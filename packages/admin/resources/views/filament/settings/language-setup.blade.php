<div
    class="flex flex-wrap gap-x-4 gap-y-1 text-sm"
    data-capell-language-setup
>
    @if ($setup->userUrl)
        <x-filament::link :href="$setup->userUrl">
            {{ __('capell-admin::form.language_edit_preference') }}
        </x-filament::link>
    @endif
    @if ($setup->sitesUrl)
        <x-filament::link :href="$setup->sitesUrl">
            {{ __('capell-admin::form.language_edit_sites') }}
        </x-filament::link>
    @endif
    <x-filament::link
        :href="$setup->docsUrl"
        target="_blank"
        rel="noopener"
        data-capell-language-learn-more
    >
        {{ __('capell-admin::form.language_learn_more') }}
    </x-filament::link>
</div>
