import { test, expect } from '../../fixtures';
import { tryCloseTourModal } from '../../utils';

test.describe( 'Share History', () => {
	test.beforeEach( async ( { ropUtils } ) => {
		await ropUtils.reset();
		await ropUtils.seedAccount();
	} );

	const openTab = async ( admin, page ) => {
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await page.waitForSelector( '.tab-view[type="accounts"]' );
		await tryCloseTourModal( page );
		await page.getByText( 'Share History', { exact: true } ).click();
	};

	test( 'starts empty', async ( { admin, page } ) => {
		await openTab( admin, page );

		await expect( page.getByText( 'Nothing shared yet' ) ).toBeVisible();
		await expect( page.getByRole( 'table' ) ).toHaveCount( 0 );
	} );

	test( 'lists the shares, filters them and links to the network', async ( { admin, page, ropUtils } ) => {
		for ( let i = 1; i <= 11; i++ ) {
			await ropUtils.runPublishNow( await ropUtils.seedQueuedPost( `Shared post ${ i }` ) );
		}
		await openTab( admin, page );

		const rows = page.locator( '.rop-share-history-records tbody tr' );
		await expect( rows ).toHaveCount( 10 );
		await expect( rows.first() ).toContainText( 'Shared post 11' );
		await expect( rows.first() ).toContainText( 'Instant' );
		await expect( rows.first().getByRole( 'link', { name: 'View post' } ) ).toHaveAttribute( 'href', 'https://x.com/i/web/status/rop-e2e-tweet' );
		await expect( page.locator( '.rop-share-history-accounts tbody td' ) ).toContainText( [ 'X (Twitter)', '11', '0' ] );

		await page.getByRole( 'button', { name: 'Show more' } ).click();
		await expect( rows ).toHaveCount( 11 );
		await expect( page.getByRole( 'button', { name: 'Show more' } ) ).toHaveCount( 0 );

		await page.getByRole( 'combobox', { name: 'Result' } ).selectOption( 'Failed' );
		await expect( page.getByText( 'No shares match these filters.' ) ).toBeVisible();
		await page.getByRole( 'combobox', { name: 'Result' } ).selectOption( 'Shared' );
		await expect( rows ).toHaveCount( 10 );
	} );

	test( 'says when the history cannot be loaded, and tries again', async ( { admin, page, ropUtils } ) => {
		await ropUtils.runPublishNow( await ropUtils.seedQueuedPost( 'Shared post' ) );
		const requests = ( url ) => url.searchParams.get( 'req' ) === 'get_share_history';
		await page.route( requests, ( route ) => route.abort() );
		await openTab( admin, page );

		await expect( page.getByRole( 'alert' ) ).toContainText( 'The share history could not be loaded.' );
		await expect( page.getByText( 'Nothing shared yet' ) ).toHaveCount( 0 );
		await page.unroute( requests );
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		const row = page.getByRole( 'cell', { name: 'Shared post', exact: true } );
		await expect( row ).toBeVisible();
		await expect( page.getByRole( 'alert' ) ).toHaveCount( 0 );

		await page.route( requests, ( route ) => route.abort() );
		await page.getByRole( 'combobox', { name: 'Result' } ).selectOption( 'Failed' );
		await expect( page.getByRole( 'alert' ) ).toBeVisible();
		await expect( row ).toHaveCount( 0 );
	} );
} );
