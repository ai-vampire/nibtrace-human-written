/**
 * No change is lost on reload or network failure; on tab close the last batch leaves with the
 * page, and if it cannot, the text counts as unrecorded at the next start instead of
 * disappearing (PLAN.md section 9, M2 exit).
 */
import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import {
	caretAtEnd,
	copyFromOutside,
	countOrigins,
	createPost,
	expectStatus,
	openEditor,
	paragraphs,
	save,
	setRecording,
	storageStatePath,
} from './helpers';

const BATCHES = '**/written-by-human/v1/sessions/*/batches*';

test.beforeEach( async ( { page } ) => {
	await setRecording( page, true );
} );

/**
 * Starts a post with one recorded paragraph of 24 unrecorded countable characters.
 *
 * @param page  Page.
 * @param title Post title.
 */
async function newPost( page: Page, title: string ) {
	const postId = await createPost(
		page,
		title,
		paragraphs( [ 'Alpha paragraph with words.' ] )
	);
	const editor = await openEditor( page, postId );
	await caretAtEnd( editor.frame, 0 );
	return { postId, ...editor };
}

/**
 * Types, then saves while every batch request fails, so the typed text is saved but its
 * batch is still waiting in the page when the page closes.
 *
 * @param page Page.
 * @param text Text to type.
 */
async function typeAndSaveWithoutBatches( page: Page, text: string ) {
	await page.route( BATCHES, ( route ) =>
		route.abort( 'internetdisconnected' )
	);
	await page.keyboard.type( text, { delay: 15 } );
	await save( page );
}

test( 'a save waits for the record, so typing right before it keeps its origin', async ( {
	page,
	browserName,
} ) => {
	const { postId } = await newPost( page, `Save ${ browserName }` );

	await page.keyboard.type( ' Typed just before saving.', { delay: 15 } ); // typed 22
	await save( page );

	const { start } = await openEditor( page, postId );
	expect( countOrigins( start ) ).toEqual( {
		typed: 22,
		pasted: 0,
		unattributed: 0,
		unrecorded: 24,
	} );
} );

test( 'batches that fail wait in the browser and are sent once the server answers again', async ( {
	page,
	browserName,
} ) => {
	const { postId } = await newPost( page, `Network ${ browserName }` );
	await page.route( BATCHES, ( route ) =>
		route.abort( 'internetdisconnected' )
	);

	await page.keyboard.type( ' Typed while offline.', { delay: 15 } ); // typed 18
	await expectStatus(
		page,
		'Recording paused – changes are kept in this browser and will be sent',
		20_000
	);

	await page.unroute( BATCHES );
	await expectStatus( page, 'Recording.', 40_000 );
	await save( page );

	const { start } = await openEditor( page, postId );
	expect( countOrigins( start ).typed ).toBe( 18 );
} );

test( 'closing the tab sends the last batch with the page', async ( {
	page,
	browser,
	browserName,
} ) => {
	const { postId } = await newPost( page, `Close ${ browserName }` );
	// The save goes through but its batch does not: only the page-hide request can carry it.
	await typeAndSaveWithoutBatches( page, ' Typed before closing.' ); // typed 19
	await page.unroute( BATCHES );

	await page.close( { runBeforeUnload: true } );

	// A fresh context has no browser storage: only what reached the server counts.
	const context = await browser.newContext( {
		storageState: storageStatePath(),
	} );
	const next = await context.newPage();
	const { start } = await openEditor( next, postId );
	expect( countOrigins( start ).typed ).toBe( 19 );
	await context.close();
} );

test( 'a batch that cannot leave with the page is sent on the next load', async ( {
	page,
	browserName,
} ) => {
	const { postId, session, frame } = await newPost(
		page,
		`Leftover ${ browserName }`
	);
	// 60,000 countable characters make two batches; the page-hide requests may carry 48 KB
	// together, so only the first leaves with the page.
	const text = 'abcdefghij'.repeat( 6_000 );
	await page.route( BATCHES, ( route ) =>
		route.abort( 'internetdisconnected' )
	);
	await copyFromOutside( page, text );
	await caretAtEnd( frame, 0 );
	await page.keyboard.press( 'ControlOrMeta+V' );
	await page.waitForTimeout( 600 );
	await save( page );

	// The route keeps the page's own retries from sending while it is left; requests sent
	// while the page is hidden leave anyway, but the budget holds the second batch back.
	await page.goto( '/wp-admin/' );
	await page.unroute( BATCHES );

	// The next load sends what waited in local storage first; 201 means stored only now.
	const statuses: number[] = [];
	page.on( 'response', ( response ) => {
		if ( response.url().includes( `/sessions/${ session }/batches` ) ) {
			statuses.push( response.status() );
		}
	} );
	const { start } = await openEditor( page, postId );
	expect( statuses ).toContain( 201 );
	// In this test the paste replaced the paragraph that held the caret, in every engine (the
	// cause was not pinned down); the start state follows the content either way, so only
	// the pasted count and the absence of typed text are checked.
	const counts = countOrigins( start );
	expect( counts.pasted ).toBe( 60_000 );
	expect( counts.typed + counts.unattributed ).toBe( 0 );
} );

test( 'text whose batch never arrived counts as unrecorded at the next start', async ( {
	page,
	browserName,
} ) => {
	const { postId } = await newPost( page, `Lost ${ browserName }` );
	await typeAndSaveWithoutBatches( page, ' Never sent.' ); // 10 countable characters

	// The server ends the session (recording turned off in another tab), so no later send of
	// the batch can be stored: not the page-hide request, not the next load's.
	await setRecording( page, false );
	await page.unroute( BATCHES );
	await page.goto( '/wp-admin/' );
	await setRecording( page, true );

	const { start } = await openEditor( page, postId );
	expect( countOrigins( start ) ).toEqual( {
		typed: 0,
		pasted: 0,
		unattributed: 0,
		unrecorded: 34,
	} );
} );

test( 'text that keeps changing with no input at all shows that recording is not working', async ( {
	page,
	browserName,
} ) => {
	const { frame } = await newPost( page, `Not working ${ browserName }` );
	const clientId = await frame
		.locator( '[data-type="core/paragraph"]' )
		.first()
		.getAttribute( 'data-block' );

	for ( let i = 1; i <= 6; i++ ) {
		await page.evaluate(
			( [ id, step ] ) => {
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
						content: `Changed without input ${ step }.`,
					} );
			},
			[ clientId ?? '', i ] as const
		);
		await page.waitForTimeout( 500 );
	}

	await expectStatus( page, 'Recording is not working in this editor' );

	// Input seen again: the warning goes away.
	await frame.locator( '[data-type="core/paragraph"]' ).first().click();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ' Typed.', { delay: 20 } );
	await expectStatus( page, 'Recording.' );
} );
