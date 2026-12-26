<?php

declare(strict_types=1);

use Capell\Admin\Actions\ProblemReports\PrepareProblemReportAction;
use Capell\Admin\Actions\ProblemReports\ReadRecentErrorsAction;
use Capell\Admin\Actions\ProblemReports\ResolveSiteWordsAction;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\ReportProblemPage;
use Capell\Admin\Models\FailedJob;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->problemLog = tempnam(sys_get_temp_dir(), 'capell-problem-log');
    config()->set('logging.default', 'problem-report-test');
    config()->set('logging.channels.problem-report-test', ['driver' => 'single', 'path' => $this->problemLog]);
});

afterEach(function (): void {
    unlink($this->problemLog);
});

function actingAsProblemReporter(): void
{
    Permission::findOrCreate('View:SiteHealthPage', 'web');
    test()->actingAsAdmin(['name' => 'Petra Müller']);
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');
}

function writeProblemLog(string $log): void
{
    file_put_contents(test()->problemLog, $log);
}

/** @return array<string, string> The errors on offer, in the order shown. */
function offeredErrors(Testable $page): array
{
    return $page->instance()->form->getComponent('error')->getOptions();
}

const DUPLICATE_ENTRY_LOG = <<<'LOG'
    [2026-12-26 09:10:11] production.INFO: Petra Müller signed in {"ip":"10.0.4.9"}
    [2026-12-26 09:12:13] production.ERROR: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'petra@baeckerei-huber.de' for key 'users.email' (Connection: mysql, Host: 10.0.4.7, Database: huber_live, SQL: insert into `users` (`name`) values (Petra Müller)) {"userId":7,"exception":"[object] (Illuminate\\Database\\QueryException(code: 23000): SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'petra@baeckerei-huber.de' for key 'users.email' (Connection: mysql, Host: 10.0.4.7, Database: huber_live, SQL: insert into `users` (`name`) values (Petra Müller)) at /var/www/huber-live/vendor/laravel/framework/src/Illuminate/Database/Connection.php:824)
    [stacktrace]
    #0 /var/www/huber-live/vendor/laravel/framework/src/Illuminate/Database/Connection.php(778): Illuminate\\Database\\Connection->runQueryCallback('insert into `us...', Array, Object(Closure))
    #1 /var/www/huber-live/app/Bakery/HuberOrders.php(12): HuberOrders->save('Petra')
    #2 /var/www/huber-live/vendor/capell-app/core/src/Models/Page.php(90): Illuminate\\Database\\Eloquent\\Model->save()
    #3 {main}
    "}

    LOG;

it('is only for somebody who may open Site health and reach every site', function (): void {
    Permission::findOrCreate('View:SiteHealthPage', 'web');

    test()->actingAsUser();
    test()->get(ReportProblemPage::getUrl())->assertForbidden();

    // May open Site health, but holds no role that reaches every site: a log can hold another site's error.
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');
    expect(ReportProblemPage::canAccess())->toBeFalse()
        ->and(CapellAdmin::getUserMenuItems(auth()->user()))->not->toHaveKey('report-problem');

    actingAsProblemReporter();
    expect(ReportProblemPage::canAccess())->toBeTrue()
        ->and(CapellAdmin::getUserMenuItems(auth()->user()))->toHaveKey('report-problem');
});

it('stops an open page once the right to use it is gone', function (): void {
    writeProblemLog(DUPLICATE_ENTRY_LOG);
    actingAsProblemReporter();
    $page = Livewire::test(ReportProblemPage::class)->set('data.what_happened', 'Saving failed');

    test()->actingAsUser();

    $page->call('prepare')->assertForbidden();
});

it('writes a report from the typed words, the versions and the chosen error, without private details', function (string $locale, string $typed, string $kept): void {
    app()->setLocale($locale);
    Http::preventStrayRequests();
    actingAsProblemReporter();
    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->createOne(['name' => 'Bäckerei Huber']);
    $record = Page::factory()->site($site)->createOne();
    $record->translations()->delete();
    $record->translations()->save(Translation::factory()->language($language)->make(['title' => 'Unsere Speisekarte']));
    writeProblemLog(DUPLICATE_ENTRY_LOG);

    $page = Livewire::test(ReportProblemPage::class);
    $errors = offeredErrors($page);
    expect($errors)->toHaveCount(1);

    $page->set('data.what_happened', $typed)
        ->set('data.error', array_key_first($errors))
        ->call('prepare')
        ->assertHasNoErrors();

    $report = $page->get('reportTitle') . "\n" . $page->get('reportBody');

    expect($report)
        ->toContain($kept)
        ->toContain('PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
        ->toContain('Laravel ')
        ->toContain('Capell ')
        ->toContain(QueryException::class)
        ->toContain('1062 Duplicate entry')
        ->toContain('laravel/framework/src/Illuminate/Database/Connection.php:824')
        ->toContain('capell-app/core/src/Models/Page.php:90')
        ->not->toContain('capell-admin::');

    // Nothing private is in the page at all, neither in the list of errors nor in its stored state.
    foreach (['petra@', 'baeckerei-huber', 'huber_live', 'huber-live', 'HuberOrders', '10.0.4', '/var/www', 'insert into'] as $private) {
        expect(str_contains($page->html() . json_encode($page->snapshot), $private))->toBeFalse($private);
    }

    foreach (['Petra', 'Müller', 'Bäckerei', 'Speisekarte'] as $private) {
        expect(str_contains($report, $private))->toBeFalse($private);
    }

    Http::assertNothingSent();
})->with([
    'English' => ['en', 'Petra Müller changed „Unsere Speisekarte“ on Bäckerei Huber and pressed Save', 'pressed Save'],
    'German' => ['de', 'Petra Müller hat „Unsere Speisekarte“ bei Bäckerei Huber geändert und gespeichert', 'geändert und gespeichert'],
]);

it('offers failed background jobs too, newest first and each fault once', function (): void {
    if (! Schema::hasTable('failed_jobs')) {
        Schema::create('failed_jobs', static function ($table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    writeProblemLog(DUPLICATE_ENTRY_LOG);
    actingAsProblemReporter();

    foreach (['2026-12-26 10:00:00', '2026-12-26 11:00:00'] as $index => $failedAt) {
        FailedJob::query()->insert([
            'uuid' => 'job-' . $index,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{"site":"Bäckerei Huber"}',
            'exception' => "Symfony\\Component\\Process\\Exception\\ProcessTimedOutException: The process \"/opt/huber/node build\" exceeded the timeout of 60 seconds. in /var/www/huber-live/vendor/symfony/process/Process.php:1181\nStack trace:\n#0 {main}",
            'failed_at' => $failedAt,
        ]);
    }

    $options = array_values(offeredErrors(Livewire::test(ReportProblemPage::class)));

    expect($options)->toHaveCount(2)
        ->and($options[0])->toContain('ProcessTimedOutException')->not->toContain('huber')
        ->and($options[1])->toContain('QueryException');
});

it('knows the name of a page however its first letter was typed', function (): void {
    actingAsProblemReporter();
    $record = Page::factory()->createOne();
    $record->translations()->delete();
    $record->translations()->save(Translation::factory()->make(['title' => 'Über uns']));

    expect(ResolveSiteWordsAction::run('Die Seite über uns bleibt leer'))->toContain('Über uns')
        ->and(ResolveSiteWordsAction::run('Die Seite bleibt leer'))->not->toContain('Über uns');
});

it('keeps a class of Capell from the log, and names no file when the log has none', function (): void {
    writeProblemLog(<<<'LOG'
        [2026-12-26 09:12:13] production.ERROR: No query results {"exception":"[object] (Illuminate\\Database\\Eloquent\\ModelNotFoundException(code: 0): No query results for model [Capell\\Core\\Models\\Page] unsere-speisekarte at /var/www/huber-live/app/Bread.php:12)
        [stacktrace]
        #0 {main}
        "}
        [2026-12-26 09:10:11] production.ERROR: Connection failed

        LOG);
    actingAsProblemReporter();

    [$exception, $plain] = ReadRecentErrorsAction::run();

    expect($exception->message)->toBe('No query results for model [Capell\Core\Models\Page] […]')
        ->and($exception->location)->toBeNull()
        ->and(PrepareProblemReportAction::run('Saving failed', $exception)->body)
        ->toContain(__('capell-admin::report_problem.body_own_code'))
        ->and(PrepareProblemReportAction::run('Saving failed', $plain)->body)
        ->toContain('Connection failed')
        ->not->toContain(__('capell-admin::report_problem.body_own_code'));
});

it('ignores a chosen error that is not on offer', function (): void {
    actingAsProblemReporter();

    Livewire::test(ReportProblemPage::class)
        ->set('data.what_happened', 'Saving failed')
        ->set('data.error', '../../.env')
        ->call('prepare')
        ->assertSet('reportBody', static fn (?string $body): bool => $body === null || ! str_contains($body, '```'));
});

it('says that a security fault goes the private way, before anything is typed', function (): void {
    actingAsProblemReporter();

    Livewire::test(ReportProblemPage::class)
        ->assertSee(__('capell-admin::report_problem.security_body'))
        ->assertSeeHtml('href="https://github.com/capell-app/capell/security/policy"')
        ->assertDontSeeHtml('data-problem-report');
});

it('sends the person to the issue form only by a link of their own that does not name this site', function (): void {
    actingAsProblemReporter();

    $html = Livewire::test(ReportProblemPage::class)
        ->set('data.what_happened', 'Saving failed')
        ->call('prepare')
        ->html();

    preg_match('~<a\b[^>]*x-bind:href="address"[^>]*>~s', $html, $link);

    expect($link[0] ?? '')
        ->toContain('rel="noopener noreferrer"')
        ->toContain('referrerpolicy="no-referrer"')
        ->toContain('target="_blank"');

    // The form the link names has to be there, with the field it fills.
    $form = file_get_contents(dirname(__DIR__, 5) . '/.github/ISSUE_TEMPLATE/' . ReportProblemPage::ISSUE_TEMPLATE);
    expect($form)->toContain('id: report');
});
