/**
 * The text check of the evidence page (PLAN.md section 5, decision E6): how much of a text the
 * reader received is in the post as judged, computed in the browser so the text is never sent.
 * It mirrors includes/Sharing/TextCheck.php; the shared vectors in
 * tests/vectors/text-check.json keep both sides in step.
 */
import { countableLength, WHITESPACE_CLASS } from '../projection/text';

/** What the page gives the check: the link's salt, the normal form and the paragraph hashes. */
export interface CheckData {
	readonly salt: string;
	readonly nfc: boolean;
	readonly minimum: number;
	readonly hashes: readonly string[];
}

/** The outcome of a check. */
export interface CheckResult {
	/** Paragraphs long enough to check. */
	readonly checked: number;
	/** Checked paragraphs that match no paragraph of the post. */
	readonly unmatched: number;
	/** Paragraphs shorter than the minimum, which are not checked. */
	readonly tooShort: number;
	/**
	 * Whole percent of the checked paragraphs' countable characters that lie in matching
	 * paragraphs, rounded down; null when nothing could be checked.
	 */
	readonly percent: number | null;
}

/**
 * Characters that change on the way to a reader, and their common form: typographic quotes,
 * dashes and three dots become plain, invisible characters go (TextCheck::REPLACEMENTS).
 */
const REPLACEMENTS = new Map< string, string >( [
	...mapped( [ 0xad, 0x200b, 0x200c, 0x200d, 0x2060, 0xfeff ], '' ),
	...mapped( [ 0x2018, 0x2019, 0x201a, 0x201b, 0x2032 ], "'" ),
	...mapped( [ 0x201c, 0x201d, 0x201e, 0x201f, 0x2033 ], '"' ),
	...mapped(
		[ 0x2010, 0x2011, 0x2012, 0x2013, 0x2014, 0x2015, 0x2212 ],
		'-'
	),
	...mapped( [ 0x2026 ], '...' ),
] );

const REPLACEABLE = new RegExp(
	`[${ [ ...REPLACEMENTS.keys() ].join( '' ) }]`,
	'gu'
);
const HYPHEN_RUN = /-{2,}/g;
const WHITESPACE_RUN = new RegExp( `${ WHITESPACE_CLASS }+`, 'gu' );
const OUTER_SPACES = /^ +| +$/g;
const LINE_BREAK = new RegExp(
	`\\r\\n|[\\r\\n${ String.fromCodePoint( 0x2028, 0x2029 ) }]`,
	'u'
);

/**
 * Pairs of characters, given as code points, with what replaces them.
 *
 * @param codePoints  Code points.
 * @param replacement Their common form.
 */
function mapped(
	codePoints: readonly number[],
	replacement: string
): Array< [ string, string ] > {
	return codePoints.map( ( codePoint ) => [
		String.fromCodePoint( codePoint ),
		replacement,
	] );
}

/**
 * The normal form of a paragraph: NFC when asked, invisible characters removed, typographic
 * quotes, dashes and three dots made plain, runs of hyphens and of whitespace made one, and the
 * ends trimmed.
 *
 * @param text Paragraph.
 * @param nfc  Whether to normalise to NFC, as the server does when it can.
 */
export function normaliseParagraph( text: string, nfc: boolean ): string {
	const composed = nfc ? text.normalize( 'NFC' ) : text;
	return composed
		.replace(
			REPLACEABLE,
			( character ) => REPLACEMENTS.get( character ) ?? ''
		)
		.replace( HYPHEN_RUN, '-' )
		.replace( WHITESPACE_RUN, ' ' )
		.replace( OUTER_SPACES, '' );
}

/**
 * Splits a text into its lines, each in the normal form, empty ones left out.
 *
 * @param text Text.
 * @param nfc  Whether to normalise to NFC.
 */
export function splitParagraphs( text: string, nfc: boolean ): string[] {
	return text
		.split( LINE_BREAK )
		.map( ( line ) => normaliseParagraph( line, nfc ) )
		.filter( ( paragraph ) => paragraph !== '' );
}

/**
 * Keys an HMAC-SHA-256 with the salt's characters, as PHP's hash_hmac() does.
 *
 * @param salt   Salt.
 * @param subtle Web Crypto.
 */
export function hmacKey(
	salt: string,
	subtle: SubtleCrypto
): Promise< CryptoKey > {
	return subtle.importKey(
		'raw',
		new TextEncoder().encode( salt ),
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		[ 'sign' ]
	);
}

/**
 * The hash of a paragraph in the normal form, in lower-case hexadecimal.
 *
 * @param paragraph Paragraph in the normal form.
 * @param key       Key from hmacKey().
 * @param subtle    Web Crypto.
 */
export async function hashParagraph(
	paragraph: string,
	key: CryptoKey,
	subtle: SubtleCrypto
): Promise< string > {
	const signature = await subtle.sign(
		'HMAC',
		key,
		new TextEncoder().encode( paragraph )
	);
	return Array.from( new Uint8Array( signature ), ( byte ) =>
		byte.toString( 16 ).padStart( 2, '0' )
	).join( '' );
}

/** U+FFFD, which stands for a lone surrogate, as TextEncoder writes it too. */
const REPLACEMENT_CHARACTER = String.fromCharCode( 0xfffd );

/**
 * The text with every lone surrogate replaced by U+FFFD. A paste can cut a surrogate pair in
 * two, and one broken character must not stop the check of every other paragraph.
 *
 * @param text Text.
 */
export function wellFormed( text: string ): string {
	let result = '';
	for ( let index = 0; index < text.length; index++ ) {
		const code = text.charCodeAt( index );
		if ( code >= 0xd800 && code <= 0xdbff ) {
			const next = text.charCodeAt( index + 1 );
			if ( next >= 0xdc00 && next <= 0xdfff ) {
				result += text.slice( index, index + 2 );
				index++;
			} else {
				result += REPLACEMENT_CHARACTER;
			}
		} else if ( code >= 0xdc00 && code <= 0xdfff ) {
			result += REPLACEMENT_CHARACTER;
		} else {
			result += text.charAt( index );
		}
	}
	return result;
}

/**
 * Checks a text against the post's paragraph hashes.
 *
 * @param text   The text the reader received.
 * @param data   What the page gives the check.
 * @param subtle Web Crypto.
 */
export async function checkText(
	text: string,
	data: CheckData,
	subtle: SubtleCrypto
): Promise< CheckResult > {
	const hashes = new Set( data.hashes );
	const key = await hmacKey( data.salt, subtle );
	let checked = 0;
	let unmatched = 0;
	let tooShort = 0;
	let checkedCountable = 0;
	let matchedCountable = 0;

	for ( const paragraph of splitParagraphs( wellFormed( text ), data.nfc ) ) {
		const countable = countableLength( paragraph );
		if ( countable < data.minimum ) {
			tooShort++;
			continue;
		}
		checked++;
		checkedCountable += countable;
		if ( hashes.has( await hashParagraph( paragraph, key, subtle ) ) ) {
			matchedCountable += countable;
		} else {
			unmatched++;
		}
	}

	return {
		checked,
		unmatched,
		tooShort,
		percent:
			checkedCountable > 0
				? Math.floor( ( matchedCountable * 100 ) / checkedCountable )
				: null,
	};
}
