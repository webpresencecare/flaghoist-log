/**
 * Flaghoist Log's admin on a WordPress site: Playwright's baseURL is that site, logged in as an administrator, and
 * WP-CLI reaches it (WordPress in the folder E2E_WP_PATH names, or where WP-CLI finds it from the current folder). The
 * plugin must be active on that site.
 *
 * Networks and accounts: a network, a project and an account added, the account edited, its connection details form,
 * then all three deleted from the screen. Settings saved and kept after a reload. Log a post by hand (no
 * address read). The entry's sidebar: a field saved from the block editor. Accessibility (axe, WCAG 2.2 AA) on each
 * screen. Everything made here carries STAMP and is deleted at the end; the settings are put back.
 */
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const TYPE = 'flaghoist_log_post';
const OPTION = 'flaghoist_log_settings';
const SCREEN = ( page ) => `/wp-admin/admin.php?page=${ page }`;
const REGISTRY = `${ SCREEN( 'flaghoist-log-settings' ) }&tab=accounts`;
const SETTINGS = `${ SCREEN( 'flaghoist-log-settings' ) }&tab=timeline`;
const LOG = SCREEN( 'flaghoist-log-log-post' );
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

const NETWORK = `E2E network ${ STAMP }`;
const NETWORK_KEY = `e2e-${ STAMP }`;
const PROJECT = `E2E project ${ STAMP }`;
const ACCOUNT = `E2E account ${ STAMP }`;
const ACCOUNT_EDITED = `E2E account edited ${ STAMP }`;
const TEXT = `Logged by hand in the E2E run ${ STAMP }`;
const WP_PATH = process.env.E2E_WP_PATH
	? [ `--path=${ process.env.E2E_WP_PATH }` ]
	: [];

test.describe.configure( { mode: 'serial' } );

let root = '';
let savedSettings = null;

const wp = ( ...args ) =>
	execFileSync( 'wp', [ ...args, ...WP_PATH, `--url=${ root }/` ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} ).trim();
const tryWp = ( ...args ) => {
	try {
		return wp( ...args );
	} catch {
		return null;
	}
};
const ids = ( output ) =>
	( output || '' ).split( /\s+/ ).filter( Boolean ).map( Number );
const entries = () =>
	ids(
		tryWp(
			'post',
			'list',
			`--post_type=${ TYPE }`,
			'--post_status=any',
			`--s=${ STAMP }`,
			'--field=ID'
		)
	);
const terms = ( taxonomy ) =>
	ids(
		tryWp(
			'term',
			'list',
			taxonomy,
			`--search=${ STAMP }`,
			'--hide_empty=0',
			'--field=term_id'
		)
	);

test.beforeAll( () => {
	root = test.info().project.use.baseURL;
	savedSettings = tryWp( 'option', 'get', OPTION, '--format=json' );
} );

test.afterAll( () => {
	// Only what carries STAMP: entries first (an account with entries cannot go), then accounts, projects, networks.
	for ( const id of entries() ) {
		tryWp( 'post', 'delete', String( id ), '--force' );
	}
	for ( const taxonomy of [
		'flaghoist_log_account',
		'flaghoist_log_workspace',
		'flaghoist_log_network',
	] ) {
		for ( const id of terms( taxonomy ) ) {
			tryWp( 'term', 'delete', taxonomy, String( id ) );
		}
	}
	if ( null === savedSettings ) {
		tryWp( 'option', 'delete', OPTION );
	} else {
		wp( 'option', 'update', OPTION, savedSettings, '--format=json' );
	}
	// The address words were changed and put back: the rewrite rules follow.
	tryWp( 'rewrite', 'flush' );
} );

/**
 * WCAG 2.2 AA checks on the screen, once animations (a dialog fading in) have ended.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector Part of the page.
 */
async function expectAccessible( page, selector = '#wpbody-content' ) {
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => 'running' !== animation.playState )
	);
	const results = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( WCAG )
		.analyze();
	expect(
		results.violations.map(
			( v ) =>
				`${ v.id }: ${ v.nodes.map( ( n ) => n.target ).join( ', ' ) }`
		)
	).toEqual( [] );
}

