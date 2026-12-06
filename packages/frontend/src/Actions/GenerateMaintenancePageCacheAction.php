<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\PublicRead\PublishPublicArtefactAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Frontend\Contracts\StaticMaintenancePageStore;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Capell\Frontend\Support\Maintenance\MaintenancePagePathResolver;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Support\Facades\Date;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @method static array<int, array<string, mixed>> run(Site $site)
 */
final class GenerateMaintenancePageCacheAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly MaintenancePagePathResolver $pathResolver,
        private readonly MaintenanceManifestStore $manifestStore,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function handle(Site $site): array
    {
        return resolve(FrontendState::class)->preserving(fn (): array => $this->generate($site));
    }

    /** @return array<int, array<string, mixed>> */
    private function generate(Site $site): array
    {
        throw_unless(app()->bound(StaticMaintenancePageStore::class), RuntimeException::class, 'No static maintenance page store is registered.');

        $store = resolve(StaticMaintenancePageStore::class);
        $site->loadMissing(['language', 'siteDomains.language', 'theme', 'translations', 'logo']);

        $page = resolve(PageCreator::class)->createMaintenancePage($site, $site->getAllLanguages());
        $domains = [];

        // The rules these pages are rendered under; checked again as each is written.
        $builtUnder = resolve(PublicReadEligibilityState::class)->freshStamp((int) $site->getKey());

        $site->siteDomains->each(function (SiteDomain $siteDomain) use ($page, $site, $store, $builtUnder, &$domains): void {
            $language = $siteDomain->language ?? $site->language;

            if (! $language instanceof Language) {
                return;
            }

            // Static files are public: check them as public output whoever triggered generation.
            resolve(FrontendState::class)->setFrontendData('renderAudience', FrontendRenderAudience::Public);
            $html = RenderPlainMaintenancePageAction::run($site, $page, $language);
            AssertPublicRenderContractAction::run(new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html']));
            $path = $this->pathResolver->pathForDomain($siteDomain);

            // Served without Laravel: written only if the public-read rules it
            // was rendered under still hold (else Laravel renders it).
            if (! PublishPublicArtefactAction::run($store, $site->id, $builtUnder, [], static function (PublicArtefactPermit $permit) use ($store, $path, $html): bool {
                $store->put($permit, $path, $html);

                return true;
            })) {
                return;
            }

            $domains[] = [
                'scheme' => $siteDomain->getAttributes()['scheme'] ?? null,
                'port' => $siteDomain->port,
                'domain' => $siteDomain->domain,
                'path' => $siteDomain->path ?? '/',
                'site_id' => $site->id,
                'site_domain_id' => $siteDomain->id,
                'language_id' => $language->id,
                'file' => $path,
                'generated_at' => Date::now()->toIso8601String(),
            ];
        });

        $this->manifestStore->replaceSiteDomains($site->id, $domains);

        return $domains;
    }
}
