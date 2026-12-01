/**
 * GET /nibtrace/v1/posts/<id>/evidence (PLAN.md section 7), with validation of the
 * answer before the sidebar shows it.
 */
import { request } from '../record/request';
import type { Counts, Criteria, Tier } from './tiers';

/** One deletion of part of the record by its author. */
export interface Deletion {
	readonly at: string;
	readonly sessions: number;
}

/** What the last integrity checks of the closed sessions found. */
export interface Integrity {
	/** The oldest of the checked sessions' last checks, or null before the first check. */
	readonly checkedAt: string | null;
	/** Closed sessions waiting for their first check. */
	readonly unchecked: number;
	readonly failing: readonly { session: number; startedAt: string }[];
}

/** The evidence of a post, as the server computes it for its saved content. */
export interface Evidence {
	readonly counts: Counts;
	readonly excluded: number;
	readonly moved: number;
	readonly sessions: number;
	readonly changedSessions: number;
	readonly contributors: number;
	readonly activeMs: number;
	readonly firstAt: string | null;
	readonly lastAt: string | null;
	readonly tier: Tier | null;
	readonly criteria: Criteria | null;
	readonly deletions: readonly Deletion[];
	readonly integrity: Integrity;
	readonly ownSessions: number;
	readonly note: string;
	/** The author's link to evidence elsewhere, an http or https address, or empty. */
	readonly link: string;
}

/** The author note and link as the server stored them. */
export interface StoredNote {
	readonly note: string;
	readonly link: string;
}

/** The server answered with data the sidebar cannot use. */
export class InvalidEvidenceError extends Error {
	readonly code = 'nibtrace_invalid_response';
}

/**
 * Fetches the evidence of a post.
 *
 * @param post Post ID.
 * @return The evidence; rejects with the REST error or an InvalidEvidenceError.
 */
export async function fetchEvidence( post: number ): Promise< Evidence > {
	const evidence = parseEvidence(
		await request< unknown >( {
			path: `/nibtrace/v1/posts/${ post }/evidence`,
		} )
	);
	if ( ! evidence ) {
		throw new InvalidEvidenceError(
			'The server answered with evidence the editor cannot read.'
		);
	}
	return evidence;
}

/**
 * Writes the author note of a post and its link to evidence elsewhere; an empty note or link
 * removes it.
 *
 * @param post Post ID.
 * @param note The note, plain text.
 * @param link An http or https address, or empty.
 * @return The note and link as the server stored them; rejects with the REST error or an
 *         InvalidEvidenceError.
 */
export async function saveNote(
	post: number,
	note: string,
	link: string
): Promise< StoredNote > {
	const answer = record(
		await request< unknown >( {
			path: `/nibtrace/v1/posts/${ post }/note`,
			method: 'PUT',
			data: { note, link },
		} )
	);
	if (
		! answer ||
		typeof answer.note !== 'string' ||
		typeof answer.link !== 'string'
	) {
		throw new InvalidEvidenceError(
			'The server answered the note with data the editor cannot read.'
		);
	}
	return { note: answer.note, link: answer.link };
}

const TIERS: readonly Tier[] = [
	'recorded',
	'mostly_human_written',
	'human_written',
];

/**
 * Reads the answer of the evidence route, or null when any part is missing or malformed.
 *
 * @param value Parsed JSON.
 */
