import { expect, test, type APIRequestContext } from '@playwright/test';
import { expectForbidden, fixture, statePath } from './support';

/**
 * "Sign out everywhere" for an app user: an admin ends every session the user holds in
 * this app at once. Sessions are independent of app keys (no key is needed to sign in),
 * so this — not key revocation — is how an admin cuts a user off. The user can sign in
 * again afterwards; disabling users is not part of this release.
 */

async function signIn(request: APIRequestContext): Promise<string> {
    const { app, app_user, password } = fixture();
    const res = await request.post(`/api/apps/${app.id}/auth/login`, {
        headers: { Accept: 'application/json' },
        data: { email: app_user.email, password },
    });
    expect(res.status()).toBe(200);
    return (await res.json()).data.session_token as string;
}

async function meStatus(
    request: APIRequestContext,
    token: string,
): Promise<number> {
    const { app } = fixture();
    const res = await request.get(`/api/apps/${app.id}/auth/me`, {
        headers: { Accept: 'application/json', 'X-Mozia-Session-Token': token },
    });
    return res.status();
}

test.describe('an app admin', () => {
    test.use({ storageState: statePath('owner') });

    test('signs an app user out of every session; old tokens are refused and the user can sign in again', async ({
        page,
    }) => {
        const { app, app_user } = fixture();
        const first = await signIn(page.request);
        const second = await signIn(page.request);
        expect(await meStatus(page.request, first)).toBe(200);
        expect(await meStatus(page.request, second)).toBe(200);

        await page.goto(`/apps/${app.id}/users`);
        await page
            .getByRole('button', { name: new RegExp(`Sign .*out everywhere`) })
            .filter({ hasText: 'Sign out everywhere' })
            .first()
            .click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toContainText(app_user.name);
        await dialog
            .getByRole('button', { name: /Sign out everywhere/ })
            .click();
        await expect(
            page.getByText(new RegExp(`Signed .* out of \\d+ sessions?\\.`)),
        ).toBeVisible();

        expect(await meStatus(page.request, first)).toBe(401);
        expect(await meStatus(page.request, second)).toBe(401);

        const again = await signIn(page.request);
        expect(await meStatus(page.request, again)).toBe(200);
    });

    test('a user with no sessions gets a clear message, not an error', async ({
        page,
    }) => {
        const { app } = fixture();
        await page.goto(`/apps/${app.id}/users`);
        const button = page
            .getByRole('button', { name: /out everywhere/ })
            .first();
        await button.click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: /Sign out everywhere/ })
            .click();
        await expect(
            page.getByText(/out of \d+ sessions?\.|had no sessions to end\./),
        ).toBeVisible();
        await button.click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: /Sign out everywhere/ })
            .click();
        await expect(page.getByText(/had no sessions to end\./)).toBeVisible();
    });
});

test.describe('a member who may read app users but not revoke sessions', () => {
    test.use({ storageState: statePath('support') });

    test('sees the users but no sign-out action, and the API refuses it', async ({
        page,
    }) => {
        const { app, app_user } = fixture();
        await page.goto(`/apps/${app.id}/users`);
        await expect(page.getByText(app_user.email).first()).toBeVisible();
        await expect(
            page.getByRole('button', { name: /out everywhere/ }),
        ).toHaveCount(0);

        const xsrf = decodeURIComponent(
            (await page.context().cookies()).find(
                (c) => c.name === 'XSRF-TOKEN',
            )?.value ?? '',
        );
        const res = await page.request.post(
            `/api/apps/${app.id}/app-users/${app_user.id}/sessions/revoke`,
            {
                // Sanctum treats a cookie request as first-party only with an Origin/Referer header.
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrf,
                    Origin: new URL(page.url()).origin,
                    Referer: page.url(),
                },
            },
        );
        expect(res.status()).toBe(403);
    });
});

test.describe('a member of another app', () => {
    test.use({ storageState: statePath('outsider') });

    test('cannot reach the users page or sign anyone out', async ({ page }) => {
        const { app, app_user } = fixture();
        await expectForbidden(page, `/apps/${app.id}/users`);
        const xsrf = decodeURIComponent(
            (await page.context().cookies()).find(
                (c) => c.name === 'XSRF-TOKEN',
            )?.value ?? '',
        );
        const res = await page.request.post(
            `/api/apps/${app.id}/app-users/${app_user.id}/sessions/revoke`,
            {
                // Sanctum treats a cookie request as first-party only with an Origin/Referer header.
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrf,
                    Origin: new URL(page.url()).origin,
                    Referer: page.url(),
                },
            },
        );
        expect(res.status()).toBe(403);
    });
});
