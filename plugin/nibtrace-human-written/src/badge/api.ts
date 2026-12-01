/**
 * The route of a post's reader badge (PLAN.md section 7, decisions W24 and W28): whether the site
 * shows the badge on the post's content type, whether it is hidden on the post, and whether the
 * post's author and the others who wrote in it accepted the notice that says readers can see a
 * summary.
 */
import { request } from '../record/request';

/** The badge's state on a post. */
export interface BadgeState {
	readonly enabled: boolean;
	readonly hidden: boolean;
	readonly authorInformed: boolean;
	/** Null when the site asks the post's author only. */
	readonly othersInformed: boolean | null;
}

/** The server answered with data the sidebar cannot use. */
export class InvalidBadgeError extends Error {
	readonly code = 'nibtrace_invalid_response';
}

/**
 * The badge's state on a post.
 *
 * @param post Post ID.
 */
export async function fetchBadge( post: number ): Promise< BadgeState > {
	return parseBadge(
		await request< unknown >( {
			path: `/nibtrace/v1/posts/${ post }/badge`,
		} )
	);
}

/**
 * Hides the badge on a post, or shows it again.
 *
 * @param post   Post ID.
 * @param hidden Whether to hide it.
 */
export async function saveBadge(
	post: number,
	hidden: boolean
): Promise< BadgeState > {
	return parseBadge(
		await request< unknown >( {
			path: `/nibtrace/v1/posts/${ post }/badge`,
			method: 'PUT',
			data: { hidden },
		} )
	);
}

/**
 * Reads the route's answer.
 *
 * @param answer Decoded answer.
 */
export function parseBadge( answer: unknown ): BadgeState {
	if ( typeof answer !== 'object' || answer === null ) {
		throw new InvalidBadgeError(
			'The badge answer has an unexpected shape.'
		);
	}
	const fields = answer as Record< string, unknown >;
	const others = fields.others_informed;
	if (
		typeof fields.enabled !== 'boolean' ||
		typeof fields.hidden !== 'boolean' ||
		typeof fields.author_informed !== 'boolean' ||
		( typeof others !== 'boolean' && others !== null )
	) {
		throw new InvalidBadgeError(
			'The badge answer has an unexpected shape.'
		);
	}
	return {
		enabled: fields.enabled,
		hidden: fields.hidden,
		authorInformed: fields.author_informed,
		othersInformed: others,
	};
}
