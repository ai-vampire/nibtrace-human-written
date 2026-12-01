/**
 * Deleting one's own record of a post, as the editor's features share it (decision T8): the
 * dialog that confirms the deletion shows what other features put in its slot, and features
 * that keep data derived from the record hear when it was deleted. A feature that is left out
 * simply adds nothing.
 */
import { createSlotFill } from '@wordpress/components';
import { addAction, doAction, removeAction } from '@wordpress/hooks';

/** What a feature adds to the deletion dialog, and where the dialog shows it. */
export const { Fill: RecordDeletionNote, Slot: RecordDeletionNotes } =
	createSlotFill( 'NibtraceRecordDeletionNotes' );

const RECORD_DELETED = 'nibtrace-human-written.recordDeleted';

/**
 * Tells the features that the user's own record of a post was deleted.
 *
 * @param post Post ID.
 */
export function announceRecordDeleted( post: number ): void {
	doAction( RECORD_DELETED, post );
}

/**
 * Calls back whenever the user's own record of a post was deleted.
 *
 * @param namespace Unique name of the listener.
 * @param callback  Called with the post ID.
 * @return Stops listening.
 */
export function onRecordDeleted(
	namespace: string,
	callback: ( post: number ) => void
): () => void {
	addAction( RECORD_DELETED, namespace, ( post: unknown ) => {
		if ( typeof post === 'number' ) {
			callback( post );
		}
	} );
	return () => {
		removeAction( RECORD_DELETED, namespace );
	};
}
