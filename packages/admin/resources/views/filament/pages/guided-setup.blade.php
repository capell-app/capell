<x-filament-panels::page>
    @if ($this->presets() === [])
        <p role="note">{{ __('capell-admin::setup.no_presets') }}</p>
    @elseif ($created)
        <section
            class="space-y-4"
            aria-live="polite"
        >
            @unless ($sitePublished)
                <p>{{ trans_choice('capell-admin::setup.created', $draftPageCount, ['count' => $draftPageCount]) }}</p>
                <p>{{ $homeIsPlaceholder ? __('capell-admin::setup.created_home_placeholder') : __('capell-admin::setup.created_next') }}</p>
            @endunless
            <div class="flex flex-wrap gap-3">
                @if ($homeUrl)
                    <x-filament::button
                        tag="a"
                        :href="$homeUrl"
                    >
                        {{ $sitePublished ? __('capell-admin::setup.edit_home') : __('capell-admin::setup.open_home') }}
                    </x-filament::button>
                @endif

                @if ($siteUrl)
                    <x-filament::button
                        tag="a"
                        color="gray"
                        :href="$siteUrl"
                        target="_blank"
                        rel="noopener"
                    >
                        {{ __('capell-admin::setup.view_site') }}
                    </x-filament::button>
                @endif

                @unless ($sitePublished)
                    {{ $this->publishAction }}
                @endunless

                @if ($logoPending)
                    {{ $this->retryLogoAction }}
                @endif
            </div>
            @if ($sitePublished)
                <p role="status">{{ __('capell-admin::setup.published') }}</p>
            @endif
        </section>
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
