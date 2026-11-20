/**
 * Compares two unit lists and describes the change as ops, without origins yet (PLAN.md
 * section 5, Differ and classifier).
 *
 * Units are matched by id (a block's clientId plus segment). Units whose id changed are paired
 * by identical text, then by a shared beginning and end; that covers the first edit after load
 * (the start units have path ids, not clientIds) and blocks replaced with the same text. Order
 * changes keep the longest increasing run of units in place and move the rest.
 */
import type { Unit } from '../projection/project';
import { codePoints } from '../projection/text';

export type RawOp =
	| { readonly op: 'rename'; readonly from: string; readonly to: string }
	| { readonly op: 'remove'; readonly id: string }
	| {
			readonly op: 'exclude';
			readonly id: string;
			readonly excluded: boolean;
	  }
	| {
			readonly op: 'edit';
			readonly id: string;
			readonly at: number;
			readonly del: number;
			readonly ins: string;
	  }
	| {
			readonly op: 'insert';
			readonly id: string;
			readonly after: string | null;
			readonly text: string;
			readonly excluded: boolean;
	  }
	| {
			readonly op: 'move';
			readonly id: string;
			readonly after: string | null;
	  };

/**
 * Describes how `previous` became `next`.
 *
 * @param previous Units before.
 * @param next     Units after.
 */
export function diffUnits(
	previous: readonly Unit[],
	next: readonly Unit[]
): RawOp[] {
	const ops: RawOp[] = [];
	const previousIds = new Set( previous.map( ( unit ) => unit.id ) );
	const nextById = new Map( next.map( ( unit ) => [ unit.id, unit ] ) );
	const renamed = new Map< string, string >();
	const renamedTargets = new Set< string >();

	// 1. Pair units that lost their id with new units of identical text.
	const lostByText = new Map< string, Unit[] >();
	for ( const unit of previous ) {
		if ( ! nextById.has( unit.id ) ) {
			const list = lostByText.get( unit.text ) ?? [];
			list.push( unit );
			lostByText.set( unit.text, list );
		}
	}
	for ( const unit of next ) {
		if ( previousIds.has( unit.id ) ) {
			continue;
		}
		const match = lostByText.get( unit.text )?.shift();
		if ( match ) {
			renamed.set( match.id, unit.id );
			renamedTargets.add( unit.id );
			ops.push( { op: 'rename', from: match.id, to: unit.id } );
		}
	}

	// 2. Pair the rest by a shared beginning and end: an id change and an edit in one sample.
	const lostRest = previous.filter(
		( unit ) => ! nextById.has( unit.id ) && ! renamed.has( unit.id )
	);
	for ( const unit of next ) {
		if ( previousIds.has( unit.id ) || renamedTargets.has( unit.id ) ) {
			continue;
		}
		let best: Unit | null = null;
		let bestScore = 0;
		for ( const candidate of lostRest ) {
			if ( renamed.has( candidate.id ) ) {
				continue;
			}
			const score = sharedEnds( candidate.text, unit.text );
			if ( score > bestScore ) {
				best = candidate;
				bestScore = score;
			}
		}
		if (
			best &&
			bestScore >=
				Math.max(
					4,
					0.5 *
						Math.min(
							codePoints( best.text ).length,
							codePoints( unit.text ).length
						)
				)
		) {
			renamed.set( best.id, unit.id );
			renamedTargets.add( unit.id );
			ops.push( { op: 'rename', from: best.id, to: unit.id } );
		}
	}

	// 3. Removals.
	let working = previous.map( ( unit ) => ( {
		...unit,
		id: renamed.get( unit.id ) ?? unit.id,
	} ) );
	for ( const unit of working ) {
		if ( ! nextById.has( unit.id ) ) {
			ops.push( { op: 'remove', id: unit.id } );
		}
	}
	working = working.filter( ( unit ) => nextById.has( unit.id ) );

	// 4. Exclusion changes and text edits of the units that stay.
	for ( const unit of working ) {
		const target = nextById.get( unit.id );
		if ( ! target ) {
			continue;
		}
		if ( target.excluded !== unit.excluded ) {
			ops.push( {
				op: 'exclude',
				id: unit.id,
				excluded: target.excluded,
			} );
		}
		if ( target.text !== unit.text ) {
			ops.push( textEdit( unit.id, unit.text, target.text ) );
		}
	}

	// 5. Order: in final order, insert new units and move the displaced ones after their final
	// predecessor.
	const workingIndex = new Map(
		working.map( ( unit, index ) => [ unit.id, index ] )
	);
	const sequence: number[] = [];
	for ( const unit of next ) {
		const index = workingIndex.get( unit.id );
		if ( index !== undefined ) {
			sequence.push( index );
		}
	}
	const stay = new Set(
		longestIncreasingSubsequence( sequence ).map(
			( index ) => working[ index ]?.id
		)
	);
	let after: string | null = null;
	for ( const unit of next ) {
		if ( ! workingIndex.has( unit.id ) ) {
			ops.push( {
				op: 'insert',
				id: unit.id,
				after,
				text: unit.text,
				excluded: unit.excluded,
			} );
		} else if ( ! stay.has( unit.id ) ) {
			ops.push( { op: 'move', id: unit.id, after } );
		}
		after = unit.id;
	}

	return ops;
}

