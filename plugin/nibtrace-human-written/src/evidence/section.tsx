/**
 * The facts, the tier and the state of the record in the Writing record sidebar (PLAN.md
 * sections 2, 2.1 and 3.3).
 *
 * The shares describe the text as it is in the editor while the recorder holds it, published
 * at most once a second; otherwise the saved text as the server counted it. Everything about
 * the record itself (sessions, time, deletions, integrity, criteria) comes from the evidence
 * route, fetched on load, after each save, and when a session starts.
 */
import { Button, Notice, Spinner } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import {
	useEffect,
	useMemo,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import type { LiveText } from '../record/live';
import type { Evidence } from './api';
import { fetchEvidence } from './api';
import { DeleteRecord } from './delete';
import {
	countable,
	formatDuration,
	formatTime,
	share,
	tierText,
} from './display';
import { NoteEditor } from './note';
import type { Counts } from './tiers';
import { countOrigins, judgeTier } from './tiers';
import { HEADING, messageOf } from './ui';

interface Props {
	readonly live: LiveText;
	/** Deletes the user's own sessions of a post; the recording feature provides it. */
	readonly deleteRecord: ( post: number ) => Promise< number >;
}

interface EditorSelectors {
	getCurrentPostId: () => number | null;
	isSavingPost: () => boolean;
	isAutosavingPost: () => boolean;
}

const LIST = { margin: '0 0 16px' };
const TERM = { fontWeight: 600 };
const DEFINITION = { margin: '0 0 8px' };

/**
 * Renders the section.
 *
 * @param props              Props.
 * @param props.live         The text the recorder holds, or null.
 * @param props.deleteRecord Deletes the user's own sessions of a post.
 */
export function EvidenceSection( { live, deleteRecord }: Props ) {
	const postId = useSelect(
		( select ) =>
			( select( 'core/editor' ) as EditorSelectors ).getCurrentPostId(),
		[]
	);
	const saves = useFinishedSaves();
	const units = useSyncExternalStore( live.subscribe, live.get );
	const starts = useSessionStarts( units !== null );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ evidence, setEvidence ] = useState< Evidence | null >( null );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		if ( ! postId ) {
			return undefined;
		}
		let current = true;
		fetchEvidence( postId ).then(
			( answer ) => {
				if ( current ) {
					setEvidence( answer );
					setError( null );
				}
			},
			( failure: unknown ) => {
				if ( current ) {
					setError( messageOf( failure ) );
				}
			}
		);
		return () => {
			current = false;
		};
	}, [ postId, saves, starts, attempt ] );

	const liveCounts = useMemo(
		() => ( units === null ? null : countOrigins( units ) ),
		[ units ]
	);
	const facts = liveCounts ?? evidence;

	return (
		<>
			<h3 style={ HEADING }>
				{ __( 'Facts', 'nibtrace-human-written' ) }
			</h3>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }{ ' ' }
					<Button
						variant="link"
						onClick={ () => setAttempt( ( n ) => n + 1 ) }
					>
						{ __( 'Try again', 'nibtrace-human-written' ) }
					</Button>
				</Notice>
			) }
			{ facts === null ? (
				error === null && <Spinner />
			) : (
				<Shares
					counts={ facts.counts }
					excluded={ facts.excluded }
					live={ liveCounts !== null }
				/>
			) }
			{ evidence !== null && (
				<Record
					evidence={ evidence }
					counts={ liveCounts?.counts ?? evidence.counts }
				/>
			) }
			{ evidence !== null && postId && (
				<>
					<NoteEditor
						post={ postId }
						saved={ evidence.note }
						savedLink={ evidence.link }
					/>
					<DeleteRecord
						post={ postId }
						ownSessions={ evidence.ownSessions }
						deleteRecord={ deleteRecord }
						onDeleted={ () => setAttempt( ( n ) => n + 1 ) }
					/>
				</>
			) }
		</>
	);
}

/**
 * The shares of the text by origin.
 *
 * @param props          Props.
 * @param props.counts   Countable characters per origin.
 * @param props.excluded Countable characters left out of the counts.
 * @param props.live     Whether the counts are of the text in the editor or of the saved text.
 */
function Shares( {
	counts,
	excluded,
	live,
}: {
	readonly counts: Counts;
	readonly excluded: number;
	readonly live: boolean;
} ) {
	const whole = countable( counts );

	return (
		<>
			<p>
				{ live
					? __(
							'The text as it is in the editor now:',
							'nibtrace-human-written'
						)
					: __( 'The saved text:', 'nibtrace-human-written' ) }
			</p>
			<dl style={ LIST }>
				<dt style={ TERM }>
					{ __( 'Typed in the editor', 'nibtrace-human-written' ) }
				</dt>
				<dd style={ DEFINITION }>{ share( counts.typed, whole ) }</dd>
				<dt style={ TERM }>
					{ __( 'Pasted', 'nibtrace-human-written' ) }
				</dt>
				<dd style={ DEFINITION }>{ share( counts.pasted, whole ) }</dd>
				<dt style={ TERM }>
					{ __(
						'Added by tools or of unknown origin',
						'nibtrace-human-written'
					) }
				</dt>
				<dd style={ DEFINITION }>
					{ share( counts.unattributed, whole ) }
				</dd>
				<dt style={ TERM }>
					{ __( 'Not recorded', 'nibtrace-human-written' ) }
				</dt>
				<dd style={ DEFINITION }>
					{ share( counts.unrecorded, whole ) }
				</dd>
				{ excluded > 0 && (
					<>
						<dt style={ TERM }>
							{ __(
								'In quotes, code and embeds, not counted',
								'nibtrace-human-written'
							) }
						</dt>
						<dd style={ DEFINITION }>
							{ sprintf(
								/* translators: %s: number of characters. */
								_n(
									'%s character',
									'%s characters',
									excluded,
									'nibtrace-human-written'
								),
								excluded.toLocaleString()
							) }
						</dd>
					</>
				) }
			</dl>
			{ counts.unrecorded > 0 && (
				<p>
					{ sprintf(
						/* translators: %s: number of characters. */
						_n(
							'%s character is not recorded. Text counts as not recorded when it was in the post before recording started, changed outside this editor, or came after the record reached its size limit; the record cannot tell these apart.',
							'%s characters are not recorded. Text counts as not recorded when it was in the post before recording started, changed outside this editor, or came after the record reached its size limit; the record cannot tell these apart.',
							counts.unrecorded,
							'nibtrace-human-written'
						),
						counts.unrecorded.toLocaleString()
					) }
				</p>
			) }
		</>
	);
}

