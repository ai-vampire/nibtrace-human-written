import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Sample } from '../../plugin/written-by-human/src/record/model';
import { emptyCounts } from '../../plugin/written-by-human/src/record/model';
import type { KeyValueStorage } from '../../plugin/written-by-human/src/record/outbox';
import {
	installKey,
	Outbox,
} from '../../plugin/written-by-human/src/record/outbox';
import type {
	SessionApi,
	TransportEvents,
} from '../../plugin/written-by-human/src/record/transport';
import {
	sendLeftover,
	SessionTransport,
	verdictOf,
} from '../../plugin/written-by-human/src/record/transport';

class MemoryStorage implements KeyValueStorage {
	readonly items = new Map< string, string >();

	get length(): number {
		return this.items.size;
	}

	key = ( index: number ): string | null =>
		[ ...this.items.keys() ][ index ] ?? null;

	getItem = ( key: string ): string | null => this.items.get( key ) ?? null;

	setItem = ( key: string, value: string ): void => {
		this.items.set( key, value );
	};

	removeItem = ( key: string ): void => {
		this.items.delete( key );
	};
}

function restError( code: string, status: number, extra = {} ) {
	return { code, message: code, data: { status, ...extra } };
}

function sample( text: string ): Sample {
	return {
		t: 1763200000000,
		ops: [
			{
				op: 'insert',
				id: 'u#0',
				after: null,
				text,
				excluded: false,
				runs: [ [ Array.from( text ).length, 'typed' ] ],
			},
		],
		ev: emptyCounts(),
	};
}

/**
 * A server that answers each batch with the next queued result.
 * @param answers
 */
function fakeApi( answers: Array< unknown > = [] ) {
	const sent: Array< { session: number; seq: number } > = [];
	const api: SessionApi & { sent: typeof sent } = {
		sent,
		sendBatch: vi.fn( async ( session: number, body: string ) => {
			sent.push( {
				session,
				seq: ( JSON.parse( body ) as { seq: number } ).seq,
			} );
			const answer = answers.shift();
			if ( answer !== undefined && answer !== 'ok' ) {
				throw answer;
			}
		} ),
		close: vi.fn( async () => undefined ),
		sendBatchOnHide: vi.fn( async () => true ),
		closeOnHide: vi.fn(),
	};
	return api;
}

function events(): TransportEvents & {
	log: string[];
} {
	const log: string[] = [];
	return {
		log,
		sending: ( state ) => log.push( `sending:${ state }` ),
		sessionOver: () => log.push( 'session-over' ),
		stop: ( reason ) => log.push( `stop:${ reason }` ),
		storage: ( kept ) => log.push( `storage:${ kept }` ),
	};
}

describe( 'verdictOf', () => {
	it.each( [
		[ { code: 'fetch_error' }, 'retry' ],
		[ { code: 'offline_error' }, 'retry' ],
		[ restError( 'written_by_human_storage_failed', 500 ), 'retry' ],
		[ restError( 'rest_cookie_invalid_nonce', 403 ), 'retry' ],
		[ restError( 'rest_not_logged_in', 401 ), 'retry' ],
		[ restError( 'written_by_human_session_closed', 409 ), 'session-over' ],
		[ restError( 'written_by_human_session_broken', 409 ), 'session-over' ],
		[ restError( 'written_by_human_no_session', 404 ), 'session-over' ],
		[ restError( 'written_by_human_batch_conflict', 409 ), 'session-over' ],
		[ restError( 'written_by_human_batch_invalid', 400 ), 'session-over' ],
		[
			restError( 'written_by_human_batch_too_large', 413 ),
			'session-over',
		],
		[ restError( 'some_other_client_error', 400 ), 'session-over' ],
		[ 'not an object', 'retry' ],
	] )( 'maps %j to %s', ( error, kind ) => {
		expect( verdictOf( error ).kind ).toBe( kind );
	} );

	it( 'stops for answers that recording cannot continue past', () => {
		expect(
			verdictOf( restError( 'written_by_human_record_full', 409 ) )
		).toEqual( { kind: 'stop', reason: 'record-full' } );
		expect(
			verdictOf( restError( 'written_by_human_content_too_large', 413 ) )
		).toEqual( { kind: 'stop', reason: 'record-full' } );
		expect(
			verdictOf( restError( 'written_by_human_recording_off', 403 ) )
		).toEqual( { kind: 'stop', reason: 'recording-off' } );
		expect( verdictOf( restError( 'rest_forbidden', 403 ) ) ).toEqual( {
			kind: 'stop',
			reason: 'forbidden',
		} );
	} );

	it( 'resends from the sequence number the server expects', () => {
		expect(
			verdictOf(
				restError( 'written_by_human_batch_out_of_order', 409, {
					expected: 3,
				} )
			)
		).toEqual( { kind: 'resend', from: 3 } );
		expect(
			verdictOf( restError( 'written_by_human_batch_out_of_order', 409 ) )
		).toEqual( { kind: 'session-over' } );
	} );
} );

