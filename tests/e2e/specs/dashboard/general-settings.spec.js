/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test.describe( 'Accounts', () => {

    test.beforeEach( async ( { page, admin } ) => {
        await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );

        // Wait for the accounts tab to load.
        await page.waitForSelector( '.tab-view[type="accounts"]' );

        await page.getByText('General Settings').click();
    } );

	test( 'Can change inputs', async ( { page }) => {

        /**
         * Check Minimum Interval Between Shares input field.
         */
        const interval = page.locator( '#default_interval' );
        await interval.waitFor();
        // Wait for Vue to bind the saved value before editing.
        await expect( interval ).not.toHaveValue( '' );
        await interval.fill( '20' );

        await expect( page.getByText('Minimum Interval Between') ).toBeVisible();
        await expect( interval ).toHaveValue( '20' );

        /**
         * Check Share More Than Once toggle.
         */
        await page.locator('#share_more_than_once').first().uncheck();
       
        await expect( page.getByText('Share More Than Once?') ).toBeVisible();
        await expect( page.locator('#share_more_than_once').first().isChecked() ).resolves.toBe(false);
	} );
} );

test.describe( 'Settings added by another plugin', () => {
	/**
	 * Serve the dashboard with the given extra settings.
	 *
	 * @param {import('@playwright/test').Page} page   Playwright page.
	 * @param {Object[]}                        fields The fields, as `rop_extra_general_settings` returns them.
	 */
	const withFields = ( page, fields ) => page.route(
		( url ) => url.searchParams.get( 'page' ) === 'TweetOldPost',
		async ( route ) => {
			const response = await route.fetch();
			const body = ( await response.text() ).replace( '"extra_settings":[]', `"extra_settings":${ JSON.stringify( fields ) }` );
			await route.fulfill( { response, body } );
		}
	);

	test( 'are shown, sent on save and named in the queue once saved', async ( { page, admin } ) => {
		await withFields( page, [ {
			id: 'color',
			label: 'Color',
			description: 'The color of the demo.',
			options: { red: 'Red', blue: 'Blue' },
			value: 'red',
			queue_label: 'Color: %s',
		} ] );
		/** @type {Object[]} */
		const sent = [];
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'save_general_settings',
			( route ) => {
				sent.push( route.request().postDataJSON().extra_settings );
				return route.fulfill( { json: { code: '200', data: {} } } );
			}
		);
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'get_queue',
			( route ) => route.fulfill( { json: { code: '200', data: [ {
				time: 2000000000,
				post_id: 1,
				post_data: { time: 2000000000, account_id: 'a', date: 'Tomorrow', post_id: 1, content: { content: 'A post', hashtags: '', post_with_image: false, post_image: '', post_url: '', short_url_service: '', mimetype: { type: '' } } },
			} ] } } )
		);
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'manage_cron',
			async ( route ) => {
				const response = await route.fetch();
				const json = await response.json();
				json.data.current_status = true;
				await route.fulfill( { response, json } );
			}
		);

		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await page.getByText( 'General Settings' ).click();
		const color = page.getByLabel( 'Color' );
		await expect( color ).toHaveValue( 'red' );
		await color.selectOption( 'Blue' );

		const queue = page.getByText( 'Sharing Queue', { exact: true } );
		await queue.click();
		await expect( page.getByText( 'Color: Red' ) ).toBeVisible();

		await page.getByText( 'General Settings' ).click();
		await page.getByLabel( 'Color' ).selectOption( 'Blue' );
		await page.getByRole( 'button', { name: 'Save' } ).click();
		await expect.poll( () => sent ).toEqual( [ { color: 'blue' } ] );
		await queue.click();
		await expect( page.getByText( 'Color: Blue' ) ).toBeVisible();
		await page.unrouteAll( { behavior: 'ignoreErrors' } );
	} );
} );
