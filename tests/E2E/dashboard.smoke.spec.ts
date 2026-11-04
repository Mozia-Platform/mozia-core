import { expect, test } from '@playwright/test';
import { fixture, inertiaProps, login, statePath } from './support';

/**
 * The journeys a pull request must not break.
 *
 * Deliberately small and fast: sign in, reach an app, reach its collections, reach its
 * records, and confirm the server actually sent the data rather than the page merely
 * rendering. Everything slower lives in the nightly suite.
 */
const f = fixture();

test.describe('dashboard smoke — the login form itself', () => {

    test('a dashboard user signs in and lands on the dashboard', async ({ page }) => {
        await login(page, f.users.owner, f.password);

        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    });

    test('a wrong password is refused and no session is issued', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Email address').fill(f.users.owner);
        await page.getByLabel('Password', { exact: true }).fill('not-the-password');
        await page.getByRole('button', { name: 'Log in' }).click();

        // Stays on the form, and the protected page is still out of reach.
        await expect(page).toHaveURL(/\/login/);
        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login/);
    });

    test('an unauthenticated visitor cannot reach the dashboard', async ({ page }) => {
        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login/);
    });

    test('the session survives a reload and ends when the cookie is dropped', async ({ page }) => {
        await login(page, f.users.owner, f.password);

        await page.reload();
        await expect(page).toHaveURL(/\/dashboard$/);

        await page.context().clearCookies();
        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login/);
    });
});

test.describe('dashboard smoke — a signed-in owner', () => {
    test.use({ storageState: statePath('owner') });

    test('the app list shows the owner their app', async ({ page }) => {
        await page.goto('/apps');

        await expect(page.getByText(f.app.name)).toBeVisible();
    });

    test('the records page serves record data in its Inertia payload', async ({ page }) => {
        await page.goto(`/apps/${f.app.id}/collections/${f.collection.id}/records`);

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<{ id: number }> }).data;

        expect(records.map((r) => r.id)).toContain(f.records.visible);
    });
});
