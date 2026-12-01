/**
 * The current user's recording switch: GET and PUT /nibtrace/v1/me/preferences.
 */
import { request } from './request';

/**
 * Version of the recording notice the panel shows (includes/Settings/Preferences.php,
 * RECORDING_NOTICE). Turning recording on accepts exactly this version; version 2 adds that
 * readers can see a summary under the author's posts (decision W24).
 */
export const RECORDING_NOTICE_VERSION = 2;

const PATH = '/nibtrace/v1/me/preferences';

/**
 * Whether recording is on for the current user (only with the current notice accepted).
 */
export async function isRecordingOn(): Promise< boolean > {
	return parseRecording( await request< unknown >( { path: PATH } ) );
}

/**
 * Turns recording on, accepting the notice the panel showed, or off.
 *
 * @param on New state.
 * @return Whether recording is on afterwards.
 */
export async function setRecording( on: boolean ): Promise< boolean > {
	return parseRecording(
		await request< unknown >( {
			path: PATH,
			method: 'PUT',
			data: on
				? {
						accept_recording_notice: RECORDING_NOTICE_VERSION,
						recording: true,
					}
				: { recording: false },
		} )
	);
}

function parseRecording( response: unknown ): boolean {
	const recording =
		typeof response === 'object' && response !== null
			? ( response as { recording?: unknown } ).recording
			: undefined;
	if ( typeof recording !== 'boolean' ) {
		throw new Error( 'The preferences answer has no recording state.' );
	}
	return recording;
}
