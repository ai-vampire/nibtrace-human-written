/**
 * The reader badge (PLAN.md section 9, M6): its block is offered in every block editor without
 * the recorder; the Writing record says whether readers see the badge and hides it on one post,
 * and so does the posts list for a contributor whose post was published;
 * readers open the badge by keyboard and pointer, with or without JavaScript, in a block theme
 * and a classic theme, and the plugin loads no script for them, only a stylesheet in the head
 * of pages that show a badge, so the closed badge does not move.
 */
import type { Browser, Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import {
	caretAtEnd,
	closeWelcomeGuide,
	createPost,
	createUser,
	deleteUser,
	expectAccessible,
	logIn,
	openEditor,
	openWritingRecord,
	paragraphs,
	rest,
	save,
	setRecording,
	writingRecord,
} from './helpers';

interface EditorWindow {
	readonly wp?: {
		readonly blocks?: {
			readonly getBlockType?: ( name: string ) => unknown;
		};
	};
	readonly nibtrace?: unknown;
}

type Placement = 'after' | 'before' | 'block';

/** The stylesheet of the badge, as it is requested. */
const STYLESHEET = '/nibtrace-human-written/assets/badge.css';

// The badge setting is the site's, so every test leaves it off as a new site has it.
test.afterEach( async ( { page } ) => {
	await setBadge( page, false );
} );

test( 'the badge block is offered in the site editor, without the recorder', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/site-editor.php' );

	await page.waitForFunction(
		() =>
			Boolean(
				(
					window as unknown as EditorWindow
				 ).wp?.blocks?.getBlockType?.( 'nibtrace/badge' )
			),
		undefined,
		{ timeout: 60_000 }
	);
	expect(
		await page.evaluate(
			() => ( window as unknown as EditorWindow ).nibtrace === undefined
		)
	).toBe( true );
} );

test( 'an author hides the badge on one post from the Writing record', async ( {
	page,
	browserName,
} ) => {
	await setBadge( page, true );
	await setRecording( page, true );
	const postId = await createPost(
		page,
		`Badge switch ${ browserName }`,
		paragraphs( [ 'Some text under a badge.' ] )
	);
	// The first readings of the badge fail, as on a bad connection.
	let failing = true;
	await page.route( '**/nibtrace/v1/posts/*/badge*', ( route ) =>
		failing && route.request().method() === 'GET'
			? route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'test_failure',
						message: 'The test failed this request.',
						data: { status: 500 },
					} ),
				} )
			: route.fallback()
	);
	await openEditor( page, postId );
	const record = writingRecord( page );
	// The record's facts settle first; until then the parts below them still move.
	await expect(
		record.getByRole( 'button', { name: 'Delete my writing record' } )
	).toBeVisible();
	await expect( record ).toContainText( 'The test failed this request.' );
	failing = false;
	await record
		.getByRole( 'button', { name: 'Load the badge again' } )
		.click();
	await expect( record ).toContainText(
		'Readers see a summary of this post’s writing record in a badge'
	);
	await page.unroute( '**/nibtrace/v1/posts/*/badge*' );

	await record
		.getByRole( 'button', { name: 'Hide the badge on this post' } )
		.click();

	await expect(
		record
			.getByRole( 'status' )
			.filter( { hasText: 'The badge is hidden on this post.' } )
	).toBeVisible();
	await expect( record ).toContainText(
		'Readers do not see the badge on this post: it is hidden here.'
	);
	await expectAccessible( page, '[id="nibtrace:writing-record"]' );

	await openEditor( page, postId );
	await expect( writingRecord( page ) ).toContainText( 'it is hidden here' );
	await expect(
		writingRecord( page ).getByRole( 'button', {
			name: 'Show the badge on this post',
		} )
	).toBeVisible();
} );

test( 'a new author learns in the Writing record that readers see the badge once they accept the notice', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true );
	const author = await createUser(
		page,
		'badgeauthor',
		browserName,
		'author'
	);
	try {
		const post = await rest< { id: number } >(
			page,
			'POST',
			'wp/v2/posts',
			{
				title: `Badge notice ${ browserName }`,
				content: paragraphs( [ 'Written before recording.' ] ),
				status: 'draft',
				author: author.id,
			}
		);
		const authorPage = await logIn( browser, author );
		await authorPage.goto(
			`/wp-admin/post.php?post=${ post.id }&action=edit`
		);
		await authorPage
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.locator( '.is-root-container' )
			.waitFor( { timeout: 60_000 } );
		await closeWelcomeGuide( authorPage );
		await openWritingRecord( authorPage );
		const record = writingRecord( authorPage );
		await expect( record ).toContainText(
			'its author has not accepted the current recording notice'
		);

		await record
			.getByRole( 'button', { name: 'Turn recording on' } )
			.click();

		await expect( record ).toContainText( 'Recording.' );
		await expect( record ).toContainText(
			'Readers see a summary of this post’s writing record in a badge'
		);
		await authorPage.context().close();
	} finally {
		await deleteUser( page, author.id );
	}
} );

