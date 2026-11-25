import { defineConfig } from 'vitepress';

// GitHub Pages serves a project site from /<repo>/, so the base path has to match or
// every asset 404s. It is configurable rather than hard-coded: set DOCS_BASE at build
// time. Nothing here enables Pages — deployment is a separate, deliberate decision.
const base = process.env.DOCS_BASE ?? '/';

export default defineConfig({
  base,
  lang: 'en-GB',
  title: 'Mozia',
  // The official tagline, used verbatim as the site's title suffix and description.
  titleTemplate: ':title — Mozia',
  description: 'Your Backend. Your Database. Your Hosting. Mozia is an open-source, self-hosted Backend-as-a-Service.',
  cleanUrls: true,
  lastUpdated: true,
  // A broken internal link fails the build instead of shipping a dead page.
  ignoreDeadLinks: false,

  head: [
    ['meta', { name: 'theme-color', content: '#0157FB' }],
    ['meta', { name: 'viewport', content: 'width=device-width, initial-scale=1' }],

    // Brand typefaces (Manrope for UI and prose, JetBrains Mono for code), both
    // SIL OFL, from Bunny Fonts: no npm dependency and no Google request. The
    // theme's system stacks take over if this never loads (see theme/brand.css).
    ['link', { rel: 'preconnect', href: 'https://fonts.bunny.net', crossorigin: '' }],
    ['link', {
      rel: 'stylesheet',
      href: 'https://fonts.bunny.net/css?family=manrope:400,500,600,700,800|jetbrains-mono:400,500&display=swap',
    }],

    // The approved brand assets, from the owner's Design folder. `base` is prepended
    // by hand: these are raw strings, not asset references, so VitePress does not
    // rewrite them for a project-path build.
    ['link', { rel: 'icon', type: 'image/svg+xml', href: `${base}brand/mozia-icon.svg` }],
    ['link', { rel: 'icon', type: 'image/x-icon', href: `${base}favicon.ico` }],
    ['link', { rel: 'apple-touch-icon', href: `${base}apple-touch-icon.png` }],

    // Social preview: the approved wordmark on its own light surface, with the
    // official tagline. Built from Design/LogoWithTextTransparent.png unmodified.
    ['meta', { property: 'og:type', content: 'website' }],
    ['meta', { property: 'og:image', content: `${base}brand/mozia-social.png` }],
    ['meta', { property: 'og:image:width', content: '1200' }],
    ['meta', { property: 'og:image:height', content: '630' }],
    ['meta', { name: 'twitter:image', content: `${base}brand/mozia-social.png` }],
    ['meta', { property: 'og:site_name', content: 'Mozia' }],
    ['meta', { property: 'og:title', content: 'Mozia — Your Backend. Your Database. Your Hosting.' }],
    ['meta', {
      property: 'og:description',
      content: 'Build freely. Deploy on your terms. An open-source, self-hosted Backend-as-a-Service: apps, collections, typed records, auth and file storage on infrastructure you control.',
    }],
    ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
    ['meta', { name: 'twitter:title', content: 'Mozia — Your Backend. Your Database. Your Hosting.' }],
    ['meta', {
      name: 'twitter:description',
      content: 'Build freely. Deploy on your terms. Open-source, self-hosted Backend-as-a-Service.',
    }],
  ],

  themeConfig: {
    // Local index: no hosted search service, no external request, works offline.
    search: { provider: 'local' },

    siteTitle: 'Mozia',
    // The navigation mark is the approved background variant, not the
    // transparent one: at 24px the transparent icon's off-white half
    // disappears into a light navigation bar and the mark reads as half a
    // shape. The hero keeps the transparent vector, where at 320px that
    // half is clearly visible.
    logo: { src: '/brand/mozia-icon-bg.png', alt: '' },

    nav: [
      { text: 'Get Started', link: '/guide/quick-start' },
      { text: 'Documentation', link: '/guide/concepts' },
      { text: 'Frameworks', link: '/frameworks/' },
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
            { text: 'Example: Notes app', link: '/guide/example-app' },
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
            { text: 'Operations', link: '/guide/operations' },
            { text: 'Backup and restore', link: '/guide/backup-restore' },
            { text: 'Security', link: '/guide/security' },
            { text: 'Compatibility', link: '/guide/compatibility' },
            { text: 'Troubleshooting', link: '/guide/troubleshooting' },
          ],
        },
        {
          text: 'Scope',
          items: [
            { text: 'Supported features', link: '/guide/features' },
            { text: 'Known limitations', link: '/guide/limitations' },
          ],
        },
      ],
      '/frameworks/': [
        {
          text: 'Frameworks',
          items: [
            { text: 'Overview', link: '/frameworks/' },
            { text: 'JavaScript and Node', link: '/frameworks/javascript' },
            { text: 'React', link: '/frameworks/react' },
            { text: 'Next.js', link: '/frameworks/nextjs' },
            { text: 'Vue', link: '/frameworks/vue' },
          ],
        },
        {
          text: 'Native SDKs',
          items: [
            { text: 'React Native', link: '/sdks/react-native' },
            { text: 'Flutter', link: '/sdks/flutter' },
            { text: 'iOS', link: '/sdks/ios' },
            { text: 'Android', link: '/sdks/android' },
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
        {
          text: 'Web frameworks',
          items: [
            { text: 'Overview', link: '/frameworks/' },
            { text: 'React', link: '/frameworks/react' },
            { text: 'Next.js', link: '/frameworks/nextjs' },
            { text: 'Vue', link: '/frameworks/vue' },
          ],
        },
      ],
    },

    outline: { level: [2, 3], label: 'On this page' },

    footer: {
      message: 'Your Backend. Your Database. Your Hosting.',
      copyright: '© 2026 Mokhlas Hussein. Mozia Core is licensed under the Apache License, Version 2.0.',
    },

    docFooter: { prev: 'Previous', next: 'Next' },
    darkModeSwitchLabel: 'Theme',
    returnToTopLabel: 'Back to top',
    sidebarMenuLabel: 'Menu',
  },
});
