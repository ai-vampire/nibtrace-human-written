/**
 * Turns samples into batch bodies: the exact bytes the server stores and hashes (PLAN.md
 * section 3.4). Every body stays under a byte limit, so a long paste is split across samples
 * and batches and the last batch always fits a page-hide request.
 */
import type { Op, Origin, Run, Sample } from './model';
import { emptyCounts } from './model';

/** Largest batch body in UTF-8 bytes: below the server's 64 KB and the 48 KB page-hide budget. */
export const MAX_BATCH_BYTES = 32_000;

/** Room kept beside an op's text and runs for ids, keys, the sample time and the event counts. */
const ENVELOPE_BYTES = 2_048;

/** A batch as it is queued, persisted and sent: its sequence number and exact body. */
export interface BatchBody {
	readonly seq: number;
	readonly body: string;
}

const encoder = new TextEncoder();

/**
 * Size of a text in UTF-8 bytes.
 *
 * @param text Text.
 */
export function byteLength( text: string ): number {
	return encoder.encode( text ).length;
}

/**
 * The body of one batch.
 *
 * @param seq     Sequence number, from 1.
 * @param samples Samples, in order.
 */
export function encodeBatch( seq: number, samples: readonly Sample[] ): string {
	return JSON.stringify( { seq, samples } );
}

/**
 * Packs samples into batch bodies of at most `maxBytes` each, numbered from `firstSeq`.
 *
 * @param samples  Samples, in order.
 * @param firstSeq Sequence number of the first batch.
 * @param maxBytes Largest body in bytes.
 */
export function packBatches(
	samples: readonly Sample[],
	firstSeq: number,
	maxBytes: number = MAX_BATCH_BYTES
): BatchBody[] {
	const overhead = byteLength( encodeBatch( Number.MAX_SAFE_INTEGER, [] ) );
	const batches: BatchBody[] = [];
	let current: Sample[] = [];
	let size = 0;
	const cut = (): void => {
		const seq = firstSeq + batches.length;
		batches.push( { seq, body: encodeBatch( seq, current ) } );
		current = [];
		size = 0;
	};

	for ( const sample of samples.flatMap( ( whole ) =>
		splitSample( whole, maxBytes )
	) ) {
		const bytes = byteLength( JSON.stringify( sample ) );
		const separator = current.length > 0 ? 1 : 0;
		if (
			current.length > 0 &&
			overhead + size + separator + bytes > maxBytes
		) {
			cut();
		}
		size += ( current.length > 0 ? 1 : 0 ) + bytes;
		current.push( sample );
	}
	if ( current.length > 0 ) {
		cut();
	}
	return batches;
}

/**
 * Splits a sample whose body would not fit a batch into several samples with the same time.
 * The first part keeps the event counts; the others carry none, so totals stay the same.
 *
 * @param sample   Sample.
 * @param maxBytes Largest batch body in bytes.
 */
export function splitSample( sample: Sample, maxBytes: number ): Sample[] {
	const budget = maxBytes - ENVELOPE_BYTES;
	if ( byteLength( JSON.stringify( sample ) ) <= budget ) {
		return [ sample ];
	}

	const parts: Op[][] = [];
	let current: Op[] = [];
	let size = 0;
	for ( const op of sample.ops.flatMap( ( whole ) =>
		splitOp( whole, budget )
	) ) {
		const bytes = byteLength( JSON.stringify( op ) ) + 1;
		if ( current.length > 0 && size + bytes > budget ) {
			parts.push( current );
			current = [];
			size = 0;
		}
		current.push( op );
		size += bytes;
	}
	parts.push( current );

	return parts.map( ( ops, index ) => ( {
		t: sample.t,
		ops,
		ev: index === 0 ? sample.ev : emptyCounts(),
	} ) );
}

/**
 * Splits an insert or edit whose text would not fit into consecutive ops on the same unit:
 * an insert becomes an insert of the first piece followed by edits appending the rest.
 *
 * @param op     Op.
 * @param budget Largest op in bytes.
 */
