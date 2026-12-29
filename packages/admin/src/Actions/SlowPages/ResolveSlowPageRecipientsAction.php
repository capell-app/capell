<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\SlowPages;

use Capell\Admin\Actions\Notifications\ResolveDefaultPackageOperationRecipientsAction;
use Capell\Admin\Support\Permissions\CapellAbility;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Administrators who may open Site health. The message names pages of every site, so somebody who looks after
 * certain sites only does not get it.
 *
 * @method static Collection<int, Model> run()
 */
final class ResolveSlowPageRecipientsAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ResolveDefaultPackageOperationRecipientsAction $administrators) {}

    /** @return Collection<int, Model> */
    public function handle(): Collection
    {
        return ResolveDefaultPackageOperationRecipientsAction::run()->filter($this->mayOpenSiteHealth(...))->values();
    }

    public function canReceive(Model $user): bool
    {
        return $this->administrators->canReceive($user) && $this->mayOpenSiteHealth($user);
    }

    private function mayOpenSiteHealth(Model $user): bool
    {
        return CapellAbility::allowsFor($user, 'View:SiteHealthPage');
    }
}
