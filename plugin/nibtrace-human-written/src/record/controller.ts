/**
 * Ties the recording switch to the recorder and describes the result for the panel: the
 * consent gate while recording is off, the recorder's status while it is on.
 */
import { __ } from '@wordpress/i18n';

import type { Recorder, RecorderStatus } from './recorder';
import { isRecordingOn, setRecording } from './preferences';

/** What the recording section of the panel shows. */
export type RecordingPanelState =
	| { readonly kind: 'loading' }
	| { readonly kind: 'unavailable'; readonly message: string }
	| {
			readonly kind: 'off';
			readonly busy: boolean;
			readonly error: string | null;
	  }
	| {
			readonly kind: 'on';
			readonly recorder: RecorderStatus;
			readonly busy: boolean;
			readonly error: string | null;
	  };

/** What deleting the user's record of a post needs besides the recorder. */
export interface RecordDeletion {
	/** Deletes the user's sessions of the post on the server; rejects with the REST error. */
	deleteRecord: ( post: number ) => Promise< number >;
	/** Forgets every unsent batch of the post kept in this browser. */
	forgetUnsent: ( post: number ) => void;
}

/**
 * One per editor page.
 */
export class RecordingController {
	private state: RecordingPanelState = { kind: 'loading' };
	private recorder: Recorder | null = null;
	private readonly listeners = new Set< () => void >();

	/**
	 * @param createRecorder Makes a recorder for this page.
	 * @param deletion       Deletes the user's record of a post.
	 */
	constructor(
		private readonly createRecorder: () => Recorder,
		private readonly deletion: RecordDeletion
	) {}

	/** Current state; a stable object between changes, as useSyncExternalStore needs. */
	readonly getState = (): RecordingPanelState => this.state;

	/**
	 * Calls the listener whenever the state changes.
	 *
	 * @param listener Listener.
	 * @return Unsubscribe function.
	 */
	readonly subscribe = ( listener: () => void ): ( () => void ) => {
		this.listeners.add( listener );
		return () => {
			this.listeners.delete( listener );
		};
	};

	/**
	 * Reads the user's switch and starts recording when it is on.
	 */
	async init(): Promise< void > {
		try {
			if ( await isRecordingOn() ) {
				this.startRecorder( null );
			} else {
				this.set( { kind: 'off', busy: false, error: null } );
			}
		} catch ( error ) {
			this.set( { kind: 'unavailable', message: messageOf( error ) } );
		}
	}

	/**
	 * Accepts the notice, turns recording on and starts the recorder.
	 */
	async turnOn(): Promise< void > {
		this.set( { kind: 'off', busy: true, error: null } );
		try {
			if ( ! ( await setRecording( true ) ) ) {
				throw new Error(
					__(
						'The server kept recording off.',
						'nibtrace-human-written'
					)
				);
			}
			this.startRecorder( null );
		} catch ( error ) {
			this.set( { kind: 'off', busy: false, error: messageOf( error ) } );
		}
	}

	/**
	 * Sends what is left, closes the session and turns recording off.
	 */
	async turnOff(): Promise< void > {
		const recorder = this.recorder;
		if ( this.state.kind === 'on' ) {
			this.set( { ...this.state, busy: true, error: null } );
		}
		this.recorder = null;
		try {
			await recorder?.stop();
		} catch {
			// The switch still goes off; the server closes the session that stop() did not.
		}
		try {
			if ( await setRecording( false ) ) {
				throw new Error(
					__(
						'The server kept recording on.',
						'nibtrace-human-written'
					)
				);
			}
			this.set( { kind: 'off', busy: false, error: null } );
		} catch ( error ) {
			// The switch is still on on the server, so recording goes on in this tab too.
			this.startRecorder( messageOf( error ) );
		}
	}

	/**
	 * Deletes the user's record of a post. The server deletes first, so a failure changes
	 * nothing in this tab; then the recorder drops what it has not sent, this browser forgets
	 * the post's unsent batches, and recording goes on in a new session when it is on (decision
	 * W15). Rejects with the REST error when the server did not delete.
	 *
	 * @param post Post ID.
	 * @return Number of sessions deleted.
	 */
	async deleteRecord( post: number ): Promise< number > {
		const deleted = await this.deletion.deleteRecord( post );
		const recorder = this.recorder;
		this.recorder = null;
		recorder?.discard();
		this.deletion.forgetUnsent( post );
		if ( recorder ) {
			this.startRecorder( null );
		}
		return deleted;
	}

	/**
	 * Sends the record before the editor saves. Never rejects: a fault in the recorder must not
	 * stop a save, so it is shown in the panel instead.
	 */
	async beforeSave(): Promise< void > {
		try {
			await this.recorder?.beforeSave();
		} catch ( error ) {
			if ( this.state.kind === 'on' ) {
				this.set( { ...this.state, error: messageOf( error ) } );
			}
		}
	}

	private startRecorder( error: string | null ): void {
		const recorder = this.createRecorder();
		this.recorder = recorder;
		recorder.subscribe( () => this.onRecorderChange( recorder ) );
		this.set( {
			kind: 'on',
			recorder: recorder.status,
			busy: false,
			error,
		} );
		void recorder.start();
	}

	private onRecorderChange( recorder: Recorder ): void {
		if ( recorder !== this.recorder ) {
			return;
		}
		const status = recorder.status;
		if ( status.stopReason === 'recording-off' ) {
			// Turned off in another tab: show the switch again.
			this.recorder = null;
			this.set( { kind: 'off', busy: false, error: null } );
			return;
		}
		const error = this.state.kind === 'on' ? this.state.error : null;
		this.set( { kind: 'on', recorder: status, busy: false, error } );
	}

	private set( state: RecordingPanelState ): void {
		this.state = state;
		for ( const listener of this.listeners ) {
			listener();
		}
	}
}

/**
 * A readable message from a failed request or a thrown error.
 *
 * @param error What was thrown.
 */
function messageOf( error: unknown ): string {
	if ( typeof error === 'object' && error !== null ) {
		const message = ( error as { message?: unknown } ).message;
		if ( typeof message === 'string' && message !== '' ) {
			return message;
		}
	}
	return String( error );
}
