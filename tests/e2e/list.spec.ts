/**
 * The lists of recorded post types have a "Writing record" column with each post's tier; a
 * post without a record says so to screen readers only (PLAN.md section 9, M4 step 8).
 */
import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import {
	expectAccessible,
	openEditor,
	paragraphs,
	rest,
	setRecording,
} from './helpers';

test( 'the posts and pages lists show which posts have a writing record', async ( {
	page,
	browserName,
} ) => {
	await setRecording( page, true );
	const title = `List ${ browserName } ${ Date.now() }`;
	const recorded = await draft( page, 'posts', `${ title } recorded` );
	const unrecorded = await draft( page, 'posts', `${ title } unrecorded` );
	const recordedPage = await draft( page, 'pages', `${ title } page` );
	// Opening a post with recording on starts its record.
	await openEditor( page, recorded );
	await openEditor( page, recordedPage );

	await page.goto( `/wp-admin/edit.php?s=${ encodeURIComponent( title ) }` );

	await expect(
		page
			.locator( 'thead' )
			.getByRole( 'columnheader', { name: 'Writing record' } )
	).toBeVisible();
	await expect( cell( page, recorded ) ).toHaveText( 'Not judged yet' );
	await expect(
		cell( page, unrecorded ).locator( '.screen-reader-text' )
	).toHaveText( 'No writing record' );
	await expect(
		cell( page, unrecorded ).locator( '[aria-hidden="true"]' )
	).toHaveText( '—' );
	await expectAccessible( page, '.column-nibtrace_record' );

	await page.goto(
		`/wp-admin/edit.php?post_type=page&s=${ encodeURIComponent( title ) }`
	);

	await expect( cell( page, recordedPage ) ).toHaveText( 'Not judged yet' );
} );

/**
 * Creates a draft through the REST API.
 *
 * @param page  Page.
 * @param route Collection: posts or pages.
 * @param title Title.
 */
async function draft(
	page: Page,
	route: 'posts' | 'pages',
	title: string
): Promise< number > {
	const created = await rest< { id: number } >(
		page,
		'POST',
		`wp/v2/${ route }`,
		{
			title,
			content: paragraphs( [ 'Written before the list was opened.' ] ),
			status: 'draft',
		}
	);
	return created.id;
}

/**
 * The writing record cell of a post's row.
 *
 * @param page   Page.
 * @param postId Post.
 */
function cell( page: Page, postId: number ) {
	return page.locator( `#post-${ postId } td.column-nibtrace_record` );
}
