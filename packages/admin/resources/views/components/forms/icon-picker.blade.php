@php
    $iconStatePath = $getStatePath();
    $alwaysShown = $isRequired() || $errors->has($iconStatePath);
@endphp

<div
    x-data="{
        icon: $wire.$entangle('{{ $iconStatePath }}'),
        adding: @js($alwaysShown),
        add() {
            this.adding = true
            this.$nextTick(() => {
                this.$refs.box.querySelector('.fi-input-wrp')?.click()
                setTimeout(() => this.$refs.box.querySelector('[x-bind=searchInput]')?.focus(), 50)
            })
        },
    }"
    x-on:click.outside="adding = @js($alwaysShown)"
    class="capell-icon-picker"
>
    @unless ($isDisabled())
        <div
            x-show="! icon && ! adding"
            @if ($alwaysShown || filled($getRawState())) x-cloak @endif
        >
            <x-filament::link
                tag="button"
                type="button"
                color="gray"
                size="sm"
                icon="heroicon-m-plus"
                x-on:click.stop="add()"
            >
                {{ __('capell-admin::button.add_icon') }}
            </x-filament::link>
        </div>
    @endunless

    <div
        x-ref="box"
        x-show="icon || adding"
        @if (! $alwaysShown && blank($getRawState())) x-cloak @endif
    >
        @include('guava-icon-picker::forms.components.icon-picker')
    </div>
</div>
