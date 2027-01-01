import { test, expect } from '../../fixtures';

const steps = {
	connect: { title: 'Connect your first account', text: 'Choose a network to connect.' },
	interval: { title: 'Choose how often to share', text: 'How often should we share?' },
	start: { title: 'Start sharing', text: 'You can stop at any time.' },
};

test.describe( 'Tour of a new site', () => {
	let dismissed;

	test.beforeEach( async ( { page, ropUtils } ) => {
		await ropUtils.reset();
		dismissed = [];
		await page.route( '**/admin-ajax.php', ( route ) => {
			const data = new URLSearchParams( route.request().postData() );
			if ( 'dismiss-wp-pointer' !== data.get( 'action' ) ) {
				return route.continue();
			}
			dismissed.push( data.get( 'pointer' ) );
			return route.fulfill( { body: '1' } );
		} );
	} );

	/**
	 * Open the dashboard with the tour.
	 *
	 * @param {import('@playwright/test').Page} page     Playwright page.
	 * @param {Object}                          admin    Admin utilities.
	 * @param {Object}                          tour     Tour settings that differ from a new free site.
	 * @param {Object}                          settings Dashboard settings that differ.
	 */
	const openDashboard = async ( page, admin, tour = {}, settings = {} ) => {
		await page.addInitScript(
			( changes ) => {
				let value;
				Object.defineProperty( window, 'ropApiSettings', {
					get: () => value,
					set: ( data ) => ( value = { ...data, ...changes } ),
				} );
			},
			{ ...settings, tour: { interval_tab: 'settings', interval_seen: false, dismiss: 'Dismiss', next: 'Next', steps, ...tour } }
		);
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
	};

	test( 'asks to connect an account first, and hides behind the sign-in dialog', async ( { page, admin } ) => {
		await openDashboard( page, admin );
		const pointer = page.locator( '.rop-pointer' );
		await expect( pointer ).toContainText( 'Connect your first account' );
		await expect( pointer ).toContainText( '1 / 3' );
		await expect( pointer.getByText( 'Next' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'link', { name: 'Documentation' } ) ).toBeVisible();

		await page.locator( '#rop-add-account-button' ).getByRole( 'button', { name: 'Facebook' } ).click();
		const modal = page.locator( '.rop-credentials-modal.active' );
		await expect( modal ).toContainText( 'You need a Facebook Page. Facebook does not allow sharing to personal profiles.' );
		await expect( pointer ).toBeHidden();
		await modal.locator( '.modal-header .btn-clear' ).click();
		await expect( pointer ).toBeVisible();
	} );

	test( 'goes on with the interval, saves it and ends at Start Sharing', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		let loadSettings;
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'get_general_settings', ( route ) => ( loadSettings = () => route.continue() ) );
		await openDashboard( page, admin );
		const pointer = page.locator( '.rop-pointer' );
		const interval = page.locator( '#default_interval' );
		await expect( interval ).toBeVisible();
		await expect.poll( () => typeof loadSettings ).toBe( 'function' );
		await expect( pointer ).toHaveCount( 0 ); // Next saves the form, so the step waits for the values.
		await loadSettings();
		await expect( pointer ).toContainText( '2 / 3' );

		const hours = Number( await interval.inputValue() ) + 5;
		await interval.fill( String( hours ) );
		const saved = page.waitForRequest( ( request ) => request.url().includes( 'req=save_general_settings' ) );
		await pointer.getByText( 'Next' ).click();
		expect( Number( ( await saved ).postDataJSON().default_interval ) ).toBe( hours );
		await expect( pointer ).toContainText( '3 / 3' );
		expect( dismissed ).toEqual( [ 'rop-tour-interval' ] );

		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'manage_cron', ( route ) => route.fulfill( { json: { data: { current_status: true } } } ) );
		await page.locator( '#rop_start_stop_btn' ).click();
		await expect( pointer ).toHaveCount( 0 );
		expect( dismissed ).toEqual( [ 'rop-tour-interval', 'rop-tour' ] );
	} );

	test( 'stays at the interval while it cannot be saved, and goes on without saving when nothing changed', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		let saves = 0;
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'save_general_settings', ( route ) => {
			saves++;
			return route.abort();
		} );
		await openDashboard( page, admin );
		const pointer = page.locator( '.rop-pointer' );
		const interval = page.locator( '#default_interval' );
		await expect( pointer ).toContainText( '2 / 3' );
		const before = await interval.inputValue();

		await interval.fill( String( Number( before ) + 5 ) );
		await pointer.getByText( 'Next' ).click();
		await expect.poll( () => saves ).toBe( 1 );
		await expect( page.locator( '.panel-footer .fa-spinner' ) ).toHaveCount( 0 );
		await expect( pointer ).toContainText( '2 / 3' );
		expect( dismissed ).toEqual( [] );

		await interval.fill( before );
		await pointer.getByText( 'Next' ).click();
		await expect( pointer ).toContainText( '3 / 3' );
		expect( saves ).toBe( 1 );
		expect( dismissed ).toEqual( [ 'rop-tour-interval' ] );
	} );

	test( 'points at the schedule type when the account has a fixed schedule', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'get_schedule', async ( route ) => {
			const response = await route.fetch();
			const json = await response.json();
			Object.values( json.data ).forEach( ( schedule ) => ( schedule.type = 'fixed' ) );
			await route.fulfill( { response, json } );
		} );
		await openDashboard( page, admin, { interval_tab: 'schedule' }, { license_type: '2' } );
		const pointer = page.locator( '.rop-pointer' );
		await expect( page.locator( '#interval_r' ) ).toHaveCount( 0 );
		await expect( pointer ).toContainText( '2 / 3' );

		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'save_schedule', ( route ) => route.fulfill( { json: { code: '201', data: {} } } ) );
		await pointer.getByText( 'Next' ).click();
		await expect( pointer ).toContainText( '3 / 3' );
	} );

	test( 'points at Custom Schedule when each account has its own interval', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await openDashboard( page, admin, { interval_tab: 'schedule' }, { license_type: '2' } );
		await expect( page.locator( '.rop-pointer' ) ).toContainText( '2 / 3' );
		await expect( page.locator( '#interval_r' ) ).toBeVisible();
		await expect( page.locator( '#interval_r' ) ).toBeEnabled();
	} );

	test( 'follows the tab, and continues at the step that is left', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await openDashboard( page, admin );
		const pointer = page.locator( '.rop-pointer' );
		await expect( pointer ).toContainText( '2 / 3' );
		await page.locator( '#sharinglogs a' ).click();
		await expect( pointer ).toHaveCount( 0 );
		await page.locator( '#generalsettings a' ).click();
		await expect( pointer ).toContainText( '2 / 3' );
	} );

	test( 'waits for an account that is switched on', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'get_active_accounts', ( route ) => route.fulfill( { json: { data: {} } } ) );
		await openDashboard( page, admin );
		await expect( page.locator( '.rop-account' ) ).toHaveCount( 1 );
		await expect( page.locator( '.rop-pointer' ) ).toHaveCount( 0 );
		await expect( page.locator( '#accounts' ) ).toHaveClass( /active/ );
	} );

	for ( const seen of [ false, true ] ) {
		test( `closing it at step ${ seen ? 3 : 2 } ends the tour`, async ( { page, admin, ropUtils } ) => {
			await ropUtils.seedAccount();
			await openDashboard( page, admin, { interval_seen: seen } );
			const pointer = page.locator( '.rop-pointer' );
			await expect( pointer ).toContainText( seen ? '3 / 3' : '2 / 3' );
			await pointer.getByText( 'Dismiss' ).click();
			await expect( pointer ).toHaveCount( 0 );
			expect( dismissed ).toEqual( [ 'rop-tour' ] );
		} );
	}
} );
