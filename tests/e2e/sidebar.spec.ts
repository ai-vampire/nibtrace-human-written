/**
 * The writing record has its own sidebar, opened and closed from its button in the editor's
 * top bar, which shows without the user pinning it (decision W15).
 */
import { expect, test } from '@playwright/test';

import {
	closeWelcomeGuide,
	createPost,
	paragraphs,
	writingRecord,
} from './helpers';

test( 'the top bar button opens and closes the writing record', async ( {
	page,
	browserName,
} ) => {
	const postId = await createPost(
		page,
		`Sidebar ${ browserName }`,
		paragraphs( [ 'Some text.' ] )
	);
	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor();
	await closeWelcomeGuide( page );
	// A user who never pinned or unpinned anything.
	await page.evaluate( () => {
		(
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							set: (
								scope: string,
								name: string,
								value: unknown
							) => void;
						};
					};
				};
			}
		 ).wp.data
			.dispatch( 'core/preferences' )
			.set( 'core', 'pinnedItems', {} );
	} );
	const button = page
		.getByRole( 'region', { name: 'Editor top bar' } )
		.getByRole( 'button', { name: 'Writing record', exact: true } );
	if ( ( await button.getAttribute( 'aria-expanded' ) ) === 'true' ) {
		await button.click();
	}
	await expect( writingRecord( page ) ).toBeHidden();

	await button.click();

	await expect( button ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( writingRecord( page ) ).toBeVisible();

	await button.click();

	await expect( writingRecord( page ) ).toBeHidden();
} );
