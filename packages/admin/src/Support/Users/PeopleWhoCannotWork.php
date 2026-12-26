<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\PanelAdmission;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * People who hold a role that works in the admin but cannot do that work: the role names no site,
 * or they cannot sign in. It counts them and never names them, because a health report can be passed on.
 */
final readonly class PeopleWhoCannotWork
{
    /** As many people as one check asks the User model about. */
    private const int MOST_ASKED = 250;

    private function __construct(public int $withoutSite, public int $withoutSignIn) {}

    public static function count(): self
    {
        $userModel = config('auth.providers.users.model');
        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');

        // An embedded install leaves accounts and sign-in to the host.
        if (InstallMode::isEmbedded() || ! is_string($userModel) || ! is_a($userModel, Model::class, true)
            || ! Schema::hasTable($pivot) || ! Schema::hasTable((new $userModel)->getTable())) {
            return new self(0, 0);
        }

        $prototype = new $userModel;
        $working = DB::table($pivot)
            ->where('model_type', $prototype->getMorphClass())
            ->whereIn('role_id', RolesThatOpenAdmin::ids())
            ->distinct()
            ->pluck('model_id')
            ->all();
        $withoutSite = array_keys(UserListState::noSiteUserIds($prototype));
        $signsIn = array_keys(UserListState::adminAccessUserIds($prototype) ?? []);
        $asked = $userModel::query()->whereKey(array_diff($working, $withoutSite, $signsIn))->limit(self::MOST_ASKED)->get();

        return new self(
            count(array_intersect($working, $withoutSite)),
            $asked->filter(static fn (Model $person): bool => self::isShutOut($person))->count(),
        );
    }

    public function total(): int
    {
        return $this->withoutSite + $this->withoutSignIn;
    }

    public function message(): string
    {
        return implode(' ', array_filter([
            $this->withoutSite > 0 ? trans_choice('capell-admin::message.people_can_work_no_site', $this->withoutSite) : null,
            $this->withoutSignIn > 0 ? trans_choice('capell-admin::message.people_can_work_no_sign_in', $this->withoutSignIn) : null,
        ])) ?: (string) __('capell-admin::message.people_can_work_ok');
    }

    /** What the owner can do about it, or null when there is nothing to do. */
    public function remedy(): ?string
    {
        return $this->total() === 0 ? null : (string) __('capell-admin::message.people_can_work_remediation');
    }

    private static function isShutOut(Model $person): bool
    {
        if (! $person instanceof Authenticatable || SiteAccess::forActor($person)->isGlobal()) {
            return false;
        }

        try {
            $panel = Filament::getPanel(AdminPanelEntrypoint::panel());

            // The User model decides, so an application with its own rule is answered by that rule.
            return $panel instanceof Panel && ! PanelAdmission::admits($person, $panel);
        } catch (Throwable) {
            // No panel to ask about; the sign-in check on the same page says so.
            return false;
        }
    }
}
