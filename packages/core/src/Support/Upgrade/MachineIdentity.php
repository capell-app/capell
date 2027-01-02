<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Support\Process\ProcessExecutionSupport;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Which server this is, and since which start of it. Anything that cannot be read stays null, and whoever compares two
 * of these must then say that they do not know. A name alone proves nothing: containers and copied servers share names.
 */
final readonly class MachineIdentity
{
    /** What Linux calls the process space of the server itself. Inside a container it has another number. */
    private const string LINUX_SERVER_PROCESS_SPACE = 'pid:[4026531836]';

    public function __construct(
        public ?string $host,
        /** Changes with every start of the server. Containers on one server share it. */
        public ?string $boot,
        /** Stays the same when the server restarts. Null inside a container, whose image can carry a copied one. */
        public ?string $machine = null,
    ) {}

    public static function current(): self
    {
        /** @var self|null $current */
        static $current = null;

        return $current ??= new self(
            host: gethostname() ?: null,
            boot: self::boot(),
            machine: self::machine(),
        );
    }

    public function isSameStartAs(self $other): bool
    {
        return $this->host !== null && $this->host === $other->host
            && $this->boot !== null && $this->boot === $other->boot;
    }

    public function isLaterStartOf(self $other): bool
    {
        return $this->host !== null && $this->host === $other->host
            && $this->machine !== null && $this->machine === $other->machine
            && $this->boot !== null && $other->boot !== null && $this->boot !== $other->boot;
    }

    private static function boot(): ?string
    {
        if (PHP_OS_FAMILY === 'Linux') {
            return self::identifier(@file_get_contents('/proc/sys/kernel/random/boot_id'));
        }

        if (PHP_OS_FAMILY !== 'Darwin' || ! ProcessExecutionSupport::isAvailable()) {
            return null;
        }

        try {
            $process = new Process(['/usr/sbin/sysctl', '-n', 'kern.bootsessionuuid'], timeout: 5);
            $process->run();

            return $process->isSuccessful() ? self::identifier($process->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function machine(): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || @readlink('/proc/self/ns/pid') !== self::LINUX_SERVER_PROCESS_SPACE) {
            return null;
        }

        $machine = self::identifier(@file_get_contents('/etc/machine-id'));

        // The system asks programs not to pass this number on as it is.
        return $machine === null ? null : substr(hash('sha256', $machine), 0, 16);
    }

    private static function identifier(string|false $contents): ?string
    {
        $identifier = strtolower(trim((string) $contents));

        return preg_match('/^[0-9a-f-]{32,36}$/', $identifier) === 1 ? $identifier : null;
    }
}
