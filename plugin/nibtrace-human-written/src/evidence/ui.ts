/**
 * Small pieces the parts of the evidence feature share in the Writing record sidebar.
 */
import { __ } from '@wordpress/i18n';

/** Space above each heading of the sidebar's parts. */
export const HEADING = { margin: '24px 0 8px' };

/**
 * A readable message from a failed request.
 *
 * @param error What was thrown.
 */
export function messageOf( error: unknown ): string {
	if ( typeof error === 'object' && error !== null ) {
		const message = ( error as { message?: unknown } ).message;
		if ( typeof message === 'string' && message !== '' ) {
			return message;
		}
	}
	return __( 'The request failed. Try again.', 'nibtrace-human-written' );
}
