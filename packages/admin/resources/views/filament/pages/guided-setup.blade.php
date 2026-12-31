@php
    use Capell\Admin\Enums\SaveButtonEnum;
    use Capell\Core\Support\Install\InstallHelp;
@endphp

<x-filament-panels::page>
    @if ($helpText !== null)
        <x-capell-admin::problem-reports.prepared-message
            wire:key="setup-help-{{ $helpNumber }}"
            x-init="$el.scrollIntoView({ block: 'start', behavior: 'smooth' })"
            data-setup-help
            style="max-width: 48rem"
            :form-url="InstallHelp::formUrl()"
            :message-title="$helpTitle"
            :message-body="$helpText"
            :heading="__('capell-core::install_help.heading')"
            :description="__('capell-core::install_help.setup_description')"
            :text-label="__('capell-core::install_help.report')"
        />
    @endif

    @if ($created)
        {{-- The last step: publish, change a line, bring the earlier version back. Each row ticks itself from the page's history. --}}
        @php
            $state = $tryIt['state'];
            $rows = [
                [
                    'key' => 'publish',
                    'title' => __('capell-admin::setup.try_it_publish_title'),
                    'help' => __('capell-admin::setup.try_it_publish_help'),
                    'done' => $sitePublished,
                ],
                [
                    'key' => 'edit',
                    'title' => __('capell-admin::setup.try_it_edit_title', ['page' => $tryIt['pageName']]),
                    'help' => __('capell-admin::setup.try_it_edit_help', ['save' => SaveButtonEnum::Save->getLabel()]),
                    'done' => $state->edited,
                    'url' => $tryIt['editUrl'],
                    'label' => __('capell-admin::setup.try_it_edit_action'),
                    'blocked' => ! $sitePublished ? __('capell-admin::setup.try_it_edit_blocked') : null,
                ],
                [
                    'key' => 'restore',
                    'title' => __('capell-admin::setup.try_it_restore_title'),
                    'help' => __('capell-admin::setup.try_it_restore_help'),
                    'done' => $state->restored,
                    'url' => $tryIt['historyUrl'],
                    'label' => __('capell-admin::setup.try_it_restore_action'),
                    'blocked' => match (true) {
                        ! $tryIt['canRestore'] => __('capell-admin::setup.try_it_restore_not_allowed'),
                        ! $state->edited => __('capell-admin::setup.try_it_restore_blocked'),
                        default => null,
                    },
                ],
            ];
        @endphp

        <div
            class="capell-guided-setup-result"
            style="max-width: 48rem"
            aria-live="polite"
            @unless ($state->complete()) wire:poll.5s @endunless
        >
            <x-filament::section
                :heading="$sitePublished
                    ? __('capell-admin::setup.try_it_heading')
                    : trans_choice('capell-admin::setup.created', $draftPageCount, ['count' => $draftPageCount])"
                :description="$sitePublished
                    ? __('capell-admin::setup.try_it_description')
                    : ($homeIsPlaceholder ? __('capell-admin::setup.created_home_placeholder') : __('capell-admin::setup.created_next'))"
            >
                <ol
                    class="capell-guided-setup-try-it"
                    style="display: grid; gap: 1rem; list-style: none; margin: 0; padding: 0"
                >
                    @foreach ($rows as $row)
                        <li
                            data-try-it-row="{{ $row['key'] }}"
                            data-done="{{ $row['done'] ? 'true' : 'false' }}"
                            style="display: flex; gap: 0.75rem; align-items: flex-start"
                        >
                            @if ($row['done'])
                                <x-filament::icon
                                    icon="heroicon-m-check-circle"
                                    class="h-5 w-5 text-success-600 dark:text-success-400"
                                    style="flex: none; margin-top: 0.125rem"
                                />
                            @else
                                <x-filament::icon
                                    icon="heroicon-o-ellipsis-horizontal-circle"
                                    class="h-5 w-5 text-gray-400 dark:text-gray-500"
                                    style="flex: none; margin-top: 0.125rem"
                                />
                            @endif

                            <div style="display: grid; gap: 0.375rem; flex: 1">
                                <p class="text-sm font-medium text-gray-950 dark:text-white">
                                    {{ $row['title'] }}
                                    <span class="sr-only"
                                        >: {{ $row['done'] ? __('capell-admin::dashboard.first_run_done') : __('capell-admin::dashboard.first_run_to_do') }}</span
                                    >
                                </p>
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $row['help'] }}</p>

                                @unless ($row['done'])
                                    <div>
                                        @if ($row['key'] === 'publish')
                                            <x-filament::actions>
                                                {{ $this->publishAction }}

                                                @if ($homeUrl)
                                                    <x-filament::button
                                                        tag="a"
                                                        :href="$homeUrl"
                                                        color="gray"
                                                        outlined
                                                    >
                                                        {{ __('capell-admin::setup.open_home') }}
                                                    </x-filament::button>
                                                @endif
                                            </x-filament::actions>
                                        @elseif (($row['blocked'] ?? null) !== null)
                                            <p class="text-sm text-gray-500 dark:text-gray-400" role="note">{{ $row['blocked'] }}</p>
                                        @elseif (($row['url'] ?? null) !== null)
                                            <x-filament::button
                                                tag="a"
                                                :href="$row['url']"
                                                target="_blank"
                                                rel="noopener"
                                                color="gray"
                                                outlined
                                                icon="heroicon-m-arrow-top-right-on-square"
                                                icon-position="after"
                                            >
                                                {{ $row['label'] }}
                                            </x-filament::button>
                                        @endif
                                    </div>
                                @endunless
                            </div>
                        </li>
                    @endforeach
                </ol>

                <x-slot name="footer">
                    <x-filament::actions>
                        @if ($sitePublished)
                            @if ($state->complete())
                                <x-filament::button wire:click="finishTryIt">
                                    {{ __('capell-admin::setup.try_it_finish') }}
                                </x-filament::button>
                            @else
                                {{-- Disabled, with the reason as visible text so touch and keyboard users read it too. --}}
                                <x-filament::button
                                    disabled
                                    aria-describedby="capell-guided-setup-finish-reason"
                                >
                                    {{ __('capell-admin::setup.try_it_finish') }}
                                </x-filament::button>
                                <p
                                    id="capell-guided-setup-finish-reason"
                                    class="text-sm text-gray-500 dark:text-gray-400"
                                >
                                    {{ __('capell-admin::setup.try_it_finish_disabled') }}
                                </p>
                            @endif

                            <x-filament::button
                                wire:click="skipTryIt"
                                color="gray"
                            >
                                {{ __('capell-admin::setup.skip') }}
                            </x-filament::button>
                        @endif

                        @if ($logoPending)
                            {{ $this->retryLogoAction }}
                        @endif

                        @if ($siteUrl)
                            <x-filament::link
                                :href="$siteUrl"
                                target="_blank"
                                rel="noopener"
                                color="gray"
                                icon="heroicon-m-arrow-top-right-on-square"
                                icon-position="after"
                            >
                                {{ __('capell-admin::setup.view_site') }}
                            </x-filament::link>
                        @endif
                    </x-filament::actions>
                </x-slot>
            </x-filament::section>
        </div>
    @else
        <fieldset
            class="capell-guided-setup-track"
            style="display: grid; gap: 0.5rem"
        >
            <legend class="text-sm font-medium text-gray-950 dark:text-white">
                {{ __('capell-admin::setup.track_question') }}
            </legend>
            <label style="display: flex; gap: 0.5rem; align-items: center">
                <input
                    type="radio"
                    wire:model.live="track"
                    value="business"
                    class="fi-radio-input"
                />
                <span
                    class="text-sm"
                    >{{ __('capell-admin::setup.track_business') }}</span
                >
            </label>
            <label style="display: flex; gap: 0.5rem; align-items: center">
                <input
                    type="radio"
                    wire:model.live="track"
                    value="developer"
                    class="fi-radio-input"
                />
                <span
                    class="text-sm"
                    >{{ __('capell-admin::setup.track_developer') }}</span
                >
            </label>
        </fieldset>

        @if ($developer !== null)
            @php($installed = $developer['installed'])
            <div
                class="capell-guided-setup-developer"
                style="display: grid; gap: 1.5rem; max-width: 48rem"
            >
                <x-filament::section
                    :heading="__('capell-admin::setup.developer_installed_heading')"
                >
                    <p class="text-sm">{{ __('capell-admin::setup.developer_theme', ['theme' => $installed['theme']]) }}</p>
                    @if ($installed['packages'] !== [])
                        <ul
                            class="text-sm"
                            style="margin-top: 0.5rem; list-style: disc; padding-left: 1.25rem"
                        >
                            @foreach ($installed['packages'] as $package)
                                <li><code>{{ $package }}</code></li>
                            @endforeach
                        </ul>
                    @endif
                </x-filament::section>

                <x-filament::section
                    :heading="__('capell-admin::setup.developer_paths_heading')"
                >
                    <dl
                        class="text-sm"
                        style="display: grid; gap: 0.5rem"
                    >
                        @foreach ($developer['paths'] as $path => $purpose)
                            <div>
                                <dt><code>{{ $path }}</code></dt>
                                <dd class="text-gray-500 dark:text-gray-400">
                                    {{ $purpose }}
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </x-filament::section>

                <x-filament::section
                    :heading="__('capell-admin::setup.developer_commands_heading')"
                >
                    <ul
                        style="display: grid; gap: 0.5rem; list-style: none; margin: 0; padding: 0"
                    >
                        @foreach ($developer['commands'] as $command)
                            <li
                                x-data="{ copied: false, command: @js($command) }"
                                style="display: flex; gap: 0.5rem; align-items: center; justify-content: space-between"
                            >
                                <code
                                    class="text-sm"
                                    data-developer-command
                                    >{{ $command }}</code
                                >
                                <x-filament::button
                                    size="xs"
                                    color="gray"
                                    x-on:click="{{ \Capell\Core\Support\Browser\ClipboardScript::copy('command') }}.then((done) => { if (done) { copied = true; setTimeout(() => copied = false, 2000) } })"
                                >
                                    <span
                                        x-show="! copied"
                                        >{{ __('capell-admin::setup.developer_copy') }}</span
                                    >
                                    <span
                                        x-show="copied"
                                        x-cloak
                                        >{{ __('capell-admin::setup.developer_copied') }}</span
                                    >
                                </x-filament::button>
                            </li>
                        @endforeach
                    </ul>
                    @if ($developer['importer'])
                        <p class="text-sm text-gray-500 dark:text-gray-400" style="margin-top: 0.5rem">{{ __('capell-admin::setup.developer_import_help') }}</p>
                    @endif
                </x-filament::section>

                <x-filament::section
                    :heading="__('capell-admin::setup.developer_links_heading')"
                >
                    <ul
                        class="text-sm"
                        style="display: grid; gap: 0.25rem; list-style: none; margin: 0; padding: 0"
                    >
                        @foreach ($developer['links'] as $label => $url)
                            <li>
                                <x-filament::link
                                    :href="$url"
                                    target="_blank"
                                    rel="noopener"
                                    icon="heroicon-m-arrow-top-right-on-square"
                                    icon-position="after"
                                >
                                    {{ $label }}
                                </x-filament::link>
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>

                <form
                    wire:submit="createSamplePage"
                    style="display: grid; gap: 1rem"
                >
                    {{ $this->developerForm }}
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('capell-admin::setup.developer_sample_help') }}</p>
                    <div>
                        <x-filament::button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="createSamplePage"
                        >
                            {{ __('capell-admin::setup.developer_create_sample') }}
                        </x-filament::button>
                    </div>
                </form>
            </div>
        @elseif ($this->presets() === [])
            <p role="note">{{ __('capell-admin::setup.no_presets') }}</p>
        @else
            <form
                wire:submit="createPages"
                class="space-y-4"
            >
                {{ $this->form }}
                <p wire:loading wire:target="createPages" role="status">
                    {{ __('capell-admin::setup.creating') }}
                </p>
            </form>
        @endif
    @endif
</x-filament-panels::page>
