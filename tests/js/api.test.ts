import { describe, expect, it } from 'vitest';

import {
	parseDeletedCount,
	parseStartedSession,
} from '../../plugin/nibtrace-human-written/src/record/api';
import {
	keyClass,
	mayProduceText,
} from '../../plugin/nibtrace-human-written/src/record/input';
import { readRecordingSettings } from '../../plugin/nibtrace-human-written/src/record/settings';

describe( 'parseDeletedCount', () => {
	it.each( [
		[ { deleted: 2 }, 2 ],
		[ { deleted: 0 }, 0 ],
		[ { deleted: -1 }, null ],
		[ { deleted: 1.5 }, null ],
		[ { deleted: '2' }, null ],
		[ {}, null ],
		[ null, null ],
	] )( 'reads %j as %j', ( value, expected ) => {
		expect( parseDeletedCount( value ) ).toBe( expected );
	} );
} );

describe( 'parseStartedSession', () => {
	it( 'accepts a start whose runs cover each text exactly', () => {
		const started = {
			session: 12,
			units: [
				{
					id: '0#0',
					text: 'Typed start',
					excluded: false,
					runs: [
						[ 5, 'typed' ],
						[ 6, 'unrecorded' ],
					],
				},
			],
		};

		expect( parseStartedSession( started ) ).toEqual( started );
	} );

	it.each( [
		[ 'no session', { units: [] } ],
		[ 'a session of 0', { session: 0, units: [] } ],
		[ 'units that are not a list', { session: 1, units: {} } ],
		[
			'runs that do not cover the text',
			{
				session: 1,
				units: [
					{
						id: 'a',
						text: 'abc',
						excluded: false,
						runs: [ [ 2, 'typed' ] ],
					},
				],
			},
		],
		[
			'an unknown origin',
			{
				session: 1,
				units: [
					{
						id: 'a',
						text: 'abc',
						excluded: false,
						runs: [ [ 3, 'human' ] ],
					},
				],
			},
		],
		[
			'an empty id',
			{
				session: 1,
				units: [
					{
						id: '',
						text: 'a',
						excluded: false,
						runs: [ [ 1, 'typed' ] ],
					},
				],
			},
		],
	] )( 'refuses %s', ( _name, value ) => {
		expect( parseStartedSession( value ) ).toBeNull();
	} );

	it( 'counts runs in code points', () => {
		const text = `a${ String.fromCodePoint( 0x1f600 ) }b`;

		expect(
			parseStartedSession( {
				session: 1,
				units: [
					{
						id: 'a',
						text,
						excluded: false,
						runs: [ [ 3, 'typed' ] ],
					},
				],
			} )
		).not.toBeNull();
	} );
} );

describe( 'readRecordingSettings', () => {
	it( 'reads valid settings and refuses incomplete ones', () => {
		const settings = {
			site: 1,
			user: 2,
			restUrl: 'http://example.test/wp-json/nibtrace/v1/',
			nonce: 'abc',
		};

		expect( readRecordingSettings( settings ) ).toEqual( settings );
		expect( readRecordingSettings( { ...settings, user: 0 } ) ).toBeNull();
		expect(
			readRecordingSettings( {
				...settings,
				restUrl: 'http://example.test',
			} )
		).toBeNull();
		expect( readRecordingSettings( undefined ) ).toBeNull();
	} );
} );

describe( 'keys', () => {
	const key = ( init: KeyboardEventInit & { keyCode?: number } ) =>
		( {
			ctrlKey: false,
			metaKey: false,
			altKey: false,
			shiftKey: false,
			keyCode: 0,
			...init,
		} ) as KeyboardEvent;

	it( 'classes undo, redo, structural and modifier keys', () => {
		expect( keyClass( key( { key: 'z', ctrlKey: true } ) ) ).toBe( 'undo' );
		expect(
			keyClass( key( { key: 'Z', metaKey: true, shiftKey: true } ) )
		).toBe( 'redo' );
		expect( keyClass( key( { key: 'y', ctrlKey: true } ) ) ).toBe( 'redo' );
		expect( keyClass( key( { key: 'Enter' } ) ) ).toBe( 'Enter' );
		expect( keyClass( key( { key: 'Shift' } ) ) ).toBe( 'modifier' );
		// AltGr arrives as Ctrl+Alt on Windows: never undo.
		expect(
			keyClass( key( { key: 'z', ctrlKey: true, altKey: true } ) )
		).toBe( 'other' );
	} );

	it( 'knows which keys can type text', () => {
		expect( mayProduceText( key( { key: 'a' } ) ) ).toBe( true );
		expect(
			mayProduceText( key( { key: '@', ctrlKey: true, altKey: true } ) )
		).toBe( true );
		expect( mayProduceText( key( { key: 'Process' } ) ) ).toBe( true );
		expect(
			mayProduceText( key( { key: 'Unidentified', keyCode: 229 } ) )
		).toBe( true );
		expect( mayProduceText( key( { key: 'ArrowLeft' } ) ) ).toBe( false );
		expect( mayProduceText( key( { key: 'Enter' } ) ) ).toBe( false );
	} );
} );
