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

test.describe( 'Test connection', () => {
	test( 'shows the answer beside the account, only where the site can test it', async ( { admin, page, ropUtils } ) => {
		await ropUtils.reset();
		const { accountId } = await ropUtils.seedAccount();
		await ropUtils.seedWebhookAccount( 'Webhook A', 'https://a.example.test/hook' );

		// The seeded account signs in through Revive Social, so the site cannot test it by itself.
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'get_authenticated_services',
			async ( route ) => {
				const response = await route.fetch();
				const json = await response.json();
				for ( const service of Object.values( json.data ) ) {
					if ( service.available_accounts[ accountId ] ) {
						expect( service.available_accounts[ accountId ].can_test_connection ).toBe( false );
						service.available_accounts[ accountId ].can_test_connection = true;
					}
				}
				await route.fulfill( { response, json } );
			}
		);

		const answers = [
			{ result: 'works', message: 'Connection works' },
			{ result: 'refused', message: 'The account needs to be reconnected.' },
		];
		/** @type {{account_id: string}[]} */
		const tests = [];
		await page.route(
			( url ) => url.searchParams.get( 'req' ) === 'test_connection',
			( route ) => {
				tests.push( route.request().postDataJSON() );
				return route.fulfill( { json: { code: '200', data: answers[ tests.length - 1 ] } } );
			}
		);

		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await expect( page.locator( '.rop-account' ) ).toHaveCount( 2 );
		const button = page.getByRole( 'button', { name: 'Test connection' } );
		await expect( button ).toHaveCount( 1 );

		const result = page.locator( '.rop-account', { has: button } ).getByRole( 'status' );
		for ( const { message } of answers ) {
			await button.click();
			await expect( result ).toContainText( message );
		}
		expect( tests ).toEqual( [ { account_id: accountId }, { account_id: accountId } ] );
	} );
} );
