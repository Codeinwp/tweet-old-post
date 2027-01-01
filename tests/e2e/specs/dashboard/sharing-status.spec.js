import { test, expect } from '../../fixtures';
import { tryCloseTourModal } from '../../utils';

test.describe('Sharing status', () => {
	/**
	 * Send a request to the plugin API.
	 *
	 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request utils.
	 * @param {string} req The API method.
	 * @param {Object} data The request data.
	 * @return {Promise<Object>}
	 */
	const callApi = (requestUtils, req, data) =>
		requestUtils.rest({
			method: 'POST',
			path: '/tweet-old-post/v8/api',
			params: { req },
			data,
		});

	test.beforeEach(async ({ ropUtils, requestUtils }) => {
		await requestUtils.deleteAllPosts();
		await ropUtils.reset();
		await ropUtils.seedAccount();
		// Earlier specs can leave errors in the log, which replace the status, and the first test changes the age.
		await callApi(requestUtils, 'get_log', { force: true });
		await callApi(requestUtils, 'save_general_settings', {
			minimum_post_age: 30,
			selected_post_types: [{ name: 'Posts', value: 'post', selected: true }],
			tracking: false,
		});
	});

	/**
	 * Publish a post some days ago.
	 *
	 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request utils.
	 * @param {number} days The age of the post in days.
	 * @return {Promise<void>}
	 */
	const createPost = async (requestUtils, days) => {
		await requestUtils.createPost({
			title: 'Old post',
			status: 'publish',
			date_gmt: new Date(Date.now() - days * 24 * 3600 * 1000).toISOString(),
		});
	};

	/**
	 * Open the dashboard and start sharing.
	 *
	 * @param {import('@playwright/test').Page} page Playwright page.
	 * @param {import('@wordpress/e2e-test-utils-playwright').Admin} admin Admin utils.
	 * @return {Promise<void>}
	 */
	const startSharing = async (page, admin) => {
		await admin.visitAdminPage('/admin.php?page=TweetOldPost');
		await tryCloseTourModal(page);
		const button = page.locator('#rop_start_stop_btn');
		if ((await button.textContent()).includes('Stop')) {
			await button.click();
			await expect(button).toContainText('Start');
		}
		await button.click();
		await expect(button).toContainText('Stop');
	};

	test('says that there is nothing to share until a post matches the settings', async ({
		page,
		admin,
		requestUtils,
	}) => {
		// The default minimum age is 30 days.
		await createPost(requestUtils, 10);
		await startSharing(page, admin);

		const sidebar = page.locator('.sidebar');
		await expect(sidebar.getByText('Status: Nothing to Share')).toBeVisible();
		await expect(
			sidebar.getByText('no post is waiting to be shared')
		).toBeVisible();
		// The countdown would appear with the next tick of the clock.
		await page.waitForTimeout(2000);
		await expect(sidebar.getByText('Next share')).toHaveCount(0);

		// An answer to the countdown does not say whether there is something to share.
		const answer = page.waitForResponse((response) =>
			response.url().includes('manage_cron')
		);
		await page.evaluate(() => {
			let element = document.querySelector('.sidebar');
			while (!element.__vue__) {
				element = element.parentElement;
			}
			element.__vue__.$store.dispatch('fetchAJAX', { req: 'manage_cron' });
		});
		await (await answer).finished();
		await page.waitForTimeout(1500);
		await expect(sidebar.getByText('Status: Nothing to Share')).toBeVisible();
		await expect(sidebar.getByText('Next share')).toHaveCount(0);

		await page.getByText('General Settings').click();
		const minimumAge = page.locator('#min_post_age');
		await expect(minimumAge).toHaveValue('30');
		await minimumAge.fill('0');
		await page.getByRole('button', { name: 'Save' }).click();
		await expect(
			sidebar.getByText('Status: Sharing to Accounts')
		).toBeVisible();
		await expect(sidebar.getByText('Next share').first()).toBeVisible();
	});

	test('says that it is sharing when a post is queued', async ({
		page,
		admin,
		requestUtils,
	}) => {
		await createPost(requestUtils, 40);
		await startSharing(page, admin);

		const sidebar = page.locator('.sidebar');
		await expect(
			sidebar.getByText('Status: Sharing to Accounts')
		).toBeVisible();
		await expect(sidebar.getByText('Next share').first()).toBeVisible();
		await expect(sidebar.getByText('Nothing to Share')).toHaveCount(0);
	});
});
