<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\ProblemReports;

use Capell\Admin\Data\ProblemReports\ProblemReportData;
use Capell\Admin\Data\ProblemReports\RecentErrorData;
use Capell\Admin\Support\ProblemReports\ReportTextCleaner;
use Capell\Admin\Support\ProblemReports\VersionList;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Writes the text of a problem report from what the person typed, the versions in use and one error they chose.
 * It sends nothing and stores nothing.
 *
 * @method static ProblemReportData run(string $whatHappened, ?RecentErrorData $error = null)
 */
final class PrepareProblemReportAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ReportTextCleaner $cleaner, private readonly VersionList $versions) {}

    public function handle(string $whatHappened, ?RecentErrorData $error = null): ProblemReportData
    {
        $whatHappened = $this->cleaner->clean($whatHappened, ResolveSiteWordsAction::run($whatHappened));

        $body = '## ' . __('capell-admin::report_problem.body_what_happened') . "\n\n" . $whatHappened
            . "\n\n## " . __('capell-admin::report_problem.body_versions') . "\n\n" . $this->versions->toMarkdown();

        if ($error instanceof RecentErrorData) {
            $body .= "\n\n## " . __('capell-admin::report_problem.body_error') . "\n\n" . $this->error($error);
        }

        return new ProblemReportData(
            title: Str::limit(Str::squish(Str::before($whatHappened, "\n")), 80, '…', preserveWords: true),
            body: $body,
        );
    }

    private function error(RecentErrorData $error): string
    {
        $lines = array_filter([
            $error->class,
            $error->message,
            $error->location ?? (string) __('capell-admin::report_problem.body_own_code'),
            ...array_map(static fn (string $frame): string => '  ' . $frame, array_values(array_diff($error->trace, [$error->location]))),
        ]);

        return "```text\n" . implode("\n", $lines) . "\n```";
    }
}
