{{--
    The page editor autosaves this person's draft a few seconds after they stop changing
    it. It only keeps the draft: the page changes when they publish. The status stays quiet.

    Typing fires an input event. An image, a link, a format or a pasted passage does not,
    so those are watched for as well. Most of them also happen without changing anything
    (an arrow key, a toolbar menu), so the draft is only saved when the form is different.
    An image or link chosen in a dialog reaches the text through run-rich-editor-commands.
    TinyMCE types inside its own frame, where no event reaches this page, so its text is
    noticed when it reaches the form.
--}}
<div
    x-data="{
        saving: false,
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
            this.timer = setTimeout(() => {
                const changed = JSON.stringify($wire.data) !== this.before

                this.before = this.timer = null

                if (changed) {
                    this.save()
                }
            }, 3000)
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
        saveSoon() {
            this.before = null
            clearTimeout(this.timer)
            this.timer = setTimeout(() => {
                this.timer = null
                this.save()
            }, 3000)
        },
        save() {
            this.saving = true
            $wire.autosave().finally(() => (this.saving = false))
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
        $wire.$watch('data', () => queueFrameText(page))
    "
    x-on:run-rich-editor-commands.window="$event.detail.livewireId === $wire.id && saveSoon()"
    class="flex items-center text-xs text-gray-500 dark:text-gray-400"
    role="status"
    aria-live="polite"
    data-page-editor-autosave
>
    <span
        x-cloak
        x-show="saving"
        >{{ __('capell-admin::scratch_drafts.autosaving') }}</span
    >
    <span
        x-cloak
        x-show="! saving && $wire.autosavedAt"
        x-bind:title="$wire.autosavedAt ? new Date($wire.autosavedAt).toLocaleString() : ''"
        >{{ __('capell-admin::scratch_drafts.autosaved') }}</span
    >
</div>
