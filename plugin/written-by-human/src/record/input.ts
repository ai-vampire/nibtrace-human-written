/**
 * Turns the canvas's input events into the counts of a sample window (PLAN.md section 3.2;
 * the event table of SPIKE-REPORT.md, question 2). Counts only: no key identities and no key
 * timings are kept (decision V2).
 */
import { codePointLength, countableLength } from '../projection/text';
import type { EventCounts } from './model';
import { emptyCounts } from './model';

/** What the classifier and the "not working" rule learn about one sample window. */
export interface SampleWindow {
	readonly counts: EventCounts;
	/** Countable characters typed into each block, keyed by clientId. */
	readonly typedByBlock: ReadonlyMap< string, number >;
	/** A paste or drop whose text equals what was copied, cut or dragged inside the post. */
	readonly internalTransfer: boolean;
	/** User actions seen in the window: key presses, clicks, structural keys. */
	readonly activity: number;
}

/** What the tracker asks of the recorder. */
export interface InputHooks {
	/** Takes a sample now, which closes the current window. */
	sample: () => void;
}

/** An IME composition counts as typing when a trusted key press came this recently. */
const COMPOSITION_KEY_WINDOW_MS = 1_000;

/**
 * Follows the input events of the editor canvas. Its handlers are attached in the capture
 * phase, before the editor's own; `clipboardSet` runs in the bubble phase, after them.
 */
export class InputTracker {
	private counts: EventCounts = emptyCounts();
	private typedByBlock = new Map< string, number >();
	private internalTransfer = false;
	private activity = 0;

	/** Trusted key presses waiting for their insertText; they expire at the end of the task. */
	private pendingKeys = 0;
	private pendingKeysExpiry = false;
	/** Time of the last trusted key press that can type text. */
	private lastTextKeyAt = Number.NEGATIVE_INFINITY;
	private compositionKeyed = false;
	/** Text last copied, cut or dragged inside the post (compared with pasted text only). */
	private clipboard: string | null = null;
	/** A structural change happened: the next key press or text input starts a new sample. */
	private boundaryPending = false;

	/**
	 * @param hooks Recorder callbacks.
	 */
	constructor( private readonly hooks: InputHooks ) {}

	/**
	 * Returns the current window and starts a new one.
	 */
	takeWindow(): SampleWindow {
		const window: SampleWindow = {
			counts: this.counts,
			typedByBlock: this.typedByBlock,
			internalTransfer: this.internalTransfer,
			activity: this.activity,
		};
		this.counts = emptyCounts();
		this.typedByBlock = new Map();
		this.internalTransfer = false;
		this.activity = 0;
		return window;
	}

	/**
	 * A key press or click outside the canvas: the inserter, the block toolbar, the sidebar.
	 */
	readonly activityOutsideCanvas = (): void => {
		this.activity++;
	};

	readonly keydown = ( event: KeyboardEvent ): void => {
		const key = keyClass( event );
		if ( ! isInBlock( event ) || key === 'modifier' ) {
			return;
		}
		// Whatever the previous structural change did is in the store by now: close its
		// sample before this key adds anything (more reliable than a timer).
		this.closeBoundary();
		this.activity++;
		if ( event.isTrusted && mayProduceText( event ) ) {
			this.lastTextKeyAt = performance.now();
			if ( event.isComposing ) {
				this.compositionKeyed = true;
			}
			this.addPendingKey();
		}
		// Structural keys and undo change text with no input event; they get a sample of their own.
		if (
			key === 'Enter' ||
			key === 'Backspace' ||
			key === 'Delete' ||
			key === 'undo' ||
			key === 'redo'
		) {
			this.hooks.sample();
			if ( key === 'undo' || key === 'redo' ) {
				this.counts.undoKeys++;
			}
			this.openBoundary();
		}
	};

	readonly beforeinput = ( event: Event ): void => {
		// Only text arriving without a key press (dictation, an IME commit) closes a boundary
		// here: WordPress 7.2 follows Enter with a cancelled beforeinput insertParagraph before
		// the split has landed.
		if (
			isInBlock( event ) &&
			isTextInsertion( ( event as InputEvent ).inputType )
		) {
			this.closeBoundary();
		}
	};