/**
 * One edit per unit: the common prefix and suffix, in code points, stay.
 *
 * @param id     Unit id.
 * @param before Text before.
 * @param after  Text after.
 */
export function textEdit( id: string, before: string, after: string ): RawOp {
	const a = codePoints( before );
	const b = codePoints( after );
	let start = 0;
	while (
		start < a.length &&
		start < b.length &&
		a[ start ] === b[ start ]
	) {
		start++;
	}
	let endA = a.length;
	let endB = b.length;
	while ( endA > start && endB > start && a[ endA - 1 ] === b[ endB - 1 ] ) {
		endA--;
		endB--;
	}
	return {
		op: 'edit',
		id,
		at: start,
		del: endA - start,
		ins: b.slice( start, endB ).join( '' ),
	};
}

/**
 * Length of the common prefix plus the common suffix, in code points, without overlap.
 *
 * @param a First text.
 * @param b Second text.
 */
export function sharedEnds( a: string, b: string ): number {
	const x = codePoints( a );
	const y = codePoints( b );
	const limit = Math.min( x.length, y.length );
	let prefix = 0;
	while ( prefix < limit && x[ prefix ] === y[ prefix ] ) {
		prefix++;
	}
	let suffix = 0;
	while (
		suffix < limit - prefix &&
		x[ x.length - 1 - suffix ] === y[ y.length - 1 - suffix ]
	) {
		suffix++;
	}
	return prefix + suffix;
}

/**
 * Values of one longest strictly increasing subsequence.
 *
 * @param sequence Numbers.
 */
export function longestIncreasingSubsequence(
	sequence: readonly number[]
): number[] {
	const tails: number[] = [];
	const previousIndex: number[] = new Array< number >( sequence.length ).fill(
		-1
	);
	for ( let i = 0; i < sequence.length; i++ ) {
		const value = sequence[ i ] ?? 0;
		let low = 0;
		let high = tails.length;
		while ( low < high ) {
			const middle = Math.floor( ( low + high ) / 2 );
			if ( ( sequence[ tails[ middle ] ?? 0 ] ?? 0 ) < value ) {
				low = middle + 1;
			} else {
				high = middle;
			}
		}
		if ( low > 0 ) {
			previousIndex[ i ] = tails[ low - 1 ] ?? -1;
		}
		tails[ low ] = i;
	}
	const values: number[] = [];
	for (
		let k = tails.length > 0 ? ( tails[ tails.length - 1 ] ?? -1 ) : -1;
		k >= 0;
		k = previousIndex[ k ] ?? -1
	) {
		values.push( sequence[ k ] ?? 0 );
	}
	return values.reverse();
}
