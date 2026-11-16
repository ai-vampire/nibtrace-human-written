/**
 * The recording routes of the plugin's REST API (PLAN.md section 7), with validation of every
 * answer before the recorder uses it.
 */
import apiFetch from '@wordpress/api-fetch';

import { codePointLength } from '../projection/text';
import type { Origin, Run, StartUnit } from './model';
import { ORIGINS } from './model';
import { request } from './request';
import type { RecordingSettings } from './settings';
import type { SessionApi } from './transport';

const NAMESPACE = '/written-by-human/v1';

/** A started session: its ID and the start units with their origins. */
export interface StartedSession {
	readonly session: number;
	readonly units: StartUnit[];
}

/** The server answered with data the recorder cannot use: a fault, never retried. */
export class InvalidResponseError extends Error {
	readonly code = 'written_by_human_invalid_response';
}

/** The server calls of the recorder. */
export interface RecordingApi extends SessionApi {
	/** Starts a session; rejects with the REST error on failure. */
	start: ( post: number, content: string ) => Promise< StartedSession >;
	/**
	 * Deletes the user's own sessions of a post; resolves with how many were deleted and
	 * rejects with the REST error on failure.
	 */
	deleteRecord: ( post: number ) => Promise< number >;
}

/**
 * Creates the server calls. Ordinary requests go through apiFetch, which adds the nonce and
 * renews it when it expires; requests sent while the page is hidden use fetch with keepalive
 * (or sendBeacon where keepalive is missing), because they must leave before the page goes.
 *
 * @param settings Recording settings from the server.
 */
export function createRecordingApi(
	settings: RecordingSettings
): RecordingApi {
	const nonce = (): string =>
		apiFetch.nonceMiddleware?.nonce ?? settings.nonce;
	const hidden = ( route: string, body: string ): Promise< boolean > => {
		const url = settings.restUrl + route;
		if ( supportsKeepalive() ) {
			return fetch( url, {
				method: 'POST',
				keepalive: true,
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': nonce(),
				},
				body,
			} ).then(
				async ( response ) => {
					// Chromium holds the request's share of the 64 KB keepalive quota until
					// the body is read (M0, question 8).
					await response.text().catch( () => '' );
					return response.ok;
				},
				() => false
			);
		}
		// A beacon gives no answer, so the batch stays queued: whatever the server did not
		// store goes out again on the next load.
		const separator = url.includes( '?' ) ? '&' : '?';
		try {
			navigator.sendBeacon(
				`${ url }${ separator }_wpnonce=${ encodeURIComponent( nonce() ) }`,
				new Blob( [ body ], { type: 'application/json' } )
			);
		} catch {
			// Refused (too large, or the page is already gone): the next load sends it.
		}
		return Promise.resolve( false );
	};

	return {
		async start( post, content ) {
			const response = await request< unknown >( {
				path: `${ NAMESPACE }/sessions`,
				method: 'POST',
				data: { post, content },
			} );
			const started = parseStartedSession( response );
			if ( ! started ) {
				throw new InvalidResponseError(
					'The server answered the session start with data the recorder cannot use.'
				);
			}
			return started;
		},

		async sendBatch( session, body ) {
			await request( {
				path: `${ NAMESPACE }/sessions/${ session }/batches`,
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body,
			} );
		},

		async close( session, lastSeq, finalHash ) {
			await request( {
				path: `${ NAMESPACE }/sessions/${ session }/close`,
				method: 'POST',
				data: closeData( lastSeq, finalHash ),
			} );
		},

		sendBatchOnHide( session, body ) {
			return hidden( `sessions/${ session }/batches`, body );
		},

		closeOnHide( session, lastSeq, finalHash ) {
			void hidden(
				`sessions/${ session }/close`,
				JSON.stringify( closeData( lastSeq, finalHash ) )
			);
		},

		async deleteRecord( post ) {
			const response = await request< unknown >( {
				path: `${ NAMESPACE }/posts/${ post }/record`,
				method: 'DELETE',
			} );
			const deleted = parseDeletedCount( response );
			if ( deleted === null ) {
				throw new InvalidResponseError(
					'The server answered the record deletion with data the editor cannot use.'
				);
			}
			return deleted;
		},
	};
}

/**
 * Reads the answer to DELETE /posts/<id>/record: the number of sessions deleted, or null.
 *
 * @param value Parsed JSON.
 */
export function parseDeletedCount( value: unknown ): number | null {
	if ( typeof value !== 'object' || value === null ) {
		return null;
	}
	const { deleted } = value as { deleted?: unknown };
	return typeof deleted === 'number' &&
		Number.isInteger( deleted ) &&
		deleted >= 0
		? deleted
		: null;
}

function closeData(
	lastSeq: number,
	finalHash: string | null
): Record< string, number | string > {
	return finalHash === null
		? { last_seq: lastSeq }
		: { last_seq: lastSeq, final_hash: finalHash };
}

function supportsKeepalive(): boolean {
	return typeof Request !== 'undefined' && 'keepalive' in Request.prototype;
}

/**
 * Reads the answer to POST /sessions, or null when it is not a valid start: every unit needs
 * an id, its text, the excluded flag and runs that cover the text exactly.
 *
 * @param value Parsed JSON.
 */
export function parseStartedSession( value: unknown ): StartedSession | null {
	if ( typeof value !== 'object' || value === null ) {
		return null;
	}
	const { session, units } = value as { session?: unknown; units?: unknown };
	if (
		typeof session !== 'number' ||
		! Number.isInteger( session ) ||
		session < 1 ||
		! Array.isArray( units )
	) {
		return null;
	}
	const parsed: StartUnit[] = [];
	for ( const unit of units as unknown[] ) {
		const start = parseStartUnit( unit );
		if ( ! start ) {
			return null;
		}
		parsed.push( start );
	}
	return { session, units: parsed };
}

function parseStartUnit( value: unknown ): StartUnit | null {
	if ( typeof value !== 'object' || value === null ) {
		return null;
	}
	const { id, text, excluded, runs } = value as Record< string, unknown >;
	if (
		typeof id !== 'string' ||
		id === '' ||
		typeof text !== 'string' ||
		typeof excluded !== 'boolean' ||
		! Array.isArray( runs )
	) {
		return null;
	}
	const parsedRuns: Run[] = [];
	let covered = 0;
	for ( const run of runs as unknown[] ) {
		if ( ! Array.isArray( run ) || run.length !== 2 ) {
			return null;
		}
		const [ length, origin ] = run as [ unknown, unknown ];
		if (
			typeof length !== 'number' ||
			! Number.isInteger( length ) ||
			length < 1 ||
			! ORIGINS.includes( origin as Origin )
		) {
			return null;
		}
		parsedRuns.push( [ length, origin as Origin ] );
		covered += length;
	}
	if ( covered !== codePointLength( text ) ) {
		return null;
	}
	return { id, text, excluded, runs: parsedRuns };
}
