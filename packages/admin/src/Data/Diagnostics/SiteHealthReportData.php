<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Diagnostics;

use Spatie\LaravelData\Data;

final class SiteHealthReportData extends Data
{
    /**
     * @param  list<DiagnosticCheckData>  $optimizerReadiness
     * @param  list<DiagnosticCheckData>  $environment
     * @param  list<DiagnosticSectionData>  $extraSections
     */
    public function __construct(
        public readonly array $optimizerReadiness,
        public readonly array $environment,
        public readonly array $extraSections = [],
    ) {}

    public function hasRedChecks(): bool
    {
        return collect($this->sections())
            ->flatMap(fn (DiagnosticSectionData $section): array => $section->checks)
            ->contains(fn (DiagnosticCheckData $check): bool => $check->isRed());
    }

    /**
     * Counts across every check, for Site health and for the dashboard's Health card.
     *
     * @return array{failing: int, warnings: int, notes: int, passing: int}
     */
    public function counts(): array
    {
        $checks = collect($this->sections())->flatMap(fn (DiagnosticSectionData $section): array => $section->checks);

        return [
            'failing' => $checks->filter(fn (DiagnosticCheckData $check): bool => $check->fails())->count(),
            'warnings' => $checks->filter(fn (DiagnosticCheckData $check): bool => $check->needsAttention())->count(),
            'notes' => $checks->filter(fn (DiagnosticCheckData $check): bool => $check->isNote())->count(),
            'passing' => $checks->filter(fn (DiagnosticCheckData $check): bool => $check->passes())->count(),
        ];
    }

    /**
     * @return list<DiagnosticSectionData>
     */
    public function sections(): array
    {
        return [
            new DiagnosticSectionData(
                label: (string) __('capell-admin::generic.site_health_optimizer'),
                checks: $this->optimizerReadiness,
            ),
            new DiagnosticSectionData(
                label: (string) __('capell-admin::generic.site_health_environment'),
                checks: $this->environment,
            ),
            ...$this->extraSections,
        ];
    }
}
