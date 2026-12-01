/**
 * Shared steps of the end-to-end tests. Origins are read the way the product reads them: the
 * start state the server returns when the editor opens a post (POST /sessions) gives the origin
 * of every character of the post's current text.
 */
import AxeBuilder from '@axe-core/playwright';
import type { Browser, Frame, Locator, Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { randomBytes } from 'node:crypto';

import { countOrigins as countUnits } from '../../plugin/nibtrace-human-written/src/evidence/tiers';

/**
 * The axe rules of WCAG 2.2 levels A and AA, which the plugin's interface meets (PLAN.md
 * section 10).
 */
const WCAG_RULES = [
	'wcag2a',
	'wcag2aa',
	'wcag21a',
	'wcag21aa',
	'wcag22a',
	'wcag22aa',
];

export type Origin = 'typed' | 'pasted' | 'unattributed' | 'unrecorded';

export type Counts = Record< Origin, number >;

export interface StartUnit {
	readonly id: string;
	readonly text: string;
	readonly excluded: boolean;
	readonly runs: ReadonlyArray< readonly [ number, Origin ] >;
}

/** An editor page with its canvas and the start state of its session. */
export interface OpenEditor {
	readonly frame: Frame;
	readonly session: number;
	readonly start: StartUnit[];
}

const SESSIONS_ROUTE = /\/nibtrace\/v1\/sessions(\?|$)/;

/**
 * Calls the REST API as the logged-in user of the page.
 *
 * @param page   Page.
 * @param method HTTP method.
 * @param path   Route below /wp-json/.
 * @param data   JSON body.
 */
export async function rest< T >(
	page: Page,
	method: 'GET' | 'POST' | 'PUT' | 'DELETE',
	path: string,
	data?: unknown
): Promise< T > {
	const nonceResponse = await page.request.get(
		'/wp-admin/admin-ajax.php?action=rest-nonce'
	);
	expect( nonceResponse.ok() ).toBeTruthy();
	const nonce = ( await nonceResponse.text() ).trim();
	const response = await page.request.fetch( `/wp-json/${ path }`, {
		method,
		headers: { 'X-WP-Nonce': nonce },
		...( data === undefined ? {} : { data } ),
	} );
	if ( ! response.ok() ) {
		throw new Error(
			`${ method } ${ path } failed: HTTP ${ response.status() } ${ await response.text() }`
		);
	}
	return ( await response.json() ) as T;
}

/**
 * Version of the recording notice that the plugin shows (includes/Settings/Preferences.php).
 */
export const RECORDING_NOTICE_VERSION = 2;

/**
 * Turns recording on (accepting the current notice) or off for the logged-in user.
 *
 * @param page Page.
 * @param on   New state.
 */
export async function setRecording( page: Page, on: boolean ): Promise< void > {
	await rest(
		page,
		'PUT',
		'nibtrace/v1/me/preferences',
		on
			? {
					accept_recording_notice: RECORDING_NOTICE_VERSION,
					recording: true,
				}
			: { recording: false }
	);
}

/** A user made for one test, with a password of its own. */
export interface TestUser {
	readonly id: number;
	readonly username: string;
	readonly email: string;
	readonly password: string;
}

/**
 * Creates a user with a password made for this test.
 *
 * @param page        Administrator's page.
 * @param name        Start of the user name; the browser and the time make it unique.
 * @param browserName Browser, to keep the names apart.
 * @param role        Role.
 */
export async function createUser(
	page: Page,
	name: string,
	browserName: string,
	role: string
): Promise< TestUser > {
	const username = `${ name }${ browserName }${ Date.now() }`;
	const email = `${ username }@example.test`;
	const password = randomBytes( 18 ).toString( 'base64url' );
	const created = await rest< { id: number } >( page, 'POST', 'wp/v2/users', {
		username,
		email,
		password,
		roles: [ role ],
	} );
	return { id: created.id, username, email, password };
}

/**
 * Deletes a user made for a test, giving their posts to the administrator.
 *
 * @param page Administrator's page.
 * @param id   The user.
 */
export async function deleteUser( page: Page, id: number ): Promise< void > {
	const me = await rest< { id: number } >( page, 'GET', 'wp/v2/users/me' );
	await rest(
		page,
		'DELETE',
		`wp/v2/users/${ id }?force=true&reassign=${ me.id }`
	);
}

/**
 * Logs a user in, in a browser context of their own.
 *
 * @param browser Browser.
 * @param user    User.
 */
export async function logIn(
	browser: Browser,
	user: TestUser
): Promise< Page > {
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
	} );
	const page = await context.newPage();
	await page.goto( '/wp-login.php' );
	// The login page focuses its first field 200 ms after loading; a field filled before that
	// can lose its text to the other one.
	await expect( page.locator( '#user_login' ) ).toBeFocused();
	await page.getByLabel( 'Username or Email Address' ).fill( user.username );
	await page.getByLabel( 'Password', { exact: true } ).fill( user.password );
	await page.getByRole( 'button', { name: 'Log In' } ).click();
	await page.waitForURL( /\/wp-admin\// );
	// A first-time user's editor can load the welcome guide's preference after the guide was
	// turned off, and then show it over the page anyway; close it whenever it is in the way.
	await page.addLocatorHandler(
		page.getByRole( 'dialog', { name: 'Welcome to the editor' } ),
		async ( guide ) => {
			await guide.getByRole( 'button', { name: 'Close' } ).click();
		}
	);
	return page;
}

