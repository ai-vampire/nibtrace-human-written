/**
 * The replay on the evidence page (PLAN.md section 9, M5 step 4): a link with the replay plays
 * its creator's two sessions to the end, labels the text that was there before them,
 * and offers the final text as a static view; a link without the replay shows no replay and its
 * route answers 404.
 */
import type { Browser, Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import {
	caretAtEnd,
	createPost,
	expectAccessible,
	openEditor,
	paragraphs,
	rest,
	save,
	setRecording,
} from './helpers';

test( 'the replay plays the creator’s writing and shows the final text', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Replay ${ browserName }`,
		paragraphs( [ 'Written before recording.' ] )
	);
	const { frame } = await openEditor( page, postId );
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' Typed for the replay.', { delay: 20 } );
	await save( page );
	// A second session, whose start text holds the first session's typing (decision W22).
	const second = await openEditor( page, postId );
	await caretAtEnd( second.frame, 0 );
	await page.keyboard.type( ' Then more.', { delay: 20 } );
	await save( page );
	const withReplay = await rest< { url: string } >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`,
		{ replay: true }
	);
	const without = await rest< { url: string } >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`
	);

	const visitor = await loggedOut( browser );
	await visitor.goto( withReplay.url );
	const replay = visitor.getByRole( 'region', { name: 'Replayed text' } );
	await expect(
		visitor.getByRole( 'heading', { name: 'Replay of the writing' } )
	).toBeVisible();
	await expectAccessible( visitor, 'html' );
	const requests: string[] = [];
	visitor.on( 'request', ( request ) => requests.push( request.url() ) );
	// Playwright's Firefox crashes the page on the next input once axe's target-size rule has
	// run over it; a new load clears that.
	await visitor.reload();

	await visitor.getByLabel( 'Speed' ).selectOption( '16' );
	await visitor.getByRole( 'button', { name: 'Play' } ).click();
	await expect( visitor.locator( '#nibtrace-replay-position' ) ).toHaveText(
		'This is the end of the record.',
		{ timeout: 60_000 }
	);
	await expect( replay ).toContainText(
		'Written before recording. Typed for the replay. Then more.'
	);
	// Only the text from before the first session is already there; the first session's
	// typing keeps its origin in the second session.
	await expect( replay.locator( '.nibtrace-origin--unrecorded' ) ).toHaveText(
		'Written before recording.'
	);
	await expect(
		visitor.getByRole( 'button', { name: 'Play' } )
	).toBeVisible();

	await visitor
		.getByRole( 'button', { name: 'Show the final text' } )
		.click();
	await expect( visitor.locator( '#nibtrace-replay-position' ) ).toHaveText(
		'The text at the end of the record'
	);
	await expect( replay ).toContainText(
		'[Already in the post: Written before recording.]'
	);
	await expect(
		visitor.getByRole( 'button', { name: 'Back to the replay' } )
	).toBeVisible();

	// The page and its replay ask for nothing but their own files and routes.
	const own = new URL( withReplay.url );
	const routes = `/nibtrace/v1/evidence/${
		own.searchParams.get( 'nibtrace_evidence' ) ?? ''
	}`;
	expect( requests.some( ( url ) => url.includes( routes ) ) ).toBe( true );
	for ( const url of requests ) {
		const requested = new URL( url );
		expect( requested.origin ).toBe( own.origin );
		expect(
			requested.search === own.search ||
				requested.pathname.endsWith(
					'/nibtrace-human-written/assets/evidence.css'
				) ||
				requested.pathname.endsWith(
					'/nibtrace-human-written/build/evidence.js'
				) ||
				requested.pathname === '/favicon.ico' ||
				(
					requested.searchParams.get( 'rest_route' ) ??
					requested.pathname
				).includes( routes )
		).toBe( true );
	}

	// After an input, axe itself crashes the page in Playwright's Firefox; the document passed
	// axe in Firefox above, before any input.
	if ( browserName !== 'firefox' ) {
		await expectAccessible( visitor, 'html' );
	}

	await visitor.goto( without.url );
	await expect(
		visitor.getByRole( 'heading', { name: 'Writing evidence', level: 1 } )
	).toBeVisible();
	await expect(
		visitor.getByRole( 'heading', { name: 'Replay of the writing' } )
	).toHaveCount( 0 );
	const token = new URL( without.url ).searchParams.get(
		'nibtrace_evidence'
	);
	const route = await visitor.request.get(
		`/?rest_route=/nibtrace/v1/evidence/${ token }`
	);
	expect( route.status() ).toBe( 404 );
	expect( route.headers()[ 'cache-control' ] ).toContain( 'no-store' );
	await visitor.context().close();
} );

/**
 * A page in a browser context of its own, with no login.
 *
 * @param browser Browser.
 */
async function loggedOut( browser: Browser ): Promise< Page > {
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
	} );
	return context.newPage();
}
