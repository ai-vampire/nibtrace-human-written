import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import {
	LiveText,
	PUBLISH_INTERVAL_MS,
} from '../../plugin/nibtrace-human-written/src/record/live';
import type { StartUnit } from '../../plugin/nibtrace-human-written/src/record/model';

function unit( text: string ): StartUnit {
	return {
		id: 'u#0',
		text,
		excluded: false,
		runs: [ [ Array.from( text ).length, 'typed' ] ],
	};
}

describe( 'LiveText', () => {
	beforeEach( () => {
		vi.useFakeTimers();
	} );
	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'publishes at once when a session starts and null when it ends', () => {
		const live = new LiveText();
		const seen: Array< readonly StartUnit[] | null > = [];
		live.subscribe( () => seen.push( live.get() ) );
		expect( live.get() ).toBeNull();

		live.attach( () => [ unit( 'One' ) ] );
		live.detach();

		expect( seen ).toEqual( [ [ unit( 'One' ) ], null ] );
	} );

	it( 'publishes changes at most once a second, with the text as it is then', () => {
		const live = new LiveText();
		let text = 'O';
		live.attach( () => [ unit( text ) ] );
		const seen: string[] = [];
		live.subscribe( () => seen.push( live.get()?.[ 0 ]?.text ?? '' ) );

		// Four changes within the first second, then one more after it was published.
		for ( const next of [ 'On', 'One', 'One ', 'One t' ] ) {
			text = next;
			live.changed();
			vi.advanceTimersByTime( 300 );
		}
		vi.advanceTimersByTime( 300 );
		text = 'One tw';
		live.changed();
		vi.advanceTimersByTime( PUBLISH_INTERVAL_MS );

		expect( seen ).toEqual( [ 'One t', 'One tw' ] );
	} );

	it( 'publishes nothing after the session ended, even for a change already waiting', () => {
		const live = new LiveText();
		live.attach( () => [ unit( 'One' ) ] );
		live.changed();
		const listener = vi.fn();
		live.subscribe( listener );

		live.detach();
		vi.advanceTimersByTime( PUBLISH_INTERVAL_MS * 2 );
		live.changed();
		vi.advanceTimersByTime( PUBLISH_INTERVAL_MS * 2 );

		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( live.get() ).toBeNull();
	} );
} );
