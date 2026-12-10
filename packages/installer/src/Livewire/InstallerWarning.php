<?php

declare(strict_types=1);

namespace Capell\Installer\Livewire;

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Installer\Actions\GetActiveInstallAction;
use Capell\Installer\Actions\RemoveSetupPackageAction;
use Capell\Installer\Filament\Pages\InstallGuidePage;
use Capell\Installer\Support\InstallerInstallationState;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Livewire\Attributes\Lazy;
use Livewire\Component;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

#[Lazy]
final class InstallerWarning extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithForms;

    public bool $capellIsInstalled = false;

    public bool $installerPackageIsInstalled = false;

    public function mount(): void
    {
        $this->capellIsInstalled = InstallerInstallationState::capellIsInstalled();
        $this->installerPackageIsInstalled = InstallerInstallationState::installerPackageIsInstalled();
    }

    public function deleteInstallerAction(): Action
    {
        return Action::make('deleteInstaller')
            ->authorize(fn (): Response => $this->deleteInstallerResponse())
            ->authorizationTooltip()
            ->label(__('capell-installer::widgets.delete_installer_action'))
            ->color('warning')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(__('capell-installer::widgets.delete_installer_modal_heading'))
            ->modalDescription(__('capell-installer::widgets.delete_installer_confirm'))
            ->action(function (): RedirectResponse {
                abort_unless($this->canDeleteInstaller(), 403);

                return redirect()->to(RemoveSetupPackageAction::run(requiresServerSideTooling: true));
            });
    }

    public function render(): View
    {
        try {
            $installGuideUrl = InstallGuidePage::getUrl();
        } catch (RouteNotFoundException) {
            $installGuideUrl = route('capell-installer.show');
        }

        return view('capell-installer::components.installer-warning', [
            'activeInstall' => GetActiveInstallAction::run(),
            'capellIsInstalled' => $this->capellIsInstalled,
            'installGuideUrl' => $installGuideUrl,
            'installUrl' => route('capell-installer.show'),
            'installerPackageIsInstalled' => $this->installerPackageIsInstalled,
            'canDeleteInstaller' => $this->canDeleteInstaller(),
            'shouldShowWarning' => $this->shouldShowWarning(),
        ]);
    }

    /**
     * Once Capell is installed, only a global administrator can remove the
     * installer, so nobody else is shown the warning.
     */
    private function shouldShowWarning(): bool
    {
        if (! $this->installerPackageIsInstalled) {
            return false;
        }

        return ! $this->capellIsInstalled || SiteAccess::current()->isGlobal();
    }

    /** The alert only renders the button when this allows it; the denial guards direct Livewire calls. */
    private function deleteInstallerResponse(): Response
    {
        if (! SiteAccess::current()->isGlobal()) {
            return Response::deny((string) __('capell-installer::widgets.delete_installer_global_access_required'));
        }

        return config('capell.server_side_tooling', false) === true
            ? Response::allow()
            : Response::deny((string) __('capell-installer::widgets.delete_installer_disabled_tooltip'));
    }

    private function canDeleteInstaller(): bool
    {
        return SiteAccess::current()->isGlobal()
            && config('capell.server_side_tooling', false) === true;
    }
}
