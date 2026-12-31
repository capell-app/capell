<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Actions\RepairCopiedPageTextAction;
use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Support\Permissions\SiteAccess;
use Override;

/**
 * Lists the copied pages whose text the upgrade could not put back, until somebody has. It looks only
 * at the texts the upgrade noted, by their ids.
 */
final readonly class CopiedPageTextSiteHealthReportExtender implements SiteHealthReportExtender
{
    private const int SHOWN = 50;

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        $left = UpgradeLogEntry::query()->where('type', 'content_repair')->where('key', RepairCopiedPageTextAction::LEFT_KEY)->first();
        $lost = array_map(intval(...), (array) $left?->metaGet('lost', []));
        $failed = array_map(intval(...), (array) $left?->metaGet('failed', []));

        $noted = [...$lost, ...$failed, ...array_map(intval(...), (array) $left?->metaGet('repaired', []))];

        if ($noted === []) {
            return [];
        }

        $translations = SiteAccess::current()->query(Translation::class)
            ->whereKey($noted)
            ->with('language')
            ->get(['id', 'language_id', 'translatable_id', 'content', 'meta', 'title'])
            // Read as stored: what the cast makes of it depends on the page type.
            // A restored version may hold the document again until the page is saved. A deleted language has no form to mend it in.
            ->filter(static fn (Translation $translation): bool => $translation->getRelation('language') !== null
                && RepairCopiedPageTextAction::isLeft($translation->getRawOriginal('content'), $translation->getRawOriginal('meta')));
        $pages = SiteAccess::current()->query(Page::class)
            ->withTrashed()
            ->whereKey($translations->pluck('translatable_id')->all())
            ->get()
            ->keyBy('id');
        $checks = [];

        foreach ($translations as $translation) {
            $page = $pages->get($translation->translatable_id);
            if (! $page instanceof Page) {
                continue;
            }

            if (count($checks) >= self::SHOWN) {
                continue;
            }

            $isLost = in_array($translation->getRawOriginal('content'), RepairCopiedPageTextAction::LOST_TEXTS, true);

            $checks[] = new DiagnosticCheckData(
                status: 'amber',
                label: (string) __('capell-admin::message.copied_page_text_label', ['page' => $page->name, 'language' => $translation->language->name]),
                detail: (string) ($isLost ? __('capell-admin::message.copied_page_text_lost') : __('capell-admin::message.copied_page_text_failed')),
                remediation: (string) ($isLost ? __('capell-admin::message.copied_page_text_lost_remedy') : __('capell-admin::message.copied_page_text_failed_remedy')),
                fixUrl: ! $page->trashed() && PageResource::canEdit($page) ? PageResource::getUrl('edit', ['record' => $page]) : null,
            );
        }

        return $checks === [] ? [] : [new DiagnosticSectionData((string) __('capell-admin::message.copied_page_text_section'), $checks)];
    }
}
