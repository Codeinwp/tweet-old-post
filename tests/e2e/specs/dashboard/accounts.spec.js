import { readFileSync } from 'fs';
import { test, expect } from '../../fixtures';

test.describe( 'Accounts', () => {

    test.beforeEach( async ( { page, admin } ) => {
        await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );

        // Wait for the accounts tab to load.
        await page.waitForSelector( '.tab-view[type="accounts"]' );
    } );

    test( 'Opening an account connection keeps available networks unlocked', async ( { page } ) => {
        const facebook = page.getByRole( 'button', { name: 'Facebook' } ).first();
        const linkedIn = page.getByRole( 'button', { name: 'LinkedIn' } );

        await expect( facebook ).toBeVisible();
        await expect( facebook.getByRole( 'img' ) ).toHaveCount( 0 );
        await expect( linkedIn.getByRole( 'img' ) ).toHaveCount( 1 );

        await facebook.click();

        await expect( page.getByRole( 'button', { name: /sign in to facebook/i } ) ).toBeVisible();
        await expect( facebook.getByRole( 'img' ) ).toHaveCount( 0 );
        await expect( linkedIn.getByRole( 'img' ) ).toHaveCount( 1 );
    } );

	test( 'Social Accounts', async ( { admin, page }) => {
        await expect( page.getByRole('button', { name: 'Facebook' }) ).toBeVisible();
        await expect( page.getByRole('button', { name: 'Twitter' }) ).toBeVisible();
        await expect( page.getByRole('button', { name: 'LinkedIn' }) ).toBeVisible();
        await expect( page.getByRole('button', { name: 'Tumblr' }) ).toBeVisible();
        await expect( page.getByRole('button', { name: 'GMB' }) ).toBeVisible();
        await expect( page.getByRole('button', { name: 'Vk' }) ).toBeVisible();
        await expect( page.getByRole('button', { name: 'Webhook' }) ).toBeVisible();
	} );
} );

test.describe( 'Webhook account editing', () => {
	test.beforeEach( async ( { ropUtils } ) => {
		await ropUtils.reset();
		await ropUtils.seedWebhookAccount( 'Webhook A', 'https://a.example.test/hook' );
		await ropUtils.seedWebhookAccount( 'Webhook B', 'https://b.example.test/hook' );
	} );

	test( 'an unadded header typed for one webhook is gone when editing another', async ( { admin, page } ) => {
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await page.waitForSelector( '.tab-view[type="accounts"]' );

		const modal = page.locator( '.modal.active' );
		const newHeader = modal.locator( '.webhook-headers input' ).last();

		await page.locator( '.rop-account', { hasText: 'Webhook A' } ).locator( '.rop-edit-account' ).click();
		await modal.getByRole( 'button', { name: 'Edit Headers' } ).click();
		await newHeader.fill( 'X-Draft: from-A' );
		await modal.locator( '.modal-header .btn-clear' ).click();
		await expect( modal ).toHaveCount( 0 );

		await page.locator( '.rop-account', { hasText: 'Webhook B' } ).locator( '.rop-edit-account' ).click();
		const editHeaders = modal.getByRole( 'button', { name: 'Edit Headers' } );
		await expect( modal.getByRole( 'button', { name: /^(Edit Headers|Hide)$/ } ) ).toBeVisible();
		if ( await editHeaders.isVisible() ) {
			await editHeaders.click();
		}
		await expect( newHeader ).toHaveValue( '' );
	} );
} );

