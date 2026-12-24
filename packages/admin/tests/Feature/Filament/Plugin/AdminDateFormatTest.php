<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Notifications\PasswordChangedNotification;
use Capell\Core\Models\Page;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('writes dates in tables and in detail views one way', function (): void {
    Filament::bootCurrentPanel();

    $table = Livewire::test(ListPages::class)->instance()->getTable();
    $schema = Livewire::test(SettingsPage::class)->instance()->form;

    expect([$table->getDefaultDateDisplayFormat(), $table->getDefaultDateTimeDisplayFormat()])->toBe(['j M Y', 'j M Y, H:i'])
        ->and([$schema->getDefaultDateDisplayFormat(), $schema->getDefaultDateTimeDisplayFormat()])->toBe(['j M Y', 'j M Y, H:i']);
});

it('follows one setting in a list, a detail view, the Publish panel and an email', function (): void {
    config()->set('capell.date_formats', ['date' => 'd.m.Y', 'date_time' => 'd.m.Y g:i A']);
    Date::setTestNow(CarbonImmutable::parse('2027-07-13 19:30', 'UTC'));
    Filament::bootCurrentPanel();
    $page = Page::factory()->createOne(['visible_from' => CarbonImmutable::parse('2027-07-01 14:05', 'UTC')]);

    $table = Livewire::test(ListPages::class)->instance()->getTable();
    $schema = Livewire::test(SettingsPage::class)->instance()->form;
    $email = implode(' ', (new PasswordChangedNotification)->toMail(User::factory()->createOne())->introLines);

    expect([$table->getDefaultDateDisplayFormat(), $table->getDefaultDateTimeDisplayFormat()])->toBe(['d.m.Y', 'd.m.Y g:i A'])
        ->and([$schema->getDefaultDateDisplayFormat(), $schema->getDefaultDateTimeDisplayFormat()])->toBe(['d.m.Y', 'd.m.Y g:i A'])
        ->and($email)->toContain('13.07.2027 7:30 PM');

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertSee('01.07.2027 2:05 PM')
        ->assertDontSee('1 Jul 2027');
});

it('keeps the format an application chose for itself', function (): void {
    Table::configureUsing(
        fn (Table $table): Table => $table->defaultDateTimeDisplayFormat('Y-m-d H:i'),
        during: function (): void {
            Filament::bootCurrentPanel();

            $table = Livewire::test(ListPages::class)->instance()->getTable();

            expect($table->getDefaultDateTimeDisplayFormat())->toBe('Y-m-d H:i')
                ->and($table->getDefaultDateDisplayFormat())->toBe('j M Y');
        },
    );
});
