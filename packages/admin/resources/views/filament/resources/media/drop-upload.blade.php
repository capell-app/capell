@php
    $siteName = $this->currentSiteName();
@endphp

{{-- Files dropped anywhere on the page upload to the current site at once. --}}
<div
    x-data="{
        dragging: false,
        uploading: false,
        hasFiles(event) {
            return Array.from(event.dataTransfer?.types ?? []).includes('Files')
        },
        drop(event) {
            this.dragging = false
            const files = event.dataTransfer?.files ?? []
            if (files.length === 0 || this.uploading) {
                return
            }
            this.uploading = true
            $wire.uploadMultiple(
                'droppedFiles',
                files,
                () => $wire.uploadDroppedFiles().finally(() => (this.uploading = false)),
                () => (this.uploading = false),
            )
        },
    }"
    x-on:dragover.window.prevent="if (hasFiles($event)) dragging = true"
    x-on:dragleave.window="if (! $event.relatedTarget) dragging = false"
    x-on:drop.window.prevent="drop($event)"
    data-media-drop-upload
>
    <p class="text-sm text-gray-500 dark:text-gray-400">
        <span
            x-show="! uploading"
            >{{ __('capell-admin::media.upload_drop_hint', ['site' => $siteName]) }}</span
        >
        <span
            x-show="uploading"
            x-cloak
            >{{ __('capell-admin::media.upload_drop_uploading') }}</span
        >
    </p>

    <div
        x-show="dragging"
        x-cloak
        x-transition.opacity
        class="border-primary-500 bg-primary-50/90 dark:bg-primary-950/80 pointer-events-none fixed inset-4 z-50 flex items-center justify-center rounded-xl border-2 border-dashed"
    >
        <p class="text-primary-700 dark:text-primary-200 text-lg font-semibold">
            {{ __('capell-admin::media.upload_drop_overlay', ['site' => $siteName]) }}
        </p>
    </div>
</div>
