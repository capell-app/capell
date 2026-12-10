<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Exports;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\URL;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Tells the person who ran an export that the file is ready and gives them a link to
 * download it. The link is signed, names the file only in encrypted form, and works
 * only for the person it was issued to, for a day.
 */
final class SendExportReadyNotificationAction
{
    use AsFake;
    use AsObject;

    public const string ROUTE = 'capell.admin.export-download';

    public const int LINK_LIFETIME_HOURS = 24;

    public static function downloadUrl(string $path, Authenticatable $user): string
    {
        return URL::temporarySignedRoute(self::ROUTE, Date::now()->addHours(self::LINK_LIFETIME_HOURS), [
            'file' => Crypt::encryptString($path),
            'user' => (string) $user->getAuthIdentifier(),
        ]);
    }

    public function handle(string $title, string $path): void
    {
        $notification = Notification::make()
            ->title($title)
            ->body(basename($path))
            ->success();

        $user = Filament::auth()->user();

        if ($user instanceof Authenticatable) {
            $notification
                ->persistent()
                ->actions([
                    Action::make('download')
                        ->label((string) __('capell-admin::exchanger.download'))
                        ->url(self::downloadUrl($path, $user)),
                ]);
        }

        $notification->send();
    }
}
