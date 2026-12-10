<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Controllers;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves an export to the person who ran it. The signed link proves the link was issued;
 * the signed-in user must also be the one it was issued to, and the file must still be
 * in the application's storage.
 */
final class ExportDownloadController extends BaseController
{
    public function __invoke(Request $request): BinaryFileResponse
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof Authenticatable, Response::HTTP_FORBIDDEN);
        abort_unless((string) $user->getAuthIdentifier() === (string) $request->query('user'), Response::HTTP_FORBIDDEN);

        try {
            $path = Crypt::decryptString((string) $request->query('file'));
        } catch (DecryptException) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $real = realpath($path);
        $storage = realpath(storage_path());
        abort_unless(
            is_string($real) && is_string($storage) && str_starts_with($real, $storage . DIRECTORY_SEPARATOR) && is_file($real),
            Response::HTTP_NOT_FOUND,
        );

        return response()->download($real, basename($real));
    }
}
