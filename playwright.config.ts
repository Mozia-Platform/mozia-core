import { defineConfig, devices } from '@playwright/test';
import { integrationBaseUrl } from './tests/E2E/base-url';

/**
 * QA-03 — browser tests against a real Mozia deployment.
 *
 * The application under test is a served Laravel process with built frontend assets,
 * backed by the same disposable PostgreSQL, Redis, S3-compatible storage and Reverb that
 * QA-01 stands up. Nothing here starts the stack; `scripts/e2e.sh` does, so a developer
 * and CI run the same thing.
 *
 * Two shapes of run, selected by project:
 *   smoke    — the journeys a pull request must not break. Fast, required.
 *   full     — everything, including the slower authorization matrix. Nightly.
 *
 * Playwright and its browsers are pinned (package.json names an exact version, and the
 * workflow installs the browser build that version ships with), so a CI run does not
 * silently change what it is testing.
 */

const baseURL = integrationBaseUrl();

export default defineConfig({
    testDir: './tests/E2E',
    // Specs touch a shared database and a shared set of dashboard users, so they run one
    // at a time. Parallelism here would buy seconds and cost determinism.
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    // No retries. A test that passes on the second attempt is a test whose result nobody
    // can read; a flake has to be visible to be fixed.
    retries: 0,
    timeout: 45_000,
    expect: { timeout: 10_000 },
    globalSetup: './tests/E2E/global-setup.ts',
    reporter: process.env.CI
        ? [
              ['list'],
              ['html', { open: 'never', outputFolder: 'storage/e2e/report' }],
              ['json', { outputFile: 'storage/e2e/results.json' }],
          ]
        : [['list']],
    outputDir: 'storage/e2e/artifacts',
    use: {
        baseURL,
        // Everything needed to understand a failure without reproducing it, and nothing
        // on success: traces and video are expensive and a green run needs neither.
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
        actionTimeout: 10_000,
        navigationTimeout: 20_000,
    },
    projects: [
        {
            name: 'smoke',
            use: { ...devices['Desktop Chrome'] },
            testMatch: /.*\.smoke\.spec\.ts/,
        },
        {
            name: 'full',
            use: { ...devices['Desktop Chrome'] },
            testMatch: /.*\.spec\.ts/,
        },
    ],
});