/**
 * Serialised paragraph blocks.
 *
 * @param texts Paragraph texts (plain, no markup).
 */
export function paragraphs( texts: readonly string[] ): string {
	return texts
		.map(
			( text ) =>
				`<!-- wp:paragraph -->\n<p>${ text }</p>\n<!-- /wp:paragraph -->`
		)
		.join( '\n\n' );
}

/**
 * Creates a draft through the REST API.
 *
 * @param page    Page.
 * @param title   Title.
 * @param content Serialised blocks.
 */
export async function createPost(
	page: Page,
	title: string,
	content: string
): Promise< number > {
	const post = await rest< { id: number } >( page, 'POST', 'wp/v2/posts', {
		title,
		content,
		status: 'draft',
	} );
	return post.id;
}

/**
 * Opens a post in the editor and waits for its recording session to start.
 *
 * @param page   Page.
 * @param postId Post ID.
 */
export async function openEditor(
	page: Page,
	postId: number
): Promise< OpenEditor > {
	const started = page.waitForResponse(
		( response ) =>
			SESSIONS_ROUTE.test( response.url() ) &&
			response.request().method() === 'POST',
		{ timeout: 90_000 }
	);
	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
	const response = await started;
	expect( response.status() ).toBe( 201 );
	const body = ( await response.json() ) as {
		session: number;
		units: StartUnit[];
	};
	// Right after a load the canvas iframe may not be attached yet: wait for its content first.
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor( { timeout: 60_000 } );
	const frame = page.frame( { name: 'editor-canvas' } );
	if ( ! frame ) {
		throw new Error( 'The editor canvas frame is missing.' );
	}
	await closeWelcomeGuide( page );
	await openWritingRecord( page );
	await expect( writingRecord( page ) ).toContainText( 'Recording.' );
	return { frame, session: body.session, start: body.units };
}

/**
 * Turns off the editor's welcome guide, which a user sees on first use and which hides the
 * rest of the page from assistive technology (and so from role queries).
 *
 * @param page Page.
 */
export async function closeWelcomeGuide( page: Page ): Promise< void > {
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
			.set( 'core/edit-post', 'welcomeGuide', false );
	} );
}

/**
 * Waits until the Writing record sidebar shows a text, opening the sidebar first.
 *
 * @param page    Page.
 * @param text    Expected text.
 * @param timeout Longest wait in milliseconds.
 */
export async function expectStatus(
	page: Page,
	text: string,
	timeout = 10_000
): Promise< void > {
	await openWritingRecord( page );
	await expect( writingRecord( page ) ).toContainText( text, { timeout } );
}

/**
 * The Writing record sidebar; the editor gives the sidebar's content its identifier, with a
 * colon for the slash.
 *
 * @param page Page.
 */
export function writingRecord( page: Page ) {
	return page.locator( '[id="nibtrace:writing-record"]' );
}

/**
 * Opens the Writing record sidebar as its button in the top bar does. It stays open while the
 * author types, unlike the Post tab.
 *
 * @param page Page.
 */
export async function openWritingRecord( page: Page ): Promise< void > {
	if ( await writingRecord( page ).isVisible() ) {
		return;
	}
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
			.enableComplementaryArea( 'core', 'nibtrace/writing-record' );
	} );
	await writingRecord( page ).waitFor();
}

/**
 * Countable characters per origin over the units that count (excluded ones do not), as the
 * plugin counts them.
 *
 * @param units Start units.
 */
export function countOrigins( units: readonly StartUnit[] ): Counts {
	return countUnits( units ).counts;
}

/**
 * Saves the post with the keyboard and waits until the save is done.
 *
 * @param page Page.
 */
export async function save( page: Page ): Promise< void > {
	await page.keyboard.press( 'ControlOrMeta+S' );
	await page.waitForFunction(
		() => {
			const select = (
				window as unknown as {
					wp: {
						data: {
							select: ( store: string ) => {
								isSavingPost: () => boolean;
								isEditedPostDirty: () => boolean;
							};
						};
					};
				}
			 ).wp.data.select;
			return (
				! select( 'core/editor' ).isSavingPost() &&
				! select( 'core/editor' ).isEditedPostDirty()
			);
		},
		null,
		{ timeout: 60_000 }
	);
}

/**
 * Puts the caret at the end of the nth paragraph through the editor's selection API, so
 * neither the block toolbar nor line wrapping gets in the way (from the M0 spike).
 *
 * @param frame Editor canvas.
 * @param index Paragraph index.
 */
