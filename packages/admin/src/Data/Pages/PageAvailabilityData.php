<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Admin\Data\RecordStateData;
use Capell\Core\Contracts\Pageable;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class PageAvailabilityData extends Data
{
    public function __construct(
        public readonly int $totalUrlCount,
        public readonly int $activeUrlCount,
        public readonly int $disabledUrlCount,
        /** Why visitors cannot open the page, when they cannot. */
        public readonly ?RecordStateData $reason = null,
    ) {}

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>  $page
     */
    public static function fromPage(Model&Pageable $page, ?RecordStateData $reason = null): self
    {
        $urls = $page->relationLoaded('pageUrls') ? $page->getRelation('pageUrls') : $page->pageUrls()->get();
        $totalUrlCount = $urls->count();
        $activeUrlCount = $urls->where('status', true)->count();

        return new self(
            totalUrlCount: $totalUrlCount,
            activeUrlCount: $activeUrlCount,
            disabledUrlCount: $totalUrlCount - $activeUrlCount,
            reason: $reason,
        );
    }

    public function state(): ?RecordStateData
    {
        if ($this->reason instanceof RecordStateData) {
            return $this->reason;
        }

        if ($this->activeUrlCount === 0) {
            return new RecordStateData(
                key: 'no_active_url',
                label: (string) __('capell-admin::table.page_availability_no_active_url'),
                description: (string) __('capell-admin::table.page_availability_no_active_url_tooltip'),
                color: 'danger',
                icon: Heroicon::OutlinedEyeSlash,
                priority: 10,
            );
        }

        if ($this->disabledUrlCount > 0) {
            return new RecordStateData(
                key: 'some_urls_disabled',
                label: trans_choice(
                    'capell-admin::table.page_availability_some_urls_disabled',
                    $this->disabledUrlCount,
                    ['count' => $this->disabledUrlCount],
                ),
                description: trans_choice(
                    'capell-admin::table.page_availability_some_urls_disabled_tooltip',
                    $this->disabledUrlCount,
                    ['count' => $this->disabledUrlCount],
                ),
                color: 'warning',
                icon: Heroicon::OutlinedEyeSlash,
                priority: 10,
            );
        }

        return null;
    }
}
