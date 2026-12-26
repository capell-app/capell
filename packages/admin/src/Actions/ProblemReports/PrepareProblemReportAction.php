<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\ProblemReports;

use Capell\Admin\Data\ProblemReports\ProblemReportData;
use Capell\Admin\Data\ProblemReports\RecentErrorData;
use Capell\Admin\Support\ProblemReports\ReportTextCleaner;
use Capell\Core\Facades\CapellCore;
use Composer\InstalledVersions;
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

    private const string FOUNDATION = '~^capell-app/(?:core|admin|frontend|installer|marketplace|capell)$~';

    public function __construct(private readonly ReportTextCleaner $cleaner) {}

    public function handle(string $whatHappened, ?RecentErrorData $error = null): ProblemReportData
    {
        $whatHappened = $this->cleaner->clean($whatHappened, ResolveSiteWordsAction::run($whatHappened));

        $body = '## ' . __('capell-admin::report_problem.body_what_happened') . "\n\n" . $whatHappened
            . "\n\n## " . __('capell-admin::report_problem.body_versions') . "\n\n" . $this->versions();

        if ($error instanceof RecentErrorData) {
            $body .= "\n\n## " . __('capell-admin::report_problem.body_error') . "\n\n" . $this->error($error);
        }

        return new ProblemReportData(
            title: Str::limit(Str::squish(Str::before($whatHappened, "\n")), 80, '…', preserveWords: true),
            body: $body,
        );
    }

    private function versions(): string
    {
        $lines = [
            'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'Laravel ' . $this->version(app()->version()),
            'Capell ' . $this->version(CapellCore::getInstalledPrettyVersion('capell-app/core')),
        ];

        $extensions = array_unique([
            ...array_filter(InstalledVersions::getInstalledPackages(), static fn (string $name): bool => str_starts_with($name, 'capell-app/')),
            ...CapellCore::getInstalledPackages()->keys()->all(),
        ]);
        sort($extensions);
        $others = 0;

        foreach ($extensions as $name) {
            if (preg_match(self::FOUNDATION, $name) === 1) {
                continue;
            }

            // An extension from somebody else can be named after the customer it was made for.
            if (! str_starts_with($name, 'capell-app/')) {
                $others++;

                continue;
            }

            $lines[] = $name . ' ' . $this->version(CapellCore::getInstalledPrettyVersion($name));
        }

        if ($others > 0) {
            $lines[] = trans_choice('capell-admin::report_problem.body_other_extensions', $others, ['count' => $others]);
        }

        return '- ' . implode("\n- ", $lines);
    }

    /** A development version is named after a branch, which can be called anything. */
    private function version(?string $version): string
    {
        return $version !== null && preg_match('~^v?\d+(?:\.\w+)*(?:-(?:alpha|beta|rc)[.\d]*)?$~i', $version) === 1
            ? $version
            : (string) __('capell-admin::report_problem.body_development_version');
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
