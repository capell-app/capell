<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use Capell\Admin\Actions\ProblemReports\PrepareProblemReportAction;
use Capell\Admin\Actions\ProblemReports\ReadRecentErrorsAction;
use Capell\Admin\Data\ProblemReports\RecentErrorData;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Override;

/**
 * Prepares the text of a problem report. Capell sends nothing: the person reads and changes the text, and the
 * link or the copy they then use is made in their own browser from what stands on the screen at that moment.
 *
 * @property-read Schema $form
 */
final class ReportProblemPage extends Page
{
    public const string ISSUE_URL = 'https://github.com/capell-app/capell/issues/new';

    /** The issue form in .github/ISSUE_TEMPLATE; its one field is called "report". */
    public const string ISSUE_TEMPLATE = 'admin_report.yml';

    /** The private way in for a security fault, as SECURITY.md describes it. */
    public const string SECURITY_URL = 'https://github.com/capell-app/capell/security/policy';

    /** GitHub refuses a longer address, so a longer text goes by Copy. */
    public const int LONGEST_URL = 7500;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?string $reportTitle = null;

    public ?string $reportBody = null;

    /** Counts each preparation, so the fields below show the new text and not the one edited before. */
    public int $preparation = 0;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'report-a-problem';

    protected string $view = 'capell-admin::filament.pages.report-problem';

    /** @var list<RecentErrorData>|null */
    private ?array $recentErrors = null;

    /**
     * An error can come from any site, so it takes the right to see how the installation is doing and access to
     * every site in it.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return Filament::auth()->check() && SiteHealthPage::canAccess() && SiteAccess::current()->isGlobal();
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-admin::report_problem.title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-admin::report_problem.subheading');
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Textarea::make('what_happened')
                    ->label(__('capell-admin::report_problem.what_happened'))
                    ->helperText(__('capell-admin::report_problem.what_happened_help'))
                    ->required()
                    ->rows(5)
                    ->maxLength(4000),
                Select::make('error')
                    ->label(__('capell-admin::report_problem.error'))
                    ->helperText(fn (): string => $this->recentErrors() === []
                        ? (string) __('capell-admin::report_problem.error_none')
                        : (string) __('capell-admin::report_problem.error_help'))
                    ->placeholder(__('capell-admin::report_problem.error_placeholder'))
                    ->options(fn (): array => $this->errorOptions())
                    ->disabled(fn (): bool => $this->recentErrors() === [])
                    ->native(false),
            ]);
    }

    public function prepare(): void
    {
        // A page stays open after a role is taken away.
        abort_unless(self::canAccess(), 403);

        $state = $this->form->getState();
        $chosen = array_find($this->recentErrors(), static fn (RecentErrorData $error): bool => $error->key === ($state['error'] ?? null));
        $report = PrepareProblemReportAction::run((string) $state['what_happened'], $chosen);

        $this->reportTitle = $report->title;
        $this->reportBody = $report->body;
        $this->preparation++;
    }

    /** @return list<RecentErrorData> */
    private function recentErrors(): array
    {
        return $this->recentErrors ??= self::canAccess() ? ReadRecentErrorsAction::run() : [];
    }

    /** @return array<string, string> */
    private function errorOptions(): array
    {
        $options = [];

        foreach ($this->recentErrors() as $error) {
            $name = $error->class === null ? $error->message : class_basename($error->class) . ': ' . $error->message;

            $options[$error->key] = $error->happenedAt->diffForHumans() . ' · ' . Str::limit($name, 110);
        }

        return $options;
    }
}
