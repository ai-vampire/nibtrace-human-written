// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { InputTracker } from '../../plugin/nibtrace-human-written/src/record/input';

/** One kana character, as an IME commits it. */
const KANA = String.fromCodePoint( 0x304b );

/**
 * The tracker reads events by duck typing (instanceof fails across the canvas iframe), so the
 * tests pass plain objects: a dispatched DOM event could never be trusted.
 * @param target
 * @param init
 */
function key( target: Element, init: Partial< KeyboardEvent > = {} ) {
	return {
		type: 'keydown',
		target,
		isTrusted: true,
		key: 'a',
		ctrlKey: false,
		metaKey: false,
		altKey: false,
		shiftKey: false,
		isComposing: false,
		keyCode: 65,
		...init,
	} as unknown as KeyboardEvent;
}

function input(
	target: Element,
	inputType: string,
	data: string,
	isTrusted = true
) {
	return {
		type: 'input',
		target,
		isTrusted,
		inputType,
		data,
		dataTransfer: null,
	} as unknown as Event;
}

function transfer( target: Element, type: string, text: string ) {
	return {
		type,
		target,
		isTrusted: true,
		clipboardData: { getData: () => text },
	} as unknown as Event;
}

describe( 'InputTracker', () => {
	let paragraph: Element;
	let samples: number;
	let tracker: InputTracker;

	beforeEach( () => {
		vi.useFakeTimers();
		document.body.innerHTML =
			'<div data-block="b1"><p contenteditable="true">Text</p></div><p id="outside"></p>';
		paragraph = document.querySelector( '[data-block] p' ) as Element;
		samples = 0;
		// Like the recorder, a sample closes the current window.
		tracker = new InputTracker( {
			sample: () => {
				samples++;
				tracker.takeWindow();
			},
		} );
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'counts text typed in the same task as a key press, per block', () => {
		tracker.keydown( key( paragraph ) );
		tracker.input( input( paragraph, 'insertText', 'a' ) );

		const window = tracker.takeWindow();
		expect( window.counts.typedEvents ).toBe( 1 );
		expect( window.counts.typedChars ).toBe( 1 );
		expect( window.typedByBlock.get( 'b1' ) ).toBe( 1 );
	} );

	it( 'never counts text without a key press as typed (execCommand, injected text)', () => {
		tracker.input(
			input( paragraph, 'insertText', 'Inserted by a script.' )
		);

		const window = tracker.takeWindow();
		expect( window.counts.typedEvents ).toBe( 0 );
		expect( window.counts.unkeyedTextEvents ).toBe( 1 );
		expect( window.counts.unkeyedChars ).toBe( 18 );
	} );

	it( 'lets a key press expire at the end of its task', () => {
		tracker.keydown( key( paragraph ) );
		vi.advanceTimersByTime( 1 );
		tracker.input( input( paragraph, 'insertText', 'late' ) );

		expect( tracker.takeWindow().counts.typedEvents ).toBe( 0 );
	} );

	it( 'never counts an untrusted input event as typed', () => {
		tracker.keydown( key( paragraph ) );
		tracker.input( input( paragraph, 'insertText', 'fake', false ) );

		const window = tracker.takeWindow();
		expect( window.counts.typedEvents ).toBe( 0 );
		expect( window.counts.unkeyedTextEvents ).toBe( 1 );
	} );

	it( 'counts a composition only after a key press that can type', () => {
		tracker.keydown( key( paragraph, { key: 'Process', keyCode: 229 } ) );
		tracker.composition( {
			type: 'compositionstart',
			target: paragraph,
			isTrusted: true,
		} as unknown as Event );
		tracker.input( input( paragraph, 'insertCompositionText', KANA ) );
		expect( tracker.takeWindow().counts.compositionEvents ).toBe( 1 );

		vi.advanceTimersByTime( 2_000 );
		tracker.composition( {
			type: 'compositionstart',
			target: paragraph,
			isTrusted: true,
		} as unknown as Event );
		tracker.input( input( paragraph, 'insertCompositionText', KANA ) );
		const window = tracker.takeWindow();
		expect( window.counts.compositionEvents ).toBe( 0 );
		expect( window.counts.unkeyedTextEvents ).toBe( 1 );
	} );

	it( 'ignores input outside blocks', () => {
		const outside = document.getElementById( 'outside' ) as Element;
		tracker.keydown( key( outside ) );
		tracker.input( input( outside, 'insertText', 'a' ) );

		const window = tracker.takeWindow();
		expect(
			window.counts.typedEvents + window.counts.unkeyedTextEvents
		).toBe( 0 );
		expect( window.activity ).toBe( 0 );
	} );

	it( 'samples before and after Enter, the second time at the next key press', () => {
		tracker.keydown( key( paragraph, { key: 'Enter', keyCode: 13 } ) );
		expect( samples ).toBe( 1 );
		expect( tracker.takeWindow().activity ).toBe( 1 );

		tracker.keydown( key( paragraph ) );
		expect( samples ).toBe( 2 );
	} );

	it( 'lets a paste keep its source only when it equals what was copied in the post', () => {
		tracker.transfer( transfer( paragraph, 'copy', '' ) );
		tracker.clipboardSet( transfer( paragraph, 'copy', 'Copied words' ) );
		tracker.transfer( transfer( paragraph, 'paste', 'Copied words' ) );
		let window = tracker.takeWindow();
		expect( window.counts.pasteEvents ).toBe( 1 );
		expect( window.internalTransfer ).toBe( true );

		tracker.transfer( transfer( paragraph, 'paste', 'Other words' ) );
		window = tracker.takeWindow();
		expect( window.internalTransfer ).toBe( false );
	} );
} );
