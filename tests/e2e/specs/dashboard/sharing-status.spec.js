import { test, expect } from '../../fixtures';
import { tryCloseTourModal } from '../../utils';

test.describe('Sharing status', () => {
	test.beforeEach(async ({ ropUtils, requestUtils }) => {
		await requestUtils.deleteAllPosts();
		await ropUtils.reset();
		await ropUtils.seedAccount();
	});

	test.afterEach(async ({ page }) => {
		await page.unrouteAll({ behavior: 'ignoreErrors' });
	});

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

	test('says that there is nothing to share when no post matches the settings', async ({
		page,
		admin,
	}) => {
		await startSharing(page, admin);

		const sidebar = page.locator('.sidebar');
		await expect(sidebar.getByText('Status: Nothing to Share')).toBeVisible();
		await expect(
			sidebar.getByText('no post is waiting to be shared')
		).toBeVisible();
		await expect(sidebar.getByText('Next share')).toHaveCount(0);
	});

	test('says that it is sharing when a post is queued', async ({
		page,
		admin,
		requestUtils,
	}) => {
		const lastMonth = new Date(Date.now() - 40 * 24 * 3600 * 1000);
		await requestUtils.createPost({
			title: 'Queued post',
			status: 'publish',
			date_gmt: lastMonth.toISOString(),
		});
		await startSharing(page, admin);

		const sidebar = page.locator('.sidebar');
		await expect(
			sidebar.getByText('Status: Sharing to Accounts')
		).toBeVisible();
		await expect(sidebar.getByText('Nothing to Share')).toHaveCount(0);
	});
});