	readonly input = ( event: Event ): void => {
		if ( ! isInBlock( event ) ) {
			return;
		}
		const input = event as InputEvent;
		const data = inputData( input );
		const type = input.inputType;
		const countable = countableLength( data );
		// A synthetic input event changes nothing by itself; whatever changed the text did so
		// outside the browser's input pipeline.
		if ( ! event.isTrusted ) {
			if ( type.startsWith( 'insert' ) ) {
				this.countUnkeyed( countable );
			}
			return;
		}
		if ( type.startsWith( 'delete' ) ) {
			this.counts.deleteEvents++;
			return;
		}
		if ( type === 'insertText' ) {
			if ( this.pendingKeys === 0 ) {
				this.countUnkeyed( countable );
				return;
			}
			this.pendingKeys--;
		} else if ( type === 'insertCompositionText' ) {
			if ( ! this.compositionKeyed ) {
				this.countUnkeyed( countable );
				return;
			}
			this.counts.compositionEvents++;
		} else if ( type !== 'insertReplacementText' ) {
			return;
		}
		this.counts.typedEvents++;
		this.counts.typedChars += countable;
		this.counts.maxTypedChunk = Math.max(
			this.counts.maxTypedChunk,
			codePointLength( data )
		);
		const block = blockIdOf( event );
		if ( block ) {
			this.typedByBlock.set(
				block,
				( this.typedByBlock.get( block ) ?? 0 ) + countable
			);
		}
	};

	readonly composition = ( event: Event ): void => {
		if ( event.type === 'compositionstart' && isInBlock( event ) ) {
			this.closeBoundary();
			this.compositionKeyed =
				performance.now() - this.lastTextKeyAt <
				COMPOSITION_KEY_WINDOW_MS;
		}
	};

	readonly transfer = ( event: Event ): void => {
		if (
			event.type === 'copy' ||
			event.type === 'cut' ||
			event.type === 'dragstart'
		) {
			// What the user took from the post; the editor may refine it (see clipboardSet).
			this.clipboard = isInBlock( event )
				? normaliseTransfer( selectionText( event ) )
				: null;
		}
		if ( event.type === 'copy' || event.type === 'dragstart' ) {
			return;
		}
		// The transfer gets a sample of its own.
		this.boundaryPending = false;
		this.hooks.sample();
		if ( event.type === 'paste' || event.type === 'drop' ) {
			const incoming = normaliseTransfer( transferText( event ) );
			this.internalTransfer =
				this.clipboard !== null &&
				incoming !== '' &&
				incoming === this.clipboard;
			if ( event.type === 'paste' ) {
				this.counts.pasteEvents++;
			} else {
				this.counts.dropEvents++;
			}
		} else {
			this.counts.cutEvents++;
		}
		this.openBoundary();
	};

	/**
	 * After the editor's handlers: the editor writes its own text to the clipboard on copy and
	 * cut, which is what a later paste carries.
	 *
	 * @param event Copy or cut event.
	 */
	readonly clipboardSet = ( event: Event ): void => {
		if ( this.clipboard === null ) {
			return;
		}
		const data =
			( event as ClipboardEvent ).clipboardData?.getData(
				'text/plain'
			) ?? '';
		if ( data !== '' ) {
			this.clipboard = normaliseTransfer( data );
		}
	};

	/**
	 * A key press and the insertText it causes arrive in the same task. A pending key that is
	 * not used by then expires, so a later insertText (execCommand, an extension) cannot use it.
	 */
	private addPendingKey(): void {
		this.pendingKeys++;
		if ( ! this.pendingKeysExpiry ) {
			this.pendingKeysExpiry = true;
			setTimeout( () => {
				this.pendingKeys = 0;
				this.pendingKeysExpiry = false;
			}, 0 );
		}
	}

	/**
	 * Called right after a structural change started. The boundary closes at the next key press
	 * or text input, not by a timer (Chromium runs input events before timers); the deferred
	 * sample only catches a change that no further input follows.
	 */
	private openBoundary(): void {
		this.boundaryPending = true;
		this.activity++;
		setTimeout( () => this.hooks.sample(), 0 );
	}