/**
 * Opens a row's action, from the row or its Actions menu.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          name  Text in the row.
 * @param {RegExp}                          label The action.
 */
async function rowAction( page, name, label ) {
	const row = page.getByRole( 'row' ).filter( { hasText: name } );
	// The list draws its rows after the tab opens: count the buttons only once the row is there.
	await expect( row ).toBeVisible();
	const direct = row.getByRole( 'button', { name: label } );
	if ( await direct.count() ) {
		await direct.first().click();
		return;
	}
	await row.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: label } ).click();
}

async function notice( page, text ) {
	await expect(
		page.locator( '.flaghoist-log-notice' ).getByText( text )
	).toBeVisible();
}

test( 'networks and accounts: add a network, a project and an account, edit the account', async ( {
	page,
} ) => {
	await page.goto( `${ REGISTRY }&tab=networks` );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Log settings' } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Add network' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await dialog.getByLabel( /^Network/ ).fill( NETWORK );
	await dialog.getByLabel( /^Key/ ).fill( NETWORK_KEY );
	await dialog
		.getByLabel( /^Protocol/ )
		.selectOption( { label: 'Fediverse (Mastodon-compatible API)' } );
	await expectAccessible( page, '.flaghoist-log-modal' );
	await dialog.getByRole( 'button', { name: 'Add network' } ).click();
	await notice( page, `Network “${ NETWORK }” added.` );
	await expect(
		page.getByRole( 'row' ).filter( { hasText: NETWORK } )
	).toBeVisible();
	expect( terms( 'flaghoist_log_network' ) ).toHaveLength( 1 );
	await expectAccessible( page );

	await page
		.getByRole( 'navigation', { name: 'Log settings' } )
		.getByRole( 'link', { name: 'Projects', exact: true } )
		.click();
	await page.getByRole( 'button', { name: 'Add project' } ).click();
	await page
		.getByRole( 'dialog' )
		.getByLabel( /^Project/ )
		.fill( PROJECT );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Add project' } )
		.click();
	await notice( page, `Project “${ PROJECT }” added.` );

	await page
		.getByRole( 'navigation', { name: 'Log settings' } )
		.getByRole( 'link', { name: 'Accounts', exact: true } )
		.click();
	await page.getByRole( 'button', { name: 'Add account' } ).click();
	const form = page.getByRole( 'dialog' );
	await form.getByLabel( /^Network/ ).selectOption( { label: NETWORK } );
	await form.getByLabel( /^Account/ ).fill( ACCOUNT );
	await form.getByLabel( /^Handle/ ).fill( `e2e${ STAMP }@social.example` );
	await form.getByLabel( /^Project/ ).selectOption( { label: PROJECT } );
	await form.getByRole( 'button', { name: 'Add account' } ).click();
	await notice( page, `Account “${ ACCOUNT }” added.` );
	await expect(
		page.getByRole( 'row' ).filter( { hasText: ACCOUNT } )
	).toBeVisible();

	await rowAction( page, ACCOUNT, /^Edit/ );
	await page
		.getByRole( 'dialog' )
		.getByLabel( /^Account/ )
		.fill( ACCOUNT_EDITED );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Save account' } )
		.click();
	await notice( page, `Account “${ ACCOUNT_EDITED }” saved.` );
	expect(
		wp(
			'term',
			'get',
			'flaghoist_log_account',
			String( terms( 'flaghoist_log_account' )[ 0 ] ),
			'--field=name'
		)
	).toBe( ACCOUNT_EDITED );
	await expectAccessible( page );
} );

