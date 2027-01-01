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
					Object.assign( json.data, { page: { service: 'facebook', user: 'Demo Page' }, insta: { service: 'facebook', user: 'demo.site' }, long: { service: 'facebook', user: 'The Very Long Name Of A Page With_A_Word_That_Does_Not_End_Anywhere_Soon' } } );
					return route.fulfill( { response, json } );
				}
				if ( req === 'get_authenticated_services' ) {
					const response = await route.fetch();
					const json = await response.json();
					json.data.facebook_1 = { service: 'facebook', available_accounts: { insta: { service: 'facebook', account_type: 'instagram_account', user: 'demo.site', account: 'demo.site' } } };
					return route.fulfill( { response, json } );
				}
				if ( req === 'update_queue_event' ) {
					const change = route.request().postDataJSON();
					changes.push( { req, ...change } );
					await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
					queue = queue.map( ( item ) => item.post_id === change.post_id && item.post_data.account_id === change.account_id
						? { ...item, post_data: { ...item.post_data, content: { ...item.post_data.content, content: change.custom_data.text } } }
						: item );
				} else if ( req.endsWith( '_queue_event' ) ) {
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

	const edit = async ( page, line, text ) => {
		await menuOf( line ).click();
		await line.getByRole( 'button', { name: 'Edit this share' } ).click();
		await line.getByLabel( 'Content' ).fill( text );
	};
	const saved = ( page ) => page.waitForResponse( ( response ) => response.url().includes( 'req=update_queue_event' ) );

	test( 'saving changes only the chosen account, and leaves the editor beside it alone', async ( { page, admin } ) => {
		const changes = await openQueue( page, admin, [ entry( 0, 1 ), entry( 0, 1, 'page' ), entry( 0, 2, 'insta' ) ] );
		const lines = page.locator( '.rop-queue-line' );
		await edit( page, lines.first(), 'New text' );
		const response = saved( page );
		await lines.first().getByRole( 'button', { name: 'Save' } ).click();
		await edit( page, lines.nth( 2 ), 'My draft' );
		await response;

		await expect( lines.first().locator( '.rop-queue-content' ) ).toContainText( 'New text' );
		await expect( lines.nth( 1 ).locator( '.rop-queue-content' ) ).toContainText( 'Post 1' );
		await expect( lines.nth( 2 ).getByLabel( 'Content' ) ).toBeFocused();
		await expect( lines.nth( 2 ).getByLabel( 'Content' ) ).toHaveValue( 'My draft' );
		expect( changes ).toEqual( [ { req: 'update_queue_event', account_id: accountId, post_id: 1, custom_data: { text: 'New text' } } ] );
	} );

	test( 'an editor that is canceled while it is saved stays closed, and a new draft stays open', async ( { page, admin } ) => {
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await openQueue( page, admin, [ entry( 0, 1 ) ] );
		const line = page.locator( '.rop-queue-line' );
		for ( const isOpenedAgain of [ false, true ] ) {
			await edit( page, line, 'Saved ' + isOpenedAgain );
			const response = saved( page );
			await line.getByRole( 'button', { name: 'Save' } ).click();
			await line.getByRole( 'button', { name: 'Cancel' } ).click();
			if ( isOpenedAgain ) {
				await edit( page, line, 'Second draft' );
			}
			await response;
			await expect( line.locator( '.fa-spinner' ) ).toHaveCount( 0 );
			if ( isOpenedAgain ) {
				await expect( line.getByLabel( 'Content' ) ).toHaveValue( 'Second draft' );
			} else {
				await expect( line.locator( '.rop-queue-content' ) ).toContainText( 'Saved false' );
			}
		}
		expect( errors ).toEqual( [] );
	} );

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
		const lineHeight = await line.locator( '.rop-queue-content' ).evaluate( ( text ) => parseFloat( window.getComputedStyle( text ).lineHeight ) );
		expect( Math.round( short / lineHeight ) ).toBe( 2 );
		await line.getByRole( 'button', { name: 'Show all' } ).click();
		await expect( line.getByRole( 'button', { name: 'Show less' } ) ).toBeVisible();
		expect( await height() ).toBeGreaterThan( short * 2 );
		await line.getByRole( 'button', { name: 'Show less' } ).click();
		expect( await height() ).toBe( short );
		await expect( page.getByRole( 'button', { name: 'Show all' } ) ).toHaveCount( 1 );
	} );

	test( 'a text that gets less room offers "Show all", also when the window stays the same', async ( { page, admin } ) => {
		await openQueue( page, admin, [ entry( 0, 1, '', { content: 'Some words for this. '.repeat( 5 ) } ) ] );
		const showAll = page.getByRole( 'button', { name: 'Show all' } );
		await expect( showAll ).toHaveCount( 0 );
		await page.locator( '#rop_core' ).evaluate( ( dashboard ) => ( dashboard.style.width = '500px' ) );
		await expect( showAll ).toBeVisible();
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

	test.describe( 'on a phone', () => {
		test.use( { hasTouch: true, viewport: { width: 390, height: 800 } } );

		test( 'fits a narrow screen', async ( { page, admin } ) => {
			await openQueue( page, admin, [ entry( 0, 1, '', { content: 'x'.repeat( 300 ) } ), entry( 0, 2, 'long' ) ] );
			for ( const line of await page.locator( '.rop-queue-line' ).all() ) {
				await menuOf( line ).tap();
				for ( const part of [ line, line.getByRole( 'list' ) ] ) {
					const box = await part.boundingBox();
					expect( box.x ).toBeGreaterThanOrEqual( 0 );
					expect( box.x + box.width ).toBeLessThanOrEqual( 390 );
				}
				await page.keyboard.press( 'Escape' );
			}
		} );
	} );
} );
