/**
 * Everything in the writing record works from the keyboard alone (PLAN.md section 10, M4 exit):
 * once the focus is on the sidebar's button in the top bar, Tab, Shift+Tab and Enter reach
 * and use every control, and the dialog keeps the focus inside it.
 */
import { expect, test } from '@playwright/test';

import {
	closeWelcomeGuide,
	createPost,
	paragraphs,
	setRecording,
	tabTo,
	writingRecord,
} from './helpers';

const SESSIONS = /\/written-by-human\/v1\/sessions(\?|$)/;

test( 'the writing record works from the keyboard alone', async ( {
	page,
	browserName,
} ) => {
	await setRecording( page, false );
	const postId = await createPost(
		page,
		`Keyboard ${ browserName }`,
		paragraphs( [ 'Some text.' ] )
	);
	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor( { timeout: 60_000 } );
	await closeWelcomeGuide( page );
	const button = page
		.getByRole( 'region', { name: 'Editor top bar' } )
		.getByRole( 'button', { name: 'Writing record', exact: true } );
	if ( ( await button.getAttribute( 'aria-expanded' ) ) === 'true' ) {
		await button.click();
	}
	const record = writingRecord( page );
	await expect( record ).toBeHidden();

	// The editor's own keyboard navigation reaches the top bar; from there on, keys only.
	await button.focus();
	await page.keyboard.press( 'Enter' );
	await expect( record ).toContainText( 'Recording is off.' );

	await tabTo(
		page,
		record.getByRole( 'button', { name: 'Turn recording on' } )
	);
	const started = page.waitForResponse(
		( response ) =>
			SESSIONS.test( response.url() ) &&
			response.request().method() === 'POST'
	);
	await page.keyboard.press( 'Enter' );
	expect( ( await started ).status() ).toBe( 201 );
	await expect( record ).toContainText( 'Recording.' );

	const note = record.getByRole( 'textbox', {
		name: 'A note shown with the evidence',
	} );
	await tabTo( page, note );
	await page.keyboard.type( 'Outlined on paper first.' );
	await tabTo( page, record.getByRole( 'button', { name: 'Save note' } ) );
	await page.keyboard.press( 'Enter' );
	await expect(
		record.getByRole( 'status' ).filter( { hasText: 'Note saved.' } )
	).toBeVisible();

	const remove = record.getByRole( 'button', {
		name: 'Delete my writing record',
	} );
	await tabTo( page, remove );
	await page.keyboard.press( 'Enter' );
	const dialog = page.getByRole( 'dialog', {
		name: 'Delete your writing record of this post?',
	} );
	await expect( dialog ).toBeVisible();
	await expect
		.poll( () =>
			dialog.evaluate( ( element ) =>
				element.contains( element.ownerDocument.activeElement )
			)
		)
		.toBe( true );
	// Tab and Shift+Tab go round the dialog's three controls and never leave it.
	for ( const key of [
		'Tab',
		'Tab',
		'Tab',
		'Tab',
		'Shift+Tab',
		'Shift+Tab',
		'Shift+Tab',
		'Shift+Tab',
	] ) {
		await page.keyboard.press( key );
		expect(
			await dialog.evaluate( ( element ) =>
				element.contains( element.ownerDocument.activeElement )
			)
		).toBe( true );
	}
	await tabTo(
		page,
		dialog.getByRole( 'button', { name: 'Delete my record' } )
	);
	await page.keyboard.press( 'Enter' );
	await expect(
		record.getByRole( 'status' ).filter( {
			hasText:
				'Your writing record of this post was deleted (1 session).',
		} )
	).toBeFocused();

	await tabTo(
		page,
		record.getByRole( 'button', { name: 'Turn recording off' } ),
		'Shift+Tab'
	);
	await page.keyboard.press( 'Enter' );
	await expect( record ).toContainText( 'Recording is off.' );
} );
