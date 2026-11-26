import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { chromium } from '@playwright/test';
import { integrationBaseUrl } from './base-url';

/**
 * Provision the world the browser suite tests, and sign each role in once.
 *
 * Fixtures are made by an artisan command rather than through the UI, deliberately: a
 * member who is supposed to have no permissions cannot be created through screens that
 * require permissions, and a test that builds its own preconditions through the feature
 * it is testing proves nothing when that feature is broken. The command refuses to run
 * outside the integration environment and against a database that does not look
 * disposable; this file relies on that guard rather than re-implementing it.
 *
 * The sign-ins happen here, once per role, because the dashboard login limiter allows
 * five attempts per minute per email and IP. A suite that logs in per test walks into
 * that limiter and starts failing on timing — which is exactly what the first full run
 * did, and exactly the kind of flake that gets "fixed" with a retry instead of
 * understood. Specs reuse the saved cookie jar; the two tests that are *about* the login
 * form still drive it for real.
 */
export const FIXTURE_PATH = resolve('storage/e2e/fixture.json');
export const ROLES = [
    'owner',
    'manager',
    'reader',
    'nobody',
    'outsider',
    'support',
] as const;
export type Role = (typeof ROLES)[number];

export function statePath(role: Role): string {
    return resolve(`storage/e2e/state-${role}.json`);
}

export default async function globalSetup(): Promise<void> {
    const output = execFileSync(
        'php',
        ['artisan', '--env=integration', 'mozia:e2e-fixture', '--json'],
        {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        },
    );

    const start = output.indexOf('{');

    if (start === -1) {
        throw new Error(
            `mozia:e2e-fixture produced no JSON. Output was:\n${output}`,
        );
    }

    const fixture = JSON.parse(output.slice(start)) as {
        password: string;
        users: Record<Role, string>;
    };

    mkdirSync(dirname(FIXTURE_PATH), { recursive: true });
    writeFileSync(FIXTURE_PATH, JSON.stringify(fixture, null, 2));

    const baseURL = integrationBaseUrl();
    const browser = await chromium.launch();

    try {
        for (const role of ROLES) {
            const context = await browser.newContext({ baseURL });
            const page = await context.newPage();

            await page.goto('/login');
            await page.getByLabel('Email address').fill(fixture.users[role]);
            await page
                .getByLabel('Password', { exact: true })
                .fill(fixture.password);

            await Promise.all([
                page.waitForURL((url) => !url.pathname.startsWith('/login'), {
                    timeout: 20_000,
                }),
                page.getByRole('button', { name: 'Log in' }).click(),
            ]);

            await context.storageState({ path: statePath(role) });
            await context.close();
        }
    } finally {
        await browser.close();
    }
}
