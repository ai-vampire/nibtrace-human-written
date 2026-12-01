/**
 * The evidence page's script (PLAN.md section 5): the text check, and the replay when the link
 * includes it. It uses no WordPress package, so the page loads nothing but its own files; the
 * words come translated from the page itself. Without crypto.subtle, which browsers offer only
 * over https or on localhost, the check's form stays hidden and the page says that the check
 * needs https.
 */
import type { Origin } from '../record/model';
import { ORIGINS } from '../record/model';
import { checkText } from './check';
import type { CheckData, CheckResult } from './check';
import { setUpReplay } from './replay-view';
import type { ReplayConfig, ReplayStrings } from './replay-view';

/** Words of the check, translated by the page. */
interface CheckStrings {
	readonly share: string;
	readonly checked: string;
	readonly unmatched: string;
	readonly tooShort: string;
	readonly nothing: string;
	readonly working: string;
	readonly failed: string;
}

/** What the page gives its script. */
interface PageData {
	readonly check: CheckData;
	readonly strings: CheckStrings;
	readonly replay: ReplayConfig | null;
}

const REPLAY_STRINGS: ReadonlyArray< keyof ReplayStrings > = [
	'play',
	'pause',
	'final',
	'back',
	'session',
	'loading',
	'failed',
	'incomplete',
	'end',
	'empty',
	'finalTitle',
	'finalIncomplete',
	'markStart',
	'markEnd',
];

/**
 * Reads the page's data, or null when it is missing or malformed.
 *
 * @param doc Document.
 */
export function readPageData( doc: Document ): PageData | null {
	const element = doc.getElementById( 'nibtrace-evidence-data' );
	let data: unknown;
	try {
		data = JSON.parse( element?.textContent ?? '' );
	} catch {
		return null;
	}
	if (
		! isRecord( data ) ||
		! isRecord( data.check ) ||
		! isRecord( data.strings )
	) {
		return null;
	}
	const { check, strings } = data;
	if (
		typeof check.salt !== 'string' ||
		typeof check.nfc !== 'boolean' ||
		typeof check.minimum !== 'number' ||
		! Array.isArray( check.hashes ) ||
		! check.hashes.every( ( hash ) => typeof hash === 'string' )
	) {
		return null;
	}
	const keys = [
		'share',
		'checked',
		'unmatched',
		'tooShort',
		'nothing',
		'working',
		'failed',
	] as const;
	if ( ! keys.every( ( key ) => typeof strings[ key ] === 'string' ) ) {
		return null;
	}
	const replay = data.replay === null ? null : readReplay( data.replay );
	if ( data.replay !== null && replay === null ) {
		return null;
	}
	return {
		check: {
			salt: check.salt,
			nfc: check.nfc,
			minimum: check.minimum,
			hashes: check.hashes as string[],
		},
		strings: strings as unknown as CheckStrings,
		replay,
	};
}

/**
 * Reads the replay's part of the page's data, or null when it is malformed.
 *
 * @param value The replay's data.
 */
function readReplay( value: unknown ): ReplayConfig | null {
	if (
		! isRecord( value ) ||
		typeof value.url !== 'string' ||
		! isRecord( value.origins ) ||
		! isRecord( value.strings )
	) {
		return null;
	}
	const { origins, strings } = value;
	if (
		! ORIGINS.every(
			( origin: Origin ) => typeof origins[ origin ] === 'string'
		) ||
		! REPLAY_STRINGS.every( ( key ) => typeof strings[ key ] === 'string' )
	) {
		return null;
	}
	return {
		url: value.url,
		origins: origins as Record< Origin, string >,
		strings: strings as unknown as ReplayStrings,
	};
}

/**
 * Sets up the text check on a document.
 *
 * @param doc    Document.
 * @param subtle Web Crypto, or undefined where the browser does not offer it.
 */
export function setUpCheck(
	doc: Document,
	subtle: SubtleCrypto | undefined
): void {
	const data = readPageData( doc );
	const form = doc.getElementById( 'nibtrace-check-form' );
	const text = doc.getElementById( 'nibtrace-check-text' );
	const result = doc.getElementById( 'nibtrace-check-result' );
	if (
		data === null ||
		! ( form instanceof HTMLFormElement ) ||
		! ( text instanceof HTMLTextAreaElement ) ||
		result === null
	) {
		return;
	}
	if ( subtle === undefined ) {
		doc.getElementById( 'nibtrace-check-unavailable' )?.removeAttribute(
			'hidden'
		);
		return;
	}

	form.removeAttribute( 'hidden' );
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		const button = form.querySelector( 'button' );
		button?.setAttribute( 'disabled', '' );
		result.replaceChildren( paragraph( doc, data.strings.working ) );
		checkText( text.value, data.check, subtle )
			.then( ( outcome ) => {
				result.replaceChildren( render( doc, outcome, data.strings ) );
			} )
			.catch( () => {
				result.replaceChildren( paragraph( doc, data.strings.failed ) );
			} )
			.finally( () => button?.removeAttribute( 'disabled' ) );
	} );
}

/**
 * The outcome as the page shows it: a list of labelled numbers, so no plural forms are needed.
 *
 * @param doc     Document.
 * @param outcome Outcome of the check.
 * @param strings Words of the check.
 */
function render(
	doc: Document,
	outcome: CheckResult,
	strings: CheckStrings
): HTMLElement {
	if ( outcome.percent === null ) {
		return paragraph( doc, strings.nothing );
	}
	const locale = doc.documentElement.lang || undefined;
	const numbers = new Intl.NumberFormat( locale );
	const share = new Intl.NumberFormat( locale, {
		style: 'percent',
		maximumFractionDigits: 0,
	} );
	const list = doc.createElement( 'dl' );
	list.className = 'nibtrace-evidence__list';
	const rows: Array< [ string, string ] > = [
		[ strings.share, share.format( outcome.percent / 100 ) ],
		[ strings.checked, numbers.format( outcome.checked ) ],
		[ strings.unmatched, numbers.format( outcome.unmatched ) ],
		[ strings.tooShort, numbers.format( outcome.tooShort ) ],
	];
	for ( const [ term, value ] of rows ) {
		const dt = doc.createElement( 'dt' );
		dt.textContent = term;
		const dd = doc.createElement( 'dd' );
		dd.textContent = value;
		list.append( dt, dd );
	}
	return list;
}

/**
 * A paragraph of text.
 *
 * @param doc  Document.
 * @param text Text.
 */
function paragraph( doc: Document, text: string ): HTMLElement {
	const element = doc.createElement( 'p' );
	element.textContent = text;
	return element;
}

/**
 * Whether a value is a plain object.
 *
 * @param value Value.
 */
function isRecord( value: unknown ): value is Record< string, unknown > {
	return (
		typeof value === 'object' && value !== null && ! Array.isArray( value )
	);
}

if ( typeof document !== 'undefined' ) {
	setUpCheck( document, globalThis.crypto?.subtle );
	const replay = readPageData( document )?.replay;
	if ( replay ) {
		setUpReplay( document, replay );
	}
}
