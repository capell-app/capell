@php
    use Filament\Support\Facades\FilamentAsset;

    $siteName = $this->currentSiteName();
@endphp

{{-- Files dropped on the page, outside any window or file field, upload to the current site at once. --}}
<div
    x-load
    x-load-src="{{ FilamentAsset::getAlpineComponentSrc('capell-media-drop-upload', 'capell-admin') }}"
    x-data="
        capellMediaDropUpload({
            maxBytes: @js(\Capell\Admin\Actions\GetTextImageLimitAction::run() * 1024),
            messages: {
                tooBig: @js(__('capell-admin::media.upload_drop_too_big', ['limit' => $this->uploadLimit()])),
                failed: @js(__('capell-admin::media.upload_drop_failed')),
            },
        })
    "
    x-on:dragover.window="dragOver($event)"
    x-on:dragleave.window="dragLeave($event)"
    x-on:drop.window="drop($event)"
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
        class="border-primary-500 bg-primary-50/90 dark:bg-primary-950/80 pointer-events-none fixed inset-4 z-40 flex items-center justify-center rounded-xl border-2 border-dashed"
    >
        <p class="text-primary-700 dark:text-primary-200 text-lg font-semibold">
            {{ __('capell-admin::media.upload_drop_overlay', ['site' => $siteName]) }}
        </p>
    </div>
</div>
