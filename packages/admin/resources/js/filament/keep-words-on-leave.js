import { personOfPage } from './person-of-page.js'

// A tab that closes takes the requests it is still preparing with it, so words typed in its last seconds would be
// lost. This sends them in a request the browser finishes by itself. The browser takes no more than 64 KB in that way:
// a larger form was kept a few seconds earlier, when the typing last stopped.
export function keepWordsOnLeave(wire, method = null, page = document) {
    const component = wire?.__instance
    if (!component) return false

    const config = page.defaultView?.livewireScriptConfig ?? {}
    const uri =
        page.querySelector('[data-update-uri]')?.dataset.updateUri ?? config.uri
    if (!uri) return false

    const person = personOfPage(page)

    page.defaultView
        .fetch(uri, {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: {
                'Content-type': 'application/json',
                'X-Livewire': '1',
                ...(person ? { 'X-Capell-Person': person } : {}),
            },
            body: JSON.stringify({
                _token:
                    page.querySelector('meta[name="csrf-token"]')?.content ??
                    page.querySelector('[data-csrf]')?.dataset.csrf ??
                    config.csrf,
                components: [
                    {
                        snapshot:
                            component.getEncodedSnapshotWithLatestChildrenMergedIn(),
                        updates: component.getUpdates(),
                        calls: method
                            ? [{ method, params: [], metadata: {} }]
                            : [],
                    },
                ],
            }),
        })
        .catch(() => {})

    return true
}
