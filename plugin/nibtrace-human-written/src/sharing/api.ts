/**
 * The routes of evidence links (PLAN.md section 7): list, create and revoke, with validation of
 * the answers before the sidebar shows them.
 */
import { request } from '../record/request';

/** Whether a link works. */
export type LinkState = 'active' | 'expired' | 'revoked';

/** An evidence link as the routes give it. */
export interface EvidenceLink {
	readonly id: number;
	readonly creator: { readonly id: number; readonly name: string };
	readonly own: boolean;
	readonly createdAt: string;
	readonly expiresAt: string | null;
	readonly revokedAt: string | null;
	readonly lastOpenedAt: string | null;
	readonly replay: boolean;
	readonly state: LinkState;
}

/** A new link, with its address, which is shown this once. */
export interface CreatedLink extends EvidenceLink {
	readonly url: string;
}

/** Expiry choices, in days; null means the link works until it is revoked. */
export const EXPIRY_DAYS = [ null, 7, 30, 90 ] as const;

/** One of the expiry choices. */
export type ExpiryDays = ( typeof EXPIRY_DAYS )[ number ];

/** The server answered with data the sidebar cannot use. */
export class InvalidLinkError extends Error {
	readonly code = 'nibtrace_invalid_response';
}

/**
 * Lists the post's links the user may see, newest first.
 *
 * @param post Post ID.
 */
export async function fetchLinks( post: number ): Promise< EvidenceLink[] > {
	const answer = await request< unknown >( {
		path: `/nibtrace/v1/posts/${ post }/shares`,
	} );
	if ( ! Array.isArray( answer ) ) {
		throw invalid();
	}
	return answer.map( ( item ) => parseLink( item ) ?? fail() );
}

/**
 * Creates a link of the post that covers the user's own sessions.
 *
 * @param post    Post ID.
 * @param expires Days until it expires, or null.
 * @param replay  Whether it includes the replay.
 */
export async function createLink(
	post: number,
	expires: ExpiryDays,
	replay: boolean
): Promise< CreatedLink > {
	const answer = await request< unknown >( {
		path: `/nibtrace/v1/posts/${ post }/shares`,
		method: 'POST',
		data:
			expires === null
				? { replay }
				: { replay, expires_in_days: expires },
	} );
	const link = parseLink( answer );
	const url = isRecord( answer ) ? answer.url : undefined;
	if ( link === null || typeof url !== 'string' ) {
		throw invalid();
	}
	return { ...link, url };
}

/**
 * Revokes a link.
 *
 * @param id Link ID.
 */
export async function revokeLink( id: number ): Promise< EvidenceLink > {
	const link = parseLink(
		await request< unknown >( {
			path: `/nibtrace/v1/shares/${ id }`,
			method: 'DELETE',
		} )
	);
	if ( link === null ) {
		throw invalid();
	}
	return link;
}

/**
 * Reads a link, or null when any part is missing or malformed.
 *
 * @param value Parsed JSON.
 */
export function parseLink( value: unknown ): EvidenceLink | null {
	if ( ! isRecord( value ) || ! isRecord( value.creator ) ) {
		return null;
	}
	const { creator } = value;
	if (
		typeof value.id !== 'number' ||
		typeof creator.id !== 'number' ||
		typeof creator.name !== 'string' ||
		typeof value.own !== 'boolean' ||
		typeof value.created_at !== 'string' ||
		! isTime( value.expires_at ) ||
		! isTime( value.revoked_at ) ||
		! isTime( value.last_opened_at ) ||
		typeof value.replay !== 'boolean' ||
		( value.state !== 'active' &&
			value.state !== 'expired' &&
			value.state !== 'revoked' )
	) {
		return null;
	}
	return {
		id: value.id,
		creator: { id: creator.id, name: creator.name },
		own: value.own,
		createdAt: value.created_at,
		expiresAt: value.expires_at,
		revokedAt: value.revoked_at,
		lastOpenedAt: value.last_opened_at,
		replay: value.replay,
		state: value.state,
	};
}

/**
 * Whether a value is a time the routes give, or null.
 *
 * @param value Value.
 */
function isTime( value: unknown ): value is string | null {
	return value === null || typeof value === 'string';
}

/**
 * Whether a value is a plain object.
 *
 * @param value Value.
 */
function isRecord( value: unknown ): value is Record< string, unknown > {
	return (
		typeof value === 'object' && value !== null && ! Array.isArray( value )
	);
}

function invalid(): InvalidLinkError {
	return new InvalidLinkError(
		'The server answered with evidence links the editor cannot read.'
	);
}

function fail(): never {
	throw invalid();
}
