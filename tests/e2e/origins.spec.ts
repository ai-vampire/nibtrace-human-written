/**
 * Scripted sessions whose correct origins are known in advance (M0, question 6): typing, a
 * paste from outside, cut and paste inside the post, undo and redo, Enter, Backspace merges,
 * a tool's insertion, a quote, a Markdown shortcut and a block move; then an edit outside the
 * editor and a second session.
 */
import { expect, test } from '@playwright/test';

import {
	caretAtEnd,
	copyFromOutside,
	countOrigins,
	createPost,
	insertByTool,
	moveBlockDown,
	openEditor,
	paragraphs,
	rest,
	save,
	selectLastWord,
	setRecording,
} from './helpers';

test.beforeEach( async ( { page } ) => {
	await setRecording( page, true );
} );

test( 'every character gets the origin the session gives it', async ( {
	page,
	browserName,
} ) => {
	// Countable characters: 24 + 27 + 24 = 75, all unrecorded at the start.
	const postId = await createPost(
		page,
		`Origins ${ browserName }`,
		paragraphs( [
			'Alpha paragraph with words.',
			'Beta paragraph with more words.',
			'Gamma paragraph to cut from.',
		] )
	);
	let { frame, start } = await openEditor( page, postId );
	expect( countOrigins( start ) ).toEqual( {
		typed: 0,
		pasted: 0,
		unattributed: 0,
		unrecorded: 75,
	} );

	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' I typed this sentence.', { delay: 25 } ); // typed 19
	await copyFromOutside( page, 'Pasted from elsewhere.' );
	await caretAtEnd( frame, 1 );
	await page.keyboard.press( 'ControlOrMeta+V' ); // pasted 20
	await page.waitForTimeout( 400 );
	await caretAtEnd( frame, 2 );
	for ( let i = 0; i < 5; i++ ) {
		await page.keyboard.press( 'Shift+ArrowLeft' );
	}
	await page.keyboard.press( 'ControlOrMeta+X' ); // "from." leaves the post
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' ', { delay: 20 } );
	await page.keyboard.press( 'ControlOrMeta+V' ); // and comes back unrecorded
	await page.waitForTimeout( 400 );
	await page.keyboard.press( 'ControlOrMeta+Z' );
	await page.waitForTimeout( 400 );
	await page.keyboard.press( 'ControlOrMeta+Shift+Z' );
	await page.waitForTimeout( 400 );
	await caretAtEnd( frame, 1 );
	await page.keyboard.press( 'Enter' );
	await page.keyboard.type( 'New paragraph typed.', { delay: 25 } ); // typed 18
	await insertByTool( page, 'Inserted by a tool.' ); // unattributed 16
	await page.waitForTimeout( 600 );
	await moveBlockDown( page, frame, 0 );
	await page.waitForTimeout( 600 );
	await save( page );

	// Playwright's WebKit on Windows carries no clipboard data inside the post (M0), so there
	// the cut text never comes back.
	const cutText = browserName === 'webkit' ? 0 : 5;
	( { frame, start } = await openEditor( page, postId ) );
	expect( countOrigins( start ) ).toEqual( {
		typed: 37,
		pasted: 20,
		unattributed: 16,
		unrecorded: 70 + cutText,
	} );

	// A change outside the editor: only "edited " (6 countable characters) is new.
	const post = await rest< { content: { raw: string } } >(
		page,
		'GET',
		`wp/v2/posts/${ postId }?context=edit`
	);
	await rest( page, 'POST', `wp/v2/posts/${ postId }`, {
		content: post.content.raw.replace(
			'Beta paragraph',
			'Beta edited paragraph'
		),
	} );

	( { frame, start } = await openEditor( page, postId ) );
	expect( countOrigins( start ) ).toEqual( {
		typed: 37,
		pasted: 20,
		unattributed: 16,
		unrecorded: 76 + cutText,
	} );
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' Second session words.', { delay: 25 } ); // typed 19
	await page.waitForTimeout( 600 );
	await save( page );

	( { start } = await openEditor( page, postId ) );
	expect( countOrigins( start ) ).toEqual( {
		typed: 56,
		pasted: 20,
		unattributed: 16,
		unrecorded: 76 + cutText,
	} );

	// The facts of the saved content agree with the start state of the session.
	const evidence = await rest< { counts: Record< string, number > } >(
		page,
		'GET',
		`written-by-human/v1/posts/${ postId }/evidence`
	);
	expect( evidence.counts ).toEqual( countOrigins( start ) );
} );

test( 'a second mixed session gives the counts M0 measured', async ( {
	page,
	browserName,
} ) => {
	const postId = await createPost(
		page,
		`Mixed ${ browserName }`,
		paragraphs( [
			'Alpha paragraph with words.',
			'Beta paragraph with more words.',
			'Gamma paragraph to cut from.',
		] )
	);
	let { frame } = await openEditor( page, postId );

	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' I typed this sentence myself.', { delay: 25 } ); // typed 25
	await copyFromOutside( page, 'This sentence came from elsewhere.' );
	await caretAtEnd( frame, 1 );
	await page.keyboard.press( 'ControlOrMeta+V' ); // pasted 30
	await page.waitForTimeout( 400 );
	await selectLastWord( page, frame, 2 );
	await page.keyboard.press( 'ControlOrMeta+X' );
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' ', { delay: 20 } );
	await page.keyboard.press( 'ControlOrMeta+V' );
	await page.waitForTimeout( 400 );
	await page.keyboard.press( 'ControlOrMeta+Z' );
	await page.waitForTimeout( 400 );
	await page.keyboard.press( 'ControlOrMeta+Shift+Z' );
	await caretAtEnd( frame, 1 );
	for ( let i = 0; i < 8; i++ ) {
		await page.keyboard.press( 'ArrowLeft' );
	}
	await page.keyboard.press( 'Enter' );
	await page.keyboard.type( 'New start ', { delay: 25 } ); // typed 8
	await caretAtEnd( frame, 2 );
	await page.keyboard.press( 'Home' );
	await page.keyboard.press( 'Backspace' );
	await moveBlockDown( page, frame, 0 );
	await page.evaluate( () => {
		const wp = (
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							insertBlocks: ( blocks: unknown ) => void;
						};
					};
					blocks: {
						createBlock: (
							name: string,
							attributes: unknown,
							inner?: unknown[]
						) => unknown;
					};
				};
			}
		 ).wp;
		wp.data.dispatch( 'core/block-editor' ).insertBlocks( [
			wp.blocks.createBlock( 'core/paragraph', {
				content: 'Inserted by a tool.',
			} ), // unattributed 16
			wp.blocks.createBlock( 'core/quote', {}, [
				wp.blocks.createBlock( 'core/paragraph', {
					content: 'A quoted line.',
				} ),
			] ), // excluded
		] );
	} );
	await caretAtEnd( frame, 0 );
	await page.keyboard.press( 'Enter' );
	await page.keyboard.type( '## A heading I typed', { delay: 25 } ); // typed 14
	await page.waitForTimeout( 800 );
	await save( page );

	const cutText = browserName === 'webkit' ? 0 : 5;
	let start;
	( { frame, start } = await openEditor( page, postId ) );
	expect( countOrigins( start ) ).toEqual( {
		typed: 47,
		pasted: 30,
		unattributed: 16,
		unrecorded: 70 + cutText,
	} );

	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' Second session words.', { delay: 25 } ); // typed 19
	await page.waitForTimeout( 800 );
	await save( page );

	( { start } = await openEditor( page, postId ) );
	expect( countOrigins( start ).typed ).toBe( 66 );
} );