export async function caretAtEnd(
	frame: Frame,
	index: number
): Promise< void > {
	const clientId = await frame
		.locator( '[data-type="core/paragraph"]' )
		.nth( index )
		.getAttribute( 'data-block' );
	if ( ! clientId ) {
		throw new Error( `Paragraph ${ index } has no block id.` );
	}
	// Focus the canvas first: WordPress 7.0 does not take focus from the top document when an
	// already selected block is selected again.
	await frame
		.page()
		.locator( 'iframe[name="editor-canvas"]' )
		.focus()
		.catch( () => undefined );
	await frame.page().evaluate( ( id ) => {
		const dispatch = (
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							clearSelectedBlock: () => void;
							selectBlock: (
								clientId: string,
								position: number
							) => void;
						};
					};
				};
			}
		 ).wp.data.dispatch( 'core/block-editor' );
		dispatch.clearSelectedBlock();
		dispatch.selectBlock( id, -1 );
	}, clientId );
	await frame.page().waitForTimeout( 80 );
}

/**
 * Puts text on the clipboard through a real copy from a text field outside the post.
 *
 * @param page Page.
 * @param text Text.
 */
export async function copyFromOutside(
	page: Page,
	text: string
): Promise< void > {
	await page.evaluate( ( value ) => {
		const field = document.createElement( 'textarea' );
		field.id = 'nibtrace-e2e-clipboard';
		field.value = value;
		field.style.cssText =
			'position:fixed;left:8px;top:8px;width:240px;height:60px;z-index:200000';
		document.body.append( field );
	}, text );
	await page.locator( '#nibtrace-e2e-clipboard' ).focus();
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.press( 'ControlOrMeta+C' );
	await page.evaluate( () =>
		document.getElementById( 'nibtrace-e2e-clipboard' )?.remove()
	);
}

/**
 * Selects the last word of the nth paragraph with the keyboard (word navigation on Windows).
 *
 * @param page  Page.
 * @param frame Editor canvas.
 * @param index Paragraph index.
 */
export async function selectLastWord(
	page: Page,
	frame: Frame,
	index: number
): Promise< void > {
	await caretAtEnd( frame, index );
	await page.keyboard.press( 'Control+Shift+ArrowLeft' );
}

/**
 * Moves the nth paragraph down with the editor's shortcut.
 *
 * @param page  Page.
 * @param frame Editor canvas.
 * @param index Paragraph index.
 */
export async function moveBlockDown(
	page: Page,
	frame: Frame,
	index: number
): Promise< void > {
	await caretAtEnd( frame, index );
	await page.keyboard.press( 'ControlOrMeta+Shift+Alt+Y' );
}

/**
 * Inserts a paragraph the way a tool does: through the data store, with no input events.
 *
 * @param page Page.
 * @param text Paragraph text.
 */
export async function insertByTool(
	page: Page,
	text: string
): Promise< void > {
	await page.evaluate( ( content ) => {
		const wp = (
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							insertBlocks: ( blocks: unknown ) => void;
						};
					};
					blocks: {
						createBlock: (
							name: string,
							attributes: unknown
						) => unknown;
					};
				};
			}
		 ).wp;
		wp.data
			.dispatch( 'core/block-editor' )
			.insertBlocks(
				wp.blocks.createBlock( 'core/paragraph', { content } )
			);
	}, text );
}

/**
 * Path of the logged-in storage state the global setup wrote.
 */
export function storageStatePath(): string {
	const path = process.env.STORAGE_STATE_PATH;
	if ( ! path ) {
		throw new Error(
			'STORAGE_STATE_PATH is not set: run the tests through playwright.config.ts.'
		);
	}
	return path;
}

/**
 * Checks the plugin's own markup with axe against WCAG 2.2 A and AA. The check is limited to
 * that markup: the WordPress screens around it are not the plugin's to change.
 *
 * @param page     Page.
 * @param selector CSS selector of the plugin's markup.
 */
export async function expectAccessible(
	page: Page,
	selector: string
): Promise< void > {
	const results = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( WCAG_RULES )
		.analyze();
	expect(
		results.violations.map(
			( violation ) =>
				`${ violation.id }: ${ violation.nodes
					.map( ( node ) => node.target.join( ' ' ) )
					.join( ', ' ) }`
		)
	).toEqual( [] );
}

/**
 * Presses Tab (or another key) until an element has the focus, as a keyboard user moves to it.
 *
 * @param page   Page.
 * @param target Element to reach.
 * @param key    Key that moves the focus.
 * @param most   Most presses before giving up.
 */
export async function tabTo(
	page: Page,
	target: Locator,
	key: 'Tab' | 'Shift+Tab' = 'Tab',
	most = 30
): Promise< void > {
	for ( let i = 0; i < most; i++ ) {
		if (
			await target.evaluate(
				( element ) => element === element.ownerDocument.activeElement
			)
		) {
			return;
		}
		await page.keyboard.press( key );
	}
	await expect( target ).toBeFocused();
}
