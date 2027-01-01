import { test, expect } from '../../fixtures';

const NOW = 2000000000;

test.describe( 'Sharing Queue groups', () => {
	/** @type {string} */
	let accountId;

	test.beforeEach( async ( { ropUtils } ) => {
		await ropUtils.reset();
		accountId = ( await ropUtils.seedAccount() ).accountId;
	} );

	test.afterEach( async ( { page } ) => {
		await page.unrouteAll( { behavior: 'ignoreErrors' } );
	} );

	/**
	 * Build a queue entry.
	 *
	 * @param {number} offset  Seconds after the first share.
	 * @param {number} postId  Post ID.
	 * @param {string} account Name of the account, the seeded one when empty.
	 * @param {Object} content Content that differs.
	 * @return {Object}
	 */
	const entry = ( offset, postId, account = '', content = {} ) => ( {
		time: NOW + offset,
		post_id: postId,
		post_data: {
			time: NOW + offset,
			account_id: account || accountId,
			date: `Time ${ offset }`,
			post_id: postId,
			content: { content: `Post ${ postId }`, hashtags: '', post_with_image: false, post_image: '', post_url: '', short_url_service: '', mimetype: { type: '' }, ...content },
		},
	} );

	/**
	 * Open the queue with the given entries, and keep the requests that change it.
	 *
	 * @param {import('@playwright/test').Page} page    Playwright page.
	 * @param {Object}                          admin   Admin utilities.
	 * @param {Object[]}                        queue   The queue entries.
	 * @param {string}                          license The plan number.
	 * @return {Promise<Object[]>}
	 */
	const openQueue = async ( page, admin, queue, license = '3' ) => {
		const changes = [];
		await page.addInitScript( ( value ) => {
			let settings;
			Object.defineProperty( window, 'ropApiSettings', {
				get: () => settings,
				set: ( data ) => ( settings = { ...data, license_type: value } ),
			} );
		}, license );
		await page.route(
			( url ) => decodeURIComponent( url.href ).includes( 'tweet-old-post/v8/api' ),
			async ( route ) => {
				const req = new URL( route.request().url() ).searchParams.get( 'req' );
				if ( req === 'manage_cron' ) {
					return route.fulfill( { json: { data: { current_status: true } } } );
				}
				if ( req === 'get_active_accounts' ) {
					const response = await route.fetch();
					const json = await response.json();
					Object.assign( json.data, { page: { service: 'facebook', user: 'Demo Page' }, insta: { service: 'facebook', user: 'demo.site' } } );
					return route.fulfill( { response, json } );
				}
				if ( req === 'get_authenticated_services' ) {
					const response = await route.fetch();
					const json = await response.json();
					json.data.facebook_1 = { service: 'facebook', available_accounts: { insta: { service: 'facebook', account_type: 'instagram_account', user: 'demo.site', account: 'demo.site' } } };
					return route.fulfill( { response, json } );
				}
				if ( req.endsWith( '_queue_event' ) ) {
					changes.push( { req, ...route.request().postDataJSON() } );
					queue = queue.filter( ( { post_id: id, post_data: data } ) => id !== changes.at( -1 ).post_id || data.account_id !== changes.at( -1 ).account_id );
				} else if ( req !== 'get_queue' ) {
					return route.continue();
				}
				return route.fulfill( { json: { code: '201', data: queue } } );
			}
		);
		await admin.visitAdminPage( '/admin.php?page=TweetOldPost' );
		await page.getByText( 'Sharing Queue', { exact: true } ).click();
		await expect( page.locator( '.rop-queue-line' ).first() ).toBeVisible();
		return changes;
	};

	const headings = ( page ) => page.locator( '.rop-queue-time' );
	const menuOf = ( line ) => line.getByRole( 'button', { name: /^More actions for/ } );

	test( 'shares less than a minute after the first one are one group', async ( { page, admin } ) => {
		await openQueue( page, admin, [
			entry( 0, 1 ), entry( 30, 2, 'page' ), entry( 59, 3, 'insta' ),
			entry( 60, 4 ),
			entry( 7200, 5 ), entry( 7200, 6 ),
			entry( 9000, 7 ), entry( 9000, 7, 'page' ),
			entry( 9900, 8 ), entry( 9900, 9 ), entry( 9900, 8, 'page' ), entry( 9900, 9, 'page' ),
		] );
		await expect( headings( page ) ).toHaveText( [
			/Time 0\s+Next share\s+3 accounts share at this time/,
			/^\s*Time 60\s+1 account shares at this time/,
			/^\s*Time 7200\s+1 account shares 2 posts at this time/,
			/^\s*Time 9000\s+2 accounts share the same post at this time/,
			/^\s*Time 9900\s+2 accounts, 4 shares at this time/,
		] );
		const lines = page.locator( '.rop-queue-line' );
		await expect( lines ).toHaveCount( 12 );
		await expect( lines.nth( 1 ) ).toContainText( 'Demo Page' );
		await expect( lines.nth( 1 ).locator( '.service' ) ).toHaveClass( /fa-facebook/ );
		await expect( lines.nth( 2 ).locator( '.service' ) ).toHaveClass( /fa-instagram/ );
		await expect( lines.nth( 2 ) ).toContainText( 'No Image' );
	} );

	for ( const [ action, req ] of Object.entries( { Skip: 'skip_queue_event', Block: 'block_queue_event' } ) ) {
		test( `${ action } changes only the chosen account, and a draft beside it stays`, async ( { page, admin } ) => {
			const changes = await openQueue( page, admin, [ entry( 0, 1 ), entry( 0, 1, 'page' ) ] );
			const lines = page.locator( '.rop-queue-line' );
			await menuOf( lines.nth( 1 ) ).click();
			await lines.nth( 1 ).getByRole( 'button', { name: 'Edit this share' } ).click();
			const editor = page.getByRole( 'group', { name: 'Edit the share for Demo Page' } );
			await expect( editor.getByLabel( 'Content' ) ).toBeFocused();
			await editor.getByLabel( 'Content' ).fill( 'My draft' );

			await menuOf( lines.first() ).click();
			await lines.first().getByRole( 'button', { name: action } ).click();
			await expect( lines ).toHaveCount( 1 );
			expect( changes ).toEqual( [ { req, account_id: accountId, post_id: 1 } ] );
			await expect( editor.getByLabel( 'Content' ) ).toHaveValue( 'My draft' );
			await editor.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( menuOf( lines.first() ) ).toBeFocused();
		} );
	}

	test( 'the menu works with the keyboard and closes by itself', async ( { page, admin } ) => {
		await openQueue( page, admin, [ entry( 0, 1, '', { post_url: 'https://example.com/post', short_url_service: 'rviv.ly' } ), entry( 0, 2, 'page' ) ] );
		const line = page.locator( '.rop-queue-line' ).first();
		const menu = line.getByRole( 'list' );
		const button = menuOf( line );

		await button.focus();
		await page.keyboard.press( 'Enter' );
		await expect( button ).toHaveAttribute( 'aria-expanded', 'true' );
		await page.keyboard.press( 'Tab' );
		await expect( line.getByRole( 'button', { name: 'Edit this share' } ) ).toBeFocused();
		await page.keyboard.press( 'Escape' );
		await expect( menu ).toHaveCount( 0 );
		await expect( button ).toBeFocused();

		await button.click();
		await expect( line.getByRole( 'link', { name: 'Open post in the editor' } ) ).toHaveAttribute( 'href', /post\.php\?post=1&action=edit/ );
		await expect( line.getByRole( 'link', { name: 'Link using rviv.ly' } ) ).toHaveAttribute( 'href', 'https://example.com/post' );
		await page.keyboard.press( 'Shift+Tab' );
		await expect( menu ).toHaveCount( 0 );

		await button.click();
		await expect( menu ).toBeVisible();
		await headings( page ).first().click();
		await expect( menu ).toHaveCount( 0 );
	} );

	test( 'only long texts can be opened', async ( { page, admin } ) => {
		await openQueue( page, admin, [ entry( 0, 1, '', { content: 'A long text. '.repeat( 60 ) } ), entry( 0, 2, 'page' ) ] );
		const line = page.locator( '.rop-queue-line' ).first();
		const height = async () => ( await line.locator( '.rop-queue-content' ).boundingBox() ).height;
		const short = await height();
		await line.getByRole( 'button', { name: 'Show all' } ).click();
		await expect( line.getByRole( 'button', { name: 'Show less' } ) ).toBeVisible();
		expect( await height() ).toBeGreaterThan( short * 2 );
		await line.getByRole( 'button', { name: 'Show less' } ).click();
		expect( await height() ).toBe( short );
		await expect( page.getByRole( 'button', { name: 'Show all' } ) ).toHaveCount( 1 );
	} );

	test( 'a plan without queue editing keeps the actions locked', async ( { page, admin } ) => {
		await openQueue( page, admin, [ entry( 0, 1 ) ], '1' );
		const line = page.locator( '.rop-queue-line' );
		await menuOf( line ).click();
		for ( const name of [ 'Edit this share', 'Skip', 'Block' ] ) {
			await expect( line.getByRole( 'button', { name } ) ).toBeDisabled();
		}
		await expect( line.getByRole( 'link', { name: 'Open post in the editor' } ) ).toBeVisible();
	} );

	test( 'fits a narrow screen', async ( { page, admin } ) => {
		await page.setViewportSize( { width: 390, height: 800 } );
		await openQueue( page, admin, [ entry( 0, 1, '', { content: 'x'.repeat( 300 ) } ), entry( 0, 2, 'insta' ) ] );
		for ( const line of await page.locator( '.rop-queue-line' ).all() ) {
			await menuOf( line ).click();
			for ( const part of [ line, line.getByRole( 'list' ) ] ) {
				const box = await part.boundingBox();
				expect( box.x ).toBeGreaterThanOrEqual( 0 );
				expect( box.x + box.width ).toBeLessThanOrEqual( 390 );
			}
			await page.keyboard.press( 'Escape' );
		}
	} );
} );
