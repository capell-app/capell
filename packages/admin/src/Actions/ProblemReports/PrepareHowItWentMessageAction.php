<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\ProblemReports;

use Capell\Admin\Data\ProblemReports\ProblemReportData;
use Capell\Admin\Enums\HowItWentAnswerEnum;
use Capell\Admin\Support\ProblemReports\ReportTextCleaner;
use Capell\Admin\Support\ProblemReports\VersionList;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Writes the message about somebody's first publish from their answer and their own words, cleaned like a
 * problem report. The versions are added only where something got in the way. It sends and stores nothing.
 *
 * @method static ProblemReportData run(HowItWentAnswerEnum $answer, string $note = '')
 */
final class PrepareHowItWentMessageAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ReportTextCleaner $cleaner, private readonly VersionList $versions) {}

    public function handle(HowItWentAnswerEnum $answer, string $note = ''): ProblemReportData
    {
        $note = $this->cleaner->clean($note, ResolveSiteWordsAction::run($note));

        $body = '## ' . __('capell-admin::how_it_went.body_question') . "\n\n" . $answer->label();

        if ($note !== '') {
            $body .= "\n\n" . $note;
        }

        if ($answer === HowItWentAnswerEnum::GotInTheWay) {
            $body .= "\n\n## " . __('capell-admin::report_problem.body_versions') . "\n\n" . $this->versions->toMarkdown();
        }

        return new ProblemReportData(
            title: (string) __('capell-admin::how_it_went.message_title', ['answer' => $answer->label()]),
            body: $body,
        );
    }
}
