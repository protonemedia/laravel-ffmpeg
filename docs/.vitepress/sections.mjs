export const docsSections = [
    {
        name: 'Getting Started',
        canonicalPath: '/introduction',
        items: [
            { text: 'Introduction', link: '/introduction' },
            { text: 'Installation', link: '/installation' },
            { text: 'Laravel PHP, Rust, and Go', link: '/php-rust-and-go' },
        ],
    },
    {
        name: 'Working With Media',
        canonicalPath: '/working-with-media/encode-and-copy',
        items: [
            { text: 'Encoding and Copying', link: '/working-with-media/encode-and-copy' },
            { text: 'Opening and Probing Media', link: '/working-with-media/inputs-and-probing' },
            { text: 'Selecting Tracks and Metadata', link: '/working-with-media/tracks-and-metadata' },
        ],
    },
    {
        name: 'Transforming Media',
        canonicalPath: '/transforming-media/geometry-and-filters',
        items: [
            { text: 'Geometry and Filters', link: '/transforming-media/geometry-and-filters' },
            { text: 'Frames, Timelapses, and Storyboards', link: '/transforming-media/frames-timelapse-and-storyboards' },
            { text: 'Changing Playback Speed and Making GIFs', link: '/transforming-media/change-playback-speed-and-make-gifs' },
            { text: 'Mixing Audio and Adding Background Music', link: '/transforming-media/mix-audio-and-add-background-music' },
            { text: 'Waveform Peaks Data', link: '/transforming-media/waveform-peaks-data' },
            { text: 'Two-Pass Loudness Normalization', link: '/transforming-media/two-pass-loudness-normalization' },
            { text: 'Adding a Watermark', link: '/transforming-media/add-a-watermark' },
            { text: 'Joining Clips', link: '/transforming-media/join-clips' },
            { text: 'Composing Multiple Inputs and Outputs', link: '/transforming-media/compose-multiple-inputs-and-outputs' },
        ],
    },
    {
        name: 'Streaming',
        canonicalPath: '/streaming/adaptive-hls-and-encryption',
        items: [
            { text: 'Adaptive HLS and Encryption', link: '/streaming/adaptive-hls-and-encryption' },
            { text: 'fMP4 and Alternate HLS Groups', link: '/streaming/fmp4-and-alternate-hls-groups' },
            { text: 'DASH and Shared HLS Segments', link: '/streaming/dash-and-shared-hls-segments' },
            { text: 'Combining Completed HLS Presentations', link: '/streaming/combine-completed-hls-presentations' },
            { text: 'Publishing Continuous HLS', link: '/streaming/publish-continuous-hls' },
            { text: 'Serving Protected HLS', link: '/streaming/serve-protected-hls-with-laravel' },
            { text: 'Customizing Raw HLS Responses', link: '/streaming/customize-raw-hls-responses' },
        ],
    },
    {
        name: 'Running Exports',
        canonicalPath: '/running-exports/progress-results-and-failures',
        items: [
            { text: 'Progress, Results, and Failures', link: '/running-exports/progress-results-and-failures' },
            { text: 'Queueing Conversions', link: '/running-exports/queue-conversions' },
            { text: 'Application Integration Recipes', link: '/running-exports/integrations' },
        ],
    },
    {
        name: 'Deployment and Development',
        canonicalPath: '/deployment-and-development/configuration-and-security',
        items: [
            { text: 'Configuration and Security', link: '/deployment-and-development/configuration-and-security' },
            { text: 'Testing Your Application', link: '/deployment-and-development/testing-your-application' },
            { text: 'Testing and Development', link: '/deployment-and-development/testing-and-development' },
        ],
    },
    {
        name: 'Community',
        canonicalPath: '/community',
        items: [
            { text: 'Community', link: '/community' },
        ],
    },
]
