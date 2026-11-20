/**
 * apiFetch with a time limit, so one stalled request can never hold the recorder.
 */
import apiFetch from '@wordpress/api-fetch';
import type { APIFetchOptions } from '@wordpress/api-fetch';

/** A request still unanswered after this long is given up and treated as a network failure. */
export const REQUEST_TIMEOUT_MS = 20_000;

/** The request was given up; the transport retries it like a network failure. */
export class RequestTimeoutError extends Error {
	readonly code = 'fetch_error';
}

/**
 * Sends a request through apiFetch and gives up after REQUEST_TIMEOUT_MS.
 *
 * @param options apiFetch options.
 * @return The parsed answer; rejects with the REST error, or a RequestTimeoutError.
 */
export async function request< T >(
	options: APIFetchOptions< true >
): Promise< T > {
	const signal = AbortSignal.timeout( REQUEST_TIMEOUT_MS );
	try {
		return await apiFetch< T >( { ...options, signal } );
	} catch ( error ) {
		if ( signal.aborted ) {
			throw new RequestTimeoutError(
				`The request to ${ options.path ?? 'the server' } timed out.`
			);
		}
		throw error;
	}
}
