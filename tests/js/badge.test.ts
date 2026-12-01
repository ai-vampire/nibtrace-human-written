/**
 * The badge's state as the editor reads it from its route.
 */
import { describe, expect, it } from 'vitest';

import {
	InvalidBadgeError,
	parseBadge,
} from '../../plugin/nibtrace-human-written/src/badge/api';

describe( 'parseBadge', () => {
	it( 'reads a complete answer', () => {
		expect(
			parseBadge( {
				enabled: true,
				hidden: false,
				author_informed: true,
				others_informed: false,
			} )
		).toEqual( {
			enabled: true,
			hidden: false,
			authorInformed: true,
			othersInformed: false,
		} );
	} );

	it( 'reads that the site asks the author only', () => {
		expect(
			parseBadge( {
				enabled: true,
				hidden: false,
				author_informed: true,
				others_informed: null,
			} ).othersInformed
		).toBeNull();
	} );

	it.each( [
		[ 'nothing', null ],
		[ 'a string', 'yes' ],
		[
			'a missing field',
			{ enabled: true, hidden: false, author_informed: true },
		],
		[
			'a field that is not a boolean',
			{
				enabled: 'yes',
				hidden: false,
				author_informed: true,
				others_informed: true,
			},
		],
		[
			'others informed as a string',
			{
				enabled: true,
				hidden: false,
				author_informed: true,
				others_informed: 'no',
			},
		],
	] )( 'refuses %s', ( _name, answer ) => {
		expect( () => parseBadge( answer ) ).toThrow( InvalidBadgeError );
	} );
} );
