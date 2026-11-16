/**
 * Gives every piece of inserted text an origin (PLAN.md section 3.2, including decision P11).
 *
 * Rules, in order, for text inserted during one sample window:
 * 1. A paste or drop happened. The inserted text keeps the origin of its source only when the
 *    pasted text equals what was copied, cut or dragged inside this post; any other paste is
 *    pasted, even when the same words already occur in the post.
 * 2. Text-input events that count as typing put at least as many countable characters into the
 *    same block, and no single event was too large: typed.
 * 3. Otherwise, text found in the record of removed text or elsewhere in the post keeps its
 *    source's origin (undo, redo, block splits and merges, duplicated blocks); anything else
 *    is unattributed.
 */
import {
	codePointLength,
	codePoints,
	countableLength,
	isWhitespace,
} from '../projection/text';
import type { RawOp } from './differ';
import type { EventCounts, Op, Origin, Run } from './model';
import type { RecordState, StateUnit } from './state';
import { toRuns } from './state';

export interface ClassifyLimits {
	/** Largest single text-input event, in code points, still treated as typing. */
	readonly maxTypedChunk: number;
	/** Shortest text that may be matched against the current post (copies). */
	readonly minCopyMatch: number;
}

/** Values proposed by M0 (SPIKE-REPORT.md, Proposed values); the largest event is provisional. */
export const DEFAULT_LIMITS: ClassifyLimits = {
	maxTypedChunk: 64,
	minCopyMatch: 4,
};

/** What the recorder knows about one sample window besides the event counts. */
export interface ClassifyContext {
	/** A paste or drop whose text equals what was copied, cut or dragged inside this post. */
	readonly internalTransfer: boolean;
	/** Countable characters typed into each block (keyed by clientId) in this window. */
	readonly typedByBlock: ReadonlyMap< string, number >;
}

/**
 * The block a unit belongs to: unit ids are "<clientId>#<segment>", or
 * "<clientId>/<path>#<segment>" for text a block serialises outside its inner blocks.
 *
 * @param unitId Unit id.
 */
export function blockKey( unitId: string ): string {
	const beforeHash = unitId.split( '#' )[ 0 ] ?? unitId;
	return beforeHash.split( '/' )[ 0 ] ?? beforeHash;
}

/** Bounded record of the text removed in the session, with the origins of its characters. */
export class SourceRecord {
	private readonly entries: Array< {
		text: string;
		origins: Origin[];
		length: number;
	} > = [];

	private size = 0;

	/**
	 * @param limit Code points kept; the oldest entries go first (200,000 proposed in M0).
	 */
	constructor( private readonly limit = 200_000 ) {}

	add( chars: readonly string[], origins: readonly Origin[] ): void {
		if ( chars.length === 0 ) {
			return;
		}
		this.entries.push( {
			text: chars.join( '' ),
			origins: [ ...origins ],
			length: chars.length,
		} );
		this.size += chars.length;
		while ( this.size > this.limit && this.entries.length > 1 ) {
			this.size -= this.entries.shift()?.length ?? 0;
		}
	}

	find( text: string ): Origin[] | null {
		for ( let i = this.entries.length - 1; i >= 0; i-- ) {
			const entry = this.entries[ i ];
			const found = entry
				? originsAt( entry.text, entry.origins, text )
				: null;
			if ( found ) {
				return found;
			}
		}
		return null;
	}
}

function originsAt(
	haystack: string,
	origins: readonly Origin[],
	needle: string
): Origin[] | null {
	const index = haystack.indexOf( needle );
	if ( index < 0 ) {
		return null;
	}
	const start = codePointLength( haystack.slice( 0, index ) );
	return origins.slice( start, start + codePointLength( needle ) );
}

function findInUnits(
	units: readonly StateUnit[],
	text: string
): Origin[] | null {
	for ( const unit of units ) {
		const found = originsAt( unit.chars.join( '' ), unit.origins, text );
		if ( found ) {
			return found;
		}
	}
	return null;
}

/**
 * Looks text up without its outer whitespace, which a unit's trimming can attach to an insertion
 * (a space typed at a block's end only shows once something follows it). The whitespace takes the
 * origin of its neighbour; it is never countable.
 *
 * @param text   Inserted text.
 * @param lookup Search for the text without outer whitespace.
 */
