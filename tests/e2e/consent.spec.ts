/**
 * Recording is off until the author turns it on in the Writing record sidebar after reading
 * the notice, and turning it off closes the session (PLAN.md section 4). The Post tab's short
 * panel says that recording is off and opens the sidebar (decision W15).
 */
import { expect, test } from '@playwright/test';

import {
	closeWelcomeGuide,
	createPost,
	expectAccessible,
	paragraphs,
	setRecording,
	writingRecord,
} from './helpers';

const SESSIONS = /\/written-by-human\/v1\/sessions(\?|$)/;
const CLOSE = /\/written-by-human\/v1\/sessions\/\d+\/close/;

test( 'the writing record asks before recording and closes the session when turned off', async ( {
	page,
	browserName,
} ) => {
	await setRecording( page, false );
	const postId = await createPost(
		page,
		`Consent ${ browserName }`,
		paragraphs( [ 'Written before recording.' ] )
	);
	let starts = 0;
	page.on( 'request', ( request ) => {
		if ( SESSIONS.test( request.url() ) && request.method() === 'POST' ) {
			starts++;
		}
	} );

	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor();
	await closeWelcomeGuide( page );
	// The sidebar a user had open last comes back on load: start from the post settings.
	await page.evaluate( () => {
		(
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							enableComplementaryArea: (
								scope: string,
								identifier: string
							) => void;
						};
					};
				};
			}
		 ).wp.data
			.dispatch( 'core/interface' )
			.enableComplementaryArea( 'core', 'edit-post/document' );
	} );
	const settings = page.getByRole( 'region', { name: 'Editor settings' } );
	const postTab = settings.getByRole( 'tab', { name: 'Post', exact: true } );
	if ( await postTab.isVisible() ) {
		await postTab.click();
	}
	const toggle = settings.getByRole( 'button', {
		name: 'Writing record',
		exact: true,
	} );
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) === 'false' ) {
		await toggle.click();
	}
	await expect( settings ).toContainText( 'Recording is off.' );
	await expectAccessible( page, '.wbhuman-writing-record-panel' );
	await settings
		.getByRole( 'button', { name: 'Open the writing record' } )
		.click();

	const panel = writingRecord( page );
	await expect( panel ).toContainText( 'Recording is off.' );
	await expect( panel ).toContainText(
		'Records the text you add and remove, and when, in short intervals, including text you delete later.'
	);
	expect( starts ).toBe( 0 );
	await expectAccessible( page, '[id="written-by-human:writing-record"]' );

	const started = page.waitForResponse(
		( response ) =>
			SESSIONS.test( response.url() ) &&
			response.request().method() === 'POST'
	);
	await panel.getByRole( 'button', { name: 'Turn recording on' } ).click();
	expect( ( await started ).status() ).toBe( 201 );
	await expect( panel ).toContainText( 'Recording.' );
	await expectAccessible( page, '[id="written-by-human:writing-record"]' );

	const closed = page.waitForResponse( ( response ) =>
		CLOSE.test( response.url() )
	);
	await panel.getByRole( 'button', { name: 'Turn recording off' } ).click();
	expect( ( await closed ).status() ).toBe( 200 );
	await expect( panel ).toContainText( 'Recording is off.' );
} );