test.describe( 'Tracking of account connections', () => {
	/** @type {Object[]} What the tracking server gets. */
	let events;
	const tracker = readFileSync( 'vendor/codeinwp/themeisle-sdk/assets/js/build/tracking/tracking.js', 'utf8' );

	test.beforeEach( async ( { page, ropUtils } ) => {
		await ropUtils.reset();
		events = [];
		await page.context().route( 'https://tracking.test/**', ( route ) => {
			for ( const { data: { feature, featureComponent, featureValue, featureData } } of route.request().postDataJSON() ) {
				if ( feature.startsWith( 'add-account' ) ) {
					events.push( { featureComponent, feature, featureValue, ...( featureData && { featureData } ) } );
				}
			}
			return route.fulfill( { json: {} } );
		} );
		await page.addInitScript( () => {
			const open = window.open;
			window.open = ( url, name, ...rest ) => {
				window.signInWindow = { closed: false, close() {} };
				return '_self' === name ? open( url, name ) : window.signInWindow;
			};
		} );
	} );

	test.afterEach( ( { page } ) => page.unrouteAll( { behavior: 'ignoreErrors' } ) );

	/**
	 * Open the accounts tab with the real tracking script.
	 *
	 * @param {import('@playwright/test').Page} page    Playwright page.
	 * @param {Object}                          admin   Admin utilities.
	 * @param {boolean}                         consent Whether the site agreed to usage tracking.
	 */
	const openAccounts = async ( page, admin, consent = true ) => {
		const products = [ { slug: 'tweet-old-post', consent, trackHash: 'free' } ];
		await page.addInitScript( `window.tiTelemetry = ${ JSON.stringify( { endpoint: 'https://tracking.test/bulk', products } ) };\n${ tracker }` );
		const services = page.waitForResponse( ( response ) => response.url().includes( 'req=get_available_services' ) );
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await services;
		await page.waitForSelector( '.tab-view[type="accounts"]' );
	};

	const failed = ( network, reason ) => ( { featureComponent: 'sign-in-btn', feature: 'add-account-failed', featureValue: network, featureData: { reason } } );
	const added = ( network ) => ( { featureComponent: 'sign-in-btn', feature: 'add-account', featureValue: network } );

	/**
	 * Answer a REST request of the dashboard.
	 *
	 * @param {import('@playwright/test').Page} page Playwright page.
	 * @param {string}                          req  The request name.
	 * @param {Object}                          [json] The answer, or nothing to let the request fail.
	 */
	const answer = ( page, req, json ) => page.route(
		( url ) => url.searchParams.get( 'req' ) === req,
		( route ) => json ? route.fulfill( { json } ) : route.abort()
	);

	test( 'each way to fail in the sign-in window sends one event with its own reason', async ( { page, admin } ) => {
		await openAccounts( page, admin );
		const signIn = async () => {
			await page.getByRole( 'button', { name: 'Facebook' } ).first().click();
			await page.getByRole( 'button', { name: /sign in to facebook/i } ).click();
		};
		const message = ( data ) => page.evaluate( ( text ) => {
			window.dispatchEvent( new MessageEvent( 'message', { origin: window.ropAuthAppData.authAppUrl, data: text } ) );
			window.signInWindow.closed = true;
		}, data );

		await signIn();
		await page.evaluate( () => { window.signInWindow.closed = true; } );
		await expect.poll( () => events ).toEqual( [ failed( 'facebook', 'window_closed' ) ] );

		await signIn();
		await message( JSON.stringify( { error: 'Jane Doe denied access' } ) );
		await expect.poll( () => events.slice( 1 ) ).toEqual( [ failed( 'facebook', 'refused' ) ] );

		await signIn();
		await message( 'no JSON' );
		await expect.poll( () => events.slice( 2 ) ).toEqual( [ failed( 'facebook', 'server_error' ) ] );

		await answer( page, 'add_account_fb', { code: '400', data: { success: false } } );
		await signIn();
		await message( JSON.stringify( { id: 'x', pages: [] } ) );
		await expect.poll( () => events.slice( 3 ) ).toEqual( [ failed( 'facebook', 'no_page' ) ] );

		// Longer than the check for a closed window, which must not add an event of its own.
		await page.waitForTimeout( 2500 );
		expect( events ).toHaveLength( 4 );

		// The window was closed, and a late answer comes while the form of X is open.
		await signIn();
		await page.evaluate( () => { window.signInWindow.closed = true; } );
		await expect.poll( () => events.slice( 4 ) ).toEqual( [ failed( 'facebook', 'window_closed' ) ] );
		await page.getByRole( 'button', { name: 'Twitter' } ).click();
		await message( JSON.stringify( { error: 'late' } ) );
		await page.waitForTimeout( 500 );
		expect( events ).toHaveLength( 5 );

		// The request to save fails on the way. That says nothing about Pages.
		await page.locator( '.modal.active .btn-clear' ).first().click();
		await answer( page, 'add_account_fb' );
		await signIn();
		await message( JSON.stringify( { id: 'x', pages: [] } ) );
		await expect.poll( () => events.slice( 5 ) ).toEqual( [ failed( 'facebook', 'server_error' ) ] );
	} );

	for ( const [ network, req ] of [ [ 'Bluesky', 'add_account_bluesky' ], [ 'Telegram', 'add_account_telegram' ], [ 'Webhook', 'add_account_webhook' ] ] ) {
		test( `${ network } sends an event when it is connected, refused or not reached`, async ( { page, admin } ) => {
			await page.route(
				( url ) => url.searchParams.get( 'req' ) === 'get_available_services',
				async ( route ) => {
					const response = await route.fetch();
					const json = await response.json();
					Object.assign( json.data[ network.toLowerCase() ], { active: true, two_step_sign_in: true, allowed_accounts: 5, credentials: { key: { name: 'Key', description: '' } } } );
					await route.fulfill( { response, json } );
				}
			);
			await openAccounts( page, admin );
			const modal = page.locator( '.rop-credentials-modal.active' );
			const submit = async ( value ) => {
				await page.getByRole( 'button', { name: network } ).first().click();
				for ( const input of await modal.locator( '.form-group input' ).all() ) {
					await input.fill( value );
				}
				await modal.getByRole( 'button', { name: 'Sign In' } ).click();
			};
			const key = network.toLowerCase();

			await submit( '' );
			await expect.poll( () => events ).toEqual( [ failed( key, 'missing_field' ) ] );
			await modal.locator( '.modal-header .btn-clear' ).click();

			await answer( page, req );
			await submit( 'secret' );
			await expect.poll( () => events.slice( 1 ) ).toEqual( [ failed( key, 'server_error' ) ] );
			const services = page.waitForResponse( ( response ) => response.url().includes( 'req=get_available_services' ) );
			await page.reload();
			await services;

			await answer( page, req, { code: '400', data: { success: false } } );
			let reloaded = page.waitForEvent( 'load' );
			await submit( 'secret' );
			await reloaded;
			expect( events.slice( 2 ) ).toEqual( [ failed( key, 'refused' ) ] );

			await answer( page, req, { code: '500', data: { success: false, reason: 'server_error' } } );
			await page.waitForLoadState( 'networkidle' );
			reloaded = page.waitForEvent( 'load' );
			await submit( 'secret' );
			await reloaded;
			expect( events.slice( 3 ) ).toEqual( [ failed( key, 'server_error' ) ] );

			await answer( page, req, { code: '200', data: [] } );
			await page.waitForLoadState( 'networkidle' );
			reloaded = page.waitForEvent( 'load' );
			await submit( 'secret' );
			await reloaded;
			expect( events.slice( 4 ) ).toEqual( [ added( key ) ] );

			// The tracking server does not answer.
			await page.context().route( 'https://tracking.test/**', () => {} );
			await page.waitForLoadState( 'networkidle' );
			reloaded = page.waitForEvent( 'load', { timeout: 6000 } );
			await submit( 'secret' );
			await reloaded;
			expect( JSON.stringify( events ) ).not.toContain( 'secret' );
		} );
	}

	for ( const [ button, network ] of [ [ 'Twitter', 'twitter' ], [ 'Mastodon', 'mastodon' ] ] ) {
		test( `a sign-in to ${ network } that leaves the dashboard is counted once on return`, async ( { page, admin, baseURL } ) => {
			await page.route(
				( url ) => url.searchParams.get( 'req' ) === 'get_available_services',
				async ( route ) => {
					const response = await route.fetch();
					const json = await response.json();
					Object.assign( json.data[ network ], { active: true, allowed_accounts: 5, credentials: json.data[ network ].credentials ?? { key: { name: 'Key', description: '' } } } );
					await route.fulfill( { response, json } );
				}
			);
			await openAccounts( page, admin );
			const signIn = async ( back ) => {
				await answer( page, 'get_service_sign_in_url', { code: '200', data: { url: `${ baseURL }/wp-admin/admin.php?page=TweetOldPost${ back }` } } );
				await page.waitForLoadState( 'networkidle' );
				await page.getByRole( 'button', { name: button } ).click();
				const modal = page.locator( '.rop-credentials-modal.active' );
				for ( const input of await modal.locator( '.form-group input.form-input' ).all() ) {
					await input.fill( 'secret' );
				}
				const reloaded = page.waitForEvent( 'load' );
				await modal.getByRole( 'button', { name: 'Sign In' } ).click();
				await reloaded;
			};

			await signIn( '&code=1&state=denied' );
			await expect.poll( () => events ).toEqual( [ failed( network, 'refused' ) ] );
			await signIn( '&rop_connected=1' );
			await expect.poll( () => events.slice( 1 ) ).toEqual( [ added( network ) ] );

			await page.reload( { waitUntil: 'networkidle' } );
			expect( events ).toHaveLength( 2 );
		} );
	}

	test( 'after tracking is switched off, nothing is sent or kept, also before a reload', async ( { page, admin, baseURL } ) => {
		await answer( page, 'save_general_settings', { code: '200', data: {} } );
		await answer( page, 'get_service_sign_in_url', { code: '200', data: { url: `${ baseURL }/wp-admin/admin.php?page=TweetOldPost&back=1` } } );
		await openAccounts( page, admin );
		await page.locator( '#generalsettings a' ).click();
		const row = page.locator( '.columns', { has: page.getByText( 'Contributing', { exact: true } ) } ).last();
		await row.locator( 'input' ).evaluate( ( input ) => input.checked && input.click() );
		const saved = page.waitForResponse( ( response ) => response.url().includes( 'req=save_general_settings' ) );
		await page.locator( '.panel-footer .btn-primary' ).click();
		await saved;

		await page.locator( '#accounts a' ).click();
		await page.getByRole( 'button', { name: 'Facebook' } ).first().click();
		await page.getByRole( 'button', { name: /sign in to facebook/i } ).click();
		await page.evaluate( () => { window.signInWindow.closed = true; } );
		await page.waitForTimeout( 2500 );

		await page.getByRole( 'button', { name: 'Twitter' } ).click();
		const modal = page.locator( '.rop-credentials-modal.active' );
		for ( const input of await modal.locator( '.form-group input.form-input' ).all() ) {
			await input.fill( 'secret' );
		}
		await modal.getByRole( 'button', { name: 'Sign In' } ).click();
		await page.waitForURL( /back=1/ );
		await page.waitForLoadState( 'networkidle' );
		expect( await page.evaluate( () => window.sessionStorage.getItem( 'rop_pending_sign_in' ) ) ).toBeNull();
		expect( events ).toEqual( [] );
	} );
} );
