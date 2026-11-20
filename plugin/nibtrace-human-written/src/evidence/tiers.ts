/**
 * Counts and tiers of a text with origins (PLAN.md section 3.3). Mirror of
 * includes/Evidence/Facts.php (counting) and includes/Evidence/Tiers.php; the shared vectors
 * in tests/vectors/tiers.json keep both in step.
 */
import { codePoints, isWhitespace } from '../projection/text';
import type { Origin, Run } from '../record/model';

export type Counts = Record< Origin, number >;

/** A unit with the origin runs of its text. */
export interface UnitWithRuns {
	readonly text: string;
	readonly excluded: boolean;
	readonly runs: readonly Run[];
}

/** One criteria version; shares are whole percentages, so both languages compare integers. */
export interface Criteria {
	readonly version: number;
	readonly minCountable: number;
	readonly mostlyPercent: number;
	readonly humanPercent: number;
}

export type Tier = 'recorded' | 'mostly_human_written' | 'human_written';

/**
 * Countable characters per origin of the counted units, and the countable characters of the
 * excluded ones.
 *
 * @param units Units with runs.
 */
export function countOrigins( units: readonly UnitWithRuns[] ): {
	counts: Counts;
	excluded: number;
} {
	const counts: Counts = {
		typed: 0,
		pasted: 0,
		unattributed: 0,
		unrecorded: 0,
	};
	let excluded = 0;
	for ( const unit of units ) {
		const chars = codePoints( unit.text );
		let index = 0;
		for ( const [ length, origin ] of unit.runs ) {
			for ( let i = 0; i < length; i++, index++ ) {
				if ( isWhitespace( chars[ index ] ?? ' ' ) ) {
					continue;
				}
				if ( unit.excluded ) {
					excluded++;
				} else {
					counts[ origin ]++;
				}
			}
		}
	}
	return { counts, excluded };
}

/**
 * Judges a tier, or null when the post is not judged: no criteria in force, or no recorded
 * change.
 *
 * @param counts          Countable characters per origin.
 * @param changedSessions Sessions with at least one recorded change.
 * @param criteria        Criteria, or null.
 * @param signalsPass     Whether the composition signals pass, or null when not computed.
 */
export function judgeTier(
	counts: Counts,
	changedSessions: number,
	criteria: Criteria | null,
	signalsPass: boolean | null
): Tier | null {
	if ( criteria === null || changedSessions < 1 ) {
		return null;
	}
	const countable =
		counts.typed + counts.pasted + counts.unattributed + counts.unrecorded;
	if ( countable === 0 || countable < criteria.minCountable ) {
		return 'recorded';
	}
	if (
		signalsPass === true &&
		counts.typed * 100 >= criteria.humanPercent * countable
	) {
		return 'human_written';
	}
	if ( counts.typed * 100 >= criteria.mostlyPercent * countable ) {
		return 'mostly_human_written';
	}
	return 'recorded';
}