test( 'connection details are never shown back', async ( { page } ) => {
	await page.goto( `${ REGISTRY }&tab=accounts` );
	await rowAction( page, ACCOUNT_EDITED, /^Connection details/ );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog.getByText( /never shown again/ ) ).toBeVisible();
	const token = dialog.getByLabel( /^Access token/ );
	await expect( token ).toHaveAttribute( 'type', 'password' );
	await expectAccessible( page, '[role="dialog"]' );
	const secret = `e2e-secret-${ STAMP }`;
	await token.fill( secret );
	await dialog
		.getByRole( 'button', { name: 'Save connection details' } )
		.click();
	await notice( page, `Connection details of “${ ACCOUNT_EDITED }” saved.` );
	const answer = await page.evaluate( () =>
		window.wp.apiFetch( { path: '/flaghoist-log/v1/accounts' } )
	);
	expect( JSON.stringify( answer ) ).not.toContain( secret );
	const mine = answer.find( ( item ) => ACCOUNT_EDITED === item.label );
	expect( mine.connection_fields ).toEqual( [ 'access_token' ] );

	await rowAction( page, ACCOUNT_EDITED, /^Connection details/ );
	await expect(
		page.getByRole( 'dialog' ).getByLabel( /^Access token/ )
	).toHaveValue( '' );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Forget all' } )
		.click();
	await notice(
		page,
		`Connection details of “${ ACCOUNT_EDITED }” forgotten.`
	);
} );

test( 'settings are saved and kept', async ( { page } ) => {
	await page.goto( SETTINGS );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Log settings' } )
	).toBeVisible();
	const save = page.getByRole( 'button', { name: 'Save changes' } );
	await expect( save ).toBeDisabled();
	const word = `tags-${ STAMP }`;
	await page.getByLabel( /^Hashtag archives/ ).fill( word );
	await page.getByRole( 'checkbox', { name: 'Reaction' } ).check();
	await expect( save ).toBeEnabled();
	await save.click();
	await notice( page, 'Settings saved.' );
	await expect( save ).toBeDisabled();

	await page.reload();
	await expect( page.getByLabel( /^Hashtag archives/ ) ).toHaveValue( word );
	await expect(
		page.getByRole( 'checkbox', { name: 'Reaction' } )
	).toBeChecked();
	const stored = JSON.parse( wp( 'option', 'get', OPTION, '--format=json' ) );
	expect( stored.bases.hashtag ).toBe( word );
	expect( stored.hidden_kinds ).toContain( 'reaction' );
	await expectAccessible( page );

	// A word WordPress uses is refused, and nothing changes.
	await page.getByLabel( /^Hashtag archives/ ).fill( 'feed' );
	await save.click();
	await expect( page.locator( '.flaghoist-log-notice' ) ).toContainText(
		'reserved'
	);
	expect(
		JSON.parse( wp( 'option', 'get', OPTION, '--format=json' ) ).bases
			.hashtag
	).toBe( word );
} );

test( 'the feeds of log posts can be switched off', async ( { page } ) => {
	await page.goto( SETTINGS );
	const toggle = page.getByRole( 'checkbox', {
		name: 'RSS feeds of log posts',
	} );
	await expect( toggle ).toBeChecked();
	const slug = JSON.parse(
		tryWp( 'option', 'get', OPTION, '--format=json' ) || '{}'
	).wall_slug;
	const feed = `${ root }/${ slug || 'timeline' }/feed/`;
	expect( ( await page.request.get( feed ) ).status() ).toBe( 200 );

	await toggle.uncheck();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await notice( page, 'Settings saved.' );
	expect(
		JSON.parse( wp( 'option', 'get', OPTION, '--format=json' ) ).feeds
	).toBe( false );
	const off = await page.request.get( feed, { maxRedirects: 0 } );
	expect( off.status() ).toBe( 404 );
	expect( off.headers()[ 'content-type' ] ).toContain( 'text/html' );
	// An entry's comments feed: "not found" too, not a redirect to the entry.
	const id = wp(
		'post',
		'create',
		`--post_type=${ TYPE }`,
		'--post_status=publish',
		`--post_title=E2E feed ${ STAMP }`,
		'--porcelain'
	);
	const entry = wp( 'post', 'url', id );
	const comments = await page.request.get( `${ entry }feed/`, {
		maxRedirects: 0,
	} );
	expect( comments.status() ).toBe( 404 );
	expect( comments.headers()[ 'content-type' ] ).toContain( 'text/html' );
	wp( 'post', 'delete', id, '--force' );
	await expectAccessible( page );

	await page.reload();
	await expect( toggle ).not.toBeChecked();
	await toggle.check();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await notice( page, 'Settings saved.' );
	expect( ( await page.request.get( feed ) ).status() ).toBe( 200 );
} );

