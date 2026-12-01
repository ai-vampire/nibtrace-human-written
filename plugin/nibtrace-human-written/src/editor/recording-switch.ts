/**
 * The recording switch, as the editor's features share it (decision T8): a feature whose part
 * of the Writing record depends on the user's switch or recording notice hears when the user
 * turns recording on or off in this tab; turning it on accepts the current notice. A feature
 * that is left out simply hears nothing.
 */
import { addAction, doAction, removeAction } from '@wordpress/hooks';

const RECORDING_SWITCHED = 'nibtrace-human-written.recordingSwitched';

/** What the announcements need from the recording feature: its state and news of changes. */
export interface SwitchSource {
	readonly getState: () => { readonly kind: string };
	readonly subscribe: ( listener: () => void ) => () => void;
}

/**
 * Announces every change of the source from off to on and from on to off. The page's first
 * reading of the switch is not a change.
 *
 * @param source The recording feature's controller.
 * @return Stops announcing.
 */
export function announceRecordingSwitches( source: SwitchSource ): () => void {
	let previous = source.getState().kind;
	return source.subscribe( () => {
		const kind = source.getState().kind;
		if (
			( previous === 'off' && kind === 'on' ) ||
			( previous === 'on' && kind === 'off' )
		) {
			doAction( RECORDING_SWITCHED, kind === 'on' );
		}
		previous = kind;
	} );
}

/**
 * Calls back whenever the user turned recording on or off in this tab.
 *
 * @param namespace Unique name of the listener.
 * @param callback  Called with whether recording is on now.
 * @return Stops listening.
 */
export function onRecordingSwitched(
	namespace: string,
	callback: ( on: boolean ) => void
): () => void {
	addAction( RECORDING_SWITCHED, namespace, ( on: unknown ) => {
		if ( typeof on === 'boolean' ) {
			callback( on );
		}
	} );
	return () => {
		removeAction( RECORDING_SWITCHED, namespace );
	};
}
