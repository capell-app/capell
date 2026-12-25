{{--
    The page editor autosaves this person's draft a few seconds after they stop changing
    it, or at once when they leave the text box or the tab. It only keeps the draft: the
    page changes when they publish. The status stays quiet.

    Typing fires an input event. An image, a link, a format or a pasted passage does not,
    so those are watched for as well. Most of them also happen without changing anything
    (an arrow key, a toolbar menu), so the draft is only saved when the form is different.
    An image or link chosen in a dialog reaches the text through run-rich-editor-commands.
    TinyMCE types inside its own frame, where no event reaches this page, so its text is
    noticed when it reaches the form.

    When a busy database refuses the draft, the words are only in this window. The status says so
    and the draft is tried again a little later.

    "Published" is only true for what was typed before it. The message goes once something newer is
    typed, also when it arrives late. A message that something was not saved stays until it is.

    The buttons beside it never move while somebody works. The status comes after them, and its messages
    lie on top of each other, so it always takes the place of the longest one. On a phone it has a line of
    its own above the buttons, so they stay in one row.
--}}
<div
    x-data="{
        saving: false,
        unsaved: false,
        isNewer: false,
        isRepeat: false,
        stopListening: null,
        timer: null,
        before: null,
        ignores(event) {
            return event.target.closest?.('.fi-modal, [data-publish-menu]')
        },
        queue(event) {
            if (this.ignores(event)) {
                return
            }

            this.saveSoon()
        },
        queueIfChanged(event) {
            if (
                this.ignores(event) ||
                ! event.target.closest?.('.fi-fo-rich-editor, .fi-fo-builder, .fi-fo-repeater')
            ) {
                return
            }

            // Already waiting to save whatever changed first.
            if (this.timer !== null && this.before === null) {
                this.saveSoon()

                return
            }

            this.before ??= JSON.stringify($wire.data)
            clearTimeout(this.timer)
            this.timer = setTimeout(() => this.flush(), 3000)
        },
        queueFrameText(page) {
            const sent = $wire.__instance?.canonical?.data

            if (
                page.querySelector('.tox-tinymce') &&
                JSON.stringify(sent) !== JSON.stringify($wire.data)
            ) {
                this.saveSoon()
            }
        },
        saveSoon(wait = 3000) {
            this.before = null
            this.isRepeat = wait !== 3000
            this.isNewer = true
            this.closeOldNews()
            clearTimeout(this.timer)
            this.timer = setTimeout(() => this.flush(), wait)
        },
        closeOldNews() {
            if (this.isNewer) {
                this.closeMessage('page-published')
            }
        },
        closeMessage(id) {
            window.dispatchEvent(
                new CustomEvent('close-notification', { detail: { id } }),
            )
        },
        wordsWereKept() {
            this.closeMessage('words-not-kept')

            if (this.isRepeat) {
                clearTimeout(this.timer)
                this.timer = null
                this.isRepeat = false
            }
        },
        pageWasSaved() {
            this.closeMessage('save-stopped')
            this.closeMessage('page-save-undone')
            this.closeMessage('words-not-kept')
            this.isNewer =
                JSON.stringify($wire.__instance?.canonical?.data) !==
                JSON.stringify($wire.data)
        },
        destroy() {
            this.stopListening?.()
        },
        flush() {
            if (this.timer === null) {
                return
            }

            const before = this.before

            clearTimeout(this.timer)
            this.before = this.timer = null

            if (before === null || JSON.stringify($wire.data) !== before) {
                this.save()
            }
        },
        save() {
            this.saving = this.unsaved = true
            $wire
                .autosave()
                .then(
                    () => {
                        this.unsaved = Boolean(
                            $wire.notSavedBecauseOf || $wire.wordsAreNotKept,
                        )

                        if ($wire.wordsAreNotKept) {
                            this.saveSoon(15000)
                        }
                    },
                    () => {},
                )
                .finally(() => (this.saving = false))
        },
    }"
    x-init="
        const page = $el.closest('.fi-page') ?? document
        page.addEventListener('input', (event) => queue(event))
        page.addEventListener('change', (event) => queue(event))
        page.addEventListener('rich-editor-uploaded-file', (event) => queue(event))
        ;['keydown', 'paste', 'cut', 'drop', 'click'].forEach((name) =>
            page.addEventListener(name, (event) => queueIfChanged(event), true),
        )
        page.addEventListener('focusout', () => flush())
        document.addEventListener(
            'visibilitychange',
            () => document.visibilityState === 'hidden' && flush(),
        )
        $wire.$watch('data', () => queueFrameText(page))
        $wire.$watch('wordsAreNotKept', (areNotKept) => {
            unsaved = areNotKept
            areNotKept ? saveSoon(15000) : wordsWereKept()
        })
        stopListening = window.Livewire?.interceptMessage?.(({ onSuccess }) =>
            onSuccess(({ onRender }) => onRender(() => closeOldNews())),
        )
    "
    x-on:run-rich-editor-commands.window="$event.detail.livewireId === $wire.id && saveSoon()"
    x-on:content-lock-free.window="unsaved && save()"
    x-on:page-editor-saved.window="pageWasSaved()"
    class="grid items-center text-xs text-gray-500 *:col-start-1 *:row-start-1 max-sm:order-first max-sm:w-full max-sm:[.fi-header-actions-ctn:has(&)]:flex-wrap max-sm:[.fi-header-actions-ctn:has(&)]:gap-y-1 dark:text-gray-400"
    role="status"
    aria-live="polite"
    data-page-editor-autosave
>
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (saving) }"
        >{{ __('capell-admin::scratch_drafts.autosaving') }}</span
    >
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (! saving && unsaved) }"
        >{{ __('capell-admin::scratch_drafts.not_autosaved') }}</span
    >
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (! saving && ! unsaved && $wire.autosavedAt) }"
        x-bind:title="$wire.autosavedAt ? new Date($wire.autosavedAt).toLocaleString() : ''"
        >{{ __('capell-admin::scratch_drafts.autosaved') }}</span
    >
    @if ($savedStatus !== null)
        {{-- Nothing is said while a change waits to be saved. --}}
        <span
            class="invisible"
            x-bind:class="{ invisible: ! (! saving && ! unsaved && ! $wire.autosavedAt && ! (timer && before === null)) }"
            data-page-editor-saved-status
            >{{ $savedStatus }}</span
        >
    @endif
</div>