test( 'log existing post by hand', async ( { page } ) => {
	await page.goto( LOG );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Log a post' } )
	).toBeVisible();
	await page.getByLabel( /^Posted from/ ).selectOption( {
		label: `${ PROJECT }: ${ NETWORK }: ${ ACCOUNT_EDITED } (@e2e${ STAMP }@social.example)`,
	} );
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Fill it in by hand' } ).click();
	await expect( page.getByText( /^Logging a post from/ ) ).toBeVisible();
	expect( entries() ).toHaveLength( 0 );

	await page.getByLabel( /^Text/ ).fill( TEXT );
	await page.getByLabel( /^Posted on/ ).fill( '2024-05-10T12:30' );
	await expectAccessible( page );
	await page.getByRole( 'button', { name: 'Save to the timeline' } ).click();
	await notice( page, 'Saved to the timeline.' );
	await expect( page.getByRole( 'link', { name: 'Edit it' } ) ).toBeVisible();

	const made = entries();
	expect( made ).toHaveLength( 1 );
	expect(
		wp(
			'post',
			'meta',
			'get',
			String( made[ 0 ] ),
			'_flaghoist_log_origin'
		)
	).toBe( 'logged' );
	expect(
		wp( 'post', 'get', String( made[ 0 ] ), '--field=post_status' )
	).toBe( 'publish' );
} );

test( 'the entry’s sidebar saves where it was posted', async ( { page } ) => {
	const [ id ] = entries();
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	const address = page.getByRole( 'textbox', {
		name: 'Address on the platform',
	} );
	const panel = page.getByRole( 'button', { name: 'Where it was posted' } );
	await page.locator( '.editor-header' ).waitFor();
	if ( ! ( await panel.isVisible() ) ) {
		// The settings sidebar is closed: open it.
		await page
			.locator( '.editor-header' )
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
	}
	if ( ! ( await address.isVisible() ) ) {
		await panel.click();
	}
	await expect(
		page.getByRole( 'combobox', { name: 'Account' } )
	).toHaveValue( String( terms( 'flaghoist_log_account' )[ 0 ] ) );
	const url = `https://social.example/@e2e/${ STAMP }`;
	await address.fill( url );
	await page
		.locator( '.editor-header' )
		.getByRole( 'button', { name: 'Save', exact: true } )
		.click();
	await expect
		.poll( () =>
			tryWp(
				'post',
				'meta',
				'get',
				String( id ),
				'_flaghoist_log_remote_url'
			)
		)
		.toBe( url );
} );

test( 'networks and accounts: delete the account, the project and the network', async ( {
	page,
} ) => {
	for ( const id of entries() ) {
		wp( 'post', 'delete', String( id ), '--force' );
	}
	await page.goto( `${ REGISTRY }&tab=accounts` );
	await rowAction( page, ACCOUNT_EDITED, /^Delete/ );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Delete' } )
		.click();
	await notice( page, `Account “${ ACCOUNT_EDITED }” deleted.` );
	expect( terms( 'flaghoist_log_account' ) ).toHaveLength( 0 );

	await page
		.getByRole( 'navigation', { name: 'Log settings' } )
		.getByRole( 'link', { name: 'Projects', exact: true } )
		.click();
	await rowAction( page, PROJECT, /^Delete/ );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Delete' } )
		.click();
	await notice( page, `Project “${ PROJECT }” deleted.` );

	await page
		.getByRole( 'navigation', { name: 'Log settings' } )
		.getByRole( 'link', { name: 'Networks', exact: true } )
		.click();
	await rowAction( page, NETWORK, /^Delete/ );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Delete' } )
		.click();
	await notice( page, `Network “${ NETWORK }” deleted.` );
	expect( terms( 'flaghoist_log_network' ) ).toHaveLength( 0 );
	expect( terms( 'flaghoist_log_workspace' ) ).toHaveLength( 0 );
} );

test( 'visitors get nothing from the routes', async ( { browser } ) => {
	const visitor = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
		ignoreHTTPSErrors: true,
	} );
	for ( const path of [ 'networks', 'accounts', 'projects', 'settings' ] ) {
		expect(
			(
				await visitor.request.get(
					`${ root }/wp-json/flaghoist-log/v1/${ path }`
				)
			).status()
		).toBe( 401 );
	}
	await visitor.close();
} );
