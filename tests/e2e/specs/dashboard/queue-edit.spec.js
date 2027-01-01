import { test, expect } from '../../fixtures';
import { tryCloseTourModal } from '../../utils';

/**
 * @typedef {Object} QueueItem
 * @property {number} time
 * @property {number} post_id
 * @property {{time: number, account_id: string, date: string, post_id: number, content: QueueContent}} post_data
 */

/**
 * @typedef {Object} QueueContent
 * @property {string}           content
 * @property {string}           hashtags
 * @property {false}            post_with_image
 * @property {''}               post_image
 * @property {''}               post_url
 * @property {''}               short_url_service
 * @property {{type: ''}}       mimetype
 */

/**
 * @typedef {Object} QueueUpdate
 * @property {string}                               account_id
 * @property {number}                               post_id
 * @property {{text?: string, image?: string|null}} custom_data
 */

/**
 * Queue editing, skipping and the Business plan gate all live in the Pro
 * add-on, so the dashboard runs against a mocked queue API and a rewritten
 * license type. What is asserted is the payload the dashboard sends.
 */
test.describe('Sharing Queue edit', () => {
	/** @type {string} */
	let accountId;

	test.beforeEach(async ({ ropUtils }) => {
		await ropUtils.reset();
		accountId = (await ropUtils.seedAccount()).accountId;
	});

	// The dashboard's cron status fetches can outlive the test.
	test.afterEach(async ({ page }) => {
		await page.unrouteAll({ behavior: 'ignoreErrors' });
	});

	/**
	 * Build a queue entry for the seeded account.
	 *
	 * @param {number} postId   Post ID.
	 * @param {string} content  Card content.
	 * @param {number} time     Scheduled timestamp.
	 * @param {string} hashtags Card hashtags.
	 * @return {QueueItem} Queue entry.
	 */
	const queueItem = (postId, content, time, hashtags = '') => ({
		time,
		post_id: postId,
		post_data: {
			time,
			account_id: accountId,
			date: 'Tomorrow',
			post_id: postId,
			content: {
				content,
				hashtags,
				post_with_image: false,
				post_image: '',
				post_url: '',
				short_url_service: '',
				mimetype: { type: '' },
			},
		},
	});

	/**
	 * Serve the dashboard on a Business plan with a mocked queue API.
	 *
	 * @param {import('@playwright/test').Page} page          Playwright page.
	 * @param {QueueItem[]}                     initialQueue  Queue the API starts with.
	 * @param {number}                          failedUpdates Number of leading updates to abort.
	 * @param {string}                          license       License type of the dashboard.
	 * @return {Promise<QueueUpdate[]>} Every update payload sent, in order.
	 */
	const mockQueueApi = async (
		page,
		initialQueue,
		failedUpdates = 0,
		license = '3'
	) => {
		let queue = initialQueue;
		/** @type {QueueUpdate[]} */
		const updates = [];

		await page.route(
			(url) => url.searchParams.get('page') === 'TweetOldPost',
			async (route) => {
				const response = await route.fetch();
				const body = (await response.text()).replace(
					/"license_type":"-?\d+"/,
					`"license_type":"${license}"`
				);
				await route.fulfill({ response, body });
			}
		);

		await page.route(
			(url) =>
				decodeURIComponent(url.href).includes('tweet-old-post/v8/api'),
			async (route) => {
				const request = route.request();
				const req = new URL(request.url()).searchParams.get('req');

				if (req === 'manage_cron') {
					const response = await route.fetch();
					const json = await response.json();
					json.data = { ...json.data, current_status: true };
					return route.fulfill({ response, json });
				}

				if (req === 'skip_queue_event') {
					const { post_id: postId } = request.postDataJSON();
					queue = queue.filter((item) => item.post_id !== postId);
				} else if (req === 'update_queue_event') {
					const data = request.postDataJSON();
					updates.push(data);
					if (updates.length <= failedUpdates) {
						return route.abort();
					}
					const item = queue.find(
						(entry) => entry.post_id === data.post_id
					);
					if (typeof data.custom_data.text === 'string') {
						item.post_data.content.content = data.custom_data.text;
					}
				} else if (req !== 'get_queue') {
					return route.continue();
				}

				return route.fulfill({ json: { code: '201', data: queue } });
			}
		);

		return updates;
	};

	/**
	 * Open the Sharing Queue tab.
	 *
	 * @param {import('@playwright/test').Page} page  Playwright page.
	 * @param {import('@wordpress/e2e-test-utils-playwright').Admin} admin Admin utils.
	 * @return {Promise<void>}
	 */
	const openQueue = async (page, admin) => {
		await admin.visitAdminPage('/admin.php?page=TweetOldPost');
		await tryCloseTourModal(page);
		await page.getByText('Sharing Queue', { exact: true }).click();
	};

	test('a queued card shows markup in its content as text and its hashtags in bold', async ({
		page,
		admin,
	}) => {
		await mockQueueApi(page, [
			queueItem(101, 'Read <b>x</b> now', 2000000000, '#rop'),
		]);
		await openQueue(page, admin);

		const content = page
			.locator('.tab-view .card')
			.first()
			.locator('p', { hasText: 'Read' });
		await expect(content).toContainText('Read <b>x</b> now');
		await expect(content.locator('b')).toHaveCount(0);
		await expect(content.locator('strong')).toHaveText('#rop');
	});

	test('saving an untouched card after a skip keeps the previous caption off the next post', async ({
		page,
		admin,
	}) => {
		const updates = await mockQueueApi(page, [
			queueItem(101, 'Content of post A', 2000000000),
			queueItem(102, 'Content of post B', 2000003600),
			queueItem(103, 'Content of post C', 2000007200),
		]);
		await openQueue(page, admin);

		const firstCard = page.locator('.tab-view .card').first();
		await expect(firstCard).toContainText('Content of post A');

		await firstCard.getByRole('button', { name: 'Edit' }).click();
		const caption = firstCard.locator('textarea');
		await caption.clear();
		await caption.pressSequentially('Caption for post A');
		await firstCard.getByRole('button', { name: 'Save' }).click();
		await expect(firstCard).toContainText('Caption for post A');

		await firstCard.getByRole('button', { name: 'Skip' }).click();
		await expect(firstCard).toContainText('Content of post B');

		await firstCard.getByRole('button', { name: 'Edit' }).click();
		await firstCard.getByRole('button', { name: 'Save' }).click();

		await expect.poll(() => updates.length).toBe(2);
		expect(updates[0]).toMatchObject({
			post_id: 101,
			custom_data: { text: 'Caption for post A' },
		});
		expect(updates[1].post_id).toBe(102);
		expect(updates[1].custom_data).toEqual({});
		await expect(firstCard).toContainText('Content of post B');
	});

	test('saving an untouched card after a failed save drops the hidden draft', async ({
		page,
		admin,
	}) => {
		const updates = await mockQueueApi(
			page,
			[ queueItem(101, 'Content of post A', 2000000000) ],
			1
		);
		await openQueue(page, admin);

		const firstCard = page.locator('.tab-view .card').first();
		await expect(firstCard).toContainText('Content of post A');

		await firstCard.getByRole('button', { name: 'Edit' }).click();
		const caption = firstCard.locator('textarea');
		await caption.clear();
		await caption.pressSequentially('Draft text');
		await firstCard.getByRole('button', { name: 'Save' }).click();
		await expect.poll(() => updates.length).toBe(1);
		await expect(firstCard).toContainText('Content of post A');

		await firstCard.getByRole('button', { name: 'Edit' }).click();
		await expect(caption).toHaveValue('Content of post A');
		await firstCard.getByRole('button', { name: 'Save' }).click();

		await expect.poll(() => updates.length).toBe(2);
		expect(updates[0].custom_data).toEqual({ text: 'Draft text' });
		expect(updates[1].post_id).toBe(101);
		expect(updates[1].custom_data).toEqual({});
	});

	test('an open editor keeps its draft when a card above it is skipped', async ({
		page,
		admin,
	}) => {
		const updates = await mockQueueApi(page, [
			queueItem(101, 'Content of post A', 2000000000),
			queueItem(102, 'Content of post B', 2000003600),
			queueItem(103, 'Content of post C', 2000007200),
		]);
		await openQueue(page, admin);

		const cards = page.locator('.tab-view .card');
		await expect(cards.nth(1)).toContainText('Content of post B');

		await cards.nth(1).getByRole('button', { name: 'Edit' }).click();
		const caption = cards.nth(1).locator('textarea');
		await caption.clear();
		await caption.pressSequentially('Draft for post B');

		await cards.first().getByRole('button', { name: 'Skip' }).click();
		await expect(cards).toHaveCount(2);

		await expect(cards.first().locator('textarea')).toHaveValue(
			'Draft for post B'
		);
		await cards.first().getByRole('button', { name: 'Save' }).click();

		await expect.poll(() => updates.length).toBe(1);
		expect(updates[0]).toMatchObject({
			post_id: 102,
			custom_data: { text: 'Draft for post B' },
		});
	});

	test('Share now explains a failure and keeps the card, then removes it once shared', async ({
		page,
		admin,
	}) => {
		await mockQueueApi(page, [
			queueItem(101, 'Content of post A', 2000000000),
			queueItem(102, 'Content of post B', 2000003600),
		]);
		/** @type {{account_id: string, post_id: number}[]} */
		const shares = [];
		await page.route(
			(url) => url.searchParams.get('req') === 'share_queue_event',
			async (route) => {
				shares.push(route.request().postDataJSON());
				const shared = shares.length > 1;
				if (shared) {
					await page.route(
						(url) => url.searchParams.get('req') === 'get_queue',
						(queueRoute) =>
							queueRoute.fulfill({
								json: {
									code: '200',
									data: [
										queueItem(
											102,
											'Content of post B',
											2000003600
										),
									],
								},
							})
					);
				}
				await route.fulfill({
					json: {
						code: '200',
						data: {
							shared,
							message: shared
								? 'Shared'
								: 'Could not share this post: try again.',
						},
					},
				});
			}
		);
		await openQueue(page, admin);

		const cards = page.locator('.tab-view .card');
		const firstCard = cards.first();
		const shareNow = firstCard.getByRole('button', { name: 'Share now' });
		await shareNow.click();
		await expect(firstCard.getByRole('status')).toContainText(
			'Could not share this post: try again.'
		);
		await expect(cards).toHaveCount(2);

		await shareNow.click();
		await expect(firstCard.getByRole('status')).toContainText('Shared');
		await expect(shareNow).toBeDisabled();
		await expect(cards).toHaveCount(1);
		await expect(firstCard).toContainText('Content of post B');
		await expect(firstCard.getByRole('status')).toBeEmpty();
		expect(shares).toEqual([
			{ account_id: accountId, post_id: 101 },
			{ account_id: accountId, post_id: 101 },
		]);
	});

	test('Share now is locked without the Business features', async ({
		page,
		admin,
	}) => {
		await mockQueueApi(
			page,
			[queueItem(101, 'Content of post A', 2000000000)],
			0,
			'1'
		);
		await openQueue(page, admin);

		await expect(
			page.getByRole('button', { name: 'Share now' })
		).toBeDisabled();
	});
});
