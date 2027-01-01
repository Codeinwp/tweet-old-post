import { test, expect } from '../../fixtures';

test.describe( 'X accounts on OAuth 1.0a', () => {
	test.beforeEach( async ( { ropUtils } ) => {
		await ropUtils.reset();
		await ropUtils.seedAccount();
	} );

	/**
	 * Open the accounts tab with an X account that uses the given credentials.
	 *
	 * @param {import('@playwright/test').Page} page        Playwright page.
	 * @param {Object}                          admin       Admin utilities.
	 * @param {Object}                          credentials The credentials of the account.
	 * @param {boolean}                         ended       Whether X has stopped OAuth 1.0a.
	 */
	const openAccounts = async ( page, admin, credentials, ended = false ) => {
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'get_authenticated_services',
			async ( route ) => {
				const response = await route.fetch();
				const json = await response.json();
				Object.values( json.data ).forEach( ( service ) => ( service.credentials = credentials ) );
				await route.fulfill( { response, json } );
			}
		);
		await page.addInitScript( ( value ) => {
			let settings;
			Object.defineProperty( window, 'ropApiSettings', {
				get: () => settings,
				set: ( data ) => ( settings = { ...data, x_oauth1_ended: value } ),
			} );
		}, ended ? '1' : '' );
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await expect( page.locator( '.rop-account' ) ).toHaveCount( 1 );
	};

	test( 'the account row asks to reconnect, and only with OAuth 2.0', async ( { page, admin } ) => {
		await openAccounts( page, admin, { oauth_token: 't', consumer_key: 'k' } );
		const row = page.locator( '.rop-account' );
		await expect( row ).toContainText( /Reconnect before .*2027\s+X turns off the sign-in that this account uses\./ );

		await row.getByRole( 'button', { name: 'Reconnect' } ).click();
		const modal = page.locator( '.rop-credentials-modal.active' );
		await expect( modal ).toContainText( 'X may charge for API use.' );
		await expect( modal.getByRole( 'radio' ) ).toHaveCount( 0 );

		let sent;
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'get_service_sign_in_url',
			( route ) => {
				sent = route.request().postDataJSON();
				return route.abort();
			}
		);
		await modal.getByPlaceholder( 'Client ID' ).fill( 'client' );
		await modal.getByPlaceholder( 'Client Secret' ).fill( 'secret' );
		await modal.getByRole( 'button', { name: 'Sign In' } ).click();
		await expect.poll( () => sent ).toEqual( { service: 'twitter', credentials: { client_id: 'client', client_secret: 'secret' } } );
	} );

	test( 'Reconnect waits until the sign-in fields are loaded', async ( { page, admin } ) => {
		let release;
		const held = new Promise( ( resolve ) => ( release = resolve ) );
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'get_available_services',
			async ( route ) => {
				await held;
				await route.continue();
			}
		);
		await openAccounts( page, admin, { oauth_token: 't' } );
		const button = page.getByRole( 'button', { name: 'Reconnect' } );
		await expect( button ).toBeDisabled();
		release();
		await button.click();
		await expect( page.locator( '.rop-credentials-modal.active' ).getByPlaceholder( 'Client ID' ) ).toBeVisible();
	} );

	test( 'the dialog can be closed and opened again', async ( { page, admin } ) => {
		await openAccounts( page, admin, { oauth_token: 't' } );
		const modal = page.locator( '.rop-credentials-modal.active' );
		for ( let i = 0; i < 2; i++ ) {
			await page.getByRole( 'button', { name: 'Reconnect' } ).click();
			await expect( modal ).toBeVisible();
			await modal.locator( '.modal-header .btn-clear' ).click();
			await expect( modal ).toHaveCount( 0 );
		}
	} );

	test( 'after the end, the row says that the sign-in is off', async ( { page, admin } ) => {
		await openAccounts( page, admin, { oauth_token: 't' }, true );
		const row = page.locator( '.rop-account' );
		await expect( row ).toContainText( 'X turned off the sign-in that this account uses.' );
		await expect( row ).not.toContainText( 'Reconnect before' );
		await expect( row.getByRole( 'button', { name: 'Reconnect' } ) ).toBeVisible();
	} );

	for ( const [ name, credentials ] of Object.entries( { 'OAuth 2.0': { auth_type: 'oauth2' }, 'the Revive Social sign-in': { rop_auth_token: 'r', consumer_key: 'k' } } ) ) {
		test( `an account with ${ name } has no warning`, async ( { page, admin } ) => {
			await openAccounts( page, admin, credentials );
			await expect( page.locator( '.rop-account' ) ).not.toContainText( 'econnect' );
		} );
	}
} );
