import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig(async () => {
    return {
        plugins: [
            laravel({
                input: [
                    'resources/css/capell-frontend.css',
                    'resources/js/capell-frontend.js',
                    'resources/js/agent-bridge.js',
                    'resources/js/stylesheet-recovery.js',
                ],
                publicDirectory: 'publishes',
                refresh: false,
            }),
            tailwindcss(),
        ],
        server: {
            open: false,
        },
        build: {
            // Public runtimes must run on Safari and iOS Safari 16, Chrome and Edge 110 and
            // Firefox 115; see docs/standards/frontend-browser-baseline.md.
            target: [
                'es2020',
                'chrome110',
                'edge110',
                'firefox115',
                'safari16',
                'ios16',
            ],
            outDir: './publishes/build',
            rollupOptions: {
                output: {
                    entryFileNames: (chunkInfo) => {
                        if (chunkInfo.name === 'stylesheet-recovery') {
                            return 'stylesheet-recovery.js'
                        }

                        return 'assets/[name]-[hash].js'
                    },
                    assetFileNames: (assetInfo) => {
                        if (assetInfo.names?.includes('capell-frontend.css')) {
                            return 'capell-frontend.css'
                        }

                        return 'assets/[name]-[hash][extname]'
                    },
                },
            },
        },
    }
})
