import js from '@eslint/js';
import prettier from 'eslint-config-prettier/flat';
import importPlugin from 'eslint-plugin-import';
import react from 'eslint-plugin-react';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import typescript from 'typescript-eslint';

/** @type {import('eslint').Linter.Config[]} */
export default [
    js.configs.recommended,
    reactHooks.configs.flat.recommended,
    ...typescript.configs.recommended,
    {
        ...react.configs.flat.recommended,
        ...react.configs.flat['jsx-runtime'], // Required for React 17+
        languageOptions: {
            globals: {
                ...globals.browser,
            },
        },
        rules: {
            'react/react-in-jsx-scope': 'off',
            'react/prop-types': 'off',
            'react/no-unescaped-entities': 'off',
        },
        settings: {
            react: {
                version: 'detect',
            },
        },
    },
    {
        ...importPlugin.flatConfigs.recommended,
        settings: {
            'import/resolver': {
                typescript: true,
                node: true,
            },
        },
        rules: {
            'import/order': [
                'error',
                {
                    groups: ['builtin', 'external', 'internal', 'parent', 'sibling', 'index'],
                    alphabetize: {
                        order: 'asc',
                        caseInsensitive: true,
                    },
                },
            ],
        },
    },
    {
        ...importPlugin.flatConfigs.typescript,
        files: ['**/*.{ts,tsx}'],
        rules: {
            // Destructuring-to-omit is used deliberately (e.g. `{ localId: _localId, ...field }`).
            '@typescript-eslint/no-unused-vars': [
                'error',
                {
                    argsIgnorePattern: '^_',
                    varsIgnorePattern: '^_',
                    caughtErrorsIgnorePattern: '^_',
                    ignoreRestSiblings: true,
                },
            ],
            '@typescript-eslint/consistent-type-imports': [
                'error',
                {
                    prefer: 'type-imports',
                    fixStyle: 'separate-type-imports',
                },
            ],
        },
    },
    {
        // The QA-01 WebSocket probe and the QA-02 SDK driver are Node scripts, not
        // browser code: they read argv and set an exit status, which the browser globals
        // do not cover.
        files: ['tests/Integration/**/*.mjs', 'tests/IntegrationSdk/**/*.mjs'],
        languageOptions: {
            globals: {
                ...globals.node,
            },
        },
    },
    {
        // REL-14 release-qualification client (G13): a CommonJS Node script run by
        // scripts/qualification/g13-realtime.sh, which hands it pusher-js by path.
        files: ['scripts/qualification/**/*.cjs'],
        languageOptions: {
            sourceType: 'commonjs',
            globals: {
                ...globals.node,
            },
        },
        rules: {
            '@typescript-eslint/no-require-imports': 'off',
        },
    },
    {
        ignores: [
            'vendor',
            'node_modules',
            'public',
            // Runtime artifacts, including the SDK bundles QA-02 builds from source.
            // Linting generated output reports on somebody else's code style.
            'storage',
            // QA-03 browser tests. `@playwright/test` is installed at run time rather
            // than declared in package.json, so
            // import resolution here would fail for every job that does not run them.
            // Playwright type-checks these specs itself when it runs them.
            'tests/E2E',
            'playwright.config.ts',
            'bootstrap/ssr',
            'tailwind.config.js',
            'vite.config.ts',
            'vite-module-loader.js',
            // Wayfinder output: generated at build time and gitignored.
            'resources/js/actions',
            'resources/js/routes',
            'resources/js/wayfinder',
            // The documentation site is a separate package with its own
            // dependencies and its own Node build config, so it is linted by its
            // own toolchain rather than by the dashboard's browser-globals rules.
            'docs-site',
            // The OSS Functions Runtime sandbox bootstrap runs under DENO (Deno.* globals),
            // not the browser/Node dashboard — it is not dashboard TS and has its own semantics.
            'resources/functions-runtime',
        ],
    },
    prettier, // Turn off all rules that might conflict with Prettier
];
