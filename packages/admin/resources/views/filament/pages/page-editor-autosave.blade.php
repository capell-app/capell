{{--
    The page editor autosaves this person's draft a few seconds after typing stops. It
    only keeps the draft: the page changes when they publish. The status stays quiet.
--}}
<div
    x-data="{
        saving: false,
        timer: null,
        queue(event) {
            if (event.target.closest('.fi-modal, [data-publish-menu]')) {
                return
            }

            clearTimeout(this.timer)
            this.timer = setTimeout(() => this.save(), 3000)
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
    "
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
