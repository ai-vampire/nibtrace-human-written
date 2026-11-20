/**
 * Finds the editor canvas and attaches the input listeners to it (PLAN.md section 5, Editor
 * adapter). The canvas is `iframe[name="editor-canvas"]`, attached again whenever its document
 * is replaced (the Code editor round trip does that); without an iframe the listeners go on the
 * main document, where they only count events inside blocks. The canvas name and the block
 * attribute are a DOM contract, not an API, so the compatibility matrix checks them.
 */
import type { InputTracker } from './input';

/** Where the listeners are attached. */
export type CanvasKind = 'iframe' | 'document' | 'none';

const CHECK_INTERVAL_MS = 500;

const CAPTURE = { capture: true } as const;

/** Event types the tracker handles in the capture phase, before the editor's handlers. */
const TRANSFER_EVENTS = [
	'paste',
	'drop',
	'cut',
	'copy',
	'dragstart',
] as const;

/**
 * Keeps the tracker attached to the current canvas.
 */
export class CanvasWatcher {
	private attachedTo: Document | null = null;
	private kindValue: CanvasKind = 'none';
	private timer: ReturnType< typeof setInterval > | null = null;

	/**
	 * @param page    The editor page's document.
	 * @param tracker Input tracker to attach.
	 */
	constructor(
		private readonly page: Document,
		private readonly tracker: InputTracker
	) {}

	/** Where the listeners are attached now. */
	get kind(): CanvasKind {
		return this.kindValue;
	}

	/**
	 * Starts looking for the canvas, and listens for clicks and key presses outside it.
	 */
	start(): void {
		this.page.addEventListener(
			'pointerdown',
			this.tracker.activityOutsideCanvas,
			CAPTURE
		);
		this.page.addEventListener(
			'keydown',
			this.tracker.activityOutsideCanvas,
			CAPTURE
		);
		this.check();
		this.timer = setInterval( () => this.check(), CHECK_INTERVAL_MS );
	}

	/**
	 * Detaches every listener.
	 */
	stop(): void {
		if ( this.timer !== null ) {
			clearInterval( this.timer );
			this.timer = null;
		}
		this.page.removeEventListener(
			'pointerdown',
			this.tracker.activityOutsideCanvas,
			CAPTURE
		);
		this.page.removeEventListener(
			'keydown',
			this.tracker.activityOutsideCanvas,
			CAPTURE
		);
		this.detach();
	}

	private check(): void {
		const iframe = this.page.querySelector< HTMLIFrameElement >(
			'iframe[name="editor-canvas"]'
		);
		if ( iframe ) {
			const doc = iframe.contentDocument;
			if (
				doc &&
				doc !== this.attachedTo &&
				doc.readyState === 'complete' &&
				doc.body?.classList.contains( 'block-editor-iframe__body' )
			) {
				this.attach( doc, 'iframe' );
			}
			return;
		}
		if (
			this.attachedTo !== this.page &&
			this.page.querySelector( '.editor-styles-wrapper [data-block]' )
		) {
			this.attach( this.page, 'document' );
		}
	}

	private attach( doc: Document, kind: CanvasKind ): void {
		this.detach();
		const tracker = this.tracker;
		doc.addEventListener( 'keydown', tracker.keydown, CAPTURE );
		doc.addEventListener( 'beforeinput', tracker.beforeinput, CAPTURE );
		doc.addEventListener( 'input', tracker.input, CAPTURE );
		doc.addEventListener(
			'compositionstart',
			tracker.composition,
			CAPTURE
		);
		doc.addEventListener( 'compositionend', tracker.composition, CAPTURE );
		for ( const type of TRANSFER_EVENTS ) {
			doc.addEventListener( type, tracker.transfer, CAPTURE );
		}
		// Bubble phase on the window: runs after the editor's handlers have set the clipboard.
		doc.defaultView?.addEventListener( 'copy', tracker.clipboardSet );
		doc.defaultView?.addEventListener( 'cut', tracker.clipboardSet );
		this.attachedTo = doc;
		this.kindValue = kind;
	}

	private detach(): void {
		const doc = this.attachedTo;
		if ( ! doc ) {
			return;
		}
		const tracker = this.tracker;
		doc.removeEventListener( 'keydown', tracker.keydown, CAPTURE );
		doc.removeEventListener( 'beforeinput', tracker.beforeinput, CAPTURE );
		doc.removeEventListener( 'input', tracker.input, CAPTURE );
		doc.removeEventListener(
			'compositionstart',
			tracker.composition,
			CAPTURE
		);
		doc.removeEventListener(
			'compositionend',
			tracker.composition,
			CAPTURE
		);
		for ( const type of TRANSFER_EVENTS ) {
			doc.removeEventListener( type, tracker.transfer, CAPTURE );
		}
		doc.defaultView?.removeEventListener( 'copy', tracker.clipboardSet );
		doc.defaultView?.removeEventListener( 'cut', tracker.clipboardSet );
		this.attachedTo = null;
		this.kindValue = 'none';
	}
}
