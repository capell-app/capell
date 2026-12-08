<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostPanelProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Override;

/**
 * In an embedded install Filament's global export download is also the host's own. Capell takes the
 * route over to serve each download through the Capell panel it was started in, but an export the host
 * started itself, or started before Capell was installed, is still downloaded exactly as Filament serves it.
 */
final class EmbeddedTransferDownloadTest extends AdminTestCase
{
    public function test_a_host_export_with_no_capell_origin_downloads_as_filament_serves_it(): void
    {
        [$owner, $url] = $this->hostExport();

        $this->actingAs($owner)->get($url)->assertOk()->assertDownload('host-export.csv');
    }

    public function test_a_host_export_is_still_held_to_filaments_download_authentication(): void
    {
        [$owner, $url] = $this->hostExport();

        // Signed out: Filament's own 401, not Capell's sign-in redirect or its origin refusal.
        $this->get($url)->assertUnauthorized();
        // Signed in as another person: Filament's own rule for who may download an export.
        $this->actingAs(User::factory()->createOne())->get($url)->assertForbidden();
        $this->assertNotNull($owner);
    }

    /** The import failures download has the same route takeover, so a host import is also Filament's to serve. */
    public function test_a_host_imports_failed_rows_download_for_its_owner_only(): void
    {
        Schema::create('imports', static function (Blueprint $table): void {
            $table->id();
            $table->timestamp('completed_at')->nullable();
            $table->string('file_name');
            $table->string('file_path');
            $table->string('importer');
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('successful_rows')->default(0);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
        Schema::create('failed_import_rows', static function (Blueprint $table): void {
            $table->id();
            $table->json('data');
            $table->foreignId('import_id')->constrained()->cascadeOnDelete();
            $table->text('validation_error')->nullable();
            $table->timestamps();
        });
        Site::factory()->createOne();
        $owner = User::factory()->createOne();
        $import = new Import;
        $import->forceFill(['file_name' => 'host.csv', 'file_path' => 'host.csv', 'importer' => Importer::class, 'total_rows' => 1, 'user_id' => $owner->getKey()])->save();
        $url = URL::signedRoute('filament.imports.failed-rows.download', ['authGuard' => 'web', 'import' => $import], absolute: false);

        $this->actingAs($owner)->get($url)->assertOk();
        $this->actingAs(User::factory()->createOne())->get($url)->assertForbidden();
    }

    public function test_an_export_started_in_a_capell_panel_still_goes_to_that_panel(): void
    {
        [$owner, $url, $export] = $this->hostExport();
        DB::table(TableName::resolve('admin_transfer_origins'))->insert([
            'transfer_type' => 'export',
            'transfer_key' => (string) $export->getKey(),
            'panel' => 'backoffice',
            'host' => request()->getHttpHost(),
        ]);

        $this->actingAs($owner)->get($url)->assertRedirectContains('/backoffice/capell/exports/');
    }

    /** @return list<class-string> */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = true;
        $app->make(Repository::class)->set('capell.install.mode', 'embedded');

        parent::getEnvironmentSetUp($app);
    }

    /**
     * An export the host started without Capell, its owner and Filament's signed download URL for it.
     *
     * @return array{0: User, 1: string, 2: Export}
     */
    private function hostExport(): array
    {
        Schema::create('exports', static function (Blueprint $table): void {
            $table->id();
            $table->timestamp('completed_at')->nullable();
            $table->string('file_disk');
            $table->string('file_name')->nullable();
            $table->string('exporter');
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('successful_rows')->default(0);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Site::factory()->createOne();
        $owner = User::factory()->createOne();
        $export = new Export;
        $export->forceFill(['file_disk' => 'local', 'file_name' => 'host-export', 'exporter' => 'exporter', 'total_rows' => 1, 'user_id' => $owner->getKey()])->save();

        Storage::fake('local');
        Storage::disk('local')->put($export->getFileDirectory() . '/headers.csv', "name\n");
        Storage::disk('local')->put($export->getFileDirectory() . '/0000000000000001.csv', "host\n");

        return [$owner, URL::signedRoute('filament.exports.download', ['authGuard' => 'web', 'export' => $export, 'format' => 'csv'], absolute: false), $export];
    }
}
