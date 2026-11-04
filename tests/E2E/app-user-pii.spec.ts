import { expect, test } from '@playwright/test';
import { documentHtml, expectForbidden, fixture, inertiaProps, statePath } from './support';

/**
 * AUTH-04 in a browser.
 *
 * The roster pages served every end user's name and address to any member of the app.
 * As with DATA-02, the assertions read the serialized Inertia payload and the raw
 * document: a table that declines to render a column is not an access control.
 */
const f = fixture();

test.describe('a member without app_users.read', () => {
    test.use({ storageState: statePath('reader') });

    test('cannot open the app user roster', async ({ page }) => {
        await expectForbidden(page, `/apps/${f.app.id}/users`);
    });

    test('receives no end-user personal data anywhere in the document', async ({ page }) => {
        await page.goto(`/apps/${f.app.id}/users`);

        const html = await documentHtml(page);

        expect(html).not.toContain(f.app_user.email);
        expect(html).not.toContain(f.app_user.name);
    });

    test('cannot open the push page either', async ({ page }) => {
        // Reaching push is about installations, which this role does not hold.
        await expectForbidden(page, `/apps/${f.app.id}/push`);
    });
});

test.describe('a member holding app_users.read', () => {
    test.use({ storageState: statePath('support') });

    test('sees the roster, with addresses, in the Inertia payload', async ({ page }) => {
        const response = await page.goto(`/apps/${f.app.id}/users`);
        expect(response!.status()).toBe(200);

        const props = await inertiaProps(page);
        const rows = (props.appUsers as { data: Array<{ id: number; email: string }> }).data;

        expect(rows.map((r) => r.id)).toContain(f.app_user.id);
        expect(rows.find((r) => r.id === f.app_user.id)!.email).toBe(f.app_user.email);
    });
});

test.describe('the app owner', () => {
    test.use({ storageState: statePath('owner') });

    test('still sees the roster', async ({ page }) => {
        const response = await page.goto(`/apps/${f.app.id}/users`);

        expect(response!.status()).toBe(200);
        expect(await documentHtml(page)).toContain(f.app_user.email);
    });
});

test.describe('a member of another app', () => {
    test.use({ storageState: statePath('outsider') });

    test('cannot reach this app’s roster', async ({ page }) => {
        await expectForbidden(page, `/apps/${f.app.id}/users`);
        expect(await documentHtml(page)).not.toContain(f.app_user.email);
    });
});
