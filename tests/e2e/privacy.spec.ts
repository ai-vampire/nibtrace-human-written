/**
 * A first-time author's record through WordPress's personal data tools (PLAN.md section 4, M4
 * step 9): the export lists their sessions, the erasure removes their sessions and preferences
 * and leaves a marker, and deleting their account deletes the record they wrote after that.
 * The author is created fresh, so the editor shows them everything a new user sees.
 */
import type { Page, Response } from '@playwright/test';
import { expect, test } from '@playwright/test';

import {
	caretAtEnd,
	closeWelcomeGuide,
	createUser,
	expectAccessible,
	logIn,
	paragraphs,
	rest,
	save,
	writingRecord,
} from './helpers';

const SESSIONS = /\/nibtrace\/v1\/sessions(\?|$)/;

interface Evidence {
	readonly sessions: number;
	readonly deletions: readonly unknown[];
}

test( 'a new author’s record is exported, erased and deleted with the account', async ( {
	page,
	browser,
	browserName,
} ) => {
	const writer = await createUser( page, 'writer', browserName, 'author' );
	const title = `Privacy ${ browserName } ${ writer.id } <200 & more`;
	const post = await rest< { id: number } >( page, 'POST', 'wp/v2/posts', {
		title,
		content: paragraphs( [ 'Written before recording.' ] ),
		status: 'draft',
		author: writer.id,
	} );
	const writerPage = await logIn( browser, writer );

	await writeWithRecording( writerPage, post.id, ' Written by me.' );

	// The export lists the session; it never holds the change log.
	await page.goto( '/wp-admin/export-personal-data.php' );
	await request( page, writer.email );
	const pages: Promise< unknown >[] = [];
	page.on( 'response', ( response ) => collect( response, pages ) );
	const row = page.locator( 'tr', { hasText: writer.email } );
	await row.getByRole( 'button', { name: 'Download personal data' } ).focus();
	await page.keyboard.press( 'Enter' );
	await expect(
		page.getByText(
			'This user’s personal data export file was downloaded.'
		)
	).toBeVisible( { timeout: 60_000 } );
	const exported = JSON.stringify( await Promise.all( pages ) );
	expect( exported ).toContain( 'nibtrace-sessions' );
	expect( exported ).toContain( `${ writer.id } &lt;200 &amp; more` );
	expect( exported ).not.toContain( 'Written by me.' );

	// The erasure removes the session and leaves a marker on the post.
	await page.goto( '/wp-admin/erase-personal-data.php' );
	await request( page, writer.email );
	await page
		.locator( 'tr', { hasText: writer.email } )
		.getByRole( 'button', { name: 'Erase personal data', exact: true } )
		.click();
	await expect(
		page.getByText(
			'All of the personal data found for this user was erased.'
		)
	).toBeVisible( { timeout: 60_000 } );
	await expect(
		page.getByText(
			'Each post whose writing record was erased keeps a note'
		)
	).toBeVisible();
	let evidence = await rest< Evidence >(
		page,
		'GET',
		`nibtrace/v1/posts/${ post.id }/evidence`
	);
	expect( evidence.sessions ).toBe( 0 );
	expect( evidence.deletions ).toHaveLength( 1 );

	// The erasure took the preferences too: recording is off again for the author.
	await writeWithRecording( writerPage, post.id, ' Written again.' );
	await writerPage.context().close();

	const me = await rest< { id: number } >( page, 'GET', 'wp/v2/users/me' );
	await rest(
		page,
		'DELETE',
		`wp/v2/users/${ writer.id }?force=true&reassign=${ me.id }`
	);

	evidence = await rest< Evidence >(
		page,
		'GET',
		`nibtrace/v1/posts/${ post.id }/evidence`
	);
	expect( evidence.sessions ).toBe( 0 );
	expect( evidence.deletions ).toHaveLength( 2 );
} );

/**
 * Opens the post as a writer whose recording is off, turns it on from the Writing record
 * sidebar after its notice, types into the first paragraph and saves.
 *
 * @param page   Writer's page.
 * @param postId Post.
 * @param text   Text to type.
 */
async function writeWithRecording(
	page: Page,
	postId: number,
	text: string
): Promise< void > {
	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor( { timeout: 60_000 } );
	await closeWelcomeGuide( page );
	const toggle = page
		.getByRole( 'region', { name: 'Editor top bar' } )
		.getByRole( 'button', { name: 'Writing record', exact: true } );
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await toggle.click();
	}
	const record = writingRecord( page );
	await expect( record ).toContainText( 'Recording is off.' );
	await expect( record ).toContainText(
		'Records the text you add and remove, and when, in short intervals, including text you delete later.'
	);
	await expectAccessible( page, '[id="nibtrace:writing-record"]' );

	const started = page.waitForResponse(
		( response ) =>
			SESSIONS.test( response.url() ) &&
			response.request().method() === 'POST'
	);
	await record.getByRole( 'button', { name: 'Turn recording on' } ).click();
	expect( ( await started ).status() ).toBe( 201 );
	await expect( record ).toContainText( 'Recording.' );

	const frame = page.frame( { name: 'editor-canvas' } );
	if ( ! frame ) {
		throw new Error( 'The editor canvas frame is missing.' );
	}
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( text, { delay: 20 } );
	await save( page );
}

/**
 * Sends a personal data request for an address, confirmed at once (no confirmation email).
 *
 * @param page  Administrator's page on a request screen.
 * @param email Address.
 */
async function request( page: Page, email: string ): Promise< void > {
	await page.getByLabel( 'Username or email address' ).fill( email );
	await page.locator( '#send_confirmation_email' ).uncheck();
	await page.getByRole( 'button', { name: 'Send Request' } ).click();
	await expect( page.locator( 'tr', { hasText: email } ) ).toBeVisible();
}

/**
 * Keeps the pages the exporters returned to the export screen.
 *
 * @param response Response.
 * @param pages    Collected pages, as they are read.
 */
function collect( response: Response, pages: Promise< unknown >[] ): void {
	if (
		response.url().includes( 'admin-ajax.php' ) &&
		( response.request().postData() ?? '' ).includes(
			'action=wp-privacy-export-personal-data'
		)
	) {
		pages.push( response.json().catch( () => null ) );
	}
}
