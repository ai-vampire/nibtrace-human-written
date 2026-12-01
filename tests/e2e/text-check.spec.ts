/**
 * The text check on the evidence page (PLAN.md section 9, M5 step 3): the delivered text
 * matches whatever happened to its quotes, spaces and line endings, an edited paragraph is
 * reported, short paragraphs are not checked, and without crypto.subtle the page says that the
 * check needs https.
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
} from './helpers';

const FIRST =
	'The client asked for a piece about the history of the harbour town.';
const SECOND =
	"It's the second paragraph, and it mentions the old lighthouse twice.";
const SHORT = 'Short line.';

test( 'the text check finds the delivered text and reports an edited paragraph', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Text check ${ browserName }`,
		paragraphs( [ FIRST, SECOND, SHORT ] )
	);
	await openEditor( page, postId );
	const { url } = await rest< { url: string } >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`
	);

	const visitor = await loggedOut( browser );
	await visitor.goto( url );
	const delivered = [
		FIRST.replace(
			'history of',
			`history${ String.fromCodePoint( 0xa0 ) } of`
		),
		SECOND.replace( "'", String.fromCodePoint( 0x2019 ) ),
		SHORT,
	].join( '\r\n' );

	expect( await check( visitor, delivered ) ).toEqual( {
		'Share of the checked paragraphs found in the post': '100%',
		'Paragraphs checked': '2',
		'Paragraphs that match no paragraph of the post': '0',
		'Paragraphs under 30 characters, not checked': '1',
	} );
	// Playwright's Firefox crashes the page on the next input once axe's target-size or
	// label-content-name-mismatch rule has run over it; the whole document passes axe in
	// Firefox in evidence-page.spec.ts, and the outcome's markup here in the other engines.
	if ( browserName !== 'firefox' ) {
		await expectAccessible( visitor, 'html' );
	}

	const edited = await check(
		visitor,
		[ FIRST, SECOND.replace( 'old', 'new' ) ].join( '\n' )
	);
	expect( edited[ 'Paragraphs that match no paragraph of the post' ] ).toBe(
		'1'
	);
	expect(
		edited[ 'Share of the checked paragraphs found in the post' ]
	).not.toBe( '100%' );
	await visitor.context().close();

	// Browsers offer crypto.subtle only over https or on localhost.
	const insecure = await loggedOut( browser );
	await insecure.addInitScript( () => {
		Object.defineProperty( globalThis.crypto, 'subtle', {
			value: undefined,
			configurable: true,
		} );
	} );
	await insecure.goto( url );
	await expect(
		insecure.getByText( 'The check needs a secure (https) connection' )
	).toBeVisible();
	await expect( insecure.locator( '#nibtrace-check-form' ) ).toBeHidden();
	await insecure.context().close();
} );

test( 'the text check reads tables, older lists and classic blocks as a reader copies them', async ( {
	page,
	browser,
	browserName,
} ) => {
	const rows = [
		[
			'The harbour master kept the ledger',
			'from the spring of that year',
		],
		[ 'Fishing boats came in at dawn', 'and left before the noon bell' ],
	];
	const items = [
		'The first item of an older list, long enough to check.',
		'The second item of that list, also long enough to check.',
	];
	const classic = [
		'A classic block keeps its first paragraph in plain HTML.',
		'Its second paragraph follows, as the old editor saved it.',
	];
	const content = [
		'<!-- wp:table -->',
		'<figure class="wp-block-table"><table><tbody>' +
			rows
				.map(
					( cells ) =>
						`<tr>${ cells
							.map( ( cell ) => `<td>${ cell }</td>` )
							.join( '' ) }</tr>`
				)
				.join( '' ) +
			'</tbody></table></figure>',
		'<!-- /wp:table -->',
		'',
		// A list saved before list items were blocks of their own.
		'<!-- wp:list -->',
		`<ul>${ items.map( ( item ) => `<li>${ item }</li>` ).join( '' ) }</ul>`,
		'<!-- /wp:list -->',
		'',
		classic.map( ( text ) => `<p>${ text }</p>` ).join( '' ),
	].join( '\n' );
	await setRecording( page, true );
	const postId = await createPost( page, `Blocks ${ browserName }`, content );
	await openEditor( page, postId );
	const { url } = await rest< { url: string } >(
		page,
		'POST',
		`nibtrace/v1/posts/${ postId }/shares`
	);
	await page.goto( `/?p=${ postId }&preview=true` );
	const copied = await page
		.locator( '.wp-block-post-content, .entry-content' )
		.first()
		.innerText();

	const visitor = await loggedOut( browser );
	await visitor.goto( url );

	expect( await check( visitor, copied ) ).toEqual( {
		'Share of the checked paragraphs found in the post': '100%',
		'Paragraphs checked': '6',
		'Paragraphs that match no paragraph of the post': '0',
		'Paragraphs under 30 characters, not checked': '0',
	} );
	await visitor.context().close();
} );

/**
 * Pastes a text into the check, runs it and reads the outcome.
 *
 * @param page Evidence page.
 * @param text Text to check.
 */
async function check(
	page: Page,
	text: string
): Promise< Record< string, string > > {
	await page.getByLabel( 'Text to check' ).fill( text );
	await page.getByRole( 'button', { name: 'Check the text' } ).click();
	const result = page.locator( '#nibtrace-check-result' );
	await expect( result.locator( 'dl' ) ).toBeVisible();
	const terms = await result.locator( 'dt' ).allInnerTexts();
	const values = await result.locator( 'dd' ).allInnerTexts();
	return Object.fromEntries(
		terms.map( ( term, index ) => [ term, values[ index ] ?? '' ] )
	);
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
