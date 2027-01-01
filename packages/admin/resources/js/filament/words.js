// The form without what is no change of the person's: empty settings the text editors fill in, the
// open tab, and the times the page and its languages were last saved. The order of blocks and
// files counts, the order of the settings of one block does not. The page editor compares its form in the same
// way before it autosaves (page-editor-autosave.blade.php, FormContent on the server).
export function contentOf(value, path = []) {
    if (value === null || typeof value !== 'object') return value ?? null
    if (Array.isArray(value))
        return value
            .map((item, index) => contentOf(item, [...path, index]))
            .filter((item) => item !== null)

    const isSavedAt = (key) =>
        key === 'updated_at' &&
        (path.length === 0 || (path.length === 2 && path[0] === 'translations'))
    // Blocks, rows and files are kept under a key each, in their order.
    const isList = Object.entries(value).every(
        ([key, item]) =>
            (item !== null && typeof item === 'object') ||
            /^[0-9a-f-]{36}$/i.test(key),
    )
    const keys = isList ? Object.keys(value) : Object.keys(value).sort()
    const kept = {}
    for (const key of keys) {
        if (key === 'activeTab' || key.endsWith('_choosing') || isSavedAt(key))
            continue
        const item = contentOf(value[key], [...path, key])
        if (item !== null) kept[key] = item
    }
    if (['doc', 'paragraph'].includes(value.type) && !kept.content?.length)
        return null
    if (kept.attrs && Object.keys(kept.attrs).length === 0) delete kept.attrs

    return Object.keys(kept).length > 0 ? kept : []
}

// A short name for what a form holds, so that the server can say which words it has without sending them back.
export function printOfWords(data) {
    const words = JSON.stringify(contentOf(data)) ?? ''
    let one = 0x811c9dc5
    let other = 0x1b873593
    for (let index = 0; index < words.length; index++) {
        const code = words.charCodeAt(index)
        one = Math.imul(one ^ code, 0x01000193)
        other = Math.imul(other ^ code, 0x85ebca6b) ^ (other >>> 13)
    }

    return [one, other, words.length]
        .map((part) => (part >>> 0).toString(36))
        .join('-')
}
