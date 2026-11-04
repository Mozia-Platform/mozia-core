import { expect, test } from '@playwright/test';
import { fixture, inertiaProps, statePath } from './support';

/**
 * The journeys an operator actually performs, driven through the real screens.
 *
 * Every wait here is for a condition — a URL, a response, an element — and never for a
 * duration. A sleep that is long enough today is a flake tomorrow.
 */
const f = fixture();

test.describe('an owner', () => {
    test.use({ storageState: statePath('owner') });

    test('creates an app and lands on it', async ({ page }) => {
        await page.goto('/apps/create');

        const name = `E2E Created ${Date.now()}`;
        await page.getByLabel('App Name').fill(name);

        await Promise.all([
            page.waitForResponse(
                (r) => r.request().method() === 'POST' && r.url().includes('/apps') && r.status() < 400,
            ),
            page.getByRole('button', { name: 'Create App' }).click(),
        ]);

        await expect(page.getByText(name).first()).toBeVisible();
    });

    test('creates a collection and sees it listed', async ({ page }) => {
        await page.goto(`/apps/${f.app.id}/collections`);

        const name = `e2e_made_${Date.now()}`;
        await page.getByRole('button', { name: 'Create Collection' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await page.getByLabel('Collection Name').fill(name);

        await Promise.all([
            page.waitForResponse(
                (r) => r.request().method() === 'POST' && r.status() < 400,
            ),
            page.getByRole('button', { name: 'Create Collection', exact: true }).last().click(),
        ]);

        await expect(page.getByText(name).first()).toBeVisible();
    });

});

test.describe('a record manager', () => {
    test.use({ storageState: statePath('manager') });

    test('creates a record and the server stores it', async ({ page }) => {
        await page.goto(`/apps/${f.app.id}/collections/${f.collection.id}/records`);

        const title = `E2E-MADE-${Date.now()}`;
        await page.getByRole('button', { name: 'Add Record' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await page.getByRole('dialog').getByLabel('title').fill(title);

        await Promise.all([
            page.waitForResponse((r) => r.request().method() === 'POST' && r.status() < 400),
            page.getByRole('button', { name: 'Create Record' }).click(),
        ]);

        // Asserted on what the server sends, not on the row the client painted. The
        // dialog posts to the API and then asks Inertia to reload, which updates the
        // component tree but not `#app[data-page]` -- so this reloads the document
        // before reading the payload, or it would read the props from before the write.
        await page.reload();

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<{ data: Record<string, unknown> }> }).data;

        expect(records.some((r) => r.data.title === title)).toBe(true);
    });

    test('uploads a file and it appears in the list', async ({ page }) => {
        await page.goto(`/apps/${f.app.id}/files`);

        const filename = `e2e-upload-${Date.now()}.txt`;
        await page.locator('input[type="file"]').setInputFiles({
            name: filename,
            mimeType: 'text/plain',
            buffer: Buffer.from('uploaded through the dashboard'),
        });

        await Promise.all([
            page.waitForResponse((r) => r.request().method() === 'POST' && r.status() < 400),
            page.getByRole('button', { name: 'Upload' }).click(),
        ]);

        await expect(page.getByText(filename).first()).toBeVisible();
    });

});

test.describe('a read-only member', () => {
    test.use({ storageState: statePath('reader') });

    test('cannot create a record', async ({ page }) => {
        await page.goto(`/apps/${f.app.id}/collections/${f.collection.id}/records`);

        // The page is reachable, the write is not. Asserted against the API the dialog
        // posts to rather than against whether a button was rendered.
        const response = await page.request.post(
            `/api/apps/${f.app.id}/collections/${f.collection.id}/records`,
            { data: { data: { title: 'should not land' } }, failOnStatusCode: false },
        );

        expect([401, 403]).toContain(response.status());
    });
});