describe( 'SessionTransport', () => {
	beforeEach( () => {
		vi.useFakeTimers();
	} );
	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'sends batches in order, keeps the queue in storage until each is stored, and resends the exact bytes', async () => {
		const storage = new MemoryStorage();
		const api = fakeApi( [ { code: 'fetch_error' } ] );
		const log = events();
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( storage, 'i', 1, 2, 3 ),
			log
		);

		transport.add( [ sample( 'One' ) ] );
		await vi.waitFor( () =>
			expect( log.log ).toContain( 'sending:retrying' )
		);
		expect( storage.getItem( 'wbhuman:outbox:i:1:2:3:5' ) ).not.toBeNull();

		await vi.advanceTimersByTimeAsync( 1_000 );
		await transport.send();

		const bodies = vi
			.mocked( api.sendBatch )
			.mock.calls.map( ( [ , body ] ) => body );
		expect( bodies ).toHaveLength( 2 );
		expect( bodies[ 0 ] ).toBe( bodies[ 1 ] );
		expect( log.log ).toContain( 'sending:ok' );
		expect( transport.pending ).toBe( 0 );
		expect( storage.getItem( 'wbhuman:outbox:i:1:2:3:5' ) ).toBeNull();
	} );

	it( 'drops batches the server already has and goes on from the one it expects', async () => {
		const api = fakeApi( [
			'ok',
			restError( 'written_by_human_batch_out_of_order', 409, {
				expected: 3,
			} ),
		] );
		const log = events();
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( new MemoryStorage(), 'i', 1, 2, 3 ),
			log
		);

		transport.add( [ sample( 'One' ) ] );
		await transport.send();
		// Batches 2 and 3 are queued; the server already stored 2 through a page-hide request.
		transport.add( [ sample( 'Two' ) ] );
		transport.add( [ sample( 'Three' ) ] );
		await transport.send();

		expect( api.sent.map( ( call ) => call.seq ) ).toEqual( [ 1, 2, 3 ] );
		expect( transport.pending ).toBe( 0 );
		expect( log.log ).not.toContain( 'session-over' );
	} );

	it( 'ends the session when the server takes no more of its batches', async () => {
		const storage = new MemoryStorage();
		const api = fakeApi( [
			restError( 'written_by_human_session_closed', 409 ),
		] );
		const log = events();
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( storage, 'i', 1, 2, 3 ),
			log
		);

		transport.add( [ sample( 'One' ) ] );
		await vi.waitFor( () => expect( log.log ).toContain( 'session-over' ) );

		expect( transport.isEnded ).toBe( true );
		expect( storage.items.size ).toBe( 0 );
		transport.add( [ sample( 'Two' ) ] );
		expect( api.sent ).toHaveLength( 1 );
	} );

	it( 'stops when the record is full', async () => {
		const api = fakeApi( [
			restError( 'written_by_human_record_full', 409 ),
		] );
		const log = events();
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( null, 'i', 1, 2, 3 ),
			log
		);

		transport.add( [ sample( 'One' ) ] );
		await vi.waitFor( () =>
			expect( log.log ).toContain( 'stop:record-full' )
		);
		expect( log.log ).toContain( 'storage:false' );
	} );

	it( 'sends on page hide only what fits the budget and closes only when everything fit', () => {
		const api = fakeApi();
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( new MemoryStorage(), 'i', 1, 2, 3 ),
			events()
		);
		vi.mocked( api.sendBatch ).mockImplementation(
			() => new Promise( () => undefined )
		);
		transport.add( [ sample( 'x'.repeat( 20_000 ) ) ] );
		transport.add( [ sample( 'y'.repeat( 20_000 ) ) ] );
		transport.add( [ sample( 'z'.repeat( 20_000 ) ) ] );

		transport.hide( 48_000, true, null );

		expect( api.sendBatchOnHide ).toHaveBeenCalledTimes( 2 );
		expect( api.closeOnHide ).not.toHaveBeenCalled();
	} );

	it( 'does not send a batch twice when the page fires visibilitychange and then pagehide', () => {
		const api = fakeApi();
		vi.mocked( api.sendBatchOnHide ).mockImplementation(
			() => new Promise( () => undefined )
		);
		vi.mocked( api.sendBatch ).mockImplementation(
			() => new Promise( () => undefined )
		);
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( new MemoryStorage(), 'i', 1, 2, 3 ),
			events()
		);
		transport.add( [ sample( 'x'.repeat( 20_000 ) ) ] );
		transport.add( [ sample( 'y'.repeat( 20_000 ) ) ] );

		transport.hide( 48_000, false, null );
		transport.hide( 48_000, true, null );

		expect( api.sendBatchOnHide ).toHaveBeenCalledTimes( 2 );
		expect( api.closeOnHide ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'drops its queue without sending it once the record is deleted, even when a batch in flight is answered later', async () => {
		const storage = new MemoryStorage();
		const api = fakeApi();
		let answer: () => void = () => undefined;
		vi.mocked( api.sendBatch ).mockImplementationOnce(
			() =>
				new Promise< void >( ( resolve ) => {
					answer = resolve;
				} )
		);
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( storage, 'i', 1, 2, 3 ),
			events()
		);
		transport.add( [ sample( 'One' ) ] );
		transport.add( [ sample( 'Two' ) ] );
		expect( storage.getItem( 'wbhuman:outbox:i:1:2:3:5' ) ).not.toBeNull();

		transport.discard();
		answer();
		await vi.runAllTimersAsync();

		expect( storage.items.size ).toBe( 0 );
		expect( transport.pending ).toBe( 0 );
		expect( api.sendBatch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'closes after the queue is stored', async () => {
		const api = fakeApi();
		const transport = new SessionTransport(
			5,
			api,
			new Outbox( new MemoryStorage(), 'i', 1, 2, 3 ),
			events()
		);
		transport.add( [ sample( 'One' ) ] );

		expect( await transport.close( 'f'.repeat( 64 ), 5_000 ) ).toBe( true );
		expect( api.close ).toHaveBeenCalledWith( 5, 1, 'f'.repeat( 64 ) );
	} );
} );

