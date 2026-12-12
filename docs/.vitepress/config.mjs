import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

import { createInertiaUiDocsConfig, createInertiaUiSeoTransform, extractInertiaUiDescription, inertiaUiHead } from '@inertiaui/docs-theme'
import tailwindcss from '@tailwindcss/vite'
import { defineConfig } from 'vitepress'
import llmstxt from 'vitepress-plugin-llms'

import { docsSections } from './sections.mjs'

const sharedConfig = createInertiaUiDocsConfig({
    productSlug: 'laravel-ffmpeg',
    githubLink: 'https://github.com/protonemedia/laravel-ffmpeg',
})
const DOCS_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const SITE_NAME = 'Laravel FFmpeg Documentation'
const SITE_TITLE_SUFFIX = 'Laravel FFmpeg'
const DOCS_PATH = '/open-source-docs/laravel-ffmpeg'
const SITE_URL = `https://protone.media${DOCS_PATH}`
const production = process.env.NODE_ENV === 'production'
const base = production ? `${DOCS_PATH}/` : '/'
const SITE_DESCRIPTION =
    'Encode media, transform audio and video, and publish adaptive streams with Laravel PHP, Laravel Rust, and Laravel Go.'
const OG_IMAGE = `${SITE_URL}/protone-block.png`
const TWITTER_HANDLE = '@pascalbaljet'
const ARTICLE_DEPENDENCIES = 'FFmpeg and FFprobe 9.0+, PHP 8.4+ with Laravel 13.44.1+, Rust 1.99+ with Laravel Rust, or Go 1.27+ with Laravel Go'

// docs-examples/rust and docs-examples/go compile each Rust and Go example
// with its `# ` setup lines. Remove them before the site and the LLM exports read the page.
const hideSetupLines = {
    name: 'hide-setup-lines',
    enforce: 'pre',
    transform(code, id) {
        if (!id.endsWith('.md')) return null
        return code.replace(/^```(?:rust|go)\b.*\n[\s\S]*?^```/gm, (fence) => fence.replace(/^#( .*)?\n/gm, ''))
    },
}

const sectionBySlug = new Map(
    docsSections.flatMap((section) => section.items.map(({ link }) => [link.slice(1), { name: section.name, url: `${SITE_URL}${section.canonicalPath}` }])),
)

const applySeo = createInertiaUiSeoTransform({
    siteName: SITE_NAME,
    siteTitleSuffix: SITE_TITLE_SUFFIX,
    siteUrl: SITE_URL,
    siteBaseUrl: SITE_URL,
    siteDescription: SITE_DESCRIPTION,
    ogImage: OG_IMAGE,
    organization: 'Protone Media',
    organizationUrl: 'https://protone.media',
    articleDependencies: ARTICLE_DEPENDENCIES,
    descriptionForPage(relativePath, fallback) {
        try {
            return extractInertiaUiDescription(fs.readFileSync(path.resolve(DOCS_ROOT, relativePath), 'utf-8'), fallback)
        } catch {
            return fallback
        }
    },
    sectionFor: (slug) => sectionBySlug.get(slug) ?? { name: 'Getting Started', url: `${SITE_URL}/introduction` },
})

export default defineConfig({
    ...sharedConfig,
    base,
    outDir: production ? `./dist${DOCS_PATH}` : './dist',
    title: SITE_NAME,
    titleTemplate: `:title - ${SITE_TITLE_SUFFIX}`,
    description: SITE_DESCRIPTION,
    lastUpdated: true,
    sitemap: {
        hostname: `${SITE_URL}/`,
    },
    head: inertiaUiHead([
        ['link', { rel: 'icon', href: `${base}favicon.ico` }],
        ['link', { rel: 'icon', href: `${base}icon.svg`, type: 'image/svg+xml' }],
        ['link', { rel: 'apple-touch-icon', href: `${base}protone-block.png` }],
        ['meta', { name: 'referrer', content: 'no-referrer' }],
        ['meta', { name: 'application-name', content: SITE_TITLE_SUFFIX }],
        ['meta', { property: 'og:type', content: 'website' }],
        ['meta', { property: 'og:site_name', content: SITE_NAME }],
        ['meta', { property: 'og:image', content: OG_IMAGE }],
        ['meta', { name: 'twitter:card', content: 'summary' }],
        ['meta', { name: 'twitter:site', content: TWITTER_HANDLE }],
        ['meta', { name: 'twitter:image', content: OG_IMAGE }],
    ]).filter(([tag, attrs]) => !(tag === 'script' && attrs.src)), // The private docs do not load external analytics.
    themeConfig: {
        ...sharedConfig.themeConfig,
        logo: { src: '/icon.svg', alt: 'Protone Media' },
        logoLink: `${base}introduction`,
        siteTitle: 'FFmpeg Documentation',
        sidebarMenuLabel: 'Content',

        nav: [
            {
                text: 'Other packages',
                items: [
                    { text: 'FFmpeg for Laravel Rust', link: 'https://github.com/protonemedia/laravel-rust-ffmpeg' },
                    { text: 'FFmpeg for Laravel Go', link: 'https://github.com/protonemedia/laravel-go-ffmpeg' },
                    { text: 'Cross Model Search', link: 'https://github.com/protonemedia/laravel-rust-cross-model-search' },
                    { text: 'XSS Protection', link: 'https://github.com/protonemedia/laravel-rust-xss-protection' },
                ],
            },
            { text: 'Inertia UI', link: 'https://inertiaui.com' },
        ],

        sidebar: docsSections.map(({ name, items }) => ({ text: name, items })),
    },
    transformPageData(page) {
        applySeo(page)
        if (page.relativePath !== 'index.md') return

        // The shared theme supplies its own publisher logo and profile on the home page.
        for (const tag of page.frontmatter.head) {
            if (tag[0] !== 'script' || tag[1].type !== 'application/ld+json') continue
            const entity = JSON.parse(tag[2])
            if (entity['@type'] !== 'Organization') continue
            entity.logo.url = OG_IMAGE
            entity.sameAs = ['https://github.com/protonemedia']
            tag[2] = JSON.stringify(entity)
        }
    },
    vite: {
        plugins: [hideSetupLines, llmstxt(), tailwindcss()],
        resolve: { dedupe: ['vue', '@inertiajs/core', '@inertiajs/vue3'] },
    },
})
