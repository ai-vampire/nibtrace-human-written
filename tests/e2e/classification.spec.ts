/**
 * Text that arrives without the user's key presses is never typed (M0, question 2): a script's
 * execCommand, one large text insertion with no key press, and a script that changes the text
 * and fires synthetic key and input events to look like typing.
 */
import { expect, test } from '@playwright/test';

import {
	caretAtEnd,
	countOrigins,
	createPost,
	openEditor,
	paragraphs,
	save,
	setRecording,
} from './helpers';

test.beforeEach( async ( { page } ) => {
	await setRecording( page, true );
} );

test( 'text without the user typing it is never typed', async ( {
	page,
	browserName,
} ) => {
	// Countable characters: 24 + 27 + 19 = 70, all unrecorded at the start.
	const postId = await createPost(
		page,
		`Not typed ${ browserName }`,
		paragraphs( [
			'Alpha paragraph with words.',
			'Beta paragraph with more words.',
			'Gamma paragraph here.',
		] )
	);
	const { frame } = await openEditor( page, postId );

	await caretAtEnd( frame, 0 );
	await frame.evaluate( () =>
		document.execCommand( 'insertText', false, ' By execCommand.' )
	); // 14 countable characters
	await page.waitForTimeout( 500 );

	await caretAtEnd( frame, 1 );
	await page.keyboard.insertText(
		' One large insertion with no key press at all.'
	); // 37 countable characters
	await page.waitForTimeout( 500 );

	const clientId = await frame
		.locator( '[data-type="core/paragraph"]' )
		.nth( 2 )
		.getAttribute( 'data-block' );
	await page.evaluate( ( id ) => {
		const canvas = document.querySelector< HTMLIFrameElement >(
			'iframe[name="editor-canvas"]'
		)?.contentDocument;
		const block = canvas?.querySelector( `[data-block="${ id }"]` );
		block?.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'F', bubbles: true } )
		);
		block?.dispatchEvent(
			new InputEvent( 'input', {
				inputType: 'insertText',
				data: ' Fake typing.',
				bubbles: true,
			} )
		);
		(
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							updateBlockAttributes: (
								clientId: string,
								attributes: unknown
							) => void;
						};
					};
				};
			}
		 ).wp.data
			.dispatch( 'core/block-editor' )
			.updateBlockAttributes( id, {
				content: 'Gamma paragraph here. Fake typing.',
			} ); // 11 countable characters
	}, clientId ?? '' );
	await page.waitForTimeout( 500 );
	await save( page );

	const { start } = await openEditor( page, postId );
	expect( countOrigins( start ) ).toEqual( {
		typed: 0,
		pasted: 0,
		unattributed: 14 + 37 + 11,
		unrecorded: 70,
	} );
} );