test( 'a contributor hides the badge on their published post from the posts list', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true );
	const contributor = await createUser(
		page,
		'badgecontributor',
		browserName,
		'contributor'
	);
	try {
		const title = `Badge contributor ${ browserName } ${ Date.now() }`;
		const post = await rest< { id: number } >(
			page,
			'POST',
			'wp/v2/posts',
			{
				title,
				content: paragraphs( [ 'Written before recording.' ] ),
				status: 'draft',
				author: contributor.id,
			}
		);
		const contributorPage = await logIn( browser, contributor );
		await setRecording( contributorPage, true );
		const { frame } = await openEditor( contributorPage, post.id );
		await caretAtEnd( frame, 0 );
		await contributorPage.keyboard.type( ' Typed by the contributor.', {
			delay: 20,
		} );
		await save( contributorPage );

		// An editor publishes it; from then on the contributor cannot open it in the editor.
		const published = await rest< { link: string } >(
			page,
			'POST',
			`wp/v2/posts/${ post.id }`,
			{ status: 'publish' }
		);
		await rest( page, 'GET', `nibtrace/v1/posts/${ post.id }/evidence` );
		const reader = await loggedOut( browser );
		await reader.goto( published.link );
		await expect( reader.locator( '.nibtrace-badge' ) ).toHaveCount( 1 );

		await contributorPage.goto( '/wp-admin/edit.php' );
		const row = contributorPage.locator( `#post-${ post.id }` );
		await row.hover();
		await row
			.getByRole( 'link', {
				name: `Hide reader badge on “${ title }”`,
			} )
			.click();

		await expect(
			contributorPage.getByText(
				'The reader badge is hidden on the post.'
			)
		).toBeVisible();
		await contributorPage.locator( `#post-${ post.id }` ).hover();
		await expect(
			contributorPage.locator( `#post-${ post.id }` ).getByRole( 'link', {
				name: `Show reader badge on “${ title }”`,
			} )
		).toBeVisible();
		await expectAccessible( contributorPage, `#post-${ post.id }` );
		await reader.reload();
		await expect( reader.locator( '.nibtrace-badge' ) ).toHaveCount( 0 );
		await reader.context().close();
		await contributorPage.context().close();
	} finally {
		await deleteUser( page, contributor.id );
	}
} );

test( 'a reader opens the badge under a recorded post, and the page loads no script for it', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true );
	const { postId, link } = await publishedRecordedPost(
		page,
		`Badge reader ${ browserName }`
	);

	const reader = await loggedOut( browser );
	const requests: string[] = [];
	reader.on( 'request', ( request ) => requests.push( request.url() ) );
	await reader.addInitScript( () => {
		document.addEventListener( 'DOMContentLoaded', () => {
			const summary = document.querySelector( '.nibtrace-badge summary' );
			( window as unknown as { badgeAtStart?: unknown } ).badgeAtStart =
				summary
					? {
							height: summary.getBoundingClientRect().height,
							border: getComputedStyle( summary ).borderTopStyle,
						}
					: undefined;
		} );
	} );
	await reader.goto( link );

	const badge = reader.locator( '.nibtrace-badge' );
	await expect( badge ).toHaveCount( 1 );
	await expect( badge.locator( 'summary' ) ).toHaveText( 'Writing record' );
	await expect( badge.getByText( 'Typed in the editor' ) ).toBeHidden();
	await expect(
		reader.locator( `head link[rel="stylesheet"][href*="${ STYLESHEET }"]` )
	).toHaveCount( 1 );
	await expectNoPluginScript( reader, requests );
	await expectSteady( reader );
	await expectAccessible( reader, '.nibtrace-badge' );
	// Playwright's Firefox crashes the page on the next input once axe has run over it; a new
	// load clears that.
	await reader.reload();

	await reader.locator( '.nibtrace-badge summary' ).focus();
	await reader.keyboard.press( 'Enter' );
	await expect( reader.locator( '.nibtrace-badge details' ) ).toHaveAttribute(
		'open',
		''
	);
	await expect(
		reader.locator( '.nibtrace-badge' ).getByText( 'Typed in the editor' )
	).toBeVisible();
	await expect( reader.locator( '.nibtrace-badge a' ) ).toHaveCount( 0 );
	if ( browserName !== 'firefox' ) {
		await expectAccessible( reader, '.nibtrace-badge' );
	}
	await reader.locator( '.nibtrace-badge summary' ).click();
	await expect(
		reader.locator( '.nibtrace-badge details' )
	).not.toHaveAttribute( 'open', '' );

	// Hidden on the post, the badge and its stylesheet are gone.
	await rest( page, 'PUT', `nibtrace/v1/posts/${ postId }/badge`, {
		hidden: true,
	} );
	requests.length = 0;
	await reader.reload();
	await expect( reader.locator( '.nibtrace-badge' ) ).toHaveCount( 0 );
	expect( requests.some( ( url ) => url.includes( STYLESHEET ) ) ).toBe(
		false
	);
	await reader.context().close();
} );

