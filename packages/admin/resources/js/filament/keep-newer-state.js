import { fitUploads } from './fit-uploads.js'
import { keepWordsOnLeave } from './keep-words-on-leave.js'
import { keepWordsWhenSignedOut } from './keep-words-when-signed-out.js'
import { waitForUploads } from './wait-for-uploads.js'

// An upload box asks for its files in a request of its own, beside any other the page sends.
// Livewire then puts the whole component back as it was when that request left. When the answer
// comes last, it undoes what happened in between: a question on screen loses its answer buttons,
// and changes just put back into a form go again. Such an answer only brings files, so what the
// component holds by then stays.
export function keepNewerState(livewire) {
    if (typeof livewire?.interceptRequest !== 'function') return

    livewire.interceptRequest(({ request, onSuccess }) => {
        const asked = [...request.messages]
            .filter((message) => message.isAsync())
            .map((message) => [message, message.component.snapshotEncoded])

        if (asked.length === 0) return

        onSuccess(({ json }) => {
            for (const [message, snapshot] of asked) {
                const { component } = message
                const answer = json?.components?.find(
                    (entry) =>
                        typeof entry.snapshot === 'string' &&
                        JSON.parse(entry.snapshot).memo?.id === component.id,
                )

                // An answer that draws the component again belongs to the state it came with.
                if (
                    !answer ||
                    answer.effects?.html !== undefined ||
                    component.snapshotEncoded === snapshot
                )
                    continue

                answer.snapshot = component.snapshotEncoded
                // Words typed since are still waiting to be sent, with the next request.
                message.updates = {}
            }
        })
    })
}

const isRow = (value) =>
    value !== null && typeof value === 'object' && !Array.isArray(value)
const isSame = (one, other) => JSON.stringify(one) === JSON.stringify(other)

/** Puts what was typed since the request left in the row that came back. A text with its layout goes over whole. */
function carryTyped(sent, typed, row) {
    for (const [name, value] of Object.entries(typed)) {
        if (isSame(sent?.[name], value)) continue

        if (
            isRow(value) &&
            isRow(row[name]) &&
            isRow(sent?.[name]) &&
            value.type === undefined
        )
            carryTyped(sent[name], value, row[name])
        else row[name] = value
    }
}

// The first save of a language just added gives its row another key. Livewire then takes the old row
// away and puts the saved one there, without the words typed while the save was on its way.
export function keepWordsOfNewLanguages(livewire) {
    if (typeof livewire?.interceptMessage !== 'function') return

    const copyOf = (component) => {
        const rows = component.reactive?.data?.translations

        return isRow(rows) ? JSON.parse(JSON.stringify(rows)) : null
    }

    livewire.interceptMessage(({ message, onSuccess }) => {
        const sent = copyOf(message.component)

        if (sent === null) return

        onSuccess(({ onSync }) => {
            const typed = copyOf(message.component)

            onSync(() => {
                const rows = message.component.reactive?.data?.translations

                if (typed === null || !isRow(rows)) return

                const added = Object.keys(rows).filter((key) => !(key in sent))

                for (const key of Object.keys(sent)) {
                    if (key in rows || !isRow(typed[key])) continue

                    const saved = added.find(
                        (other) =>
                            sent[key].language_id != null &&
                            String(rows[other]?.language_id) ===
                                String(sent[key].language_id),
                    )

                    if (saved) carryTyped(sent[key], typed[key], rows[saved])
                }
            })
        })
    })
}

if (typeof window !== 'undefined' && !window.capellKeepsNewerState) {
    window.capellKeepsNewerState = true
    window.capellKeepWordsOnLeave = (wire, method, isNamed = false) =>
        keepWordsOnLeave(wire, method, document, isNamed)
    const followUploads = waitForUploads()
    fitUploads()

    const install = () => {
        followUploads(window.Livewire)
        keepNewerState(window.Livewire)
        keepWordsOfNewLanguages(window.Livewire)
        keepWordsWhenSignedOut(window.Livewire)
    }

    if (window.Livewire) install()
    else document.addEventListener('livewire:init', install, { once: true })
}
