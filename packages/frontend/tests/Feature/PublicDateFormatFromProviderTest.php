<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Feature;

use Capell\Core\Support\Dates\DisplayDate;
use Capell\Frontend\Tests\FrontendTestCase;
use Illuminate\Support\ServiceProvider;
use Override;

/** An application may set the date format in its own provider, which starts after Capell's. */
final class PublicDateFormatFromProviderTest extends FrontendTestCase
{
    public function test_public_pages_follow_a_format_set_in_the_applications_own_provider(): void
    {
        $this->assertSame('d.m.Y', DisplayDate::dateFormat());
        $this->assertSame('d.m.Y', config('capell-frontend.date_format'));
    }

    #[Override]
    protected function getPackageProviders($app): array
    {
        $provider = new class($app) extends ServiceProvider
        {
            public function boot(): void
            {
                config()->set('capell.date_formats.date', 'd.m.Y');
            }
        };

        return [...parent::getPackageProviders($app), $provider::class];
    }
}
