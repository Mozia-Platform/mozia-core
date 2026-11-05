import { defineConfig } from 'vitepress';

// GitHub Pages serves a project site from /<repo>/, so the base path has to match or
// every asset 404s. It is configurable rather than hard-coded: set DOCS_BASE at build
// time. Nothing here enables Pages — deployment is a separate, deliberate decision.
const base = process.env.DOCS_BASE ?? '/';

export default defineConfig({
  base,
  lang: 'en-GB',
  title: 'Mozia',
  description: 'Self-hostable backend platform: apps, collections, typed records, auth, files.',
  cleanUrls: true,
  lastUpdated: true,
  // A broken internal link fails the build instead of shipping a dead page.
  ignoreDeadLinks: false,

  head: [
    ['meta', { name: 'theme-color', content: '#2d6cdf' }],
    ['meta', { name: 'viewport', content: 'width=device-width, initial-scale=1' }],
  ],

  themeConfig: {
    // Local index: no hosted search service, no external request, works offline.
    search: { provider: 'local' },

    nav: [
      { text: 'Quick Start', link: '/guide/quick-start' },
      { text: 'Guide', link: '/guide/concepts' },
      { text: 'API', link: '/api/' },
      { text: 'SDKs', link: '/sdks/' },
    ],

    sidebar: {
      '/guide/': [
        {
          text: 'Getting started',
          items: [
            { text: 'Quick Start', link: '/guide/quick-start' },
            { text: 'Core concepts', link: '/guide/concepts' },
          ],
        },
        {
          text: 'Using the API',
          items: [
            { text: 'Authentication', link: '/guide/authentication' },
            { text: 'Data', link: '/guide/data' },
            { text: 'Files', link: '/guide/files' },
            { text: 'Realtime', link: '/guide/realtime' },
          ],
        },
        {
          text: 'Running Mozia',
          items: [
            { text: 'Deployment', link: '/guide/deployment' },
            { text: 'Compatibility', link: '/guide/compatibility' },
            { text: 'Troubleshooting', link: '/guide/troubleshooting' },
          ],
        },
      ],
      '/api/': [
        {
          text: 'API reference',
          items: [
            { text: 'Overview', link: '/api/' },
            { text: 'Authentication', link: '/api/authentication' },
            { text: 'Apps', link: '/api/apps' },
            { text: 'Collections', link: '/api/collections' },
            { text: 'Records', link: '/api/records' },
            { text: 'Files', link: '/api/files' },
            { text: 'Keys', link: '/api/keys' },
            { text: 'Errors', link: '/api/errors' },
          ],
        },
      ],
      '/sdks/': [
        {
          text: 'SDKs',
          items: [
            { text: 'Status', link: '/sdks/' },
            { text: 'JavaScript', link: '/sdks/javascript' },
            { text: 'React Native', link: '/sdks/react-native' },
            { text: 'Flutter', link: '/sdks/flutter' },
            { text: 'iOS', link: '/sdks/ios' },
            { text: 'Android', link: '/sdks/android' },
            { text: 'CLI', link: '/sdks/cli' },
          ],
        },
      ],
    },

    outline: { level: [2, 3], label: 'On this page' },
    docFooter: { prev: 'Previous', next: 'Next' },
    darkModeSwitchLabel: 'Theme',
    returnToTopLabel: 'Back to top',
    sidebarMenuLabel: 'Menu',
  },
});