	private closeBoundary(): void {
		if ( this.boundaryPending ) {
			this.boundaryPending = false;
			this.hooks.sample();
		}
	}

	private countUnkeyed( countable: number ): void {
		this.counts.unkeyedTextEvents++;
		this.counts.unkeyedChars += countable;
	}
}

/**
 * The block element an event target sits in.
 *
 * @param target Event target or node.
 */
function blockOf( target: EventTarget | Node | null ): Element | null {
	const node = target as
		( Node & { closest?: ( selector: string ) => Element | null } ) | null;
	if ( ! node ) {
		return null;
	}
	const element =
		typeof node.closest === 'function' ? node : node.parentElement;
	return element?.closest?.( '[data-block]' ) ?? null;
}

function documentOf( event: Event ): Document | null {
	// Duck-typed on purpose: instanceof fails across the iframe boundary.
	const target = event.target as
		( Node & { getSelection?: () => Selection | null } ) | null;
	return (
		target?.ownerDocument ??
		( typeof target?.getSelection === 'function'
			? ( target as unknown as Document )
			: null )
	);
}

/**
 * The block an event belongs to. WordPress 7.2 makes the canvas body editable and sends key
 * and input events to it, so the selection decides when the target does not.
 *
 * @param event Event.
 */
export function eventBlock( event: Event ): Element | null {
	return (
		blockOf( event.target ) ??
		blockOf( documentOf( event )?.getSelection()?.anchorNode ?? null )
	);
}

function isInBlock( event: Event ): boolean {
	return eventBlock( event ) !== null;
}

function blockIdOf( event: Event ): string | null {
	return eventBlock( event )?.getAttribute( 'data-block' ) ?? null;
}

function selectionText( event: Event ): string {
	return documentOf( event )?.getSelection()?.toString() ?? '';
}

function transferText( event: Event ): string {
	return (
		( event as ClipboardEvent ).clipboardData?.getData( 'text/plain' ) ??
		( event as DragEvent ).dataTransfer?.getData( 'text/plain' ) ??
		''
	);
}

/**
 * Pasted and copied text in one form, so a paste can be compared with the copy.
 *
 * @param text Text.
 */
export function normaliseTransfer( text: string ): string {
	return text.replace( /\r\n?/g, '\n' ).trim();
}

function isTextInsertion( inputType: string ): boolean {
	return (
		inputType === 'insertText' ||
		inputType === 'insertCompositionText' ||
		inputType === 'insertReplacementText'
	);
}

function inputData( event: InputEvent ): string {
	return event.data ?? event.dataTransfer?.getData( 'text/plain' ) ?? '';
}

/**
 * Whether a key press can type text: printable keys with any modifiers (AltGr arrives as
 * Ctrl+Alt on Windows), IME processing, dead keys and Android's unidentified keys.
 *
 * @param event Key event.
 */
export function mayProduceText( event: KeyboardEvent ): boolean {
	const key = event.key;
	return (
		Array.from( key ).length === 1 ||
		key === 'Process' ||
		key === 'Unidentified' ||
		key === 'Dead' ||
		event.keyCode === 229
	);
}

/**
 * The class of a key press, never the key itself.
 *
 * @param event Key event.
 */
export function keyClass( event: KeyboardEvent ): string {
	const key = event.key;
	const command = ( event.ctrlKey || event.metaKey ) && ! event.altKey;
	if ( command && ( key === 'z' || key === 'Z' ) ) {
		return event.shiftKey ? 'redo' : 'undo';
	}
	if ( command && ! event.shiftKey && ( key === 'y' || key === 'Y' ) ) {
		return 'redo';
	}
	if ( key === 'Enter' || key === 'Backspace' || key === 'Delete' ) {
		return key;
	}
	if (
		key === 'Shift' ||
		key === 'Control' ||
		key === 'Alt' ||
		key === 'Meta' ||
		key === 'AltGraph'
	) {
		return 'modifier';
	}
	return 'other';
}
