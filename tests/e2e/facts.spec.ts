/**
 * The Writing record shows the shares of the text while the author writes. After a save they
 * equal the facts the server counts for the saved text, and the facts of the record itself
 * (sessions, tier) come from the server (PLAN.md sections 2 and 5).
 */
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

import { share } from '../../plugin/written-by-human/src/evidence/display';
import {
	caretAtEnd,
	copyFromOutside,
	createPost,
	openEditor,
	paragraphs,
	rest,
	save,
	setRecording,
	writingRecord,
} from './helpers';

test.beforeEach( async ( { page } ) => {
	await setRecording( page, true );
} );

test( 'the shares in the sidebar equal the saved facts after a save', async ( {
	page,
	browserName,
} ) => {
	// Countable characters at the start: 13 + 10 = 23, all unrecorded.
	const postId = await createPost(
		page,
		`Facts ${ browserName }`,
		paragraphs( [ 'Already there.', 'Second one.' ] )
	);
	const { frame } = await openEditor( page, postId );
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' Typed here.', { delay: 25 } );
	// Playwright's WebKit on Windows carries no clipboard data inside the post (M0). The paste
	// goes into another paragraph: selecting the block that has the caret again would select the
	// whole block, and the paste would replace it.
	if ( browserName !== 'webkit' ) {
		await copyFromOutside( page, ' Pasted text.' );
		await caretAtEnd( frame, 1 );
		await page.keyboard.press( 'ControlOrMeta+V' );
	}
	await page.waitForTimeout( 600 );
	await save( page );

	const evidence = await rest< {
		counts: {
			typed: number;
			pasted: number;
			unattributed: number;
			unrecorded: number;
		};
	} >( page, 'GET', `written-by-human/v1/posts/${ postId }/evidence` );
	const { typed, pasted, unattributed, unrecorded } = evidence.counts;
	const whole = typed + pasted + unattributed + unrecorded;
	expect( typed ).toBeGreaterThan( 0 );
	expect( pasted > 0 ).toBe( browserName !== 'webkit' );
	expect( unrecorded ).toBe( 23 );

	const record = writingRecord( page );
	await expect( record ).toContainText(
		'The text as it is in the editor now:'
	);
	await expect( fact( page, 'Typed in the editor' ) ).toHaveText(
		share( typed, whole )
	);
	await expect( fact( page, 'Pasted' ) ).toHaveText( share( pasted, whole ) );
	await expect(
		fact( page, 'Added by tools or of unknown origin' )
	).toHaveText( share( unattributed, whole ) );
	await expect( fact( page, 'Not recorded' ) ).toHaveText(
		share( unrecorded, whole )
	);
	await expect( fact( page, 'Writing sessions' ) ).toHaveText( '1' );
	await expect( record ).toContainText( 'Not judged yet' );
	await expect( record ).toContainText( '23 characters are not recorded.' );
} );

/**
 * The value the Writing record gives for a fact.
 *
 * @param page Page.
 * @param term The fact's label.
 */
function fact( page: Page, term: string ) {
	return writingRecord( page )
		.locator( 'dt', { hasText: term } )
		.locator( 'xpath=following-sibling::dd[1]' );
}
