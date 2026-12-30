<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\ApplySiteSpecToSiteAction;
use Capell\Core\Actions\BuildSiteFromSpecFileAction;
use Capell\Core\Actions\FindIgnoredSiteSpecFieldsAction;
use Capell\Core\Actions\PlanSiteSpecAction;
use Capell\Core\Actions\PublishSiteSpecSiteAction;
use Capell\Core\Actions\ReadSiteSpecFileAction;
use Capell\Core\Data\SiteSpec\SiteSpecPlanData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanItemData;
use Capell\Core\Enums\SiteSpecPlanAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\SiteSpec\SiteSpecHasher;
use Capell\Core\Support\SiteSpec\SiteSpecTextDiff;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Console\Command\Command as CommandAlias;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

final class ImportSiteSpecCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:site-spec-import
        {spec : Absolute or application-relative path to a Capell SiteSpec JSON file}
        {--audit-private : List the existing imported pages without changing publication state}
        {--repair-private : Repair a legacy private import after reviewing its publication decisions}
        {--keep-published=* : Original spec slugs whose later publication decisions must be preserved}
        {--overwrite-shared : When creating a new site, replace an existing language or theme (shared by every site) whose values differ from the spec; without it the import lists the differences and stops}
        {--site= : Apply the spec to this existing site (by ID) instead of creating a new one}
        {--plan : Show what applying the spec would create, update and leave alone, without writing anything}
        {--diff : Like --plan, and also show each changed field line by line, without writing anything}
        {--overwrite-edited : With --site, --plan or --diff, also replace what somebody changed or made on the site; without it that stays and the plan names it}
        {--publish : After applying to --site, make every spec page public and clear the caches (names a page and changes nothing if one cannot be published)}
        {--user= : With --publish, the email or ID of the user to publish as}';

    protected $description = 'Import a deterministic Capell site from a SiteSpec JSON file.';

    public function handle(): int
    {
        $path = $this->argument('spec');

        if (! is_string($path) || $path === '') {
            $this->components->error((string) __('capell::message.site_spec_import_path_required'));

            return CommandAlias::FAILURE;
        }

        $this->warnIgnoredFields($path);

        $planOnly = (bool) $this->option('plan') || (bool) $this->option('diff');
        $siteOption = $this->option('site');

        if ($planOnly || $siteOption !== null || $this->option('publish') || $this->option('overwrite-edited')) {
            return $this->planOrApply($path, $planOnly, is_string($siteOption) ? $siteOption : null);
        }

        try {
            /** @var list<string> $keepPublished */
            $keepPublished = $this->option('keep-published');
            $repair = (bool) $this->option('repair-private');
            $audit = (bool) $this->option('audit-private');
            throw_if(($audit && $repair) || ($keepPublished !== [] && ! $repair), RuntimeException::class, 'Use --keep-published with --repair-private; run --audit-private separately.');
            $site = BuildSiteFromSpecFileAction::run($path, $repair, $keepPublished, $audit, (bool) $this->option('overwrite-shared'));
        } catch (ValidationException $validationException) {
            $this->components->error((string) __('capell::message.site_spec_import_validation_failed'));

            foreach ($validationException->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->components->bulletList([sprintf('%s: %s', $field, $message)]);
                }
            }

            return CommandAlias::FAILURE;
        } catch (Throwable $throwable) {
            $this->components->error($throwable->getMessage());

            return CommandAlias::FAILURE;
        }

        if ($audit) {
            $this->table(['ID', 'Page', 'Slug', 'Visible from'], $site->pages()->with('translations')->get()->map(
                fn (Page $page): array => [$page->id, $page->name, $page->translations->firstWhere('language_id', $site->language_id)?->slug, $page->visible_from?->toDateString() ?? 'NULL (review required)'],
            )->all());

            return CommandAlias::SUCCESS;
        }

        $pageCount = $site->pages()->count();
        $this->components->info(trans_choice('capell::message.site_spec_import_complete', $pageCount, [
            'name' => $site->name,
            'id' => $site->getKey(),
            'pages' => $pageCount,
        ]));

        return CommandAlias::SUCCESS;
    }

    /**
     * Says which fields of the spec the import will not use, before anything is
     * planned or written. A file that cannot be read or decoded is left to the
     * import, which reports why.
     */
    private function warnIgnoredFields(string $path): void
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        $payload = is_string($contents) ? json_decode($contents, true) : null;

        if (! is_array($payload)) {
            return;
        }

        $ignored = FindIgnoredSiteSpecFieldsAction::run($payload);

        if ($ignored !== []) {
            $this->components->warn((string) __('capell-core::message.site_spec_import_ignored_fields', ['fields' => implode(', ', $ignored)]));
        }
    }

    private function planOrApply(string $path, bool $planOnly, ?string $siteOption): int
    {
        if ($this->option('audit-private') || $this->option('repair-private') || $this->option('keep-published') !== [] || ($planOnly && $this->option('publish'))) {
            $this->components->error((string) __('capell-core::message.site_spec_options_conflict'));

            return CommandAlias::FAILURE;
        }

        try {
            $spec = ReadSiteSpecFileAction::run($path);
            $site = $siteOption === null ? null : Site::query()->find($siteOption);

            if ($siteOption !== null && ! $site instanceof Site) {
                $this->components->error((string) __('capell-core::message.site_spec_site_not_found', ['id' => $siteOption]));

                return CommandAlias::FAILURE;
            }

            if ($planOnly) {
                // With no site named, plan against the site this spec was last applied to, if any.
                $hash = SiteSpecHasher::hash($spec);
                $site ??= Site::query()->where('meta->site_spec_applied_hash', $hash)->orWhere('meta->site_spec_hash', $hash)->first();
                $plan = $this->writing(static fn (): SiteSpecPlanData => PlanSiteSpecAction::run($spec, $site));
                $this->renderPlan($plan);

                if ($this->option('diff')) {
                    $this->renderDifferences($plan);
                }

                $this->components->info((string) __('capell-core::message.site_spec_plan_summary', $this->planCounts($plan)));

                return CommandAlias::SUCCESS;
            }

            throw_unless($site instanceof Site, RuntimeException::class, 'Name the site to apply the spec to with --site.');
            $actor = $this->option('publish') ? $this->publishingUser() : null;

            // One transaction: a page that cannot be published undoes the apply too.
            $plan = DB::transaction(function () use ($spec, $site, $actor, &$published): SiteSpecPlanData {
                $plan = $this->writing(static fn (): SiteSpecPlanData => ApplySiteSpecToSiteAction::run($spec, $site));

                if ($actor instanceof Authenticatable) {
                    $published = PublishSiteSpecSiteAction::run($spec, $site, $actor);
                }

                return $plan;
            });
        } catch (ValidationException $validationException) {
            $this->components->error((string) __('capell::message.site_spec_import_validation_failed'));

            foreach ($validationException->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->components->bulletList([sprintf('%s: %s', $field, $message)]);
                }
            }

            return CommandAlias::FAILURE;
        } catch (Throwable $throwable) {
            $this->components->error($throwable->getMessage());

            return CommandAlias::FAILURE;
        }

        $this->renderPlan($plan);
        $this->components->info((string) __('capell-core::message.site_spec_apply_complete', ['name' => $site->name, 'id' => $site->getKey(), ...$this->planCounts($plan)]));

        if (isset($published)) {
            $this->components->info(trans_choice('capell-core::message.site_spec_publish_complete', $published, ['count' => $published, 'name' => $site->name, 'id' => $site->getKey()]));
        }

        return CommandAlias::SUCCESS;
    }

    /** @param  Closure(): SiteSpecPlanData  $run */
    private function writing(Closure $run): SiteSpecPlanData
    {
        return $this->option('overwrite-edited') ? SiteSpecWrites::overChanges($run) : $run();
    }

    private function publishingUser(): Authenticatable
    {
        $identifier = $this->option('user');
        throw_unless(is_string($identifier) && $identifier !== '', RuntimeException::class, (string) __('capell-core::message.site_spec_publish_no_user'));

        /** @var class-string<Model&Authenticatable> $userModel */
        $userModel = config('auth.providers.users.model');
        $user = $userModel::query()->where('email', $identifier)->first() ?? $userModel::query()->find($identifier);
        throw_unless($user instanceof Authenticatable, RuntimeException::class, (string) __('capell-core::message.site_spec_publish_no_user'));

        return $user;
    }

    private function renderPlan(SiteSpecPlanData $plan): void
    {
        $this->table(['Kind', 'Key', 'Action', 'Changes'], array_map(
            fn (SiteSpecPlanItemData $item): array => [$item->kind, $item->key, $item->action->value, $this->changesOf($item)],
            $plan->items,
        ));

        if ($plan->appliers !== []) {
            $this->components->warn((string) __('capell-core::message.site_spec_plan_appliers', ['appliers' => implode(', ', $plan->appliers)]));
        }

        if ($plan->packagePartsHeld) {
            $this->components->warn((string) __('capell-core::message.site_spec_plan_parts_held'));
        }

        $kept = array_values(array_filter($plan->items, static fn (SiteSpecPlanItemData $item): bool => $item->kept !== []));

        if ($kept !== []) {
            $this->components->warn((string) __('capell-core::message.site_spec_plan_kept', [
                'items' => implode('; ', array_map(static fn (SiteSpecPlanItemData $item): string => $item->key . ': ' . implode(', ', $item->kept), $kept)),
            ]));
        }

        if (! $plan->hasChanges() && $kept === []) {
            $this->components->info((string) __('capell-core::message.site_spec_plan_nothing'));
        }
    }

    private function changesOf(SiteSpecPlanItemData $item): string
    {
        $note = match ($item->note) {
            null => null,
            SiteSpecPlanItemData::NOTE_EDITED_HERE_KEPT => (string) __('capell-core::message.site_spec_plan_note_edited_here_kept'),
            default => (string) __('capell-core::message.site_spec_plan_note_live_page_held'),
        };

        return implode(', ', $item->changes) . ($note === null ? '' : ' (' . $note . ')');
    }

    private function renderDifferences(SiteSpecPlanData $plan): void
    {
        foreach ($plan->items as $item) {
            if ($item->differences === []) {
                continue;
            }

            $this->newLine();
            $this->line('<options=bold>' . $this->printable((string) __('capell-core::message.site_spec_diff_item', [
                'kind' => $item->kind,
                'key' => $item->key,
                'action' => $item->action->value,
            ])) . '</>');

            if ($item->note !== null) {
                $this->line(OutputFormatter::escape((string) __('capell-core::message.site_spec_diff_not_applied')));
            }

            foreach ($item->differences as $difference) {
                $this->line($this->printable((string) __('capell-core::message.site_spec_diff_field', ['field' => $difference->field])));

                foreach (SiteSpecTextDiff::lines($difference->before, $difference->after) as $line) {
                    $colour = match ($line[0]) {
                        '-' => 'red',
                        '+' => 'green',
                        default => null,
                    };
                    $escaped = $this->printable('    ' . $line);
                    $this->line($colour === null ? $escaped : sprintf('<fg=%s>%s</>', $colour, $escaped));
                }
            }
        }
    }

    /** Site content escaped for the console, with control characters removed so stored text cannot send terminal codes. */
    private function printable(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}]/u', '', $text));
    }

    /** @return array{created: int, updated: int, skipped: int} */
    private function planCounts(SiteSpecPlanData $plan): array
    {
        return [
            'created' => $plan->count(SiteSpecPlanAction::Create),
            'updated' => $plan->count(SiteSpecPlanAction::Update),
            'skipped' => $plan->count(SiteSpecPlanAction::Skip),
        ];
    }
}
