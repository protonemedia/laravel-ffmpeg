import { createInertiaUiTheme } from '@inertiaui/docs-theme'
import { useRoute, withBase } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { h } from 'vue'

import './style.css'
import '@inertiaui/docs-theme/base.css'

const Layout = () =>
    h(DefaultTheme.Layout, null, {
        'layout-top': () =>
            h('div', { class: 'beta-banner', role: 'note' }, [
                h('strong', 'Beta'),
                h('span', 'FFmpeg for Laravel Rust and Laravel Go is in beta.'),
                h('span', { class: 'beta-banner-detail' }, 'Releases before 1.0 may include breaking changes.'),
                h('a', { href: withBase('/installation') }, 'Installation'),
            ]),
    })

export default createInertiaUiTheme(DefaultTheme, {
    codeGroupStorageKey: 'inertiauiFfmpegCodeGroupTab',
    Layout,
    useRoute,
})
