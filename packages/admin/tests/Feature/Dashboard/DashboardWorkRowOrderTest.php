<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('leads the work row with needs attention, then approvals, then drafts when no order has been saved', function (): void {
    config()->set('capell-admin.dashboard.work_first.enabled', false);
    test()->actingAsAdmin(['id' => 4012]);
    Site::factory()->createOne(['id' => 1014]);
    app()->instance(DashboardApprovalsDataProvider::class, new class implements DashboardApprovalsDataProvider
    {
        #[Override]
        /** @param list<int> $retainedPageIds */
        public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
        {
            return new DashboardApprovalsData(true, true, false, 0, 0, null, []);
        }
    });

    expect(AdminSettings::instance()->widget_order)->not->toHaveKeys(['needs_attention', 'approvals', 'your_work']);

    Livewire::test(CapellDashboard::class)
        ->assertSuccessful()
        ->assertSeeInOrder([
            'wire:name="capell.admin.filament.widgets.dashboard.needs-attention-filament-widget"',
            'wire:name="capell.admin.filament.widgets.dashboard.work-first.approvals-widget"',
            'wire:name="capell.admin.filament.widgets.dashboard.work-first.personal-drafts-widget"',
        ], escape: false);
});
