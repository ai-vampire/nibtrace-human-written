/**
 * Projects parsed blocks into plain-text units (PLAN.md section 3.2, Counting).
 *
 * Mirror of includes/Projection/Projector.php. Both sides read the same block HTML (the
 * default block parser's innerContent), so they produce identical units; the shared vectors
 * in tests/vectors/projection.json keep them in step.
 */
import { normaliseText } from './text';

/** One run of a block's own text, in document order. */
export interface Unit {
	readonly id: string;
	readonly text: string;
	readonly excluded: boolean;
}

/** Blocks whose text is reported apart and left out of the typed ratio (decision P7). */
export const EXCLUDED_BLOCKS: ReadonlySet< string > = new Set( [
	'core/quote',
	'core/pullquote',
	'core/code',
	'core/preformatted',
	'core/embed',
	'core/html',
	'core/shortcode',
] );

/**
 * Elements whose content PHP's HTML Tag Processor treats as one atomic token, or that a
 * browser template does not expose as ordinary text; their text is skipped on both sides.
 */
export const SKIPPED_TEXT_ELEMENTS: ReadonlySet< string > = new Set( [
	'SCRIPT',
	'STYLE',
	'TEXTAREA',
	'TITLE',
	'IFRAME',
	'NOEMBED',
	'NOFRAMES',
	'XMP',
	'NOSCRIPT',
] );

/** The shape the default block serialization parser returns (like PHP's parse_blocks()). */
export interface ParsedBlock {
	readonly blockName: string | null;
	readonly innerBlocks: readonly ParsedBlock[];
	readonly innerContent: ReadonlyArray< string | null >;
}

/** Extracts the text of an HTML fragment. */
export type ExtractText = ( html: string ) => string;

/** Maps a block's index path to the id used for its units. */
export type IdForPath = ( path: readonly number[] ) => string;

/**
 * Ids from the index path, as the PHP projector makes them: "0", "0.1", ...
 *
 * @param path Index path of the block.
 */
export const pathIds: IdForPath = ( path ) => path.join( '.' );

/**
 * Projects parsed blocks into units. A block's own text is split wherever an inner block
 * sits, so units follow document order; unit ids are "<block id>#<segment>".
 *
 * @param blocks  Parsed blocks.
 * @param idFor   Id of a block from its index path.
 * @param extract Text extraction.
 */
export function projectParsed(
	blocks: readonly ParsedBlock[],
	idFor: IdForPath,
	extract: ExtractText
): Unit[] {
	const units: Unit[] = [];
	blocks.forEach( ( block, index ) =>
		walk( block, [ index ], false, idFor, extract, units )
	);
	return units;
}

function walk(
	block: ParsedBlock,
	path: readonly number[],
	excludedAncestor: boolean,
	idFor: IdForPath,
	extract: ExtractText,
	units: Unit[]
): void {
	const excluded =
		excludedAncestor ||
		EXCLUDED_BLOCKS.has( block.blockName ?? 'core/freeform' );
	let buffer = '';
	let segment = 0;
	let inner = 0;

	const flush = (): void => {
		const text = normaliseText( extract( buffer ) );
		if ( text !== '' ) {
			units.push( {
				id: `${ idFor( path ) }#${ segment }`,
				text,
				excluded,
			} );
		}
		segment++;
		buffer = '';
	};

	for ( const part of block.innerContent ) {
		if ( part === null ) {
			flush();
			const child = block.innerBlocks[ inner ];
			if ( child ) {
				walk(
					child,
					[ ...path, inner ],
					excluded,
					idFor,
					extract,
					units
				);
			}
			inner++;
			continue;
		}
		buffer += part;
	}
	flush();
}

/**
 * Text extraction with the browser's HTML parser: decoded text nodes, and BR as a line break.
 *
 * @param doc Document that creates the parsing template.
 */
export function createDomExtractor( doc: Document ): ExtractText {
	const template = doc.createElement( 'template' );
	return ( html ) => {
		if ( html === '' ) {
			return '';
		}
		template.innerHTML = html;
		let text = '';
		const walker = doc.createTreeWalker(
			template.content,
			// Elements and text nodes: NodeFilter.SHOW_ELEMENT and NodeFilter.SHOW_TEXT.
			// eslint-disable-next-line no-bitwise -- Combining NodeFilter flags.
			NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT
		);
		for (
			let node = walker.nextNode();
			node !== null;
			node = walker.nextNode()
		) {
			if ( insideSkippedElement( node ) ) {
				continue;
			}
			if ( node.nodeType === node.TEXT_NODE ) {
				text += ( node as Text ).data;
			} else if ( ( node as Element ).tagName.toUpperCase() === 'BR' ) {
				text += '\n';
			}
		}
		return text;
	};
}

function insideSkippedElement( node: Node ): boolean {
	for (
		let element = node.parentElement;
		element !== null;
		element = element.parentElement
	) {
		if ( SKIPPED_TEXT_ELEMENTS.has( element.tagName.toUpperCase() ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Joins units into the projection text, one line feed between units.
 *
 * @param units Units.
 */
export function joinUnits( units: readonly Unit[] ): string {
	return units.map( ( unit ) => unit.text ).join( '\n' );
}
