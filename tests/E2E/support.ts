import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, type Page } from '@playwright/test';
import { statePath, type Role } from './global-setup';

export type { Role };
export { statePath };

export interface Fixture {
    password: string;
    users: Record<Role, string>;
    app: { id: number; name: string; slug: string };
    neighbour: { id: number; collection_id: number };
    collection: { id: number; name: string };
    records: { visible: number; redacted: number; hidden_value: string };
    app_user: { id: number; name: string; email: string };
}

export function fixture(): Fixture {
    return JSON.parse(readFileSync(resolve('storage/e2e/fixture.json'), 'utf8')) as Fixture;
}

/**
 * Sign in through the real login form.
 *
 * Only for the tests that are about logging in. Everything else reuses the cookie jar
 * global setup saved, so the suite does not spend the login limiter's five attempts a
 * minute on setup.
 */
export async function login(page: Page, email: string, password: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);

    await Promise.all([
        page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 }),
        page.getByRole('button', { name: 'Log in' }).click(),
    ]);
}

/**
 * The serialized Inertia page payload — what the server actually sent.
 *
 * Asserting on the DOM proves a component chose not to paint something. DATA-02 is about
 * what crosses the wire, so every confidentiality assertion in this suite reads this.
 *
 * `data-page` is written by the server on a full page load, and Inertia's client-side
 * visits do not rewrite it. Anything asserting on props *after* a client-side mutation
 * has to reload first, or it reads the payload from before the change.
 */
export async function inertiaProps(page: Page): Promise<Record<string, unknown>> {
    const raw = await page.locator('#app').getAttribute('data-page');

    if (!raw) {
        throw new Error('No Inertia payload on this page (no #app[data-page]).');
    }

    return (JSON.parse(raw) as { props: Record<string, unknown> }).props;
}

/** The raw document, for "this string must not appear anywhere" assertions. */
export async function documentHtml(page: Page): Promise<string> {
    return page.content();
}

export async function expectForbidden(page: Page, path: string): Promise<void> {
    const response = await page.goto(path);

    expect(response, `no response for ${path}`).not.toBeNull();
    expect(response!.status(), `expected ${path} to be refused`).toBe(403);
}