export function splitOp( op: Op, budget: number ): Op[] {
	if ( op.op !== 'insert' && op.op !== 'edit' ) {
		return [ op ];
	}
	if ( byteLength( JSON.stringify( op ) ) <= budget ) {
		return [ op ];
	}

	const text = op.op === 'insert' ? op.text : op.ins;
	const pieces = chunkText( text, op.runs, budget );
	const moved = op.moved ? { moved: true as const } : {};
	const ops: Op[] = [];
	let at = op.op === 'insert' ? 0 : op.at;
	pieces.forEach( ( piece, index ) => {
		if ( index === 0 && op.op === 'insert' ) {
			ops.push( {
				op: 'insert',
				id: op.id,
				after: op.after,
				text: piece.text,
				excluded: op.excluded,
				runs: piece.runs,
				...moved,
			} );
		} else {
			ops.push( {
				op: 'edit',
				id: op.id,
				at,
				del: index === 0 && op.op === 'edit' ? op.del : 0,
				ins: piece.text,
				runs: piece.runs,
				...moved,
			} );
		}
		at += piece.length;
	} );
	return ops;
}

/**
 * Cuts a text with its origin runs into pieces whose JSON stays within a byte budget.
 * Sizes are upper bounds per code point, so a piece may come out a little smaller than allowed.
 *
 * @param text   Text.
 * @param runs   Origin runs covering the text.
 * @param budget Largest piece in bytes, text and runs together.
 */
function chunkText(
	text: string,
	runs: readonly Run[],
	budget: number
): Array< { text: string; runs: Run[]; length: number } > {
	const origins: Origin[] = [];
	for ( const [ count, origin ] of runs ) {
		for ( let i = 0; i < count; i++ ) {
			origins.push( origin );
		}
	}

	const pieces: Array< { text: string; runs: Run[]; length: number } > = [];
	let chars: string[] = [];
	let pieceOrigins: Origin[] = [];
	let size = 0;
	const cut = (): void => {
		pieces.push( {
			text: chars.join( '' ),
			runs: runsOf( pieceOrigins ),
			length: chars.length,
		} );
		chars = [];
		pieceOrigins = [];
		size = 0;
	};

	let index = 0;
	for ( const char of text ) {
		const origin = origins[ index ] ?? 'unattributed';
		const startsRun = pieceOrigins[ pieceOrigins.length - 1 ] !== origin;
		const cost = jsonBytes( char ) + ( startsRun ? origin.length + 12 : 0 );
		if ( chars.length > 0 && size + cost > budget ) {
			cut();
		}
		size +=
			chars.length === 0 ? jsonBytes( char ) + origin.length + 12 : cost;
		chars.push( char );
		pieceOrigins.push( origin );
		index++;
	}
	if ( chars.length > 0 ) {
		cut();
	}
	return pieces;
}

function runsOf( origins: readonly Origin[] ): Run[] {
	const runs: Array< [ number, Origin ] > = [];
	for ( const origin of origins ) {
		const last = runs[ runs.length - 1 ];
		if ( last && last[ 1 ] === origin ) {
			last[ 0 ]++;
		} else {
			runs.push( [ 1, origin ] );
		}
	}
	return runs;
}

/**
 * Upper bound of the bytes one code point takes inside a JSON string.
 *
 * @param char One code point.
 */
function jsonBytes( char: string ): number {
	const code = char.codePointAt( 0 ) ?? 0;
	if ( char === '"' || char === '\\' ) {
		return 2;
	}
	if ( code < 0x20 || ( code >= 0xd800 && code <= 0xdfff ) ) {
		return 6;
	}
	if ( code < 0x80 ) {
		return 1;
	}
	if ( code < 0x800 ) {
		return 2;
	}
	return code < 0x10000 ? 3 : 4;
}
