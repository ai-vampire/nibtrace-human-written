/**
 * The author note in the Writing record sidebar: plain text shown with the evidence (decisions
 * E5 and W15). Anyone who can edit the post can write it; it stays when the record is deleted.
 */
import { Button, Notice, TextareaControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { saveNote } from './api';
import { HEADING, messageOf } from './ui';

/** Longest note in characters, as the server checks it (includes/Evidence/AuthorNote.php). */
export const NOTE_MAX_LENGTH = 500;

interface Props {
	readonly post: number;
	/** The note as stored when the sidebar loaded it. */
	readonly saved: string;
}

/**
 * Renders the note editor.
 *
 * @param props       Props.
 * @param props.post  Post ID.
 * @param props.saved The stored note.
 */
export function NoteEditor( { post, saved }: Props ) {
	const [ text, setText ] = useState( saved );
	const [ stored, setStored ] = useState( saved );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ status, setStatus ] = useState( '' );
	const length = Array.from( text ).length;
	const tooLong = length > NOTE_MAX_LENGTH;

	async function save(): Promise< void > {
		setBusy( true );
		setError( null );
		try {
			const note = await saveNote( post, text );
			setStored( note );
			setText( note );
			setStatus(
				note === ''
					? __( 'Note removed.', 'written-by-human' )
					: __( 'Note saved.', 'written-by-human' )
			);
		} catch ( failure ) {
			setError( messageOf( failure ) );
		} finally {
			setBusy( false );
		}
	}

	return (
		<>
			<h3 style={ HEADING }>
				{ __( 'Author note', 'written-by-human' ) }
			</h3>
			<TextareaControl
				label={ __(
					'A note shown with the evidence',
					'written-by-human'
				) }
				help={ sprintf(
					/* translators: 1: characters written; 2: largest number of characters. */
					__(
						'Plain text, for example where text that counts as pasted was drafted. %1$d of %2$d characters.',
						'written-by-human'
					),
					length,
					NOTE_MAX_LENGTH
				) }
				value={ text }
				rows={ 4 }
				onChange={ ( value ) => {
					setText( value );
					setStatus( '' );
				} }
			/>
			{ tooLong && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: largest number of characters. */
						__(
							'The note can have at most %d characters.',
							'written-by-human'
						),
						NOTE_MAX_LENGTH
					) }
				</Notice>
			) }
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<Button
				variant="secondary"
				onClick={ () => void save() }
				disabled={ busy || tooLong || text === stored }
				accessibleWhenDisabled
				isBusy={ busy }
			>
				{ __( 'Save note', 'written-by-human' ) }
			</Button>
			<p role="status">{ status }</p>
		</>
	);
}
