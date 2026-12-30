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
            <x-capell-admin::problem-reports.prepared-message
                wire:key="report-{{ $preparation }}"
                x-init="$el.scrollIntoView({ block: 'start', behavior: 'smooth' })"
                data-problem-report
                :form-url="$formUrl"
                :message-title="$reportTitle"
                :message-body="$reportBody"
                :heading="__('capell-admin::report_problem.check_heading')"
                :description="__('capell-admin::report_problem.check_description')"
                :text-label="__('capell-admin::report_problem.report_text')"
            />
        @endif
    </div>
</x-filament-panels::page>
