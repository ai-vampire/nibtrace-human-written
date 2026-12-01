/**
 * The recording switch as the editor's features hear it.
 */
import { describe, expect, it } from 'vitest';

import {
	announceRecordingSwitches,
	onRecordingSwitched,
} from '../../plugin/nibtrace-human-written/src/editor/recording-switch';

/**
 * A switch whose state the test sets.
 *
 * @param kind State before the page's first reading.
 */
function fakeSwitch( kind: string ) {
	let state = { kind };
	const listeners = new Set< () => void >();
	return {
		getState: () => state,
		subscribe: ( listener: () => void ) => {
			listeners.add( listener );
			return () => {
				listeners.delete( listener );
			};
		},
		set( next: string ): void {
			state = { kind: next };
			listeners.forEach( ( listener ) => listener() );
		},
	};
}

describe( 'announceRecordingSwitches', () => {
	it( 'announces turning recording on and off, but not the first reading', () => {
		const heard: boolean[] = [];
		const stopListening = onRecordingSwitched( 'test/heard', ( on ) =>
			heard.push( on )
		);
		const recording = fakeSwitch( 'loading' );
		const stopAnnouncing = announceRecordingSwitches( recording );

		recording.set( 'on' );
		recording.set( 'off' );
		// Busy turning it on, then on, then a change of the recorder's status.
		recording.set( 'off' );
		recording.set( 'on' );
		recording.set( 'on' );

		stopAnnouncing();
		recording.set( 'off' );
		stopListening();

		expect( heard ).toEqual( [ false, true ] );
	} );

	it( 'stops calling a listener that stopped listening', () => {
		const heard: boolean[] = [];
		const stopListening = onRecordingSwitched( 'test/stopped', ( on ) =>
			heard.push( on )
		);
		const recording = fakeSwitch( 'off' );
		const stopAnnouncing = announceRecordingSwitches( recording );
		stopListening();

		recording.set( 'on' );
		stopAnnouncing();

		expect( heard ).toEqual( [] );
	} );
} );