describe( 'sendLeftover', () => {
	it( 'sends what an earlier load left and forgets it, without closing a session another tab may still use', async () => {
		const storage = new MemoryStorage();
		const outbox = new Outbox( storage, 'i', 1, 2, 3 );
		outbox.save( 4, [
			{ seq: 2, body: '{"seq":2}' },
			{ seq: 3, body: '{"seq":3}' },
		] );
		const api = fakeApi();

		expect(
			await sendLeftover( outbox.leftovers()[ 0 ]!, api, outbox )
		).toBe( 'done' );

		expect( api.sent ).toEqual( [
			{ session: 4, seq: 2 },
			{ session: 4, seq: 3 },
		] );
		expect( api.close ).not.toHaveBeenCalled();
		expect( storage.items.size ).toBe( 0 );
	} );

	it( 'keeps a batch the owning tab added while the leftovers were sent', async () => {
		const storage = new MemoryStorage();
		const outbox = new Outbox( storage, 'i', 1, 2, 3 );
		outbox.save( 4, [ { seq: 2, body: '{"seq":2}' } ] );
		const leftover = outbox.leftovers()[ 0 ]!;
		const api = fakeApi();
		vi.mocked( api.sendBatch ).mockImplementationOnce( async () => {
			// The live tab queues batch 3 while batch 2 is on its way.
			outbox.save( 4, [
				{ seq: 2, body: '{"seq":2}' },
				{ seq: 3, body: '{"seq":3}' },
			] );
		} );

		await sendLeftover( leftover, api, outbox );

		expect( outbox.leftovers()[ 0 ]?.batches ).toEqual( [
			{ seq: 3, body: '{"seq":3}' },
		] );
	} );

	it( 'keeps the batches when the server cannot be reached', async () => {
		const storage = new MemoryStorage();
		const outbox = new Outbox( storage, 'i', 1, 2, 3 );
		outbox.save( 4, [ { seq: 2, body: '{"seq":2}' } ] );

		expect(
			await sendLeftover(
				outbox.leftovers()[ 0 ]!,
				fakeApi( [ { code: 'offline_error' } ] ),
				outbox
			)
		).toBe( 'retry' );
		expect( outbox.leftovers() ).toHaveLength( 1 );
	} );

	it( 'drops batches of a session the server already closed', async () => {
		const storage = new MemoryStorage();
		const outbox = new Outbox( storage, 'i', 1, 2, 3 );
		outbox.save( 4, [ { seq: 2, body: '{"seq":2}' } ] );

		expect(
			await sendLeftover(
				outbox.leftovers()[ 0 ]!,
				fakeApi( [
					restError( 'written_by_human_session_closed', 409 ),
				] ),
				outbox
			)
		).toBe( 'done' );
		expect( storage.items.size ).toBe( 0 );
	} );
} );

