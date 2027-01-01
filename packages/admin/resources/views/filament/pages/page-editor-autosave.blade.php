{{--
    The badge beside the name says where the page stands, and nothing else. The one beside it opens a preview, while
    there is something to preview and an extension can draw it.

    What is typed is kept for this person alone a few seconds after they stop, or at once when they leave the text box
    or the tab. A small line says when that was, or that it was not kept. It is offered when they come back without
    having saved.

    Typing fires an input event. Another choice in a list, a tag or a picture taken away, a format and what TinyMCE types
    in its own frame do not. So the form is looked at when it changes and after every answer of the server, and there is
    something to keep when the server says that its own form is not kept as it stands (EditPage::$isFormKept), or when
    the form here differs from that one. Nothing about earlier answers is remembered here: a button, a save that is undone
    and a save in the same request as an autosave each made such a memory wrong. A tab that is opened and the empty
    settings a text editor fills in are no change, as on the server (FormContent).

    When a busy database refuses the words, they are only in this window. The server says so in a message, and they are
    tried again a little later. "Saved" is only true for what was typed before it, so that message goes once something
    newer is typed. A message that something was not saved stays until it is.
--}}
<div
    x-data="{
        unsaved: false,
        isNewer: false,
        isRepeat: false,
        stopListening: null,
        whenLeft: null,
        timer: null,
        asked: null,
        isTyped: false,
        isSending: false,
        isAnswered: false,
        ignores(event) {
            return event.target.closest?.('.fi-modal, [data-publish-menu]')
        },
        queue(event) {
            if (this.ignores(event)) {
                return
            }

            this.saveSoon()
        },
        contentOf(value) {
            if (value === null || typeof value !== 'object') {
                return value ?? null
            }

            if (Array.isArray(value)) {
                return value.map((item) => this.contentOf(item)).filter((item) => item !== null)
            }

            // The order of blocks and files counts, the order of the settings of one block does not.
            const isList = Object.entries(value).every(
                ([key, item]) =>
                    (item !== null && typeof item === 'object') || /^[0-9a-f-]{36}$/i.test(key),
            )
            const keys = isList ? Object.keys(value) : Object.keys(value).sort()
            const kept = {}

            keys.forEach((key) => {
                const item = key === 'activeTab' || key.endsWith('_choosing') ? null : this.contentOf(value[key])

                if (item !== null) {
                    kept[key] = item
                }
            })

            if (['doc', 'paragraph'].includes(value.type) && ! kept.content?.length) {
                return null
            }

            if (kept.attrs && ! Object.keys(kept.attrs).length) {
                delete kept.attrs
            }

            return Object.keys(kept).length ? kept : []
        },
        formNow() {
            return JSON.stringify(this.contentOf($wire.data))
        },
        isChanged() {
            return (
                $wire.isFormKept === false ||
                this.formNow() !== JSON.stringify(this.contentOf($wire.__instance?.canonical?.data))
            )
        },
        formChanged() {
            if (this.timer !== null && this.isTyped && ! this.isRepeat) {
                return
            }

            if (! this.isChanged()) {
                if (this.timer !== null && ! this.isTyped) {
                    this.forgetChange()
                }
            } else if (this.formNow() !== this.asked) {
                this.saveSoon(3000, false)
            }
        },
        answered() {
            this.isSending = false

            // It never came back, so the server refused nothing: the next change or answer has the form kept.
            if (! this.isAnswered) {
                this.asked = null

                return
            }

            if ($wire.wordsAreNotKept) {
                if (this.timer === null) {
                    this.saveSoon(15000)
                }

                return
            }

            if (this.isChanged()) {
                // The server was asked to keep exactly this and did not, for example because somebody else is editing.
                if (this.timer === null && this.formNow() !== this.asked) {
                    this.saveSoon(3000, false)
                }

                return
            }

            this.asked = null

            if (this.timer !== null && ! this.isTyped) {
                this.forgetChange()
            }
        },
        forgetChange() {
            clearTimeout(this.timer)
            this.timer = null
            this.isNewer = false
        },
        saveSoon(wait = 3000, isTyped = true) {
            this.isTyped = isTyped
            this.isRepeat = wait !== 3000

            if (! this.isNewer) {
                this.isNewer = true
                this.closeOldNews()
            }

            clearTimeout(this.timer)
            this.timer = setTimeout(() => this.flush(), wait)
        },
        closeOldNews() {
            if (this.isNewer && $wire.publishedMessageId) {
                this.closeMessage($wire.publishedMessageId)
            }
        },
        closeNotSaved(...kinds) {
            kinds.forEach((kind) => {
                const id = $wire.notSavedMessages?.[kind]

                if (id) {
                    this.closeMessage(id)
                }
            })
        },
        closeMessage(id) {
            window.dispatchEvent(
                new CustomEvent('close-notification', { detail: { id } }),
            )
        },
        wordsWereKept() {
            this.closeNotSaved('words-not-kept')

            if (this.isRepeat) {
                clearTimeout(this.timer)
                this.timer = null
                this.isRepeat = false
            }
        },
        pageWasSaved() {
            this.closeNotSaved('save-stopped', 'page-save-undone', 'words-not-kept')
            // It is also said when only the dates changed, and then the form was not stored.
            this.isNewer = this.isChanged()
        },
        formWasSaved() {
            if (this.isChanged()) {
                this.isNewer = true
            } else {
                this.forgetChange()
            }
        },
        destroy() {
            this.stopListening?.()
            window.removeEventListener('pagehide', this.whenLeft)
        },
        flush() {
            if (this.timer === null) {
                return
            }

            clearTimeout(this.timer)

            // It may be a save that takes long. What it stores is not kept as well, so its answer comes first.
            if (this.isSending) {
                this.timer = setTimeout(() => this.flush(), 500)

                return
            }

            this.timer = null

            if (this.isTyped || this.isChanged()) {
                this.save()
            }
        },
        save() {
            this.unsaved = true
            this.asked = this.formNow()
            $wire
                .autosave()
                .then(
                    () => {
                        this.unsaved = Boolean(
                            $wire.notSavedBecauseOf || $wire.wordsAreNotKept,
                        )

                        this.$dispatch('capell-work-kept')

                        if ($wire.wordsAreNotKept) {
                            this.saveSoon(15000)
                        }
                    },
                    () => {
                        this.$dispatch('capell-work-not-kept')

                        if (this.timer === null) {
                            this.saveSoon(15000)
                        }
                    },
                )
        },
    }"
    x-init="
        const page = $el.closest('.fi-page') ?? document
        page.addEventListener('input', (event) => queue(event))
        page.addEventListener('change', (event) => queue(event))
        page.addEventListener('rich-editor-uploaded-file', (event) => queue(event))
        page.addEventListener('focusout', () => flush())
        document.addEventListener(
            'visibilitychange',
            () => document.visibilityState === 'hidden' && flush(),
        )
        // A tab that closes does not send what is still on its way.
        whenLeft = () => (timer !== null || unsaved) && window.capellKeepWordsOnLeave?.($wire, 'autosave', true)
        window.addEventListener('pagehide', whenLeft)
        $wire.$watch('data', () => formChanged())
        $wire.$watch('wordsAreNotKept', (areNotKept) => {
            unsaved = areNotKept
            areNotKept ? saveSoon(15000) : wordsWereKept()
        })
        $wire.$watch('publishedMessageId', (id, earlier) => {
            if (earlier) {
                closeMessage(earlier)
            }
        })
        stopListening = window.Livewire?.interceptMessage?.(({ message, onSend, onSuccess, onFinish }) => {
            onSuccess(({ onRender }) => {
                isAnswered ||= message.component.id === $wire.id
                onRender(() => closeOldNews())
            })

            if (message.component.id === $wire.id) {
                onSend(() => {
                    isSending = true
                    isAnswered = false
                })
                onFinish(() => answered())
            }
        })
    "
    x-on:run-rich-editor-commands.window="$event.detail.livewireId === $wire.id && saveSoon()"
    x-on:content-lock-free.window="unsaved && save()"
    x-on:page-editor-saved.window="pageWasSaved()"
    x-on:page-editor-save-acknowledged.window="formWasSaved()"
    class="capell-record-badge"
    data-page-editor-autosave
    data-record-state="{{ $standing->value }}"
>
    <x-filament::badge
        :color="$standing->getColor()"
        data-page-standing
    >
        {{ $standing->getLabel() }}
    </x-filament::badge>
    @if ($preview)
        {{-- Its place is kept while there is nothing to preview, so nothing else moves when it comes or goes. --}}
        <span
            @class(['capell-page-preview', 'invisible' => ! $hasPreview])
            x-bind:class="{ invisible: ! (@js($hasPreview) || isNewer || $wire.autosavedAt) }"
            wire:key="page-preview-{{ $hasPreview ? 'always' : 'typed' }}"
            data-page-preview
        >
            {{ $preview }}
        </span>
    @endif
</div>
<x-capell-admin::kept-work-line
    :kept="$kept"
    :problem="$problem"
/>
