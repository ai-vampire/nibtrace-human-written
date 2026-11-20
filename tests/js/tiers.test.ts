import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

import type {
	Counts,
	Criteria,
	UnitWithRuns,
} from '../../plugin/nibtrace-human-written/src/evidence/tiers';
import {
	countOrigins,
	judgeTier,
} from '../../plugin/nibtrace-human-written/src/evidence/tiers';

interface Vectors {
	counts: Array< {
		name: string;
		units: UnitWithRuns[];
		counts: Counts;
		excluded: number;
	} >;
	tiers: Array< {
		name: string;
		counts: Counts;
		changed: number;
		criteria: Criteria | null;
		signals: boolean | null;
		tier: string | null;
	} >;
}

const vectors = JSON.parse(
	readFileSync( new URL( '../vectors/tiers.json', import.meta.url ), 'utf8' )
) as Vectors;

describe( 'countOrigins', () => {
	it.each(
		vectors.counts.map( ( entry ) => [ entry.name, entry ] as const )
	)( '%s', ( _name, entry ) => {
		expect( countOrigins( entry.units ) ).toEqual( {
			counts: entry.counts,
			excluded: entry.excluded,
		} );
	} );
} );

describe( 'judgeTier', () => {
	it.each( vectors.tiers.map( ( entry ) => [ entry.name, entry ] as const ) )(
		'%s',
		( _name, entry ) => {
			expect(
				judgeTier(
					entry.counts,
					entry.changed,
					entry.criteria,
					entry.signals
				)
			).toBe( entry.tier );
		}
	);
} );
