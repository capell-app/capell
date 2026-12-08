<?php

declare(strict_types=1);

namespace Capell\Marketplace\Filament\Actions;

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Marketplace\MarketplaceAssetUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Marketplace\Actions\RunMarketplaceHeartbeatAction;
use Capell\Marketplace\Actions\StartMarketplaceAccountConnectionAction;
use Capell\Marketplace\Data\MarketplaceConnectionStartResultData;
use Capell\Marketplace\Enums\MarketplaceConnectionFailure;
use Capell\Marketplace\Enums\MarketplaceConnectionMode;
use Capell\Marketplace\Enums\MarketplacePermission;
use Capell\Marketplace\Exceptions\MarketplaceConnectionStartException;
use Capell\Marketplace\Filament\Pages\MarketplacePage;
use Capell\Marketplace\Models\MarketplaceInstance;
use Capell\Marketplace\Support\MarketplaceInstanceResolver;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MarketplaceConnectionFormModel
{
    public const INSTALL_FAILED_NOTIFICATION_ID = 'capell-marketplace-install-failed';

    public function __construct(private readonly MarketplaceInstanceResolver $instances) {}

    public function heartbeatAction(): Action
    {
        return Action::make('runMarketplaceHeartbeat')
            ->label((string) __('capell-marketplace::marketplace.install.run_heartbeat'))
            ->icon(Heroicon::ArrowPath)
            ->color('gray')
            ->tooltip((string) __('capell-marketplace::marketplace.marketplace.heartbeat_tooltip'))
            ->visible(fn (): bool => ExtensionsPage::canManageExtensions())
            ->authorize(fn (): bool => ExtensionsPage::canManageExtensions())
            ->disabled(fn (): bool => ! $this->instance() instanceof MarketplaceInstance)
            ->action(function (): void {
                $this->runHeartbeat();
            });
    }

    public function connectionState(): string
    {
        if (! $this->marketplaceBaseUrlConfigured()) {
            return 'needs_configuration';
        }

        return $this->hasAccountLinkedInstance() ? 'connected' : 'not_connected';
    }

    public function connectionLanguagePath(string $languageKey): string
    {
        $state = match ($this->connectionState()) {
            'needs_configuration', 'connected', 'not_connected' => $this->connectionState(),
            default => 'not_connected',
        };
        $key = match ($languageKey) {
            'label', 'title', 'body' => $languageKey,
            default => 'body',
        };

        return sprintf('capell-marketplace::marketplace.marketplace.status.%s.%s', $state, $key);
    }

    public function connectionTitle(): string
    {
        return (string) __($this->connectionLanguagePath('title'));
    }

    public function connectionBody(): string
    {
        return (string) __($this->connectionLanguagePath('body'));
    }

    public function instance(): ?MarketplaceInstance
    {
        return $this->instances->latest();
    }

    public function hasAccountLinkedInstance(): bool
    {
        $instance = $this->instance();

        return $instance instanceof MarketplaceInstance
            && $instance->connection_mode === MarketplaceConnectionMode::AccountLinked
            && is_string($instance->account_id)
            && $instance->account_id !== '';
    }

    /** @return array<int, string> */
    public function verifiedDomains(): array
    {
        return [];
    }

    public function hasVerifiedDomains(): bool
    {
        return false;
    }

    /** @return array<int, string> */
    public function accountLinkedDomains(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function domainStatuses(): array
    {
        return [];
    }

    public function startAccountConnection(): MarketplaceConnectionStartResultData
    {
        abort_unless($this->canManageConnectionActions(), 403);

        try {
            return new MarketplaceConnectionStartResultData(approvalUrl: StartMarketplaceAccountConnectionAction::run());
        } catch (Throwable $throwable) {
            $failure = $throwable instanceof MarketplaceConnectionStartException
                ? $throwable->failure
                : MarketplaceConnectionFailure::Service;

            Log::warning('capell-marketplace: marketplace account connection failed', [
                'exception_class' => $throwable::class,
                'failure' => $failure->value,
                'reason' => MarketplaceConnectionStartException::diagnostic($throwable),
            ]);

            $actions = [
                Action::make('reviewMarketplaceConnection')
                    ->label((string) __('capell-marketplace::marketplace.connection_failures.review_connection'))
                    ->url(MarketplacePage::getUrl()),
            ];
            $accountUrl = $this->capellAppAccountUrl();

            if ($accountUrl !== null) {
                $actions[] = Action::make('marketplaceAccountLogin')
                    ->label((string) __('capell-marketplace::marketplace.connection_failures.account_login'))
                    ->url($accountUrl, shouldOpenInNewTab: true);
            }

            Notification::make()
                ->danger()
                ->title((string) __('capell-marketplace::marketplace.marketplace.connection_failed'))
                ->body($failure->description())
                ->actions($actions)
                ->persistent()
                ->send();

            return new MarketplaceConnectionStartResultData(failure: $failure);
        }
    }

    public function runHeartbeat(): void
    {
        $result = RunMarketplaceHeartbeatAction::run();

        if (! $result->successful) {
            $notification = Notification::make('marketplace-error')
                ->title((string) __('capell-marketplace::marketplace.install.heartbeat_failed'))
                ->body((string) __('capell-marketplace::marketplace.install.heartbeat_failed_body', [
                    'reason' => $result->failureMessage ?? (string) __('capell-marketplace::marketplace.install.heartbeat_default_failure'),
                ]))
                ->danger()
                ->persistent();

            $troubleshootingUrl = config('capell-marketplace.marketplace.troubleshooting_url');

            if (is_string($troubleshootingUrl) && $troubleshootingUrl !== '') {
                $notification->actions([
                    Action::make('marketplaceHeartbeatDocs')
                        ->label((string) __('capell-marketplace::marketplace.install.heartbeat_docs'))
                        ->icon(Heroicon::BookOpen)
                        ->link()
                        ->url($troubleshootingUrl, shouldOpenInNewTab: true),
                ]);
            }

            $notification->send();

            return;
        }

        Notification::make()
            ->title((string) __('capell-marketplace::marketplace.install.heartbeat_completed'))
            ->success()
            ->send();
    }

    public function canStartRegistration(): bool
    {
        return $this->marketplaceBaseUrlConfigured();
    }

    public function canUseConnectionActions(): bool
    {
        $user = auth()->user();
        if (ExtensionsPage::canAccess()) {
            return true;
        }

        if (CapellAbility::allowsFor($user, MarketplacePermission::ViewExtensionsPage->value)) {
            return true;
        }

        return CapellAbility::allowsFor($user, MarketplacePermission::ViewMarketplacePage->value);
    }

    public function canManageConnectionActions(): bool
    {
        return ExtensionsPage::canManageExtensions();
    }

    public function canViewConnectionDetails(): bool
    {
        $user = auth()->user();

        return resolve(UserAccess::class)->managesRoles($user)
            && SiteAccess::forActor($user)->isGlobal();
    }

    private function marketplaceBaseUrlConfigured(): bool
    {
        $baseUrl = config('capell-marketplace.marketplace.base_url');

        return is_string($baseUrl) && $baseUrl !== '';
    }

    private function capellAppAccountUrl(): ?string
    {
        $webUrl = MarketplaceAssetUrl::webUrl();

        if ($webUrl === null || filter_var($webUrl, FILTER_VALIDATE_URL) === false
            || ! in_array(parse_url($webUrl, PHP_URL_SCHEME), ['http', 'https'], true)
            || parse_url($webUrl, PHP_URL_USER) !== null
            || parse_url($webUrl, PHP_URL_PASS) !== null
            || parse_url($webUrl, PHP_URL_QUERY) !== null
            || parse_url($webUrl, PHP_URL_FRAGMENT) !== null
        ) {
            return null;
        }

        return $webUrl . '/login';
    }
}
