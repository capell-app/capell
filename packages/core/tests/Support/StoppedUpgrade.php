<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Support\Upgrade\MachineIdentity;
use Capell\Core\Support\Upgrade\UpgradeProcessProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The lock as an upgrade leaves it when it is killed: a row, and a file that nobody has locked any more. How the system
 * lets go of the file is proven with real processes in KilledUpgradeLockTest.
 */
final class StoppedUpgrade
{
    /** @var list<string> */
    private static array $files = [];

    public static function onThisServer(): string
    {
        $here = MachineIdentity::current();

        return self::leave((string) $here->host, $here->boot);
    }

    public static function onAnotherServer(string $host): string
    {
        return self::leave($host, '00000000-0000-4000-8000-000000000002');
    }

    public static function tidyUp(): void
    {
        array_map(unlink(...), array_filter(self::$files, is_file(...)));
        self::$files = [];
    }

    /** @return string the id a person names to free it */
    private static function leave(string $host, ?string $boot): string
    {
        $token = (string) Str::uuid();
        $path = UpgradeProcessProof::path($token);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }

        touch($path);
        self::$files[] = $path;

        DB::table(DatabaseUpgradeLock::TABLE)->insert([
            'name' => 'capell:upgrade',
            'token' => $token,
            'owner' => json_encode([
                'host' => $host, 'pid' => 4321, 'boot' => $boot, 'machine' => null, 'device' => stat($path)['dev'] ?? null,
                // No session of the database has this number.
                'session' => 0,
            ], JSON_THROW_ON_ERROR),
            'acquired_at' => now(),
            'expires_at' => now()->addMinutes(25),
        ]);

        return substr($token, 0, 8);
    }
}
