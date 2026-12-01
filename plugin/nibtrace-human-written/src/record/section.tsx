/**
 * The recording part of the Writing record sidebar: the consent gate while recording is off,
 * and the recorder's status while it is on (PLAN.md sections 2.1 and 4). Its summary is the
 * one line the Post tab shows.
 */
import { Button, Notice, Spinner } from '@wordpress/components';
import { useSyncExternalStore } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import type { RecordingController, RecordingPanelState } from './controller';
import type { RecorderStatus } from './recorder';

interface Props {
	readonly controller: RecordingController;
}

/**
 * Renders the section.
 *
 * @param props            Props.
 * @param props.controller The page's recording controller.
 */
export function RecordingSection( { controller }: Props ) {
	const state = useSyncExternalStore(
		controller.subscribe,
		controller.getState
	);

	switch ( state.kind ) {
		case 'loading':
			return <Spinner />;

		case 'unavailable':
			return (
				<Notice status="warning" isDismissible={ false }>
					{ state.message }
				</Notice>
			);

		case 'off':
			return (
				<>
					<p>
						<strong>
							{ __(
								'Recording is off.',
								'nibtrace-human-written'
							) }
						</strong>
					</p>
					{ /* Version 2 of the recording notice (src/record/preferences.ts). */ }
					<p>
						{ __(
							'Records the text you add and remove, and when, in short intervals, including text you delete later.',
							'nibtrace-human-written'
						) }
					</p>
					<p>
						{ __(
							'Text already in the post when you turn recording on counts as unrecorded.',
							'nibtrace-human-written'
						) }
					</p>
					<p>
						{ __(
							'If this site shows the writing record badge, readers can see a summary of the record under the posts you write in: the time spent writing, the sessions, and how much was typed and pasted. You can hide it on any post.',
							'nibtrace-human-written'
						) }
					</p>
					{ state.error && (
						<Notice status="error" isDismissible={ false }>
							{ state.error }
						</Notice>
					) }
					<Button
						variant="primary"
						isBusy={ state.busy }
						disabled={ state.busy }
						onClick={ () => void controller.turnOn() }
					>
						{ __( 'Turn recording on', 'nibtrace-human-written' ) }
					</Button>
				</>
			);

		case 'on':
			return (
				<>
					<RecorderMessage status={ state.recorder } />
					{ state.error && (
						<Notice status="error" isDismissible={ false }>
							{ state.error }
						</Notice>
					) }
					{ /* Also after the recorder stopped by itself: the switch is still on. */ }
					<Button
						variant="secondary"
						isBusy={ state.busy }
						disabled={ state.busy }
						onClick={ () => void controller.turnOff() }
					>
						{ __( 'Turn recording off', 'nibtrace-human-written' ) }
					</Button>
				</>
			);
	}
}

/**
 * The one line the Post tab shows about recording: whether it is on, or its most important
 * problem. Not a live region: the sidebar's status announces changes.
 *
 * @param props            Props.
 * @param props.controller The page's recording controller.
 */
export function RecordingSummary( { controller }: Props ) {
	const state = useSyncExternalStore(
		controller.subscribe,
		controller.getState
	);

	return <p>{ summaryOf( state ) }</p>;
}

function summaryOf( state: RecordingPanelState ): string {
	switch ( state.kind ) {
		case 'loading':
			return __(
				'Checking whether recording is on…',
				'nibtrace-human-written'
			);
		case 'unavailable':
			return state.message;
		case 'off':
			return __( 'Recording is off.', 'nibtrace-human-written' );
		case 'on':
			return (
				recorderProblems( state.recorder )[ 0 ] ??
				( state.recorder.phase === 'starting'
					? __( 'Starting the recording…', 'nibtrace-human-written' )
					: __( 'Recording.', 'nibtrace-human-written' ) )
			);
	}
}

/**
 * The recorder's problems in words, the most important first.
 *
 * @param status Recorder status.
 */
function recorderProblems( status: RecorderStatus ): string[] {
	if ( status.phase === 'stopped' ) {
		return [ stoppedMessage( status.stopReason ) ];
	}
	const problems: string[] = [];
	if ( status.canvas === 'not-working' ) {
		problems.push(
			__(
				'Recording is not working in this editor',
				'nibtrace-human-written'
			)
		);
	}
	if ( status.sending === 'paused' ) {
		problems.push(
			status.phase === 'starting'
				? __(
						'Recording cannot start – the server cannot be reached. It will try again; text written until then counts as unrecorded.',
						'nibtrace-human-written'
					)
				: __(
						'Recording paused – changes are kept in this browser and will be sent',
						'nibtrace-human-written'
					)
		);
	}
	if ( status.storage === 'failed' ) {
		problems.push(
			__(
				'This browser cannot keep unsent changes. If the page closes before they are sent, that text counts as unrecorded.',
				'nibtrace-human-written'
			)
		);
	}
	return problems;
}

/**
 * The recorder's state in words, the most important problem first.
 *
 * @param props        Props.
 * @param props.status Recorder status.
 */
function RecorderMessage( { status }: { readonly status: RecorderStatus } ) {
	const problems = recorderProblems( status );

	return (
		<div role="status">
			{ problems.length === 0 ? (
				<p>
					{ status.phase === 'starting'
						? __(
								'Starting the recording…',
								'nibtrace-human-written'
							)
						: __(
								'Recording. Your writing in this post is recorded.',
								'nibtrace-human-written'
							) }
				</p>
			) : (
				problems.map( ( problem ) => (
					<Notice
						key={ problem }
						status="warning"
						isDismissible={ false }
					>
						{ problem }
					</Notice>
				) )
			) }
		</div>
	);
}

function stoppedMessage( reason: RecorderStatus[ 'stopReason' ] ): string {
	switch ( reason ) {
		case 'record-full':
			return __(
				'Record size limit reached – new text is unrecorded',
				'nibtrace-human-written'
			);
		case 'forbidden':
			return __(
				'Recording stopped: you cannot record writing on this post.',
				'nibtrace-human-written'
			);
		case 'recording-off':
		case null:
			return __( 'Recording is off.', 'nibtrace-human-written' );
		case 'error':
			return __(
				'Recording stopped because of an error. Reload the page to try again.',
				'nibtrace-human-written'
			);
	}
}
