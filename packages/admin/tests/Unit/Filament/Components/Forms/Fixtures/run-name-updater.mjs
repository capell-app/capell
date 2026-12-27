import { readFileSync } from 'node:fs'

const { scripts, changeScript, typing, state, data, focus, pointer, later } =
    JSON.parse(readFileSync(0, 'utf8'))
const get = (path) => path.split('.').reduce((value, key) => value?.[key], data)
const set = (path, value) => {
    const keys = path.split('.')
    const lastKey = keys.pop()
    const parent = keys.reduce((value, key) => (value[key] ??= {}), data)
    parent[lastKey] = value
}

// The field the person moves into as they leave the name: focus follows the
// change event. When the button of a mouse is up, the browser places the cursor
// and reports the click. Safari takes a selection made during the press away
// after that event. Not every browser knows of the press while focus moves, so
// nothing matches :active here.
const listeners = []
const timers = []
const selections = []
let pressed = false
const document = {
    activeElement: null,
    querySelector: () => null,
    addEventListener: (type, listener, { once = false, signal } = {}) =>
        listeners.push({ type, listener, once, signal }),
}
const dispatch = (type) => {
    for (const entry of listeners.filter(
        (candidate) => candidate.type === type && !candidate.signal?.aborted,
    )) {
        if (entry.once) listeners.splice(listeners.indexOf(entry), 1)
        entry.listener()
    }
}
const enter = (path) => {
    document.activeElement = {
        attributes: [{ name: 'wire:model', value: `data.${path}` }],
        get value() {
            return get(path) ?? ''
        },
        select: () => selections.push(path),
    }
    dispatch('focusin')
}

const execute = (script, value) => {
    new Function(
        '$state',
        '$get',
        '$set',
        'document',
        'queueMicrotask',
        'setTimeout',
        script,
    )(
        value,
        get,
        set,
        document,
        (callback) => callback(),
        (callback) => timers.push(callback),
    )
}

// Ordinary wire:model changes reactive state on each input event, even without
// a network request. Filament runs afterStateUpdatedJs through a $wire watcher.
const values = typing
    ? Array.from(state, (_, index) => state.slice(0, index + 1))
    : [state]
for (const value of values) {
    data.name = value
    for (const script of scripts) execute(script, value)
}

// Native change fires once when the completed input is committed or blurred.
// Filament's $set updates client state locally and does not call server hooks.
pressed = pointer && !later
if (changeScript) execute(changeScript, state)
if (later) {
    // The person clicked empty space first, saw the title fill, then came back to it.
    dispatch('pointerdown')
    pressed = pointer
}
if (focus) {
    enter(focus)
    if (pressed) {
        const selectedDuringPress = selections.length > 0
        selections.length = 0
        dispatch('click')
        if (selectedDuringPress) selections.length = 0
        timers.forEach((timer) => timer())
    }
}

process.stdout.write(JSON.stringify(focus ? { data, selections } : data))
