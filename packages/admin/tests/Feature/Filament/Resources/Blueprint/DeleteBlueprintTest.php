<?php

declare(strict_types=1);

use Capell\Admin\Contracts\ValidationSubscriber;
use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\Subscriber\SubscriberRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('type');

it('says so when an extension keeps a type from being deleted', function (bool $bulk): void {
    // Bug caught: the window closed, the type was still there, and nobody said why.
    test()->actingAsAdmin();
    $guard = new class implements ValidationSubscriber
    {
        public function handle(string $event, object $context): void {}

        public function validate(string $event, object $context): bool
        {
            return ! $context instanceof Blueprint || $context->key !== 'service';
        }
    };
    resolve(SubscriberRegistry::class)->subscribe($guard::class);
    $kept = Blueprint::factory()->page()->createOne(['key' => 'service', 'name' => 'Service']);
    $page = Livewire::test(ManageBlueprints::class)->filterTable('built_in', null);

    $bulk
        ? $page->selectTableRecords([$kept->id])->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        : $page->callAction(TestAction::make(DeleteAction::class)->table($kept));

    $page->assertNotified(__('capell-admin::message.type_not_deletable', ['name' => 'Service']));
    expect($kept->fresh()?->trashed())->toBeFalse();
})->with(['one' => [false], 'several at once' => [true]]);
