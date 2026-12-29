@php
    use Capell\Admin\Enums\HowItWentAnswerEnum;
    use Capell\Admin\Filament\Pages\ReportProblemPage;
    use Capell\Admin\Filament\Widgets\Dashboard\HowItWentFilamentWidget;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        :heading="__('capell-admin::how_it_went.heading')"
        data-how-it-went
    >
        <div class="space-y-4">
            <div class="space-y-1">
                <p
                    id="how-it-went-question"
                    class="text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ __('capell-admin::how_it_went.question') }}
                </p>
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('capell-admin::how_it_went.nothing_sent') }}
                </p>
            </div>

            <div
                role="group"
                aria-labelledby="how-it-went-question"
                class="flex flex-wrap gap-3"
            >
                @foreach (HowItWentAnswerEnum::cases() as $case)
                    <x-filament::button
                        type="button"
                        size="sm"
                        :color="$answer === $case->value ? 'primary' : 'gray'"
                        wire:click="choose('{{ $case->value }}')"
                        aria-pressed="{{ $answer === $case->value ? 'true' : 'false' }}"
                    >
                        {{ $case->label() }}
                    </x-filament::button>
                @endforeach
            </div>

            @if ($answer !== null)
                <form
                    wire:submit="prepare"
                    class="space-y-3"
                >
                    <label
                        for="how-it-went-note"
                        class="block text-sm font-medium text-gray-950 dark:text-white"
                    >
                        {{ __('capell-admin::how_it_went.note') }}
                    </label>
                    <x-filament::input.wrapper
                        class="fi-fo-textarea"
                        :valid="! $errors->has('note')"
                    >
                        <textarea
                            id="how-it-went-note"
                            rows="2"
                            maxlength="{{ HowItWentFilamentWidget::LONGEST_NOTE }}"
                            wire:model="note"
                        ></textarea>
                    </x-filament::input.wrapper>
                    @error('note')
                        <p
                            role="alert"
                            class="text-sm text-danger-600 dark:text-danger-400"
                        >
                            {{ $message }}
                        </p>
                    @enderror
                    <x-filament::button
                        type="submit"
                        size="sm"
                        :color="$messageBody === null ? 'primary' : 'gray'"
                    >
                        {{ $messageBody === null ? __('capell-admin::how_it_went.prepare') : __('capell-admin::how_it_went.prepare_again') }}
                    </x-filament::button>
                </form>
            @endif

            @if ($messageBody !== null)
                <x-capell-admin::problem-reports.prepared-message
                    wire:key="how-it-went-{{ $preparation }}"
                    x-on:prepared-message-taken="$wire.markAnswered()"
                    data-how-it-went-message
                    :form-url="ReportProblemPage::ISSUE_URL . '?template=' . HowItWentFilamentWidget::ISSUE_TEMPLATE"
                    :message-title="$messageTitle"
                    :message-body="$messageBody"
                    :heading="__('capell-admin::how_it_went.check_heading')"
                    :description="__('capell-admin::how_it_went.check_description')"
                    :text-label="__('capell-admin::how_it_went.message_label')"
                    :email="HowItWentFilamentWidget::CONTACT_EMAIL"
                />

                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('capell-admin::report_problem.security_heading') }}
                    <x-filament::link
                        :href="ReportProblemPage::SECURITY_URL"
                        target="_blank"
                        rel="noopener noreferrer"
                        referrerpolicy="no-referrer"
                    >
                        {{ __('capell-admin::report_problem.security_link') }}
                    </x-filament::link>
                </p>
            @endif

            @if ($answered)
                <p
                    role="status"
                    class="text-sm text-gray-950 dark:text-white"
                >
                    {{ __('capell-admin::how_it_went.answered') }}
                </p>
            @else
                <div class="flex flex-wrap items-center gap-3">
                    <x-filament::button
                        type="button"
                        color="gray"
                        size="sm"
                        wire:click="notNow"
                        aria-describedby="how-it-went-not-now-help"
                    >
                        {{ __('capell-admin::how_it_went.not_now') }}
                    </x-filament::button>
                    <p
                        id="how-it-went-not-now-help"
                        class="text-xs text-gray-500 dark:text-gray-400"
                    >
                        {{ __('capell-admin::how_it_went.not_now_help') }}
                    </p>
                </div>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