describe( 'installKey', () => {
	it( 'tells installs on one origin apart and stays the same for one install', () => {
		const a = installKey(
			'http://example.test/a/wp-json/written-by-human/v1/'
		);
		const b = installKey(
			'http://example.test/b/wp-json/written-by-human/v1/'
		);

		expect( a ).toMatch( /^[0-9a-f]{8}$/ );
		expect( a ).not.toBe( b );
		expect(
			installKey( 'http://example.test/a/wp-json/written-by-human/v1/' )
		).toBe( a );
	} );
} );

describe( 'Outbox', () => {
	it( 'lists only the sessions of this post, oldest first, and removes unreadable entries', () => {
		const storage = new MemoryStorage();
		storage.setItem(
			'wbhuman:outbox:i:1:2:3:9',
			JSON.stringify( { v: 1, batches: [ { seq: 1, body: '{}' } ] } )
		);
		storage.setItem(
			'wbhuman:outbox:i:1:2:3:4',
			JSON.stringify( { v: 1, batches: [ { seq: 5, body: '{}' } ] } )
		);
		storage.setItem( 'wbhuman:outbox:i:1:2:3:7', 'not json' );
		storage.setItem(
			'wbhuman:outbox:i:1:2:30:1',
			JSON.stringify( { v: 1, batches: [ { seq: 1, body: '{}' } ] } )
		);

		const leftovers = new Outbox( storage, 'i', 1, 2, 3 ).leftovers();

		expect( leftovers.map( ( leftover ) => leftover.session ) ).toEqual( [
			4, 9,
		] );
		expect( storage.getItem( 'wbhuman:outbox:i:1:2:3:7' ) ).toBeNull();
		expect( storage.getItem( 'wbhuman:outbox:i:1:2:30:1' ) ).not.toBeNull();
	} );

	it( 'clears every queue of this post and nothing else', () => {
		const storage = new MemoryStorage();
		const outbox = new Outbox( storage, 'i', 1, 2, 3 );
		outbox.save( 4, [ { seq: 1, body: '{}' } ] );
		outbox.save( 9, [ { seq: 2, body: '{}' } ] );
		storage.setItem( 'wbhuman:outbox:i:1:2:30:1', 'another post' );
		storage.setItem( 'unrelated', 'kept' );

		outbox.clear();

		expect( [ ...storage.items.keys() ] ).toEqual( [
			'wbhuman:outbox:i:1:2:30:1',
			'unrelated',
		] );
	} );

	it( 'reports a storage that refuses writes', () => {
		const storage = new MemoryStorage();
		storage.setItem = () => {
			throw new Error( 'QuotaExceededError' );
		};

		expect(
			new Outbox( storage, 'i', 1, 2, 3 ).save( 4, [
				{ seq: 1, body: '{}' },
			] )
		).toBe( false );
	} );
} );
