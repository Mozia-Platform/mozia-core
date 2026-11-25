import {
    expect,
    test,
    type APIRequestContext,
    type BrowserContext,
    type Page,
} from '@playwright/test';
import { expectForbidden, fixture, inertiaProps, statePath } from './support';

/**
 * API keys P0 — the key lifecycle as an app admin sees it, and what a member without
 * `keys.manage` does not see.
 *
 * Every key value in this file is created by the test and lives only in memory. The
 * assertions that matter are about values: shown once, copied exactly, never sent back
 * by the server afterwards, and refused once retired.
 */

const KEY = /mz_[a-z]+_[A-Za-z0-9]{20,}/g;

async function visibleKeys(page: Page): Promise<string[]> {
    return page.evaluate((source) => {
        const re = new RegExp(source, 'g');
        const found = new Set<string>();
        document.querySelectorAll('input, textarea').forEach((el) => {
            ((el as HTMLInputElement).value.match(re) ?? []).forEach((v) =>
                found.add(v),
            );
        });
        (document.body.innerText.match(re) ?? []).forEach((v) => found.add(v));
        return [...found];
    }, KEY.source);
}

async function authStatus(
    request: APIRequestContext,
    appId: number,
    key: string,
): Promise<number> {
    const res = await request.get(`/api/apps/${appId}/collections`, {
        headers: { 'X-Mozia-App-Key': key, Accept: 'application/json' },
    });
    return res.status();
}

async function openKeys(page: Page, appId: number): Promise<void> {
    await page.goto(`/apps/${appId}/settings`);
    // The tab list is role="tab" with the brand redesign and plain buttons without it.
    await page
        .getByRole('tab', { name: /Security/ })
        .or(page.getByRole('button', { name: /Security/ }))
        .first()
        .click();
}

async function generate(
    page: Page,
    type: string,
    name: string,
): Promise<string> {
    await page
        .getByRole('button', { name: /^Generate( new)? key$/i })
        .first()
        .click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('combobox').first().click();
    await page.getByRole('option', { name: type }).click();
    await dialog.getByLabel(/^Name/).fill(name);
    await dialog.getByRole('button', { name: /^Generate/ }).click();
    await expect(
        page.getByRole('button', { name: /stored this key/i }).first(),
    ).toBeVisible();
    const values = await visibleKeys(page);
    expect(values).toHaveLength(1);
    return values[0];
}

async function dismissPanel(page: Page): Promise<void> {
    await page
        .getByRole('button', { name: /stored this key/i })
        .first()
        .click();
    await expect(
        page.getByRole('button', { name: /stored this key/i }),
    ).toHaveCount(0);
}

function keyRow(page: Page, name: string) {
    return page
        .locator('li, article, div')
        .filter({ has: page.getByText(name, { exact: true }) })
        .filter({ has: page.getByRole('button', { name: /Rotate/ }) })
        .last();
}

