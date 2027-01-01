import { test, expect } from '../../fixtures';
import { tryCloseTourModal } from '../../utils';

test.describe('Sharing status', () => {
	test.beforeEach(async ({ ropUtils, requestUtils }) => {
		await requestUtils.deleteAllPosts();
		await ropUtils.reset();
		await ropUtils.seedAccount();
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

		await page.getByText('General Settings').click();
		await page.locator('#min_post_age').fill('0');
		await page.getByRole('button', { name: 'Save' }).click();
		await expect(
			sidebar.getByText('Status: Sharing to Accounts')
		).toBeVisible();
		await expect(sidebar.getByText('Next share')).toBeVisible();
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
		await expect(sidebar.getByText('Next share')).toBeVisible();
		await expect(sidebar.getByText('Nothing to Share')).toHaveCount(0);
	});
});
