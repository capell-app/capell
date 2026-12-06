// Answers web-font requests during the upgrade-path check without the network.
//
// The skeleton's vite.config.js asks laravel-vite-plugin for a Bunny font, and the plugin
// downloads it on every `vite build`. A slow font CDN then failed the check with ETIMEDOUT,
// which says nothing about the upgrade. The check reads HTML only, so a stand-in font is
// enough: this module, loaded into every Node process with NODE_OPTIONS="--import ...", answers
// the font hosts' stylesheet requests with one @font-face rule per requested weight and style,
// and their font files with placeholder bytes. Every other request goes to the real fetch.

const FONT_HOSTS = new Set([
    'fonts.bunny.net',
    'fonts.googleapis.com',
    'fonts.gstatic.com',
])

export const OFFLINE_FONT_HEADER = 'x-capell-offline-font'

const realFetch = globalThis.fetch

function requestUrl(input) {
    if (input instanceof URL) {
        return input
    }

    return new URL(typeof input === 'string' ? input : input.url)
}

// The faces a css2 request names: family=Name:wght@400;500 or family=Name:ital,wght@0,400;1,400.
export function requestedFaces(url) {
    const [family, axes = 'wght@400'] = (
        url.searchParams.get('family') ?? 'Offline'
    ).split(':')
    const [names, tuples = '400'] = axes.split('@')
    const axisNames = names.split(',')

    return tuples.split(';').map((tuple) => {
        const values = tuple.split(',')
        const value = (axis, fallback) => {
            const index = axisNames.indexOf(axis)

            return index === -1 ? fallback : values[index]
        }

        return {
            family,
            style: value('ital', '0') === '1' ? 'italic' : 'normal',
            weight: value('wght', '400'),
        }
    })
}

function stylesheet(url) {
    const display = url.searchParams.get('display') ?? 'swap'

    return requestedFaces(url)
        .map(({ family, style, weight }) => {
            const file = `${family}-${weight}-${style}`
                .toLowerCase()
                .replace(/[^a-z0-9-]+/g, '-')

            return [
                '@font-face {',
                `  font-family: '${family}';`,
                `  font-style: ${style};`,
                `  font-weight: ${weight};`,
                `  font-display: ${display};`,
                `  src: url(https://${url.host}/upgrade-path-offline/${file}.woff2) format('woff2');`,
                '}',
            ].join('\n')
        })
        .join('\n')
}

globalThis.fetch = async function offlineFontFetch(input, init) {
    const url = requestUrl(input)

    if (!FONT_HOSTS.has(url.hostname)) {
        return realFetch(input, init)
    }

    const headers = { [OFFLINE_FONT_HEADER]: '1' }

    if (url.pathname.startsWith('/css')) {
        return new Response(stylesheet(url), {
            headers: { ...headers, 'content-type': 'text/css' },
        })
    }

    return new Response(`upgrade-path stand-in font for ${url.pathname}\n`, {
        headers: { ...headers, 'content-type': 'font/woff2' },
    })
}
