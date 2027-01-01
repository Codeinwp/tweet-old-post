import { test, expect } from '../../fixtures';

test.describe( 'Locked features', () => {
	test.beforeEach( async ( { page, ropUtils } ) => {
		await ropUtils.reset();
		await page.context().route( 'https://revive.social/**', ( route ) => route.fulfill( { body: 'plans' } ) );
	} );

	/**
	 * Open the dashboard and keep the usage events that it adds.
	 *
	 * @param {import('@playwright/test').Page} page     Playwright page.
	 * @param {Object}                          admin    Admin utilities.
	 * @param {Object}                          settings Dashboard settings that differ.
	 * @param {boolean}                         tracked  Whether the site agreed to usage tracking.
	 */
	const openDashboard = async ( page, admin, settings = {}, tracked = true ) => {
		await page.addInitScript(
			( [ changes, hasTracking ] ) => {
				let value;
				Object.defineProperty( window, 'ropApiSettings', {
					get: () => value,
					set: ( data ) => ( value = { ...data, ...changes } ),
				} );
				window.events = [];
				const tiTrk = { with: () => ( { add: ( event ) => window.events.push( event ) } ), uploadEvents: () => {} };
				Object.defineProperty( window, 'tiTrk', { get: () => ( hasTracking ? tiTrk : undefined ), set: () => {} } );
			},
			[ settings, tracked ]
		);
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await expect( page.locator( '#rop-add-account-button' ) ).toBeVisible();
	};

	const upgradeEvents = ( page ) => page.evaluate( () => window.events.filter( ( { feature } ) => feature.startsWith( 'upgrade-' ) ) );
	const network = ( page, name ) => page.locator( '#rop-add-account-button' ).getByRole( 'button', { name } );

	test( 'a locked network names its plan, and the click is counted', async ( { page, admin } ) => {
		await openDashboard( page, admin );
		await network( page, 'Google My Business' ).click();
		const modal = page.locator( '.rop-upsell-modal.active' );
		await expect( modal ).toContainText( 'Google My Business needs the Business plan' );
		await expect( modal ).toContainText( 'You are on the Free plan. Sharing to Google My Business is included from the Business plan.' );

		const link = modal.getByRole( 'link', { name: 'See the Business plan' } );
		await expect( link ).toHaveAttribute( 'href', /utm_medium=network-gmb&utm_campaign=business/ );
		const popup = page.waitForEvent( 'popup' );
		await link.click();
		await popup;
		expect( await upgradeEvents( page ) ).toEqual( [
			{ feature: 'upgrade-message-opened', featureComponent: 'network-gmb', featureValue: '-1' },
			{ feature: 'upgrade-link-clicked', featureComponent: 'network-gmb', featureValue: '-1' },
		] );

		await modal.locator( '.btn-clear' ).click();
		await network( page, 'LinkedIn' ).click();
		await expect( modal ).toContainText( 'LinkedIn needs the Starter plan' );
	} );

	test( 'a second account on Free needs the Starter plan', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await openDashboard( page, admin );
		await network( page, 'Twitter' ).click();
		const modal = page.locator( '.rop-upsell-modal.active' );
		await expect( modal ).toContainText( 'More than one X (Twitter) account needs the Starter plan' );
		await expect( modal ).toContainText( 'You are on the Free plan, which includes one X (Twitter) account. The Starter plan includes more.' );
	} );

	test( 'a line names the plan and counts once per visit of its screen', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await openDashboard( page, admin );
		const counted = async () => ( await upgradeEvents( page ) ).filter( ( event ) => event.featureComponent === 'post-types' ).length;
		const line = page.locator( '.upsell', { hasText: 'Post Types: included from the Starter plan.' } );
		const open = ( tab ) => page.locator( `#${ tab } a` ).click();

		await open( 'generalsettings' );
		await expect( line.getByRole( 'link', { name: 'See the Starter plan' } ) ).toHaveAttribute( 'href', /utm_medium=post-types&utm_campaign=starter/ );
		expect( await counted() ).toBe( 1 );
		await open( 'sharinglogs' );
		await expect( line ).toHaveCount( 0 );
		await open( 'generalsettings' );
		await expect( line ).toBeVisible();
		expect( await counted() ).toBe( 2 );
	} );

	test( 'a line that comes back on the same screen does not count again', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await openDashboard( page, admin );
		await page.locator( '#postformat a' ).click();
		const content = page.locator( 'select', { has: page.locator( 'option[value="custom_content"]' ) } );
		const line = page.locator( '.upsell', { hasText: 'Custom Content: included from the Starter plan.' } );
		for ( let i = 0; i < 2; i++ ) {
			await content.selectOption( 'custom_content' );
			await expect( line ).toBeVisible();
			await content.selectOption( 'post_title' );
			await expect( line ).toHaveCount( 0 );
		}
		expect( ( await upgradeEvents( page ) ).filter( ( event ) => event.featureComponent === 'custom-content' ) ).toHaveLength( 1 );
	} );

	test( 'the schedule, Yoast SEO and X Premium name their plan, and the banner counts its clicks', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		await openDashboard( page, admin, { rop_get_yoast_seo_active_status: true } );
		await page.locator( '#customschedule a' ).click();
		await expect( page.locator( '.upsell' ) ).toContainText( 'Custom Schedule: included from the Business plan. See the Business plan' );
		await page.locator( '#postformat a' ).click();
		await expect( page.locator( '.upsell', { hasText: 'Yoast SEO titles and descriptions: included from the Starter plan. See the Starter plan' } ) ).toBeVisible();
		await expect( page.locator( '.upsell a[href*="utm_medium=x-premium&utm_campaign=starter"]' ) ).toBeVisible();

		const popup = page.waitForEvent( 'popup' );
		await page.locator( '.rop-upsell-pro-card a' ).click();
		await popup;
		expect( ( await upgradeEvents( page ) ).filter( ( event ) => event.featureComponent === 'sidebar' ) ).toEqual( [
			{ feature: 'upgrade-link-clicked', featureComponent: 'sidebar', featureValue: '-1' },
		] );
	} );

	test( 'nothing is counted after the site switched tracking off, also before a reload', async ( { page, admin, ropUtils } ) => {
		await ropUtils.seedAccount();
		const sent = [];
		await page.addInitScript( () => {
			// The tracking script reads this, and the site gave its permission before.
			const product = { slug: 'tweet-old-post', consent: true, trackHash: 'free' };
			Object.defineProperty( window, 'tiTelemetry', { get: () => ( { endpoint: 'https://tracking.test/bulk', products: [ product ] } ), set: () => {} } );
		} );
		await page.context().route( 'https://tracking.test/**', ( route ) => {
			sent.push( ...route.request().postDataJSON().map( ( event ) => event.data.feature ) );
			return route.fulfill( { json: {} } );
		} );
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'save_general_settings', ( route ) => route.fulfill( { json: { code: '200', data: {} } } ) );
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await page.addScriptTag( { path: 'vendor/codeinwp/themeisle-sdk/assets/js/build/tracking/tracking.js' } );

		await page.locator( '#generalsettings a' ).click();
		await expect.poll( () => sent ).toContain( 'upgrade-message-opened' );
		const before = sent.length;

		const row = page.locator( '.columns', { has: page.getByText( 'Contributing', { exact: true } ) } ).last();
		await row.locator( 'input' ).evaluate( ( input ) => input.checked && input.click() );
		const saved = page.waitForResponse( ( response ) => response.url().includes( 'req=save_general_settings' ) );
		await page.locator( '.panel-footer .btn-primary' ).click();
		await saved;
		await page.locator( '#postformat a' ).click();
		await expect( page.locator( '.upsell' ).first() ).toBeVisible();
		expect( sent.slice( before ) ).toEqual( [] );
	} );

	test( 'the queue names the Business plan', async ( { page, admin, ropUtils } ) => {
		const { accountId } = await ropUtils.seedAccount();
		const content = { content: 'Queued', hashtags: '', post_with_image: false, post_image: '', post_url: '', short_url_service: '', mimetype: { type: '' } };
		const queue = [ { time: 2000000000, post_id: 1, post_data: { time: 2000000000, account_id: accountId, date: 'Tomorrow', post_id: 1, content } } ];
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'get_queue', ( route ) => route.fulfill( { json: { code: '201', data: queue } } ) );
		await page.route( ( url ) => url.searchParams.get( 'req' ) === 'manage_cron', ( route ) => route.fulfill( { json: { data: { current_status: true } } } ) );
		await openDashboard( page, admin );
		await page.locator( '#sharingqueue a' ).click();
		await expect( page.locator( '.upsell' ) ).toContainText( 'Queue editing: included from the Business plan. See the Business plan' );
	} );

	test( 'the post editor names the Starter plan once per visit', async ( { page, admin } ) => {
		await page.addInitScript( () => {
			window.events = [];
			window.tiTrk = { with: () => ( { add: ( event ) => window.events.push( event ) } ), uploadEvents: () => {} };
		} );
		await admin.createNewPost( { title: 'Test Post' } );
		const button = page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: 'Revive Social' } );
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		for ( let i = 0; i < 2; i++ ) {
			await button.click();
			await expect( sidebar ).toContainText( 'Share content variations: included from the Starter plan. See the Starter plan' );
			await button.click();
			await expect( sidebar ).not.toContainText( 'See the Starter plan' );
		}
		expect( ( await upgradeEvents( page ) ).map( ( event ) => event.featureComponent ) ).toEqual( [ 'share-variations' ] );
	} );

	test( 'without permission for tracking, the messages still work', async ( { page, admin } ) => {
		await openDashboard( page, admin, {}, false );
		await network( page, 'Telegram' ).click();
		await expect( page.locator( '.rop-upsell-modal.active' ) ).toContainText( 'Telegram needs the Business plan' );
		expect( await upgradeEvents( page ) ).toEqual( [] );
	} );
} );
