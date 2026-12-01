/**
 * Evidence links in the Writing record sidebar (PLAN.md section 9, M5 step 5): the dialog has
 * the replay off, warns when it is turned on, and shows the new link once; the list shows when
 * the link was opened and revokes it; the link to evidence elsewhere accepts only web addresses
 * and appears on the evidence page.
 */
import type { Browser, Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import {
	createPost,
	expectAccessible,
	openEditor,
	paragraphs,
	rest,
	setRecording,
	writingRecord,
} from './helpers';

test( 'an author creates, follows and revokes an evidence link', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Share ${ browserName }`,
		paragraphs( [ 'Some text to share.' ] )
	);
	await openEditor( page, postId );
	const record = await settledRecord( page );

	await record
		.getByRole( 'button', { name: 'Create an evidence link' } )
		.click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Create an evidence link',
	} );
	await expect( dialog ).toBeVisible();
	const replay = dialog.getByLabel( 'Replay of the writing' );
	await expect( replay ).toHaveValue( 'left-out' );
	await replay.selectOption( 'included' );
	await expect( dialog ).toContainText(
		'The replay shows the text you deleted later'
	);
	await expectAccessible( page, '.components-modal__frame' );
	await replay.selectOption( 'left-out' );
	await dialog.getByLabel( 'The link works' ).selectOption( '7' );
	await dialog.getByRole( 'button', { name: 'Create the link' } ).click();

	const shown = page.getByRole( 'dialog', { name: 'Your evidence link' } );
	const field = shown.getByRole( 'textbox', { name: 'Evidence link' } );
	await expect( field ).toHaveValue( /[?&]nibtrace_evidence=[0-9a-f]{64}$/ );
	const url = await field.inputValue();
	await shown.getByRole( 'button', { name: 'Copy the link' } ).click();
	await expect( shown.getByRole( 'status' ) ).not.toBeEmpty();
	await shown.getByRole( 'button', { name: 'Done' } ).click();
	await expect( shown ).toBeHidden();
	await expect( record ).toContainText( 'Your link' );
	await expect( record ).toContainText( 'Works until' );
	await expect( record ).toContainText(
		'Without the replay. Not opened yet.'
	);

	const visitor = await loggedOut( browser );
	expect( ( await visitor.goto( url ) )?.status() ).toBe( 200 );
	await openEditor( page, postId );
	await expect( writingRecord( page ) ).toContainText( 'Last opened on' );

	await writingRecord( page )
		.getByRole( 'button', { name: /^Revoke the link created on / } )
		.click();
	await expect(
		writingRecord( page )
			.getByRole( 'status' )
			.filter( { hasText: 'The link was revoked.' } )
	).toBeVisible();
	await expect( writingRecord( page ) ).toContainText( 'Revoked on' );
	expect( ( await visitor.goto( url ) )?.status() ).toBe( 404 );
	await visitor.context().close();
} );

test( 'deleting the record says that the author’s links go with it, and they do', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Links go ${ browserName }`,
		paragraphs( [ 'Some text to share.' ] )
	);
	await openEditor( page, postId );
	const record = await settledRecord( page );
	await record
		.getByRole( 'button', { name: 'Create an evidence link' } )
		.click();
	await page
		.getByRole( 'dialog', { name: 'Create an evidence link' } )
		.getByRole( 'button', { name: 'Create the link' } )
		.click();
	const shown = page.getByRole( 'dialog', { name: 'Your evidence link' } );
	const field = shown.getByRole( 'textbox', { name: 'Evidence link' } );
	await expect( field ).toHaveValue( /nibtrace_evidence=/ );
	const url = await field.inputValue();
	await shown.getByRole( 'button', { name: 'Done' } ).click();
	await expect( record ).toContainText( 'Your link' );

	await record
		.getByRole( 'button', { name: 'Delete my writing record' } )
		.click();
	const confirm = page.getByRole( 'dialog', {
		name: 'Delete your writing record of this post?',
	} );
	await expect( confirm ).toContainText(
		'1 evidence link you created for this post is deleted too, so whoever holds it can no longer open it.'
	);
	await confirm.getByRole( 'button', { name: 'Delete my record' } ).click();
	await expect(
		record.getByRole( 'status' ).filter( {
			hasText: 'Your writing record of this post was deleted',
		} )
	).toBeVisible();
	await expect( record ).not.toContainText( 'Your link' );

	const visitor = await loggedOut( browser );
	expect( ( await visitor.goto( url ) )?.status() ).toBe( 404 );
	await visitor.context().close();
} );

test( 'the link to evidence elsewhere takes only web addresses and shows on the evidence page', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Elsewhere ${ browserName }`,
		paragraphs( [ 'Drafted in another tool.' ] )
	);
	await openEditor( page, postId );
	const record = await settledRecord( page );
	const link = record.getByRole( 'textbox', {
		name: 'Link to evidence elsewhere',
	} );
	const save = record.getByRole( 'button', { name: 'Save note' } );

	await link.fill( 'javascript:alert(1)' );
	await save.click();
	await expect( record ).toContainText(
		'The link must be a web address that starts with http:// or https://.'
	);

	await link.fill( 'https://example.test/draft?from=tool' );
	await save.click();
	await expect(
		record.getByRole( 'status' ).filter( { hasText: 'Note saved.' } )
	).toBeVisible();

	const { url } = await rest< { url: string } >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`
	);
	const visitor = await loggedOut( browser );
	await visitor.goto( url );
	const elsewhere = visitor.getByRole( 'link', {
		name: 'https://example.test/draft?from=tool',
	} );
	await expect( elsewhere ).toHaveAttribute(
		'rel',
		'noopener noreferrer nofollow'
	);
	await expect( elsewhere ).toHaveAttribute(
		'href',
		'https://example.test/draft?from=tool'
	);
	await visitor.context().close();
} );

/**
 * The Writing record sidebar once its facts include the session that just started. Until then
 * the "Delete my writing record" button is missing above the note and the links, and its
 * arrival moves them: a click on its way can land where a button was a moment before.
 *
 * @param page Page.
 */
async function settledRecord( page: Page ) {
	const record = writingRecord( page );
	await expect(
		record.getByRole( 'button', { name: 'Delete my writing record' } )
	).toBeVisible();
	return record;
}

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
