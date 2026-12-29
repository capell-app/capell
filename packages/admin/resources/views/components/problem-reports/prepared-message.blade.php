@php
    use Capell\Admin\Filament\Pages\ReportProblemPage;
@endphp

@props([
    'formUrl',
    'messageTitle',
    'messageBody',
    'heading',
    'description',
    'textLabel',
    'email' => null,
    // Windows hands a mail program no longer address than about this.
    'longestMailUrl' => 2000,
])

{{-- The text lives in the browser from here on: what is opened or copied is what stands on the screen. --}}
<div
    {{ $attributes }}
    x-data="{
        title: @js($messageTitle),
        body: @js($messageBody),
        copied: false,
        copyFailed: false,
        get url() {
            return (
                @js($formUrl) +
                '&title=' +
                encodeURIComponent(this.title.toWellFormed?.() ?? this.title) +
                '&report=' +
                encodeURIComponent(this.body.toWellFormed?.() ?? this.body)
            )
        },
        get tooLong() {
            return this.url.length > @js(ReportProblemPage::LONGEST_URL)
        },
        get address() {
            return this.tooLong ? @js($formUrl) : this.url
        },
        get mailUrl() {
            return (
                @js('mailto:' . $email . '?subject=') +
                encodeURIComponent(this.title.toWellFormed?.() ?? this.title) +
                '&body=' +
                encodeURIComponent(
                    (this.body.toWellFormed?.() ?? this.body).replace(
                        /\r?\n/g,
                        '\r\n',
                    ),
                )
            )
        },
        get mailTooLong() {
            return this.mailUrl.length > @js($longestMailUrl)
        },
        get mailAddress() {
            return this.mailTooLong ? @js('mailto:' . $email) : this.mailUrl
        },
        async copy() {
            this.copyFailed = false

            try {
                await navigator.clipboard.writeText(
                    this.title + '\n\n' + this.body,
                )
                this.copied = true
                this.$dispatch('prepared-message-taken')
                setTimeout(() => (this.copied = false), 2500)
            } catch {
                this.$refs.body.focus()
                this.$refs.body.select()
                this.copyFailed = true
            }
        },
    }"
>
    <x-filament::section
        :heading="$heading"
        :description="$description"
    >
        <div class="space-y-4">
            <div>
                <label
                    for="problem-report-title"
                    class="mb-1 block text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ __('capell-admin::report_problem.report_title') }}
                </label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        id="problem-report-title"
                        type="text"
                        maxlength="200"
                        x-model="title"
                    />
                </x-filament::input.wrapper>
            </div>

            <div>
                <label
                    for="problem-report-body"
                    class="mb-1 block text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ $textLabel }}
                </label>
                <x-filament::input.wrapper class="fi-fo-textarea">
                    <textarea
                        id="problem-report-body"
                        rows="18"
                        x-ref="body"
                        x-model="body"
                        spellcheck="false"
                    ></textarea>
                </x-filament::input.wrapper>
            </div>

            <p
                x-cloak
                x-show="tooLong"
                role="status"
                class="text-sm text-warning-700 dark:text-warning-400"
            >
                {{ __('capell-admin::report_problem.too_long') }}
            </p>

            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button
                    tag="a"
                    :href="$formUrl"
                    x-bind:href="address"
                    target="_blank"
                    rel="noopener noreferrer"
                    referrerpolicy="no-referrer"
                    icon="heroicon-m-arrow-top-right-on-square"
                    icon-position="after"
                    x-on:click="$dispatch('prepared-message-taken')"
                >
                    {{ __('capell-admin::report_problem.open_github') }}
                </x-filament::button>

                @if ($email !== null)
                    <x-filament::button
                        tag="a"
                        color="gray"
                        :href="'mailto:' . $email"
                        x-bind:href="mailAddress"
                        icon="heroicon-m-envelope"
                        x-on:click="$dispatch('prepared-message-taken')"
                    >
                        {{ __('capell-admin::how_it_went.write_email') }}
                    </x-filament::button>
                @endif

                <x-filament::button
                    type="button"
                    color="gray"
                    icon="heroicon-m-clipboard"
                    x-on:click="copy()"
                >
                    <span x-show="! copied">
                        {{ __('capell-admin::report_problem.copy') }}
                    </span>
                    <span
                        x-cloak
                        x-show="copied"
                    >
                        {{ __('capell-admin::report_problem.copied') }}
                    </span>
                </x-filament::button>
            </div>

            <p
                x-cloak
                x-show="copyFailed"
                role="status"
                class="text-sm text-warning-700 dark:text-warning-400"
            >
                {{ __('capell-admin::report_problem.copy_failed') }}
            </p>

            <div class="space-y-1 text-sm text-gray-600 dark:text-gray-400">
                <p>{{ __('capell-admin::report_problem.open_github_help') }}</p>
                @if ($email === null)
                    <p>{{ __('capell-admin::report_problem.copy_help') }}</p>
                @else
                    <p>
                        {{ __('capell-admin::how_it_went.write_email_help', ['email' => $email]) }}
                    </p>
                    <p
                        x-cloak
                        x-show="mailTooLong"
                        role="status"
                    >
                        {{ __('capell-admin::how_it_went.email_too_long') }}
                    </p>
                @endif
            </div>
        </div>
    </x-filament::section>
</div>
