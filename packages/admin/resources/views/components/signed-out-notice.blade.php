@php
    use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
    use Filament\Support\Icons\Heroicon;
@endphp

{{-- Said by fit-uploads.js. --}}
<template
    data-capell-picture-too-large="{{ __('capell-admin::media.picture_too_large') }}"
></template>

{{-- Shown by keep-words-when-signed-out.js. --}}
<div
    class="capell-signed-out-notice"
    role="alert"
    data-capell-signed-out
    data-check="{{ $check }}"
    data-sign-in="{{ $signIn }}"
    hidden
>
    @foreach ([
            'out' => [__('capell-admin::message.signed_out'), __('capell-admin::message.signed_out_body')],
            'other' => [__('capell-admin::message.signed_in_as_other'), __('capell-admin::message.signed_in_as_other_body', ['name' => ResolveContentLockHolderNameAction::run(filament()->auth()->user())])]
        ]
        as $state => [$heading, $description])
        <div
            data-capell-when="{{ $state }}"
            hidden
        >
            <x-filament::callout
                color="warning"
                :icon="Heroicon::OutlinedExclamationTriangle"
                :heading="$heading"
                :description="$description"
            >
                @if (filled($signIn))
                    <x-slot name="footer">
                        <x-filament::button
                            tag="a"
                            :href="$signIn"
                            target="_blank"
                            :icon="Heroicon::OutlinedArrowTopRightOnSquare"
                        >
                            {{ __('capell-admin::button.sign_in_new_tab') }}
                        </x-filament::button>
                    </x-slot>
                @endif
            </x-filament::callout>
        </div>
    @endforeach

    <div
        data-capell-when="again"
        hidden
    >
        <x-filament::callout
            color="success"
            :icon="Heroicon::OutlinedCheckCircle"
            :heading="__('capell-admin::message.signed_in_again')"
        />
    </div>
</div>
