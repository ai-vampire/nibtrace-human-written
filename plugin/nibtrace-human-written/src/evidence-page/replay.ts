/**
 * The replay's model (PLAN.md section 5, decisions E7, W20 and W22): the routes' answers, a
 * session's text with the origin of every character as its changes are applied, the pauses
 * between the changes, and the text as runs of one origin. It applies ops with the recorder's
 * own state (src/record/state.ts), so the replay shows what the record holds.
 */
import { codePointLength } from '../projection/text';
import type { Op, Origin, StartUnit } from '../record/model';
import { ORIGINS } from '../record/model';
import { applyOp, stateFromStart, toRuns } from '../record/state';
import type { RecordState } from '../record/state';

/** One of the creator's sessions, as GET /evidence/<token> lists it. */
export interface ReplaySession {
	readonly index: number;
	readonly startedAt: string;
}

/** The changes of one sample: its client time and ops. */
export interface ReplaySample {
	readonly t: number;
	readonly ops: readonly Op[];
}

/** One page of a session's changes. */
export interface ChangesPage {
	/** The start state, on the session's first page only. */
	readonly start: readonly StartUnit[] | null;
	readonly samples: readonly ReplaySample[];
	/** The batch to continue after, or null at the end of the session. */
	readonly next: number | null;
	/** Whether the stored record stopped being readable. */
	readonly incomplete: boolean;
}

/** A unit of the text as runs of one origin each. */
export interface RenderedUnit {
	readonly id: string;
	readonly runs: ReadonlyArray< {
		readonly text: string;
		readonly origin: Origin;
	} >;
}

/** Longest pause kept between two changes when pauses are shortened, in milliseconds. */
export const SHORT_PAUSE_MS = 1_500;

/**
 * The start state of a session in a replay. A unit whose text the creator's session before left
 * exactly as it is keeps the origins it had there (decision W22); all other text counts as
 * already there, whoever wrote it (decision W20). Within a session no other text is
 * unrecorded, so the replay shows that origin as "already in the post".
 *
 * @param units    Start units of the session.
 * @param previous The text at the end of the creator's session before, if any.
 */
export function replayStart(
	units: readonly StartUnit[],
	previous: RecordState | null = null
): RecordState {
	// Units are matched by their text, each earlier unit at most once.
	const kept = new Map< string, Origin[][] >();
	for ( const unit of previous?.units ?? [] ) {
		const text = unit.chars.join( '' );
		kept.set( text, [ ...( kept.get( text ) ?? [] ), unit.origins ] );
	}
	return stateFromStart(
		units.map( ( unit ) => {
			const origins = kept.get( unit.text )?.shift();
			return {
				...unit,
				runs:
					origins === undefined
						? [
								[
									codePointLength( unit.text ),
									'unrecorded',
								] as const,
							]
						: toRuns( origins ),
			};
		} )
	);
}

/**
 * Applies a sample's ops.
 *
 * @param state  State, changed in place.
 * @param sample Sample.
 * @return The units the sample changed, or null when an op does not fit, where the session's
 *         replay stops.
 */
export function applySample(
	state: RecordState,
	sample: ReplaySample
): string[] | null {
	const changed: string[] = [];
	for ( const op of sample.ops ) {
		if ( applyOp( state, op ) !== null ) {
			return null;
		}
		if ( op.op === 'edit' || op.op === 'insert' || op.op === 'move' ) {
			changed.push( op.id );
		} else if ( op.op === 'rename' ) {
			changed.push( op.to );
		}
	}
	return changed;
}

/**
 * The pause before a sample, after the one before it: the real gap, at most SHORT_PAUSE_MS when
 * pauses are shortened.
 *
 * @param previous Time of the sample before, or null for a session's first sample.
 * @param current  Time of this sample.
 * @param shorten  Whether to shorten long pauses.
 */
export function pauseBefore(
	previous: number | null,
	current: number,
	shorten: boolean
): number {
	if ( previous === null ) {
		return 0;
	}
	const gap = Math.max( 0, current - previous );
	return shorten ? Math.min( gap, SHORT_PAUSE_MS ) : gap;
}

/**
 * The text of a state as units of runs of one origin each.
 *
 * @param state State.
 */
export function renderState( state: RecordState ): RenderedUnit[] {
	return state.units.map( ( unit ) => {
		const runs: Array< { text: string; origin: Origin } > = [];
		unit.chars.forEach( ( char, position ) => {
			const origin = unit.origins[ position ] ?? 'unrecorded';
			const last = runs[ runs.length - 1 ];
			if ( last && last.origin === origin ) {
				last.text += char;
			} else {
				runs.push( { text: char, origin } );
			}
		} );
		return { id: unit.id, runs };
	} );
}

/**
 * Reads the list of sessions, or null when the answer is malformed.
 *
 * @param data Decoded answer.
 */
export function parseSessions( data: unknown ): ReplaySession[] | null {
	if ( ! isRecord( data ) || ! Array.isArray( data.sessions ) ) {
		return null;
	}
	const sessions: ReplaySession[] = [];
	for ( const session of data.sessions ) {
		if (
			! isRecord( session ) ||
			typeof session.index !== 'number' ||
			typeof session.started_at !== 'string'
		) {
			return null;
		}
		sessions.push( {
			index: session.index,
			startedAt: session.started_at,
		} );
	}
	return sessions;
}

/**
 * Reads a page of changes, or null when the answer is malformed. The ops were checked by the
 * server when they were recorded and again when they were read; only their shape is checked
 * here, and an op that does not fit stops the session's replay.
 *
 * @param data Decoded answer.
 */
export function parseChanges( data: unknown ): ChangesPage | null {
	if (
		! isRecord( data ) ||
		! Array.isArray( data.samples ) ||
		typeof data.incomplete !== 'boolean' ||
		! ( data.next === null || typeof data.next === 'number' ) ||
		! ( data.start === null || Array.isArray( data.start ) )
	) {
		return null;
	}
	const start = data.start === null ? null : parseUnits( data.start );
	if ( data.start !== null && start === null ) {
		return null;
	}
	const samples: ReplaySample[] = [];
	for ( const sample of data.samples ) {
		if (
			! isRecord( sample ) ||
			typeof sample.t !== 'number' ||
			! Array.isArray( sample.ops ) ||
			! sample.ops.every(
				( op ) => isRecord( op ) && typeof op.op === 'string'
			)
		) {
			return null;
		}
		samples.push( { t: sample.t, ops: sample.ops as Op[] } );
	}
	return { start, samples, next: data.next, incomplete: data.incomplete };
}

/**
 * Reads start units.
 *
 * @param units Decoded units.
 */
function parseUnits( units: readonly unknown[] ): StartUnit[] | null {
	const parsed: StartUnit[] = [];
	for ( const unit of units ) {
		if (
			! isRecord( unit ) ||
			typeof unit.id !== 'string' ||
			typeof unit.text !== 'string' ||
			typeof unit.excluded !== 'boolean' ||
			! Array.isArray( unit.runs ) ||
			! unit.runs.every(
				( run ) =>
					Array.isArray( run ) &&
					typeof run[ 0 ] === 'number' &&
					ORIGINS.includes( run[ 1 ] as Origin )
			)
		) {
			return null;
		}
		parsed.push( {
			id: unit.id,
			text: unit.text,
			excluded: unit.excluded,
			runs: unit.runs as StartUnit[ 'runs' ],
		} );
	}
	return parsed;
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
