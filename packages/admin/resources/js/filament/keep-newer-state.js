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

if (typeof window !== 'undefined' && !window.capellKeepsNewerState) {
    window.capellKeepsNewerState = true

    if (window.Livewire) keepNewerState(window.Livewire)
    else
        document.addEventListener(
            'livewire:init',
            () => keepNewerState(window.Livewire),
            { once: true },
        )
}
