<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Actions\ApplySiteSpecToSiteAction;
use Capell\Core\Actions\PlanSiteSpecAction;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanData;
use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Exceptions\GuidedSetupRefusedException;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\FirstRun\GuidedSetupLogo;
use Capell\Core\Support\FirstRun\GuidedSetupStateMemo;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Creates the pages a person chose in guided setup and records that setup is done. The pages are
 * written by the SiteSpec apply path and stay private until the site is published.
 *
 * It writes only to a site that is still exactly as the installer left it. The install's public
 * placeholder home page stays as it is until the person publishes, so the site never shows nothing
 * at its address; the pages setup adds are private drafts. The site row is locked
 * and checked inside the transaction before anything is applied, so a repeated or concurrent
 * submit, or a request aimed at a live or half-built site, is refused instead of overwriting it.
 */
final class CompleteGuidedSetupAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  string|null  $logo  The uploaded logo's path on the guided setup logo disk; it is attached when the site is published
     *
     * @throws GuidedSetupRefusedException when guided setup is not owed to the site or it already holds work
     */
    public function handle(GuidedSetupInputData $input, Site $site, ?string $logo = null): SiteSpecPlanData
    {
        $spec = BuildGuidedSetupSpecAction::run($input, $site);

        $plan = DB::transaction(function () use ($input, $site, $spec, $logo): SiteSpecPlanData {
            $locked = Site::query()->lockForUpdate()->whereKey($site->getKey())->firstOrFail();
            $refusal = ResolveGuidedSetupStateAction::refusalFor($locked);

            throw_if($refusal === ResolveGuidedSetupStateAction::REASON_SET_UP, GuidedSetupRefusedException::alreadySetUp((int) $locked->getKey()));
            throw_if($refusal === ResolveGuidedSetupStateAction::REASON_EXISTING_WORK, GuidedSetupRefusedException::hasExistingWork((int) $locked->getKey()));

            $this->useTheme($locked, $spec);
            // Each draft goes live on its own later, so it is not marked as hidden from search engines.
            // The person chose these pages and this look just now, on a site that holds no work yet.
            $plan = SiteSpecWrites::overChanges(static fn (): SiteSpecPlanData => ApplySiteSpecToSiteAction::run($spec, $locked, hideDrafts: false));
            $this->rename($locked, $spec->site->name);

            // Re-read after the apply, which writes its own meta, so nothing recorded alongside is lost.
            $fresh = Site::query()->whereKey($locked->getKey())->firstOrFail();
            $meta = is_array($fresh->meta) ? $fresh->meta : [];
            $drafts = $this->createdDrafts($spec, $fresh);
            $meta['guided_setup'] = [
                ...(array) data_get($meta, 'guided_setup', []),
                'preset_key' => $input->presetKey,
                'page_slugs' => $input->pageSlugs,
                'tagline' => $input->tagline,
                'public_contact' => $input->publicContact,
                'theme_key' => $input->themeKey,
                'primary_colour' => $input->primaryColour,
                'type_pairing' => $input->typePairing,
                'look_preset' => $input->lookPreset,
                // Held privately until the person publishes: the logo must not reach a live site before then.
                'logo' => GuidedSetupLogo::path($logo) !== null ? $logo : null,
                // Publish works from what was created when the preset is gone by then.
                'spec' => $spec->toArray(),
                'page_uuids' => $drafts,
                'track' => $input->track->value,
                // The page the last step asks the person to change and restore: the sample page on the developer track, the home page otherwise.
                'try_it_page_uuid' => $this->tryItPageUuid($input->track, $drafts, $fresh),
                'completed_at' => now()->toIso8601String(),
            ];
            $fresh->forceFill(['meta' => $meta])->save();
            $site->setRawAttributes($fresh->getAttributes(), true);

            return $plan;
        });

        resolve(GuidedSetupStateMemo::class)->flush();

        return $plan;
    }

    /**
     * The theme the person chose becomes the site's, and their main colour goes where the visual editor's theme
     * panel keeps it, for buttons and links alike, so they can still change it there.
     */
    private function useTheme(Site $site, CapellSiteSpecData $spec): void
    {
        $theme = Theme::query()->where('key', $spec->theme->key)->first();

        if (! $theme instanceof Theme) {
            return;
        }

        if ((int) $site->theme_id !== (int) $theme->getKey()) {
            $site->update(['theme_id' => $theme->getKey()]);
            $site->setRelation('theme', $theme);
        }

        $colour = $spec->theme->colors->primary;

        if (blank($colour)) {
            return;
        }

        $settings = resolve(ThemeStudioSettings::class);
        $settings->themeOverrides = [
            ...$settings->themeOverrides,
            $theme->key => [...(array) ($settings->themeOverrides[$theme->key] ?? []), 'primaryColor' => $colour, 'accentColor' => $colour],
        ];
        $settings->save();
    }

    /** The name goes everywhere visitors see it: a title that still carries the old name follows, one somebody wrote stays. */
    private function rename(Site $site, string $name): void
    {
        $before = (string) $site->name;
        $site->update(['name' => $name]);

        foreach ($site->translations()->where('title', $before)->get() as $translation) {
            $translation->update(['title' => $name]);
        }
    }

    /** @param  list<string>  $drafts */
    private function tryItPageUuid(GuidedSetupTrack $track, array $drafts, Site $site): ?string
    {
        if ($track === GuidedSetupTrack::Developer && $drafts !== []) {
            return $drafts[0];
        }

        $home = Page::query()->where('site_id', $site->getKey())->homePage()->orderBy('id')->first();

        return $home instanceof Page ? (string) $home->uuid : null;
    }

    /**
     * The pages this setup created, still private drafts; the install's own home page is not one of them.
     *
     * @return list<string>
     */
    private function createdDrafts(CapellSiteSpecData $spec, Site $site): array
    {
        $uuids = [];

        foreach (PlanSiteSpecAction::make()->existingPagesBySlug($spec, $site) as $found) {
            $page = $found['page'];

            if (ResolveGuidedSetupStateAction::isPrivateDraft($page) && ! Page::query()->homePage()->whereKey($page->getKey())->exists()) {
                $uuids[] = (string) $page->uuid;
            }
        }

        return $uuids;
    }
}
