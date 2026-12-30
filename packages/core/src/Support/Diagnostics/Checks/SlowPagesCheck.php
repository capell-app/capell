<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\SlowPages\SlowPageSettings;

/** Names the slowest pages of the last week. Advisory only: a slow page is still answered, so it never blocks a deploy. */
final class SlowPagesCheck extends AbstractDoctorCheck
{
    public const string ID = 'core.pages.slow';

    private const int NAMED = 3;

    public function __construct(private readonly ListSlowPagesAction $slowPages) {}

    protected function id(): string
    {
        return self::ID;
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $label = (string) __('capell-core::health.slow_pages.label');

        if (! SlowPageSettings::enabled()) {
            return new DoctorCheckResultData(label: $label, passed: true, message: (string) __('capell-core::health.slow_pages.disabled'), severity: $this->severity());
        }

        $pages = $this->slowPages->handle(self::NAMED);

        if ($pages === []) {
            return new DoctorCheckResultData(label: $label, passed: true, message: (string) __('capell-core::health.slow_pages.none'), severity: $this->severity());
        }

        return new DoctorCheckResultData(
            label: $label,
            passed: false,
            message: (string) __('capell-core::health.slow_pages.slowest', [
                'pages' => implode('; ', array_map($this->line(...), $pages)),
            ]),
            remediation: (string) __('capell-core::health.slow_pages.remediation'),
            severity: $this->severity(),
            evidence: ['pages' => array_map(static fn (SlowPageData $page): array => [
                'name' => $page->name,
                'usual_ms' => $page->usualMilliseconds,
                'worst_ms' => $page->worstMilliseconds,
                'times' => $page->times,
                'cause' => $page->cause()->value,
            ], $pages)],
        );
    }

    private function line(SlowPageData $page): string
    {
        $measured = ['page' => $page->plainName(), 'seconds' => SlowPageData::seconds($page->usualMilliseconds), 'count' => $page->times];

        return $page->isUpdate
            ? trans_choice('capell-core::health.slow_pages.update', $page->times, $measured)
            : trans_choice('capell-core::health.slow_pages.page', $page->times, $measured);
    }
}
