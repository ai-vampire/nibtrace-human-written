import { describe, expect, it } from 'vitest';

import { parseEvidence } from '../../plugin/nibtrace-human-written/src/evidence/api';
import {
	formatDuration,
	percent,
	share,
	tierText,
} from '../../plugin/nibtrace-human-written/src/evidence/display';
import { judgeTier } from '../../plugin/nibtrace-human-written/src/evidence/tiers';

/**
 * An answer of the evidence route.
 *
 * @param changes Fields to replace.
 */
function answer( changes: Record< string, unknown > = {} ) {
	return {
		post: 7,
		counts: { typed: 62, pasted: 20, unattributed: 3, unrecorded: 15 },
		excluded: 12,
		moved: 4,
		sessions: 3,
		changed_sessions: 2,
		contributors: 1,
		active_ms: 4_320_000,
		first_at: '2026-11-16T09:00:00Z',
		last_at: '2026-11-16T10:12:00Z',
		tier: null,
		criteria: null,
		deletions: [ { at: '2026-11-16T11:00:00Z', sessions: 1 } ],
		integrity: {
			checked_at: '2026-11-16T12:00:00Z',
			unchecked: 1,
			failing: [ { session: 9, started_at: '2026-11-16T09:00:00Z' } ],
		},
		own_sessions: 2,
		note: 'Drafted <on paper>.',
		link: 'https://example.test/draft',
		...changes,
	};
}

describe( 'parseEvidence', () => {
	it( 'reads a complete answer', () => {
		expect( parseEvidence( answer() ) ).toEqual( {
			counts: { typed: 62, pasted: 20, unattributed: 3, unrecorded: 15 },
			excluded: 12,
			moved: 4,
			sessions: 3,
			changedSessions: 2,
			contributors: 1,
			activeMs: 4_320_000,
			firstAt: '2026-11-16T09:00:00Z',
			lastAt: '2026-11-16T10:12:00Z',
			tier: null,
			criteria: null,
			deletions: [ { at: '2026-11-16T11:00:00Z', sessions: 1 } ],
			integrity: {
				checkedAt: '2026-11-16T12:00:00Z',
				unchecked: 1,
				failing: [ { session: 9, startedAt: '2026-11-16T09:00:00Z' } ],
			},
			ownSessions: 2,
			note: 'Drafted <on paper>.',
			link: 'https://example.test/draft',
		} );
	} );

	it( 'reads criteria in force and a tier', () => {
		const evidence = parseEvidence(
			answer( {
				tier: 'mostly_human_written',
				criteria: {
					version: 1,
					min_countable: 400,
					mostly_percent: 80,
					human_percent: 98,
				},
			} )
		);

		expect( evidence?.tier ).toBe( 'mostly_human_written' );
		expect( evidence?.criteria ).toEqual( {
			version: 1,
			minCountable: 400,
			mostlyPercent: 80,
			humanPercent: 98,
		} );
	} );

	it.each( [
		[ 'a negative count', { excluded: -1 } ],
		[ 'a count that is not a whole number', { sessions: 1.5 } ],
		[ 'an unknown tier', { tier: 'certified' } ],
		[ 'criteria with a value missing', { criteria: { version: 1 } } ],
		[ 'a malformed deletion', { deletions: [ { at: 'yesterday' } ] } ],
		[ 'a time that is not a time', { last_at: 'soon' } ],
		[ 'a note that is not text', { note: 7 } ],
		[ 'a link that is not text', { link: null } ],
		[ 'no integrity', { integrity: null } ],
		[
			'counts with an origin missing',
			{ counts: { typed: 1, pasted: 0, unattributed: 0 } },
		],
	] )( 'refuses %s', ( _name, changes ) => {
		expect( parseEvidence( answer( changes ) ) ).toBeNull();
	} );

	it( 'refuses what is not an object', () => {
		expect( parseEvidence( null ) ).toBeNull();
		expect( parseEvidence( [ answer() ] ) ).toBeNull();
	} );
} );

describe( 'display', () => {
	it( 'rounds shares down, as the tiers compare them', () => {
		const counts = {
			typed: 799,
			pasted: 201,
			unattributed: 0,
			unrecorded: 0,
		};
		const criteria = {
			version: 1,
			minCountable: 0,
			mostlyPercent: 80,
			humanPercent: 98,
		};

		expect( percent( 799, 1000 ) ).toBe( 79 );
		expect( judgeTier( counts, 1, criteria, null ) ).toBe( 'recorded' );
		expect( percent( 0, 0 ) ).toBe( 0 );
	} );

	it( 'shows a share with its characters', () => {
		expect( share( 1, 3 ) ).toBe( '33% (1 character)' );
		expect( share( 2, 3 ) ).toBe( '66% (2 characters)' );
	} );

	it( 'shows durations in hours and minutes', () => {
		expect( formatDuration( 59_000 ) ).toBe( 'less than a minute' );
		expect( formatDuration( 60_000 ) ).toBe( '1 minute' );
		expect( formatDuration( 3_600_000 ) ).toBe( '1 hour' );
		expect( formatDuration( 4_320_000 ) ).toBe( '1 hour and 12 minutes' );
	} );

	it( 'says why a post is not judged, and what a tier means', () => {
		const criteria = {
			version: 1,
			minCountable: 400,
			mostlyPercent: 80,
			humanPercent: 98,
		};

		expect( tierText( null, null, 3 ) ).toContain( 'Not judged yet' );
		expect( tierText( null, criteria, 0 ) ).toContain(
			'nothing has been recorded'
		);
		expect( tierText( 'mostly_human_written', criteria, 2 ) ).toBe(
			'Mostly human-written: at least 80% of the text was typed in the editor.'
		);
		expect( tierText( 'recorded', criteria, 2 ) ).toContain( '400' );
	} );
} );