/**
 * The record behind the facts: time, sessions, tier, deletions and integrity.
 *
 * @param props          Props.
 * @param props.evidence Evidence from the server.
 * @param props.counts   The counts the tier is judged on.
 */
function Record( {
	evidence,
	counts,
}: {
	readonly evidence: Evidence;
	readonly counts: Counts;
} ) {
	const tier = judgeTier(
		counts,
		evidence.changedSessions,
		evidence.criteria,
		null
	);
	const { integrity } = evidence;

	return (
		<>
			<dl style={ LIST }>
				<dt style={ TERM }>
					{ __( 'Time spent writing', 'nibtrace-human-written' ) }
				</dt>
				<dd style={ DEFINITION }>
					{ formatDuration( evidence.activeMs ) }
				</dd>
				<dt style={ TERM }>
					{ __( 'Writing sessions', 'nibtrace-human-written' ) }
				</dt>
				<dd style={ DEFINITION }>
					{ evidence.sessions.toLocaleString() }
				</dd>
				{ evidence.contributors > 1 && (
					<>
						<dt style={ TERM }>
							{ __(
								'People in the record',
								'nibtrace-human-written'
							) }
						</dt>
						<dd style={ DEFINITION }>
							{ evidence.contributors.toLocaleString() }
						</dd>
					</>
				) }
			</dl>
			{ evidence.deletions.map( ( deletion ) => (
				<p key={ deletion.at }>
					{ sprintf(
						/* translators: 1: date and time; 2: number of sessions. */
						_n(
							'Part of the record was deleted by its author on %1$s (%2$s session).',
							'Part of the record was deleted by its author on %1$s (%2$s sessions).',
							deletion.sessions,
							'nibtrace-human-written'
						),
						formatTime( deletion.at ),
						deletion.sessions.toLocaleString()
					) }
				</p>
			) ) }

			<h3 style={ HEADING }>
				{ __( 'Tier', 'nibtrace-human-written' ) }
			</h3>
			<p>
				{ tierText(
					tier,
					evidence.criteria,
					evidence.changedSessions
				) }
			</p>

			<h3 style={ HEADING }>
				{ __( 'Integrity', 'nibtrace-human-written' ) }
			</h3>
			{ integrity.failing.map( ( failing ) => (
				<Notice
					key={ failing.session }
					status="warning"
					isDismissible={ false }
				>
					{ sprintf(
						/* translators: %s: date and time the session started. */
						__(
							'The session started on %s failed its integrity check: its stored record was changed after it was written.',
							'nibtrace-human-written'
						),
						formatTime( failing.startedAt )
					) }
				</Notice>
			) ) }
			{ integrity.failing.length === 0 && (
				<p>
					{ integrity.checkedAt === null
						? __(
								'No finished session has been checked yet. Finished sessions are checked in the background every hour.',
								'nibtrace-human-written'
							)
						: sprintf(
								/* translators: %s: date and time. */
								__(
									'Every checked session passed its last integrity check; the oldest of these checks ran on %s.',
									'nibtrace-human-written'
								),
								formatTime( integrity.checkedAt )
							) }
				</p>
			) }
			{ integrity.unchecked > 0 && (
				<p>
					{ sprintf(
						/* translators: %s: number of sessions. */
						_n(
							'%s finished session waits for its first check.',
							'%s finished sessions wait for their first check.',
							integrity.unchecked,
							'nibtrace-human-written'
						),
						integrity.unchecked.toLocaleString()
					) }
				</p>
			) }
		</>
	);
}

/**
 * Counts the saves that finished, autosaves left out.
 */
function useFinishedSaves(): number {
	const saving = useSelect( ( select ) => {
		const editor = select( 'core/editor' ) as EditorSelectors;
		return editor.isSavingPost() && ! editor.isAutosavingPost();
	}, [] );
	const [ finished, setFinished ] = useState( 0 );
	const wasSaving = useRef( saving );
	useEffect( () => {
		if ( wasSaving.current && ! saving ) {
			setFinished( ( n ) => n + 1 );
		}
		wasSaving.current = saving;
	}, [ saving ] );
	return finished;
}

/**
 * Counts the times a session started: the recorder's text went from none to some.
 *
 * @param recording Whether the recorder holds a text now.
 */
function useSessionStarts( recording: boolean ): number {
	const [ starts, setStarts ] = useState( 0 );
	const wasRecording = useRef( recording );
	useEffect( () => {
		if ( recording && ! wasRecording.current ) {
			setStarts( ( n ) => n + 1 );
		}
		wasRecording.current = recording;
	}, [ recording ] );
	return starts;
}
