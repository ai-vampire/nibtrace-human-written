/**
 * The text of the post as the recorder holds it, with the origin runs of every unit: what the
 * Writing record shows while the author writes (PLAN.md sections 2 and 5).
 *
 * The recording feature publishes it and other features read it, through this one object the
 * editor entry creates (decision T8). It is null whenever the recorder holds no current text:
 * before its first session starts, while a session is being replaced, and after recording
 * stopped. Changes are published at most once a second, so nothing re-renders per sample: in M0
 * a panel that did stalled Firefox.
 */
import type { StartUnit } from './model';

/** Changes to the text are published at most this often. */
export const PUBLISH_INTERVAL_MS = 1_000;

export class LiveText {
	private units: readonly StartUnit[] | null = null;
	private read: ( () => readonly StartUnit[] ) | null = null;
	private timer: ReturnType< typeof setTimeout > | null = null;
	private readonly listeners = new Set< () => void >();

	/** The current text with origin runs, or null; a stable object between changes. */
	readonly get = (): readonly StartUnit[] | null => this.units;

	/**
	 * Calls the listener whenever the published text changes.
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
	 * A session started: from now on the text is what the function reads. It is published at
	 * once, which also tells readers that a session exists.
	 *
	 * @param read Reads the current text with origin runs.
	 */
	attach( read: () => readonly StartUnit[] ): void {
		this.clearTimer();
		this.read = read;
		this.publish( read() );
	}

	/**
	 * The text changed: it is published again within PUBLISH_INTERVAL_MS.
	 */
	changed(): void {
		if ( this.read === null || this.timer !== null ) {
			return;
		}
		this.timer = setTimeout( () => {
			this.timer = null;
			if ( this.read ) {
				this.publish( this.read() );
			}
		}, PUBLISH_INTERVAL_MS );
	}

	/**
	 * The recorder holds no current text any more.
	 */
	detach(): void {
		this.clearTimer();
		this.read = null;
		if ( this.units !== null ) {
			this.publish( null );
		}
	}

	private publish( units: readonly StartUnit[] | null ): void {
		this.units = units;
		for ( const listener of this.listeners ) {
			listener();
		}
	}

	private clearTimer(): void {
		if ( this.timer !== null ) {
			clearTimeout( this.timer );
			this.timer = null;
		}
	}
}