test( 'the badge opens without JavaScript', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true );
	const { link } = await publishedRecordedPost(
		page,
		`Badge without script ${ browserName }`
	);
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
		javaScriptEnabled: false,
	} );
	const reader = await context.newPage();

	await reader.goto( link );
	await reader.locator( '.nibtrace-badge summary' ).click();

	await expect(
		reader.locator( '.nibtrace-badge' ).getByText( 'Typed in the editor' )
	).toBeVisible();
	await context.close();
} );

test( 'the badge goes where the block is placed, once', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true, 'block' );
	const { link } = await publishedRecordedPost(
		page,
		`Badge block ${ browserName }`,
		`${ paragraphs( [ 'Written before recording.' ] ) }\n\n<!-- wp:nibtrace/badge /-->\n\n${ paragraphs( [ 'After the badge.' ] ) }`
	);

	const reader = await loggedOut( browser );
	await reader.goto( link );

	await expect( reader.locator( '.nibtrace-badge' ) ).toHaveCount( 1 );
	await expect(
		reader.locator(
			'.wp-block-nibtrace-badge + p, .wp-block-nibtrace-badge ~ p'
		)
	).toContainText( 'After the badge.' );
	await reader.context().close();
} );

test( 'a post split into pages shows the badge after its page links in a block theme', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true );
	const { link } = await publishedRecordedPost(
		page,
		`Badge pages ${ browserName }`,
		`${ paragraphs( [ 'Written before recording.' ] ) }\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n${ paragraphs( [ 'On the second page.' ] ) }`
	);

	const reader = await loggedOut( browser );
	await reader.goto( link );

	await expect(
		reader.locator( '.post-page-numbers' ).first()
	).toBeVisible();
	await expect( reader.locator( '.nibtrace-badge' ) ).toHaveCount( 1 );
	await reader.context().close();
} );

test( 'a classic theme shows the badge after the content, with its stylesheet in the head', async ( {
	page,
	browser,
	browserName,
} ) => {
	await setBadge( page, true );
	const { link } = await publishedRecordedPost(
		page,
		`Badge classic ${ browserName }`
	);
	const active = await activeTheme( page );
	await activateTheme( page, 'nibtrace-classic-test' );
	try {
		const reader = await loggedOut( browser );
		const requests: string[] = [];
		reader.on( 'request', ( request ) => requests.push( request.url() ) );
		await reader.goto( link );

		const badge = reader.locator( '.entry-content > .nibtrace-badge' );
		await expect( badge ).toHaveCount( 1 );
		await expect(
			reader.locator(
				`head link[rel="stylesheet"][href*="${ STYLESHEET }"]`
			)
		).toHaveCount( 1 );
		await expectNoPluginScript( reader, requests );
		await expectAccessible( reader, '.nibtrace-badge' );
		await reader.context().close();
	} finally {
		await activateTheme( page, active );
	}
} );

/**
 * A published post with a recorded session that typed text, whose facts are ready for readers.
 *
 * @param page    Page of an administrator.
 * @param title   Title.
 * @param content Content before the session.
 */
async function publishedRecordedPost(
	page: Page,
	title: string,
	content = paragraphs( [ 'Written before recording.' ] )
): Promise< { postId: number; link: string } > {
	await setRecording( page, true );
	const postId = await createPost( page, title, content );
	const { frame } = await openEditor( page, postId );
	await caretAtEnd( frame, 0 );
	await page.keyboard.type( ' Typed in the editor for readers.', {
		delay: 20,
	} );
	await save( page );
	const post = await rest< { link: string } >(
		page,
		'POST',
		`wp/v2/posts/${ postId }`,
		{ status: 'publish' }
	);
	// Readers' pages never compute facts; the editor prepares them after a save, as here.
	await rest( page, 'GET', `nibtrace/v1/posts/${ postId }/evidence` );
	return { postId, link: post.link };
}

