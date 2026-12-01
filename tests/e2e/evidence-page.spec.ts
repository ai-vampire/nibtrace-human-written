/**
 * The evidence page an evidence link opens (PLAN.md section 9, M5 step 2): it works logged out
 * and for a draft, sends the privacy headers, loads nothing but its own files, and answers
 * every unavailable link (revoked, or its post in the trash) with the same 404 until the post
 * is restored.
 */
import type { APIResponse, Browser, Page, Response } from '@playwright/test';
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

interface CreatedLink {
	readonly id: number;
	readonly url: string;
}

test( 'an evidence link opens the evidence logged out, and stops when revoked or trashed', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Evidence ${ browserName } <draft>`,
		paragraphs( [ 'Written before recording.' ] )
	);
	const { frame } = await openEditor( page, postId );
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' Typed for the client.', { delay: 20 } );
	await save( page );
	const link = await rest< CreatedLink >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`
	);
	const visitor = await loggedOut( browser );

	const requests: string[] = [];
	visitor.on( 'request', ( request ) => requests.push( request.url() ) );
	const opened = await visitor.goto( link.url );

	expect( opened?.status() ).toBe( 200 );
	expectPrivate( opened );
	await expect(
		visitor.getByRole( 'heading', { level: 1, name: 'Writing evidence' } )
	).toBeVisible();
	await expect( visitor.locator( 'main' ) ).toContainText(
		`Evidence ${ browserName } <draft>`
	);
	await expect( visitor.locator( 'main' ) ).toContainText(
		'Draft, not published'
	);
	await expect( visitor.locator( 'main' ) ).toContainText(
		'Typed in the editor'
	);
	const own = new URL( link.url );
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
				requested.pathname === '/favicon.ico'
		).toBe( true );
	}
	await expectAccessible( visitor, 'html' );

	// Every unavailable link gets one answer.
	const unknown = await visitor.goto(
		`${ own.origin }/?nibtrace_evidence=${ 'a'.repeat( 64 ) }`
	);
	expect( unknown?.status() ).toBe( 404 );
	expectPrivate( unknown );
	const unavailable = await visitor.locator( 'main' ).innerText();
	expect( unavailable ).toContain( 'This evidence link is not available' );

	await rest( page, 'DELETE', `nibtrace/v1/shares/${ link.id }` );
	const revoked = await visitor.goto( link.url );
	expect( revoked?.status() ).toBe( 404 );
	expect( await visitor.locator( 'main' ).innerText() ).toBe( unavailable );

	const second = await rest< CreatedLink >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`
	);
	await rest( page, 'DELETE', `wp/v2/posts/${ postId }` );
	const trashed = await visitor.goto( second.url );
	expect( trashed?.status() ).toBe( 404 );
	expect( await visitor.locator( 'main' ).innerText() ).toBe( unavailable );

	await rest( page, 'POST', `wp/v2/posts/${ postId }`, { status: 'draft' } );
	expect( ( await visitor.goto( second.url ) )?.status() ).toBe( 200 );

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

/**
 * Checks the headers every answer of the evidence page carries.
 *
 * @param response Response of the page.
 */
function expectPrivate( response: Response | APIResponse | null ): void {
	expect( response ).not.toBeNull();
	const headers = response?.headers() ?? {};
	expect( headers[ 'cache-control' ] ).toContain( 'no-store' );
	expect( headers[ 'cache-control' ] ).toContain( 'private' );
	expect( headers[ 'referrer-policy' ] ).toBe( 'no-referrer' );
	expect( headers[ 'x-robots-tag' ] ).toBe( 'noindex, nofollow' );
}
