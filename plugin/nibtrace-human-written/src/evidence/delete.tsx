/**
 * Deleting one's own record of a post from the Writing record sidebar, behind a confirmation
 * dialog (PLAN.md section 4, decision W15). Only the user's own sessions go; the note stays.
 * Other features say in the dialog what else goes with them (src/editor/record-deletion.ts).
 */
import { Button, Modal, Notice } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { RecordDeletionNotes } from '../editor/record-deletion';
import { HEADING, messageOf } from './ui';

interface Props {
	readonly post: number;
	/** The user's own sessions in the record. */
	readonly ownSessions: number;
	/** Deletes them; the recording feature provides it. */
	readonly deleteRecord: ( post: number ) => Promise< number >;
	/** Called once they are deleted. */
	readonly onDeleted: () => void;
}

const ACTIONS = {
	display: 'flex',
	gap: '8px',
	justifyContent: 'flex-end',
	marginTop: '16px',
};

/**
 * Renders the button, the dialog and the result.
 *
 * @param props              Props.
 * @param props.post         Post ID.
 * @param props.ownSessions  The user's own sessions in the record.
 * @param props.deleteRecord Deletes them.
 * @param props.onDeleted    Called once they are deleted.
 */
export function DeleteRecord( {
	post,
	ownSessions,
	deleteRecord,
	onDeleted,
}: Props ) {
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ result, setResult ] = useState( '' );
	const status = useRef< HTMLParagraphElement >( null );

	// The button may go with the deleted sessions, so focus moves to the result.
	useEffect( () => {
		if ( result !== '' ) {
			status.current?.focus();
		}
	}, [ result ] );

	if ( ownSessions === 0 && result === '' ) {
		return null;
	}

	async function confirm(): Promise< void > {
		setBusy( true );
		setError( null );
		try {
			const deleted = await deleteRecord( post );
			setOpen( false );
			setResult(
				sprintf(
					/* translators: %d: number of sessions. */
					_n(
						'Your writing record of this post was deleted (%d session).',
						'Your writing record of this post was deleted (%d sessions).',
						deleted,
						'nibtrace-human-written'
					),
					deleted
				)
			);
			onDeleted();
		} catch ( failure ) {
			setError( messageOf( failure ) );
		} finally {
			setBusy( false );
		}
	}

	return (
		<>
			<h3 style={ HEADING }>
				{ __( 'Your record', 'nibtrace-human-written' ) }
			</h3>
			{ ownSessions > 0 && (
				<>
					<p>
						{ sprintf(
							/* translators: %d: number of sessions. */
							_n(
								'You recorded %d session in this post.',
								'You recorded %d sessions in this post.',
								ownSessions,
								'nibtrace-human-written'
							),
							ownSessions
						) }
					</p>
					<Button
						variant="secondary"
						isDestructive
						onClick={ () => {
							setResult( '' );
							setError( null );
							setOpen( true );
						} }
					>
						{ __(
							'Delete my writing record',
							'nibtrace-human-written'
						) }
					</Button>
				</>
			) }
			<p ref={ status } tabIndex={ -1 } role="status">
				{ result }
			</p>
			{ open && (
				<Modal
					title={ __(
						'Delete your writing record of this post?',
						'nibtrace-human-written'
					) }
					onRequestClose={ () => {
						if ( ! busy ) {
							setOpen( false );
						}
					} }
				>
					<p>
						{ sprintf(
							/* translators: %d: number of sessions. */
							_n(
								'This deletes the %d session you recorded in this post: the text you typed, pasted and deleted, and when. It cannot be undone.',
								'This deletes the %d sessions you recorded in this post: the text you typed, pasted and deleted, and when. It cannot be undone.',
								ownSessions,
								'nibtrace-human-written'
							),
							ownSessions
						) }
					</p>
					<p>
						{ __(
							"Other people's sessions stay. Text that someone else's later session already holds keeps its origin, and the evidence says that part of the record was deleted by its author. The author note stays.",
							'nibtrace-human-written'
						) }
					</p>
					<p>
						{ __(
							'If recording is on, it goes on in a new session, in which the text now in the post counts as not recorded.',
							'nibtrace-human-written'
						) }
					</p>
					<RecordDeletionNotes />
					{ error !== null && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<div style={ ACTIONS }>
						<Button
							variant="tertiary"
							onClick={ () => setOpen( false ) }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Cancel', 'nibtrace-human-written' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							onClick={ () => void confirm() }
							isBusy={ busy }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __(
								'Delete my record',
								'nibtrace-human-written'
							) }
						</Button>
					</div>
				</Modal>
			) }
		</>
	);
}
