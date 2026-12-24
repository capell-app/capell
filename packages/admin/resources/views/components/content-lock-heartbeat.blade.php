@php
    use Filament\Support\Facades\FilamentAsset;
    use Filament\Support\Icons\Heroicon;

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

{{--
    A script older than this page, kept by the browser or not published again after an upgrade, lacks
    what the notices read. They then stay hidden, and one plain sentence asks for a reload instead.
    Every label is in the page itself, so no script can leave a button without words.
--}}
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
>
    <div
        x-cloak
        x-show="(typeof noticeVersion === 'number' ? noticeVersion : 0) < 2 && (readOnly || localDraftAvailable)"
        class="mb-8"
        role="alert"
        data-capell-content-lock-outdated
    >
        <x-filament::callout
            color="warning"
            :icon="Heroicon::OutlinedExclamationTriangle"
            :heading="__('capell-admin::message.content_lock_outdated')"
        >
            <x-slot name="footer">
                <x-filament::button
                    :icon="Heroicon::OutlinedArrowPath"
                    x-on:click="window.location.reload()"
                >
                    {{ __('capell-admin::button.reload_page') }}
                </x-filament::button>
            </x-slot>
        </x-filament::callout>
    </div>

    <div
        x-cloak
        x-show="(typeof noticeVersion === 'number' ? noticeVersion : 0) >= 2 && (localDraftChanged || localDraftUnavailable || localDraftAvailable || readOnly || refusal())"
        class="mb-8 flex flex-col gap-3"
        data-capell-content-lock-notices
    >
        <x-filament::callout
            x-cloak
            x-show="localDraftChanged"
            role="status"
            color="warning"
            :icon="Heroicon::OutlinedExclamationTriangle"
            :heading="$config['localDraftChangedMessage'] ?? __('capell-admin::scratch_drafts.local_changed')"
        />

        <x-filament::callout
            x-cloak
            x-show="localDraftUnavailable"
            role="alert"
            color="danger"
            :icon="Heroicon::OutlinedExclamationCircle"
            :heading="$config['localDraftUnavailableMessage'] ?? __('capell-admin::scratch_drafts.local_unavailable')"
        />

        <x-filament::callout
            x-cloak
            x-show="localDraftAvailable"
            role="status"
            aria-live="polite"
            color="info"
            :icon="Heroicon::OutlinedDocumentText"
        >
            <x-slot name="heading">
                <span
                    x-text="localDraftAvailableMessage"
                    >{{ $config['localDraftAvailableMessage'] ?? __('capell-admin::scratch_drafts.local_available') }}</span
                >
            </x-slot>
            <x-slot name="footer">
                <x-filament::button
                    x-bind:disabled="readOnly"
                    x-on:click="restoreLocalDraft()"
                >
                    {{ $config['localDraftRestoreLabel'] ?? __('capell-admin::scratch_drafts.local_restore') }}
                </x-filament::button>
                <x-filament::button
                    color="gray"
                    x-on:click="discardLocalDraft()"
                >
                    {{ $config['localDraftDiscardLabel'] ?? __('capell-admin::scratch_drafts.local_discard') }}
                </x-filament::button>
            </x-slot>
        </x-filament::callout>

        {{-- One of these shows at a time: why this person cannot edit or save just now. --}}
        <div
            x-cloak
            x-show="readOnly || refusal()"
            role="alert"
            aria-live="assertive"
        >
            <x-filament::callout
                x-show="heartbeatUnavailable && ! signedOut && ! pageGone"
                color="warning"
                :icon="Heroicon::OutlinedSignalSlash"
                :heading="$config['contentLockUnavailableMessage'] ?? __('capell-admin::message.content_lock_unavailable')"
            />

            <x-filament::callout
                x-show="heartbeatUnavailable && signedOut"
                color="warning"
                :icon="Heroicon::OutlinedArrowRightStartOnRectangle"
                :heading="__('capell-admin::message.content_lock_signed_out')"
            />

            <x-filament::callout
                x-show="heartbeatUnavailable && ! signedOut && pageGone"
                color="warning"
                :icon="Heroicon::OutlinedTrash"
                :heading="__('capell-admin::message.content_lock_page_gone')"
            />

            <x-filament::callout
                x-show="permissionBlocked"
                color="warning"
                :icon="Heroicon::OutlinedShieldExclamation"
                :heading="$config['contentLockPermissionMessage'] ?? __('capell-admin::message.content_lock_permission')"
            />

            <x-filament::callout
                x-show="! heartbeatUnavailable && ! permissionBlocked && ! refusal()"
                color="warning"
                :icon="Heroicon::OutlinedLockClosed"
            >
                <x-slot name="heading">
                    <span
                        x-text="contentLockReadOnlyMessage"
                        >{{ $config['contentLockReadOnlyMessage'] ?? __('capell-admin::message.content_lock_read_only') }}</span
                    >
                </x-slot>
                <x-slot name="footer">
                    <x-filament::button
                        x-show="canRequestTakeover"
                        :icon="Heroicon::OutlinedLockOpen"
                        x-on:click="requestTakeover()"
                    >
                        {{ $config['contentLockTakeoverLabel'] ?? __('capell-admin::button.take_over_content_lock') }}
                    </x-filament::button>
                </x-slot>
            </x-filament::callout>

            <x-filament::callout
                x-show="refusal()"
                color="warning"
                :icon="Heroicon::OutlinedExclamationTriangle"
            >
                <x-slot name="heading">
                    <span x-text="refusal()"></span>
                </x-slot>
                <x-slot name="description">
                    <span
                        x-show="conflict"
                        >{{ $config['notSavedHelp'] ?? __('capell-admin::message.content_lock_save_blocked') }}</span
                    >
                    <span
                        x-show="! conflict"
                        >{{ $config['newerSaveHelp'] ?? __('capell-admin::message.newer_save_blocked_body') }}</span
                    >
                </x-slot>
                <x-slot name="footer">
                    <x-filament::button
                        x-show="canRequestTakeover"
                        :icon="Heroicon::OutlinedLockOpen"
                        x-on:click="requestTakeover()"
                    >
                        {{ $config['contentLockTakeoverLabel'] ?? __('capell-admin::button.take_over_content_lock') }}
                    </x-filament::button>
                    <x-filament::button
                        x-show="! conflict"
                        :icon="Heroicon::OutlinedArrowPath"
                        x-on:click="window.location.reload()"
                    >
                        {{ $config['reloadLabel'] ?? __('capell-admin::button.reload_page') }}
                    </x-filament::button>
                    <x-filament::button
                        color="gray"
                        :icon="Heroicon::OutlinedClipboardDocument"
                        x-on:click="copyText()"
                        data-capell-copy-my-text
                    >
                        {{ $config['copyTextLabel'] ?? __('capell-admin::button.copy_my_text') }}
                    </x-filament::button>
                    <div
                        x-cloak
                        x-show="copiedMessage"
                        class="w-full"
                    >
                        <p
                            role="status"
                            class="text-sm text-gray-700 dark:text-gray-300"
                            x-text="copiedMessage"
                        ></p>
                        <x-filament::input.wrapper
                            x-show="uncopiedText"
                            class="fi-fo-textarea mt-2"
                        >
                            <textarea
                                x-bind:value="uncopiedText"
                                aria-label="{{ $config['copyTextLabel'] ?? __('capell-admin::button.copy_my_text') }}"
                                readonly
                                rows="6"
                            ></textarea>
                        </x-filament::input.wrapper>
                    </div>
                </x-slot>
            </x-filament::callout>
        </div>
    </div>
</div>
