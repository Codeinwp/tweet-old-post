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

test.describe( 'Number of Posts', () => {
	test( 'zero is corrected to one in the field after saving', async ( { page, admin } ) => {
		// The field is locked without a Pro license, so the page gets a Business one.
		await page.route(
			( url ) => url.searchParams.get( 'page' ) === 'TweetOldPost',
			async ( route ) => {
				const response = await route.fetch();
				const body = ( await response.text() ).replace( /"license_type":"-?\d+"/, '"license_type":"3"' );
				await route.fulfill( { response, body } );
			}
		);
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await page.getByText( 'General Settings' ).click();

		const field = page.locator( '#no_of_posts' );
		await expect( field ).toHaveValue( '1' );

		// The arrow stops at the minimum.
		await page.locator( '.rop-counter-group', { has: field } ).locator( '.down' ).click();
		await expect( field ).toHaveValue( '1' );

		// A typed value is corrected by the server, and so is an empty field.
		for ( const value of [ '0', '' ] ) {
			await field.fill( value );
			await page.getByRole( 'button', { name: 'Save' } ).click();
			await expect( field ).toHaveValue( '1' );
		}

		// The arrow stops at the maximum.
		await field.fill( '4' );
		await page.locator( '.rop-counter-group', { has: field } ).locator( '.up' ).click();
		await expect( field ).toHaveValue( '4' );
	} );
} );
