/**
 * Evidence links as the editor reads them from the routes.
 */
import { describe, expect, it } from 'vitest';

import { parseLink } from '../../plugin/nibtrace-human-written/src/sharing/api';

function answer( changes: Record< string, unknown > = {} ): unknown {
	return {
		id: 4,
		post: 9,
		creator: { id: 2, name: 'Ada' },
		own: true,
		created_at: '2026-11-16T10:00:00Z',
		expires_at: '2026-11-23T10:00:00Z',
		revoked_at: null,
		last_opened_at: null,
		replay: false,
		state: 'active',
		...changes,
	};
}

describe( 'parseLink', () => {
	it( 'reads a complete link', () => {
		expect( parseLink( answer() ) ).toEqual( {
			id: 4,
			creator: { id: 2, name: 'Ada' },
			own: true,
			createdAt: '2026-11-16T10:00:00Z',
			expiresAt: '2026-11-23T10:00:00Z',
			revokedAt: null,
			lastOpenedAt: null,
			replay: false,
			state: 'active',
		} );
	} );

	it.each( [
		[ 'an unknown state', { state: 'paused' } ],
		[ 'no creator', { creator: null } ],
		[ 'a replay that is not a boolean', { replay: 'no' } ],
		[ 'an expiry that is not a time', { expires_at: 7 } ],
	] )( 'refuses %s', ( _name, changes ) => {
		expect( parseLink( answer( changes ) ) ).toBeNull();
	} );
} );