test.describe('an app admin managing keys', () => {
    test.use({ storageState: statePath('owner') });

    let context: BrowserContext;

    test.beforeEach(async ({ context: ctx }) => {
        context = ctx;
        await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    });

    test('creating an app shows its default client key exactly once', async ({
        page,
    }) => {
        const name = `E2E Keys ${Date.now()}`;
        await page.goto('/apps/create');
        await page.getByLabel('App name').fill(name);
        await page.getByRole('button', { name: 'Create app' }).click();
        await expect(page.getByText(`${name} is ready`)).toBeVisible();

        const values = await visibleKeys(page);
        expect(values).toHaveLength(1);
        expect(values[0]).toMatch(/^mz_client_/);

        const example = (await page.locator('pre, code').allInnerTexts()).join(
            '\n',
        );
        expect(example).toContain(values[0]);
        expect(example).not.toMatch(/mz_(rest|master|file|wh)_/);

        await dismissPanel(page);
        expect(await visibleKeys(page)).toHaveLength(0);

        const href = await page
            .getByRole('link', { name: /Open app/i })
            .first()
            .getAttribute('href');
        const appId = Number(href?.match(/\/apps\/(\d+)/)?.[1]);
        await openKeys(page, appId);
        expect(await page.content()).not.toContain(values[0]);
        await expect(
            page.getByText('No active server keys', { exact: false }),
        ).toBeVisible();
    });

    test('a named key is shown once, copied exactly and listed by its fingerprint', async ({
        page,
    }) => {
        const { app } = fixture();
        await openKeys(page, app.id);
        const name = `E2E server ${Date.now()}`;
        const value = await generate(page, 'REST API Key', name);

        await page.getByRole('button', { name: /^Copy/ }).first().click();
        await expect(
            page.getByText('Copied', { exact: false }).first(),
        ).toBeVisible();
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
            value,
        );

        await dismissPanel(page);
        await expect(page.getByText(name, { exact: true })).toBeVisible();
        await expect(
            page.getByText(`mz_rest_…${value.slice(-4)}`),
        ).toBeVisible();
        expect(await authStatus(page.request, app.id, value)).toBe(200);
    });

    test('two keys of the same type stay distinct', async ({ page }) => {
        const { app } = fixture();
        await openKeys(page, app.id);
        const stamp = Date.now();
        const a = await generate(page, 'REST API Key', `E2E pair A ${stamp}`);
        await dismissPanel(page);
        const b = await generate(page, 'REST API Key', `E2E pair B ${stamp}`);
        await dismissPanel(page);

        expect(a).not.toBe(b);
        await expect(page.getByText(`mz_rest_…${a.slice(-4)}`)).toBeVisible();
        await expect(page.getByText(`mz_rest_…${b.slice(-4)}`)).toBeVisible();
        expect(await authStatus(page.request, app.id, a)).toBe(200);
        expect(await authStatus(page.request, app.id, b)).toBe(200);
    });

    test('rotating shows the replacement once and retires the old key; a stale rotate is refused', async ({
        page,
    }) => {
        const { app } = fixture();
        await openKeys(page, app.id);
        const name = `E2E rotate ${Date.now()}`;
        const old = await generate(page, 'REST API Key', name);
        await dismissPanel(page);

        const stale = await context.newPage();
        await openKeys(stale, app.id);

        await keyRow(page, name)
            .getByRole('button', { name: /Rotate/ })
            .click();
        await expect(page.getByRole('dialog')).toContainText(old.slice(-4));
        await page
            .getByRole('dialog')
            .getByRole('button', { name: /^Rotate/ })
            .click();
        await expect(
            page.getByRole('button', { name: /stored this key/i }).first(),
        ).toBeVisible();
        const replacement = (await visibleKeys(page))[0];
        expect(replacement).toMatch(/^mz_rest_/);
        expect(replacement).not.toBe(old);
        expect(await authStatus(page.request, app.id, old)).toBe(401);
        expect(await authStatus(page.request, app.id, replacement)).toBe(200);
        await dismissPanel(page);

        await keyRow(stale, name)
            .getByRole('button', { name: /Rotate/ })
            .click();
        await stale
            .getByRole('dialog')
            .getByRole('button', { name: /^Rotate/ })
            .click();
        await expect(stale.getByRole('dialog')).toContainText(
            /already been revoked|wasn.t rotated/i,
        );
        expect(await visibleKeys(stale)).toHaveLength(0);
        await stale.close();
    });

    test('revoking a server key needs its name typed, then the key is refused', async ({
        page,
    }) => {
        const { app } = fixture();
        await openKeys(page, app.id);
        const name = `E2E revoke ${Date.now()}`;
        const value = await generate(page, 'REST API Key', name);
        await dismissPanel(page);

        await keyRow(page, name)
            .getByRole('button', { name: /Revoke/ })
            .click();
        const dialog = page.getByRole('dialog');
        const confirm = dialog.getByRole('button', { name: /^Revoke/ });
        await expect(confirm).toBeDisabled();
        await dialog.getByRole('textbox').fill(name);
        await confirm.click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        expect(await authStatus(page.request, app.id, value)).toBe(401);
    });

    test('a failed copy says so and never claims success', async ({
        browser,
    }) => {
        const { app } = fixture();
        const ctx = await browser.newContext({
            storageState: statePath('owner'),
        });
        await ctx.addInitScript(() => {
            Object.defineProperty(navigator, 'clipboard', {
                value: {
                    writeText: () => Promise.reject(new Error('denied')),
                    readText: () => Promise.reject(new Error('denied')),
                },
            });
        });
        const page = await ctx.newPage();
        await openKeys(page, app.id);
        await generate(
            page,
            'JavaScript Key',
            `E2E copy failure ${Date.now()}`,
        );
        await page.getByRole('button', { name: /^Copy/ }).first().click();
        await expect(page.getByText(/Copy failed/i).first()).toBeVisible();
        await expect(page.getByText(/^Copied$/)).toHaveCount(0);
        await dismissPanel(page);
        await ctx.close();
    });
});

test.describe('a member without keys.manage', () => {
    test.use({ storageState: statePath('manager') });

    test('sees a no-access notice, no key data and no key actions', async ({
        page,
    }) => {
        const { app } = fixture();
        await openKeys(page, app.id);
        await expect(
            page.getByText(
                /don.t have permission to view or manage this app.s keys/i,
            ),
        ).toBeVisible();
        await expect(
            page.getByRole('button', {
                name: /Generate( new)? key|Rotate|Revoke/i,
            }),
        ).toHaveCount(0);

        const props = await inertiaProps(page);
        expect(
            (props.can as { manageKeys?: boolean } | undefined)?.manageKeys,
        ).toBe(false);
        const keys = props.keys as { data?: unknown[] } | unknown[] | undefined;
        const rows = Array.isArray(keys) ? keys : (keys?.data ?? []);
        expect(rows).toHaveLength(0);
        expect(await page.content()).not.toMatch(/mz_[a-z]+_…/);
    });

    test('is refused by the key-management API', async ({ page }) => {
        const { app } = fixture();
        await page.goto(`/apps/${app.id}/settings`);
        const xsrf = decodeURIComponent(
            (await page.context().cookies()).find(
                (c) => c.name === 'XSRF-TOKEN',
            )?.value ?? '',
        );
        // Sanctum treats a cookie request as first-party only with an Origin/Referer header.
        const headers = {
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf,
            Origin: new URL(page.url()).origin,
            Referer: page.url(),
        };
        expect(
            (
                await page.request.get(`/api/apps/${app.id}/keys`, { headers })
            ).status(),
        ).toBe(403);
        expect(
            (
                await page.request.post(`/api/apps/${app.id}/keys`, {
                    headers,
                    data: { key_type: 'rest_api_key', name: 'nope' },
                })
            ).status(),
        ).toBe(403);
    });
});

test.describe('a member of another app', () => {
    test.use({ storageState: statePath('outsider') });

    test('cannot open the settings of an app they do not belong to', async ({
        page,
    }) => {
        const { app } = fixture();
        await expectForbidden(page, `/apps/${app.id}/settings`);
    });
});