export function parseEvidence( value: unknown ): Evidence | null {
	const data = record( value );
	const counts = record( data?.counts );
	const integrity = record( data?.integrity );
	if ( ! data || ! counts || ! integrity ) {
		return null;
	}

	const typed = count( counts.typed );
	const pasted = count( counts.pasted );
	const unattributed = count( counts.unattributed );
	const unrecorded = count( counts.unrecorded );
	const excluded = count( data.excluded );
	const moved = count( data.moved );
	const sessions = count( data.sessions );
	const changedSessions = count( data.changed_sessions );
	const contributors = count( data.contributors );
	const activeMs = count( data.active_ms );
	const ownSessions = count( data.own_sessions );
	const tier =
		data.tier === null ? null : TIERS.find( ( t ) => t === data.tier );
	const criteria =
		data.criteria === null ? null : parseCriteria( data.criteria );
	const deletions = list( data.deletions, parseDeletion );
	const failing = list( integrity.failing, parseFailing );
	const unchecked = count( integrity.unchecked );
	const checkedAt = time( integrity.checked_at );
	const firstAt = time( data.first_at );
	const lastAt = time( data.last_at );
	if (
		typed === null ||
		pasted === null ||
		unattributed === null ||
		unrecorded === null ||
		excluded === null ||
		moved === null ||
		sessions === null ||
		changedSessions === null ||
		contributors === null ||
		activeMs === null ||
		ownSessions === null ||
		tier === undefined ||
		criteria === undefined ||
		deletions === null ||
		failing === null ||
		unchecked === null ||
		checkedAt === undefined ||
		firstAt === undefined ||
		lastAt === undefined ||
		typeof data.note !== 'string' ||
		typeof data.link !== 'string'
	) {
		return null;
	}

	return {
		counts: { typed, pasted, unattributed, unrecorded },
		excluded,
		moved,
		sessions,
		changedSessions,
		contributors,
		activeMs,
		firstAt,
		lastAt,
		tier,
		criteria,
		deletions,
		integrity: { checkedAt, unchecked, failing },
		ownSessions,
		note: data.note,
		link: data.link,
	};
}

function parseCriteria( value: unknown ): Criteria | undefined {
	const data = record( value );
	const version = count( data?.version );
	const minCountable = count( data?.min_countable );
	const mostlyPercent = count( data?.mostly_percent );
	const humanPercent = count( data?.human_percent );
	if (
		version === null ||
		minCountable === null ||
		mostlyPercent === null ||
		humanPercent === null
	) {
		return undefined;
	}
	return { version, minCountable, mostlyPercent, humanPercent };
}

function parseDeletion( value: unknown ): Deletion | null {
	const data = record( value );
	const at = time( data?.at );
	const sessions = count( data?.sessions );
	return at && sessions !== null ? { at, sessions } : null;
}

function parseFailing(
	value: unknown
): { session: number; startedAt: string } | null {
	const data = record( value );
	const session = count( data?.session );
	const startedAt = time( data?.started_at );
	return session !== null && startedAt ? { session, startedAt } : null;
}

/**
 * An object, or null.
 *
 * @param value Value.
 */
function record( value: unknown ): Record< string, unknown > | null {
	return typeof value === 'object' &&
		value !== null &&
		! Array.isArray( value )
		? ( value as Record< string, unknown > )
		: null;
}

/**
 * A non-negative integer, or null.
 *
 * @param value Value.
 */
function count( value: unknown ): number | null {
	return typeof value === 'number' && Number.isInteger( value ) && value >= 0
		? value
		: null;
}

/**
 * An ISO 8601 time, null when the value is null, or undefined when it is anything else.
 *
 * @param value Value.
 */
function time( value: unknown ): string | null | undefined {
	if ( value === null ) {
		return null;
	}
	return typeof value === 'string' && ! Number.isNaN( Date.parse( value ) )
		? value
		: undefined;
}

/**
 * Every item of a list read by the parser, or null when it is not a list or an item is bad.
 *
 * @param value Value.
 * @param parse Reads one item, or gives null.
 */
function list< T >(
	value: unknown,
	parse: ( item: unknown ) => T | null
): T[] | null {
	if ( ! Array.isArray( value ) ) {
		return null;
	}
	const items: T[] = [];
	for ( const item of value as unknown[] ) {
		const parsed = parse( item );
		if ( parsed === null ) {
			return null;
		}
		items.push( parsed );
	}
	return items;
}
