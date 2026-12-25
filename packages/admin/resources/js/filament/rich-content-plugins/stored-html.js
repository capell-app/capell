// Stored HTML is fitted to the editor's rules before it gets here. These notes
// say what was added, so that saving can take it out again. They are never
// written to the page, and so never travel with copied text.
const note = { default: null, rendered: false }

export default () =>
    window.FilamentRichEditor.tiptap.core.Extension.create({
        name: 'capellStoredHtml',

        addGlobalAttributes() {
            return [
                {
                    types: [
                        'paragraph',
                        'listItem',
                        'detailsSummary',
                        'detailsContent',
                    ],
                    attributes: { bareIn: note },
                },
                {
                    // The first block of a text carries it, whichever that is.
                    types: [
                        'paragraph',
                        'heading',
                        'blockquote',
                        'bulletList',
                        'orderedList',
                        'codeBlock',
                        'table',
                        'details',
                        'grid',
                        'lead',
                        'horizontalRule',
                        'customBlock',
                    ],
                    attributes: { stored: { ...note, keepOnSplit: false } },
                },
            ]
        },
    })
