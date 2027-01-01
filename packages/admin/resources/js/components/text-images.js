/**
 * Photos pasted or dropped into a text box.
 *
 * Filament locks the text while a photo uploads, so anything typed meanwhile is
 * lost, and it says nothing when the server turns the photo away. This takes the
 * photo first: the text stays open, the photo lands where it was put however much
 * is typed after it, and a photo that is too big is made smaller, or refused with
 * its size and the site's limit. Text copied together with its pictures is still left to Filament.
 */
import { fitPhotos, megabytes } from './fit-photo.js'
import { tidyPastedText } from './word-paste.js'

const BOX = '[data-text-images]'

export function photoProblem(files, { types, maxBytes, messages }) {
    for (const file of files) {
        if (types.length && !types.includes(file.type)) {
            return messages.type
        }

        if (maxBytes && file.size > maxBytes) {
            return messages.size.replace(':size', megabytes(file.size))
        }
    }

    return null
}

/** Follows a place in the text while the text changes. */
export function followPosition(editor, start) {
    let position = start
    const follow = ({ transaction }) => {
        position = transaction.mapping.map(position, -1)
    }

    editor.on('transaction', follow)

    return {
        current: () => position,
        stop: () => editor.off('transaction', follow),
    }
}

/** Browsers leave crypto.randomUUID out on a site without https. */
function fileKey() {
    return '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (digit) =>
        (
            digit ^
            (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (digit / 4)))
        ).toString(16),
    )
}

export async function uploadPhoto(file, { key, statePath, wire }) {
    const id = fileKey()

    await new Promise((resolve, reject) =>
        wire.upload(
            `componentFileAttachments.${statePath}.${id}`,
            file,
            resolve,
            reject,
            () => {},
            reject,
        ),
    )

    const src = await window.Livewire.fireAction(
        wire.__instance,
        'callSchemaComponentMethod',
        [key, 'getUploadedFileAttachmentTemporaryUrl', { attachment: id }],
        { async: true },
    )

    if (!src) {
        throw new Error('The photo was refused.')
    }

    return { type: 'image', attrs: { id, src } }
}

export async function addPhotos(
    editor,
    chosen,
    position,
    settings,
    upload = uploadPhoto,
    fit = fitPhotos,
) {
    const { form, messages, refuse, tellBox, tellForm } = settings
    const notPhotos = photoProblem(chosen, { ...settings, maxBytes: 0 })

    if (notPhotos) {
        return refuse(notPhotos)
    }

    const place = followPosition(editor, position)

    // Saving waits for the photo, also while it is made smaller. Writing does not.
    tellForm('form-processing-started', { message: messages.uploading })

    // The page stops an upload that has made no progress for a minute. Where it has said so itself, once is enough.
    let isSaid = false
    const givenUp = ({ detail }) => {
        isSaid = detail?.said === true
    }

    form?.addEventListener('capell-upload-given-up', givenUp)

    const files = await fit(chosen, settings)
    const problem = photoProblem(files, settings)

    if (problem || editor.isDestroyed) {
        form?.removeEventListener('capell-upload-given-up', givenUp)
        place.stop()
        tellForm('form-processing-finished')

        return problem ? refuse(problem) : undefined
    }

    tellBox('rich-editor-uploading-file')

    const results = await Promise.allSettled(
        files.map((file) => upload(file, settings)),
    )

    form?.removeEventListener('capell-upload-given-up', givenUp)

    const photos = results
        .filter(({ status }) => status === 'fulfilled')
        .map(({ value }) => value)

    place.stop()
    tellForm('form-processing-finished')

    if (editor.isDestroyed) {
        return
    }

    tellBox('rich-editor-uploaded-file')

    if (photos.length) {
        editor.commands.insertContentAt(place.current(), photos, {
            updateSelection: false,
        })
    }

    if (photos.length < files.length && !isSaid) {
        refuse(messages.failed)
    }
}

function openBox(target) {
    const box = target?.closest?.(BOX)
    const field = box?.querySelector('[data-rich-editor-key]')
    const editor = field && window.Alpine.$data(field).getEditor?.()

    if (!editor?.isEditable || !editor.view.dom.contains(target)) {
        return null
    }

    const key = field.dataset.richEditorKey
    const livewireId = field.closest('[wire\\:id]').getAttribute('wire:id')
    const text = editor.view.dom
    const form = text.closest('form')
    const send = (element, name, detail) =>
        element?.dispatchEvent(
            new CustomEvent(name, {
                bubbles: element === text,
                cancelable: true,
                composed: true,
                detail,
            }),
        )

    return {
        editor,
        settings: {
            ...JSON.parse(box.dataset.textImages),
            key,
            form,
            wire: window.Livewire.find(livewireId),
            tellBox: (name, detail = {}) =>
                send(text, name, { key, livewireId, ...detail }),
            tellForm: (name, detail = {}) => send(form, name, detail),
            // The text box's own message sits at its top, out of sight in a long text.
            refuse: (problem) =>
                window.FilamentNotification
                    ? new window.FilamentNotification()
                          .title(problem)
                          .danger()
                          .duration(15000)
                          .send()
                    : send(text, 'rich-editor-file-validation-message', {
                          key,
                          livewireId,
                          validationMessage: problem,
                      }),
        },
    }
}

export function takePhotos(event, files, positionIn) {
    const opened = files.length ? openBox(event.target) : null

    if (!opened || (event.type === 'drop' && opened.editor.view.dragging)) {
        return null
    }

    event.preventDefault()
    event.stopPropagation()

    const { editor, settings } = opened

    return addPhotos(editor, files, positionIn(editor), settings)
}

/**
 * Words copied from a word processor or another site, tidied. The text box gets them directly: Firefox
 * empties a paste event that a script makes.
 */
export function takeWords(event, html) {
    const tidy = html ? tidyPastedText(html) : null
    const opened = tidy ? openBox(event.target) : null

    if (!opened) {
        return
    }

    event.preventDefault()
    event.stopPropagation()

    opened.editor.view.pasteHTML(tidy.html)

    if (tidy.lostPictures) {
        const { messages, refuse } = opened.settings

        refuse(messages.lost.replace(':count', String(tidy.lostPictures)))
    }
}

export function startTextImages(document) {
    // Heard on the way down, ahead of the text box's own handling.
    document.addEventListener(
        'paste',
        (event) => {
            const pasted = event.clipboardData

            if (!pasted?.getData('text')) {
                takePhotos(
                    event,
                    Array.from(pasted?.files ?? []),
                    ({ state }) => state.selection.from,
                )
            } else {
                takeWords(event, pasted.getData('text/html'))
            }
        },
        true,
    )
    document.addEventListener(
        'drop',
        (event) =>
            takePhotos(
                event,
                Array.from(event.dataTransfer?.files ?? []),
                ({ state, view }) =>
                    view.posAtCoords({
                        left: event.clientX,
                        top: event.clientY,
                    })?.pos ?? state.selection.from,
            ),
        true,
    )
}