/**
 * Checks that the plugin added no script to a reader's page.
 *
 * @param reader   Reader's page.
 * @param requests Addresses the page requested.
 */
async function expectNoPluginScript(
	reader: Page,
	requests: readonly string[]
): Promise< void > {
	await expect(
		reader.locator( 'script[src*="/plugins/nibtrace-human-written/"]' )
	).toHaveCount( 0 );
	expect(
		await reader
			.locator( 'script[type="importmap"]' )
			.evaluateAll( ( maps ) =>
				maps.some( ( map ) =>
					( map.textContent ?? '' ).includes(
						'nibtrace-human-written'
					)
				)
			)
	).toBe( false );
	expect(
		requests.filter(
			( url ) =>
				url.includes( '/plugins/nibtrace-human-written/' ) &&
				! url.includes( STYLESHEET )
		)
	).toEqual( [] );
}

/**
 * Checks that the badge's stylesheet already applied when the page was first parsed, so the
 * closed badge has its form from the first paint, that its height stayed the same until the
 * page loaded (its width follows the theme's fonts as they load), and in Chromium, which
 * reports layout shifts, that the badge took part in none.
 *
 * @param reader Reader's page.
 */
async function expectSteady( reader: Page ): Promise< void > {
	const { start, end } = await reader.evaluate( () => ( {
		start: (
			window as unknown as {
				badgeAtStart?: { height: number; border: string };
			}
		 ).badgeAtStart,
		end: document
			.querySelector( '.nibtrace-badge summary' )
			?.getBoundingClientRect().height,
	} ) );
	expect( start?.border ).toBe( 'solid' );
	expect( end ).toBe( start?.height );
	expect( end ?? 0 ).toBeGreaterThanOrEqual( 24 );

	const shifted = await reader.evaluate(
		() =>
			new Promise< boolean | null >( ( resolve ) => {
				if (
					! PerformanceObserver.supportedEntryTypes.includes(
						'layout-shift'
					)
				) {
					resolve( null );
					return;
				}
				const badge = document.querySelector( '.nibtrace-badge' );
				let found = false;
				new PerformanceObserver( ( list ) => {
					for ( const entry of list.getEntries() ) {
						const sources =
							(
								entry as unknown as {
									sources?: Array< { node?: Node | null } >;
								}
							 ).sources ?? [];
						found =
							found ||
							sources.some(
								( source ) =>
									Boolean( source.node ) &&
									Boolean(
										badge?.contains( source.node ?? null )
									)
							);
					}
				} ).observe( { type: 'layout-shift', buffered: true } );
				setTimeout( () => resolve( found ), 300 );
			} )
	);
	expect( shifted === null || shifted === false ).toBe( true );
}

/**
 * Turns the reader badge on or off in Settings > Nibtrace, with its placement.
 *
 * @param page      Page of an administrator.
 * @param on        New state.
 * @param placement Where the badge goes when it is on.
 */
async function setBadge(
	page: Page,
	on: boolean,
	placement: Placement = 'after'
): Promise< void > {
	await page.goto( '/wp-admin/options-general.php?page=nibtrace' );
	await page
		.getByLabel( 'Show readers the writing record badge' )
		.setChecked( on );
	const labels: Record< Placement, string > = {
		after: 'After the content',
		before: 'Before the content',
		block: 'Only where the Writing record badge block is placed',
	};
	await page.getByLabel( labels[ placement ] ).check();
	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

/**
 * The stylesheet of the active theme.
 *
 * @param page Page of an administrator.
 */
async function activeTheme( page: Page ): Promise< string > {
	const themes = await rest< Array< { stylesheet: string } > >(
		page,
		'GET',
		'wp/v2/themes?status=active'
	);
	const active = themes[ 0 ]?.stylesheet;
	if ( ! active ) {
		throw new Error( 'No active theme.' );
	}
	return active;
}

/**
 * Activates a theme through Appearance > Themes.
 *
 * @param page       Page of an administrator.
 * @param stylesheet The theme's stylesheet.
 */
async function activateTheme(
	page: Page,
	stylesheet: string
): Promise< void > {
	await page.goto( '/wp-admin/themes.php' );
	const link = page.locator(
		`a[href*="action=activate"][href*="stylesheet=${ stylesheet }"]`
	);
	if ( ( await link.count() ) === 0 ) {
		return;
	}
	const href = await link.first().getAttribute( 'href' );
	if ( ! href ) {
		throw new Error( `No activation link for ${ stylesheet }.` );
	}
	await page.goto( new URL( href, page.url() ).toString() );
	expect( await activeTheme( page ) ).toBe( stylesheet );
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
