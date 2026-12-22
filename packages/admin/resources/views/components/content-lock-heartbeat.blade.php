@php
    use Filament\Support\Facades\FilamentAsset;

    /**
     * @var array{
     *     heartbeatUrl: string,
     *     releaseUrl: string,
     *     logoutUrl: string,
     *     csrfToken: string,
     *     intervalMs: int,
     *     initialConflict: bool,
     *     pageId: int,
     *     storageKey: string,
     *     formSelector: string,
     *     localDraftDebounceMs: int,
     *     localDraftTtlMs: int,
     *     localDraftVersion: int,
     *     localDraftAvailableMessage: string,
     *     localDraftRestoreLabel: string,
     *     localDraftDiscardLabel: string,
     *     contentLockReadOnlyMessage: string,
     *     contentLockPermissionMessage: string,
     *     contentLockUnavailableMessage: string,
     *     contentLockTakeoverLabel: string,
     * } $config
     */
@endphp

<div
    x-load
    x-load-src="{{ FilamentAsset::getAlpineComponentSrc('capell-content-lock-heartbeat', 'capell-admin') }}"
    x-data="capellContentLockHeartbeat(@js($config))"
    x-init="init()"
    x-on:content-lock-taken-over.window="if (Number($event.detail.pageId) === {{ $config['pageId'] }}) clearConflict()"
    x-on:content-lock-reloading.window="if (Number($event.detail.pageId) === {{ $config['pageId'] }}) keepLockForReload()"
    x-on:page-editor-save-acknowledged.window="if (Number($event.detail.pageId) === {{ $config['pageId'] }}) markEditorSaved($event.detail.data)"
    x-on:page-scratch-context-changed.window="if (Number($event.detail.pageId) === {{ $config['pageId'] }}) changeDraftSession($event.detail.context)"
    data-capell-content-lock-heartbeat
    x-bind:class="{ 'mb-8': localDraftChanged || localDraftUnavailable || localDraftAvailable || readOnly || refusal() }"
    class="flex flex-col gap-3"
>
    <p x-cloak x-show="localDraftChanged" role="status" class="text-sm text-warning-600" x-text="localDraftChangedMessage"></p>
    <p x-cloak x-show="localDraftUnavailable" role="alert" class="text-sm text-danger-600" x-text="localDraftUnavailableMessage"></p>
    <div
        x-cloak
        x-show="localDraftAvailable"
        class="rounded-lg bg-primary-50 p-4 text-sm text-primary-950 ring-1 ring-primary-200 dark:bg-primary-950/30 dark:text-primary-100 dark:ring-primary-800"
        role="status"
        aria-live="polite"
    >
        <p x-text="localDraftAvailableMessage"></p>
        <div class="mt-3 flex flex-wrap gap-2">
            <button
                type="button"
                class="fi-btn fi-btn-size-md fi-color-primary"
                x-bind:disabled="readOnly"
                x-on:click="restoreLocalDraft()"
                x-text="localDraftRestoreLabel"
            ></button>
            <button
                type="button"
                class="fi-btn fi-btn-size-md fi-color-gray"
                x-on:click="discardLocalDraft()"
                x-text="localDraftDiscardLabel"
            ></button>
        </div>
    </div>

    <div
        x-cloak
        x-show="readOnly || refusal()"
        class="rounded-lg bg-warning-50 p-4 text-sm text-warning-950 ring-1 ring-warning-200 dark:bg-warning-950/30 dark:text-warning-100 dark:ring-warning-800"
        role="alert"
        aria-live="assertive"
    >
        <p
            x-show="heartbeatUnavailable && !signedOut"
            x-text="contentLockUnavailableMessage"
        ></p>
        <p x-show="heartbeatUnavailable && signedOut">
            {{ __('capell-admin::message.content_lock_signed_out') }}
        </p>
        <p
            x-show="permissionBlocked"
            x-text="contentLockPermissionMessage"
        ></p>
        <p
            x-show="!heartbeatUnavailable && !permissionBlocked && !refusal()"
            x-text="contentLockReadOnlyMessage"
        ></p>
        <div
            x-cloak
            x-show="refusal()"
        >
            <p
                class="font-medium"
                x-text="refusal()"
            ></p>
            <p x-text="conflict ? notSavedHelp : newerSaveHelp"></p>
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
            <button
                x-cloak
                x-show="refusal()"
                type="button"
                class="fi-btn fi-btn-size-md fi-color-gray"
                x-on:click="copyText()"
                x-text="copyTextLabel"
                data-capell-copy-my-text
            ></button>
            <button
                x-cloak
                x-show="refusal() && ! conflict"
                type="button"
                class="fi-btn fi-btn-size-md fi-color-warning"
                x-on:click="window.location.reload()"
                x-text="reloadLabel"
            ></button>
            <button
                x-cloak
                x-show="canRequestTakeover"
                type="button"
                class="fi-btn fi-btn-size-md fi-color-warning"
                x-on:click="requestTakeover()"
                x-text="contentLockTakeoverLabel"
            ></button>
        </div>
        <div
            x-cloak
            x-show="refusal() && copiedMessage"
            class="mt-2"
        >
            <p
                role="status"
                x-text="copiedMessage"
            ></p>
            <textarea
                x-show="uncopiedText"
                x-bind:value="uncopiedText"
                x-bind:aria-label="copyTextLabel"
                readonly
                rows="6"
                class="mt-2 w-full rounded-lg text-sm"
            ></textarea>
        </div>
    </div>
</div>
