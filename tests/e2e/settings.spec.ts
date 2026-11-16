/**
 * The welcome card of the settings screen goes for good once dismissed, and saving the
 * settings form does not bring it back (PLAN.md section 4, decision W16).
 */
import { expect, test } from '@playwright/test';

import { expectAccessible } from './helpers';

test( 'the welcome card goes for good once dismissed', async ( { page } ) => {
	await page.goto( '/wp-admin/options-general.php?page=written-by-human' );
	const card = page.getByRole( 'heading', {
		name: 'Welcome to Written by Human',
	} );

	// A site where an earlier run dismissed it shows the form only.
	if ( await card.isVisible() ) {
		await expectAccessible( page, '.wrap' );
		await expect( page.getByText( 'badge', { exact: false } ) ).toHaveCount(
			0
		);
		await page.getByRole( 'button', { name: 'Got it' } ).click();
		await page.waitForURL( /page=written-by-human/ );
		await expect( card ).toBeHidden();
	}

	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await page.waitForURL( /settings-updated=true/ );
	await expect( card ).toBeHidden();
	await expectAccessible( page, '.wrap' );
} );
