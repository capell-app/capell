@php
    use Capell\Admin\Filament\Pages\ReportProblemPage;

    $formUrl = ReportProblemPage::ISSUE_URL . '?template=' . ReportProblemPage::ISSUE_TEMPLATE;
@endphp

<x-filament-panels::page>
    <div class="max-w-3xl space-y-6">
        <x-filament::callout
            color="warning"
            icon="heroicon-o-shield-exclamation"
            :heading="__('capell-admin::report_problem.security_heading')"
            :description="__('capell-admin::report_problem.security_body')"
        >
            <x-slot name="footer">
                <x-filament::link
                    :href="ReportProblemPage::SECURITY_URL"
                    target="_blank"
                    rel="noopener noreferrer"
                    referrerpolicy="no-referrer"
                    icon="heroicon-m-arrow-top-right-on-square"
                    icon-position="after"
                    color="warning"
                >
                    {{ __('capell-admin::report_problem.security_link') }}
                </x-filament::link>
            </x-slot>
        </x-filament::callout>

        <x-filament::section>
            <form
                wire:submit="prepare"
                class="space-y-6"
            >
                {{ $this->form }}

                <x-filament::button
                    type="submit"
                    :color="$reportBody === null ? 'primary' : 'gray'"
                >
                    {{ $reportBody === null ? __('capell-admin::report_problem.prepare') : __('capell-admin::report_problem.prepare_again') }}
                </x-filament::button>
            </form>
        </x-filament::section>

        @if ($reportBody !== null)
            {{-- The text lives in the browser from here on: what is opened or copied is what stands on the screen. --}}
            <div
                wire:key="report-{{ $preparation }}"
                x-data="{
                    title: @js($reportTitle),
                    body: @js($reportBody),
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
                    async copy() {
                        this.copyFailed = false

                        try {
                            await navigator.clipboard.writeText(
                                this.title + '\n\n' + this.body,
                            )
                            this.copied = true
                            setTimeout(() => (this.copied = false), 2500)
                        } catch {
                            this.$refs.body.focus()
                            this.$refs.body.select()
                            this.copyFailed = true
                        }
                    },
                }"
                x-init="$el.scrollIntoView({ block: 'start', behavior: 'smooth' })"
                data-problem-report
            >
                <x-filament::section
                    :heading="__('capell-admin::report_problem.check_heading')"
                    :description="__('capell-admin::report_problem.check_description')"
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
                                {{ __('capell-admin::report_problem.report_text') }}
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
                            >
                                {{ __('capell-admin::report_problem.open_github') }}
                            </x-filament::button>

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

                        <div
                            class="space-y-1 text-sm text-gray-600 dark:text-gray-400"
                        >
                            <p>
                                {{ __('capell-admin::report_problem.open_github_help') }}
                            </p>
                            <p>
                                {{ __('capell-admin::report_problem.copy_help') }}
                            </p>
                        </div>
                    </div>
                </x-filament::section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
