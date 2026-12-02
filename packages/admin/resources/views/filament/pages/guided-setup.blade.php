<x-filament-panels::page>
    @if ($this->presets() === [])
        <p role="note">{{ __('capell-admin::setup.no_presets') }}</p>
    @elseif ($created)
        {{-- One calm card: the outcome as its heading, the consequences as muted text and a single primary action. --}}
        <div
            class="capell-guided-setup-result"
            style="max-width: 48rem"
            aria-live="polite"
        >
            <x-filament::section
                :heading="$sitePublished
                    ? __('capell-admin::setup.published')
                    : trans_choice('capell-admin::setup.created', $draftPageCount, ['count' => $draftPageCount])"
                :description="$sitePublished
                    ? null
                    : ($homeIsPlaceholder ? __('capell-admin::setup.created_home_placeholder') : __('capell-admin::setup.created_next'))"
            >
                <x-filament::actions>
                    @unless ($sitePublished)
                        {{ $this->publishAction }}
                    @endunless

                    @if ($homeUrl)
                        <x-filament::button
                            tag="a"
                            :href="$homeUrl"
                            :color="$sitePublished ? 'primary' : 'gray'"
                            :outlined="! $sitePublished"
                        >
                            {{ $sitePublished ? __('capell-admin::setup.edit_home') : __('capell-admin::setup.open_home') }}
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
            </x-filament::section>
        </div>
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
</x-filament-panels::page>
