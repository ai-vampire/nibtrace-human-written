/**
 * The current text with the origin of every character, kept up to date by applying ops.
 *
 * Mirror of the op handling in includes/Recording/Replay.php; the shared vectors in
 * tests/vectors/replay.json keep both in step.
 */
import { codePoints } from '../projection/text';
import type { Op, Origin, Run, StartUnit } from './model';
import { ORIGINS } from './model';

export interface StateUnit {
	id: string;
	chars: string[];
	origins: Origin[];
	excluded: boolean;
}

export interface RecordState {
	units: StateUnit[];
	/** Code points inserted with the moved flag (a fact for the panel, never part of the ratio). */
	moved: number;
}

/**
 * Builds a state from the start units the server returned.
 *
 * @param units Start units with their origin runs.
 */
export function stateFromStart( units: readonly StartUnit[] ): RecordState {
	return {
		units: units.map( ( unit ) => {
			const chars = codePoints( unit.text );
			return {
				id: unit.id,
				chars,
				origins: fitRuns( unit.runs, chars.length ).origins,
				excluded: unit.excluded,
			};
		} ),
		moved: 0,
	};
}

/**
 * Applies one op to the state.
 *
 * @param state State, changed in place.
 * @param op    Op to apply.
 * @return An error message when the op does not fit the state, or null.
 */
export function applyOp( state: RecordState, op: Op ): string | null {
	switch ( op.op ) {
		case 'rename': {
			const unit = findUnit( state, op.from );
			if ( ! unit ) {
				return `rename: unknown unit ${ op.from }`;
			}
			unit.id = op.to;
			return null;
		}
		case 'remove': {
			const index = findIndex( state, op.id );
			if ( index < 0 ) {
				return `remove: unknown unit ${ op.id }`;
			}
			state.units.splice( index, 1 );
			return null;
		}
		case 'exclude': {
			const unit = findUnit( state, op.id );
			if ( ! unit ) {
				return `exclude: unknown unit ${ op.id }`;
			}
			unit.excluded = op.excluded;
			return null;
		}
		case 'edit': {
			const unit = findUnit( state, op.id );
			if ( ! unit ) {
				return `edit: unknown unit ${ op.id }`;
			}
			if (
				op.at < 0 ||
				op.del < 0 ||
				op.at + op.del > unit.chars.length
			) {
				return `edit: range outside unit ${ op.id }`;
			}
			const chars = codePoints( op.ins );
			const fit = fitRuns( op.runs, chars.length );
			unit.chars.splice( op.at, op.del, ...chars );
			unit.origins.splice( op.at, op.del, ...fit.origins );
			if ( op.moved ) {
				state.moved += chars.length;
			}
			return fit.ok
				? null
				: `edit: runs do not match the inserted text in ${ op.id }`;
		}
		case 'insert': {
			const chars = codePoints( op.text );
			const fit = fitRuns( op.runs, chars.length );
			if ( op.moved ) {
				state.moved += chars.length;
			}
			const error = placeUnit(
				state,
				{
					id: op.id,
					chars,
					origins: fit.origins,
					excluded: op.excluded,
				},
				op.after
			);
			if ( error ) {
				return `insert: ${ error }`;
			}
			return fit.ok
				? null
				: `insert: runs do not match the text of ${ op.id }`;
		}
		case 'move': {
			const index = findIndex( state, op.id );
			const unit = state.units[ index ];
			if ( index < 0 || ! unit ) {
				return `move: unknown unit ${ op.id }`;
			}
			state.units.splice( index, 1 );
			const error = placeUnit( state, unit, op.after );
			return error ? `move: ${ error }` : null;
		}
	}
}

/**
 * Finds a unit by id.
 *
 * @param state State.
 * @param id    Unit id.
 */
export function findUnit(
	state: RecordState,
	id: string
): StateUnit | undefined {
	return state.units.find( ( unit ) => unit.id === id );
}

/**
 * Run-length encodes per-character origins.
 *
 * @param origins Origins, one per code point.
 */
export function toRuns( origins: readonly Origin[] ): Run[] {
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

function placeUnit(
	state: RecordState,
	unit: StateUnit,
	after: string | null
): string | null {
	if ( after === null ) {
		state.units.unshift( unit );
		return null;
	}
	const anchor = findIndex( state, after );
	if ( anchor < 0 ) {
		state.units.push( unit );
		return `unknown anchor ${ after }`;
	}
	state.units.splice( anchor + 1, 0, unit );
	return null;
}

function findIndex( state: RecordState, id: string ): number {
	return state.units.findIndex( ( unit ) => unit.id === id );
}

/**
 * Expands runs to per-character origins. A length mismatch is a recorder fault: the text is
 * then labelled unattributed, never typed, and the caller reports it.
 *
 * @param runs   Runs.
 * @param length Expected number of code points.
 */
function fitRuns(
	runs: readonly Run[],
	length: number
): { origins: Origin[]; ok: boolean } {
	const origins: Origin[] = [];
	for ( const [ count, origin ] of runs ) {
		const safe: Origin = ORIGINS.includes( origin )
			? origin
			: 'unattributed';
		for ( let i = 0; i < count; i++ ) {
			origins.push( safe );
		}
	}
	if ( origins.length === length ) {
		return { origins, ok: true };
	}
	return {
		origins: Array.from( { length }, (): Origin => 'unattributed' ),
		ok: false,
	};
}
