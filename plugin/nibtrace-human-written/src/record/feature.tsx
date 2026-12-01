/**
 * The recording feature of the editor: starts the controller, makes saves wait for the
 * record, provides the recording parts of the Writing record, tells the other features when
 * the user turns recording on or off, and deletes the user's own record of a post for
 * whichever feature offers it.
 */
import { Notice } from '@wordpress/components';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

import type { EditorFeature } from '../editor/feature';
import { announceRecordDeleted } from '../editor/record-deletion';
import { announceRecordingSwitches } from '../editor/recording-switch';
import { createRecordingApi } from './api';
import { RecordingController } from './controller';
import type { LiveText } from './live';
import { installKey, Outbox } from './outbox';
import { Recorder } from './recorder';
import { RecordingSection, RecordingSummary } from './section';
import { readRecordingSettings } from './settings';

/** The recording feature, with the record deletion it offers to other features. */
export interface RecordingFeature extends EditorFeature {
	/** Deletes the user's own sessions of a post; resolves with how many were deleted. */
	readonly deleteRecord: ( post: number ) => Promise< number >;
}

/**
 * Creates the feature for this page.
 *
 * @param serverSettings The value of window.nibtrace.
 * @param live           Where the recorder publishes the current text with its origins.
 */
export function createRecordingFeature(
	serverSettings: unknown,
	live: LiveText
): RecordingFeature {
	const settings = readRecordingSettings( serverSettings );
	if ( ! settings ) {
		return {
			name: 'recording',
			Section: MissingSettings,
			deleteRecord: () =>
				Promise.reject(
					new Error(
						__(
							'The recorder could not read its settings from the page. Reload the page.',
							'nibtrace-human-written'
						)
					)
				),
		};
	}

	const api = createRecordingApi( settings );
	const storage = browserStorage();
	const controller = new RecordingController(
		() => new Recorder( settings, api, storage, document, live ),
		{
			deleteRecord: ( post ) => api.deleteRecord( post ),
			forgetUnsent: ( post ) =>
				new Outbox(
					storage,
					installKey( settings.restUrl ),
					settings.site,
					settings.user,
					post
				).clear(),
		}
	);
	// A save waits until the record is sent, so it never overtakes the record (M0, question 8).
	addFilter(
		'editor.preSavePost',
		'nibtrace/send-record-before-save',
		async ( edits: unknown ) => {
			await controller.beforeSave();
			return edits;
		}
	);
	announceRecordingSwitches( controller );
	void controller.init();

	function Section() {
		return <RecordingSection controller={ controller } />;
	}
	function Summary() {
		return <RecordingSummary controller={ controller } />;
	}
	return {
		name: 'recording',
		Section,
		Summary,
		deleteRecord: async ( post ) => {
			const deleted = await controller.deleteRecord( post );
			announceRecordDeleted( post );
			return deleted;
		},
	};
}

function MissingSettings() {
	return (
		<Notice status="error" isDismissible={ false }>
			{ __(
				'The recorder could not read its settings from the page. Reload the page; if this message stays, reinstall the plugin.',
				'nibtrace-human-written'
			) }
		</Notice>
	);
}

/**
 * The browser's local storage, or null where the browser refuses access to it.
 */
function browserStorage(): Storage | null {
	try {
		return window.localStorage;
	} catch {
		return null;
	}
}
