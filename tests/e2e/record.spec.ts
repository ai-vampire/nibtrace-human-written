/**
 * The author note and the deletion of one's own record in the Writing record sidebar (PLAN.md
 * section 4, decisions E5 and W15).
 */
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

const SESSIONS = /\/written-by-human\/v1\/sessions(\?|$)/;

test.beforeEach( async ( { page } ) => {
	await setRecording( page, true );
} );

test( 'the note is kept as written and is there after a reload', async ( {
	page,
	browserName,
} ) => {
	const postId = await createPost(
		page,
		`Note ${ browserName }`,
		paragraphs( [ 'Some text.' ] )
	);
	await openEditor( page, postId );
	const record = writingRecord( page );
	const label = 'A note shown with the evidence';

	await record
		.getByRole( 'textbox', { name: label } )
		.fill( 'Under <200 words, drafted on paper.' );
	await record.getByRole( 'button', { name: 'Save note' } ).click();

	await expect(
		record.getByRole( 'status' ).filter( { hasText: 'Note saved.' } )
	).toBeVisible();
	await openEditor( page, postId );
	await expect(
		writingRecord( page ).getByRole( 'textbox', { name: label } )
	).toHaveValue( 'Under <200 words, drafted on paper.' );
} );

test( 'deleting one’s record asks first, keeps the focus, and recording goes on', async ( {
	page,
	browserName,
} ) => {
	const postId = await createPost(
		page,
		`Delete ${ browserName }`,
		paragraphs( [ 'Some text.' ] )
	);
	await openEditor( page, postId );
	const record = writingRecord( page );
	await expect( record ).toContainText(
		'You recorded 1 session in this post.'
	);
	const open = record.getByRole( 'button', {
		name: 'Delete my writing record',
	} );
	const dialog = page.getByRole( 'dialog', {
		name: 'Delete your writing record of this post?',
	} );

	// From the keyboard: a mouse click gives a button no focus in WebKit, as in Safari.
	await open.focus();
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toBeVisible();
	await expectAccessible( page, '.components-modal__frame' );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toBeHidden();
	await expect( open ).toBeFocused();

	await open.click();
	const restarted = page.waitForResponse(
		( response ) =>
			SESSIONS.test( response.url() ) &&
			response.request().method() === 'POST'
	);
	await dialog.getByRole( 'button', { name: 'Delete my record' } ).click();

	await expect(
		record.getByRole( 'status' ).filter( {
			hasText:
				'Your writing record of this post was deleted (1 session).',
		} )
	).toBeFocused();
	expect( ( await restarted ).status() ).toBe( 201 );
	await expect( record ).toContainText(
		'Part of the record was deleted by its author'
	);
	await expectAccessible( page, '[id="written-by-human:writing-record"]' );
	const evidence = await rest< { sessions: number; deletions: unknown[] } >(
		page,
		'GET',
		`written-by-human/v1/posts/${ postId }/evidence`
	);
	expect( evidence.deletions ).toHaveLength( 1 );
	expect( evidence.sessions ).toBe( 1 );
} );
