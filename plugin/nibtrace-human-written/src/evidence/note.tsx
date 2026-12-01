/**
 * The author note in the Writing record sidebar: plain text shown with the evidence, and a link
 * to evidence elsewhere (decisions E5 and W15). Anyone who can edit the post can write them;
 * they stay when the record is deleted.
 */
import {
	Button,
	Notice,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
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
	/** The link as stored when the sidebar loaded it. */
	readonly savedLink: string;
}

/**
 * Renders the note editor.
 *
 * @param props           Props.
 * @param props.post      Post ID.
 * @param props.saved     The stored note.
 * @param props.savedLink The stored link.
 */
export function NoteEditor( { post, saved, savedLink }: Props ) {
	const [ text, setText ] = useState( saved );
	const [ stored, setStored ] = useState( saved );
	const [ link, setLink ] = useState( savedLink );
	const [ storedLink, setStoredLink ] = useState( savedLink );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ status, setStatus ] = useState( '' );
	const length = Array.from( text ).length;
	const tooLong = length > NOTE_MAX_LENGTH;

	async function save(): Promise< void > {
		const sentText = text;
		const sentLink = link.trim();
		setBusy( true );
		setError( null );
		try {
			const answer = await saveNote( post, sentText, sentLink );
			setStored( answer.note );
			setStoredLink( answer.link );
			// What was typed while the note was being saved stays, to be saved next.
			setText( ( current ) =>
				current === sentText ? answer.note : current
			);
			setLink( ( current ) =>
				current.trim() === sentLink ? answer.link : current
			);
			setStatus(
				answer.note === '' && answer.link === ''
					? __( 'Note removed.', 'nibtrace-human-written' )
					: __( 'Note saved.', 'nibtrace-human-written' )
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
				{ __( 'Author note', 'nibtrace-human-written' ) }
			</h3>
			<TextareaControl
				label={ __(
					'A note shown with the evidence',
					'nibtrace-human-written'
				) }
				help={ sprintf(
					/* translators: 1: characters written; 2: largest number of characters. */
					__(
						'Plain text, for example where text that counts as pasted was drafted. %1$d of %2$d characters.',
						'nibtrace-human-written'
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
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __(
					'Link to evidence elsewhere',
					'nibtrace-human-written'
				) }
				help={ __(
					'Optional: an http or https address shown with the note, for example a draft in another tool.',
					'nibtrace-human-written'
				) }
				value={ link }
				onChange={ ( value ) => {
					setLink( value );
					setStatus( '' );
				} }
			/>
			{ tooLong && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: largest number of characters. */
						__(
							'The note can have at most %d characters.',
							'nibtrace-human-written'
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
				disabled={
					busy ||
					tooLong ||
					( text === stored && link.trim() === storedLink )
				}
				accessibleWhenDisabled
				isBusy={ busy }
			>
				{ __( 'Save note', 'nibtrace-human-written' ) }
			</Button>
			<p role="status">{ status }</p>
		</>
	);
}
