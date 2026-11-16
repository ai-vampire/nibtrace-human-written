/**
 * What the server tells the recorder about the page (includes/Recording/EditorAssets.php).
 */

export interface RecordingSettings {
	/** Site ID, part of the browser storage key. */
	readonly site: number;
	/** Current user ID, part of the browser storage key. */
	readonly user: number;
	/** URL of the plugin's REST namespace, ending in a slash, for requests sent on page hide. */
	readonly restUrl: string;
	/** REST nonce at page load; apiFetch's renewed nonce is preferred when there is one. */
	readonly nonce: string;
}

/**
 * Reads the settings the server printed into the page, or null when they are missing or
 * malformed.
 *
 * @param value The value of window.writtenByHuman.
 */
export function readRecordingSettings(
	value: unknown
): RecordingSettings | null {
	if ( typeof value !== 'object' || value === null ) {
		return null;
	}
	const { site, user, restUrl, nonce } = value as Record< string, unknown >;
	if (
		typeof site !== 'number' ||
		! Number.isInteger( site ) ||
		site < 1 ||
		typeof user !== 'number' ||
		! Number.isInteger( user ) ||
		user < 1 ||
		typeof restUrl !== 'string' ||
		! restUrl.endsWith( '/' ) ||
		typeof nonce !== 'string' ||
		nonce === ''
	) {
		return null;
	}
	return { site, user, restUrl, nonce };
}