function findIgnoringOuterWhitespace(
	text: string,
	lookup: ( core: string ) => Origin[] | null
): Origin[] | null {
	const chars = codePoints( text );
	let start = 0;
	while ( start < chars.length && isWhitespace( chars[ start ] ?? '' ) ) {
		start++;
	}
	let end = chars.length;
	while ( end > start && isWhitespace( chars[ end - 1 ] ?? '' ) ) {
		end--;
	}
	if ( start === end ) {
		return null;
	}
	const core = lookup( chars.slice( start, end ).join( '' ) );
	if ( ! core ) {
		return null;
	}
	const first = core[ 0 ] ?? 'unattributed';
	const last = core[ core.length - 1 ] ?? 'unattributed';
	return [
		...Array.from( { length: start }, () => first ),
		...core,
		...Array.from( { length: chars.length - end }, () => last ),
	];
}

/**
 * Turns raw ops into ops with origins.
 *
 * @param raw     Raw ops of one sample, in order.
 * @param state   State before the sample.
 * @param record  Removed text so far; this sample's removals are added to it.
 * @param events  Event counts of the sample window.
 * @param context Typing per block and paste matching of the window.
 * @param limits  Limits.
 */
export function classify(
	raw: readonly RawOp[],
	state: RecordState,
	record: SourceRecord,
	events: EventCounts,
	context: ClassifyContext,
	limits: ClassifyLimits = DEFAULT_LIMITS
): Op[] {
	// Pass 1: put every removed piece into the record before any insertion is judged.
	const byId = new Map( state.units.map( ( unit ) => [ unit.id, unit ] ) );
	for ( const op of raw ) {
		if ( op.op === 'rename' ) {
			const unit = byId.get( op.from );
			if ( unit ) {
				byId.delete( op.from );
				byId.set( op.to, unit );
			}
		} else if ( op.op === 'remove' ) {
			const unit = byId.get( op.id );
			if ( unit ) {
				record.add( unit.chars, unit.origins );
			}
		} else if ( op.op === 'edit' && op.del > 0 ) {
			const unit = byId.get( op.id );
			if ( unit ) {
				record.add(
					unit.chars.slice( op.at, op.at + op.del ),
					unit.origins.slice( op.at, op.at + op.del )
				);
			}
		}
	}

	// Pass 2: judge the insertions.
	const pasted = events.pasteEvents + events.dropEvents > 0;
	const typingPlausible =
		events.typedEvents > 0 && events.maxTypedChunk <= limits.maxTypedChunk;
	const budgets = new Map( context.typedByBlock );

	const inherit = ( text: string ): Origin[] | null =>
		findIgnoringOuterWhitespace(
			text,
			( core ) =>
				record.find( core ) ??
				( codePointLength( core ) >= limits.minCopyMatch
					? findInUnits( state.units, core )
					: null )
		);
	const inheritCopy = ( text: string ): Origin[] | null =>
		findIgnoringOuterWhitespace(
			text,
			( core ) => record.find( core ) ?? findInUnits( state.units, core )
		);

	const judge = (
		text: string,
		unitId: string
	): { runs: Run[]; moved: boolean } => {
		const length = codePointLength( text );
		if ( length === 0 ) {
			return { runs: [], moved: false };
		}
		if ( pasted ) {
			const source = context.internalTransfer
				? inheritCopy( text )
				: null;
			return source
				? { runs: toRuns( source ), moved: true }
				: { runs: [ [ length, 'pasted' ] ], moved: false };
		}
		// The budget is in countable characters: whitespace trimmed at a unit's end can
		// reappear inside an insertion with no event, and it never counts anyway.
		const countable = countableLength( text );
		const block = blockKey( unitId );
		const budget = budgets.get( block ) ?? 0;
		if ( typingPlausible && budget >= countable ) {
			budgets.set( block, budget - countable );
			return { runs: [ [ length, 'typed' ] ], moved: false };
		}
		const source = inherit( text );
		return source
			? { runs: toRuns( source ), moved: true }
			: { runs: [ [ length, 'unattributed' ] ], moved: false };
	};

	return raw.map( ( op ): Op => {
		switch ( op.op ) {
			case 'edit': {
				const { runs, moved } = judge( op.ins, op.id );
				return moved ? { ...op, runs, moved: true } : { ...op, runs };
			}
			case 'insert': {
				const { runs, moved } = judge( op.text, op.id );
				return moved ? { ...op, runs, moved: true } : { ...op, runs };
			}
			default:
				return op;
		}
	} );
}
