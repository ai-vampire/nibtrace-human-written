/**
 * Batches not yet acknowledged by the server, kept in browser storage that survives closing
 * the tab (PLAN.md section 5, Buffer and transport). Each session has its own key, so two tabs
 * never overwrite each other's queue; the next editor load sends what an earlier one left.
 */
import type { BatchBody } from './batches';

/** The part of the Storage interface the outbox uses. */
export interface KeyValueStorage {
	readonly length: number;
	key: ( index: number ) => string | null;
	getItem: ( key: string ) => string | null;
	setItem: ( key: string, value: string ) => void;
	removeItem: ( key: string ) => void;
}

/** Batches an earlier page load left for one session. */
export interface Leftover {
	readonly session: number;
	readonly batches: BatchBody[];
}

/** Largest stored queue of one session, in UTF-16 code units (browsers allow about 5 MB). */
const MAX_STORED_LENGTH = 2_000_000;

/**
 * A short key for one WordPress install, so installs that share an origin (for example
 * example.test/a and example.test/b) never read each other's queues.
 *
 * @param restUrl URL of the install's REST namespace.
 */
export function installKey( restUrl: string ): string {
	// 32-bit FNV-1a: stable and short; it names, it does not protect.
	let hash = 0x811c9dc5;
	for ( let i = 0; i < restUrl.length; i++ ) {
		hash = Math.imul( hash ^ restUrl.charCodeAt( i ), 0x01000193 ) >>> 0; // eslint-disable-line no-bitwise -- FNV-1a.
	}
	return hash.toString( 16 ).padStart( 8, '0' );
}

/**
 * Keeps each session's queue under
 * `nibtrace:outbox:<install>:<site>:<user>:<post>:<session>`.
 */
export class Outbox {
	private readonly prefix: string;

	/**
	 * @param storage Browser storage, or null when the browser refuses it.
	 * @param install Install key (installKey()).
	 * @param site    Site ID.
	 * @param user    User ID.
	 * @param post    Post ID.
	 */
	constructor(
		private readonly storage: KeyValueStorage | null,
		install: string,
		site: number,
		user: number,
		post: number
	) {
		this.prefix = `nibtrace:outbox:${ install }:${ site }:${ user }:${ post }:`;
	}

	/**
	 * Stores a session's queue, or removes it when it is empty.
	 *
	 * @param session Session ID.
	 * @param batches Queued batches.
	 * @return False when the queue could not be kept in browser storage.
	 */
	save( session: number, batches: readonly BatchBody[] ): boolean {
		if ( ! this.storage ) {
			return false;
		}
		try {
			if ( batches.length === 0 ) {
				this.storage.removeItem( this.prefix + session );
				return true;
			}
			const value = JSON.stringify( { v: 1, batches } );
			if ( value.length > MAX_STORED_LENGTH ) {
				return false;
			}
			this.storage.setItem( this.prefix + session, value );
			return true;
		} catch {
			// Quota exceeded or storage disabled: the caller reports it in the panel.
			return false;
		}
	}

	/**
	 * Removes a session's queue.
	 *
	 * @param session Session ID.
	 */
	remove( session: number ): void {
		try {
			this.storage?.removeItem( this.prefix + session );
		} catch {
			// Nothing to clean up when storage is unavailable.
		}
	}

	/**
	 * Removes some batches from a session's stored queue and keeps the rest, which another tab
	 * may have added since the queue was read.
	 *
	 * @param session Session ID.
	 * @param seqs    Sequence numbers to remove.
	 */
	forget( session: number, seqs: readonly number[] ): void {
		if ( ! this.storage || seqs.length === 0 ) {
			return;
		}
		try {
			const queue = parseQueue(
				this.storage.getItem( this.prefix + session )
			);
			if ( queue ) {
				this.save(
					session,
					queue.filter( ( batch ) => ! seqs.includes( batch.seq ) )
				);
			}
		} catch {
			// Storage became unavailable: there is nothing left to forget.
		}
	}

	/**
	 * Removes every queue of this post, whichever session or tab it belongs to: after the user
	 * deleted their record of the post, none of it may be sent or kept.
	 */
	clear(): void {
		if ( ! this.storage ) {
			return;
		}
		try {
			for ( const key of this.keys() ) {
				this.storage.removeItem( key );
			}
		} catch {
			// Storage became unavailable: nothing is left in it to remove.
		}
	}

	/**
	 * Queues earlier page loads left behind for this post, oldest session first. Unreadable
	 * entries are removed: they cannot be sent.
	 */
	leftovers(): Leftover[] {
		if ( ! this.storage ) {
			return [];
		}
		const found: Leftover[] = [];
		try {
			for ( const key of this.keys() ) {
				const session = Number( key.slice( this.prefix.length ) );
				const batches = parseQueue( this.storage.getItem( key ) );
				if (
					! Number.isInteger( session ) ||
					session < 1 ||
					! batches
				) {
					this.storage.removeItem( key );
					continue;
				}
				found.push( { session, batches } );
			}
		} catch {
			return found;
		}
		return found.sort( ( a, b ) => a.session - b.session );
	}

	/**
	 * Storage keys of this post's queues, collected before any is removed, because removing a
	 * key shifts the indexes of the others. Throws when storage is unavailable.
	 */
	private keys(): string[] {
		const keys: string[] = [];
		if ( ! this.storage ) {
			return keys;
		}
		for ( let i = 0; i < this.storage.length; i++ ) {
			const key = this.storage.key( i );
			if ( key?.startsWith( this.prefix ) ) {
				keys.push( key );
			}
		}
		return keys;
	}
}

/**
 * Reads a stored queue, or null when it is malformed.
 *
 * @param value Stored JSON.
 */
export function parseQueue( value: string | null ): BatchBody[] | null {
	if ( value === null ) {
		return null;
	}
	let data: unknown;
	try {
		data = JSON.parse( value );
	} catch {
		return null;
	}
	if (
		typeof data !== 'object' ||
		data === null ||
		( data as { v?: unknown } ).v !== 1
	) {
		return null;
	}
	const batches = ( data as { batches?: unknown } ).batches;
	if ( ! Array.isArray( batches ) ) {
		return null;
	}
	const parsed: BatchBody[] = [];
	for ( const batch of batches as unknown[] ) {
		const seq = ( batch as { seq?: unknown } | null )?.seq;
		const body = ( batch as { body?: unknown } | null )?.body;
		if (
			typeof seq !== 'number' ||
			! Number.isInteger( seq ) ||
			seq < 1 ||
			typeof body !== 'string'
		) {
			return null;
		}
		parsed.push( { seq, body } );
	}
	return parsed.sort( ( a, b ) => a.seq - b.seq );
}
