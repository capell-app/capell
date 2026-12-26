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
    typed, also when it arrives late, and the next one takes its place. A message that something was not
    saved stays until it is.

    It is the badge beside the name: where the page stands, or what happens to the words typed since. Its
    messages lie on top of each other, so it always takes the room of the longest one, and neither the name
    nor the buttons move while somebody works.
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
        $wire.$watch('publishedMessageId', (id, earlier) => {
            if (earlier) {
                closeMessage(earlier)
            }
        })
        stopListening = window.Livewire?.interceptMessage?.(({ onSuccess }) =>
            onSuccess(({ onRender }) => onRender(() => closeOldNews())),
        )
    "
    x-on:run-rich-editor-commands.window="$event.detail.livewireId === $wire.id && saveSoon()"
    x-on:content-lock-free.window="unsaved && save()"
    x-on:page-editor-saved.window="pageWasSaved()"
    class="capell-record-badge"
    role="status"
    aria-live="polite"
    data-page-editor-autosave
    data-record-state="{{ $state->key }}"
>
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (saving) }"
        ><x-filament::badge
            color="gray"
            >{{
            __('capell-admin::scratch_drafts.autosaving')
        }}</x-filament::badge
        ></span
    >
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (! saving && unsaved) }"
        ><x-filament::badge
            color="danger"
            >{{
            __('capell-admin::scratch_drafts.not_autosaved')
        }}</x-filament::badge
        ></span
    >
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (! saving && ! unsaved && ($wire.autosavedAt || (timer && before === null))) }"
        x-bind:title="$wire.autosavedAt ? new Date($wire.autosavedAt).toLocaleString() : ''"
        data-page-editor-draft-status
        ><x-filament::badge
            :color="$draftDiffersFromSite ? 'warning' : $state->color"
            >{{
                $draftDiffersFromSite ? __('capell-admin::publish_panel.badge_unpublished_changes') : $state->label
            }}</x-filament::badge
        ></span
    >
    {{-- Not while a change waits to be saved: visitors do not see that change. --}}
    <span
        class="invisible"
        x-bind:class="{ invisible: ! (! saving && ! unsaved && ! $wire.autosavedAt && ! (timer && before === null)) }"
        data-page-editor-saved-status
        ><x-filament::badge
            :color="$state->color"
            >{{
            $state->label
        }}</x-filament::badge
        ></span
    >
</div>
