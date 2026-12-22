<?php

declare(strict_types=1);

namespace Capell\Core\Support\Runtime;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/** The application's own provider list, read from bootstrap/providers.php each time it is needed. */
final readonly class ApplicationProviderList
{
    /** Records which version of the file a cached configuration was built from. */
    public const string CONFIG_HASH_KEY = 'capell-runtime.provider_list_sha256';

    private string $path;

    public function __construct(Application $application)
    {
        $this->path = $application->bootstrapPath('providers.php');
    }

    /** @return list<string> */
    public function providers(): array
    {
        if (! is_file($this->path)) {
            return [];
        }

        $providers = require $this->path;

        throw_unless(is_array($providers), RuntimeException::class, sprintf('The provider list [%s] must return an array.', $this->path));

        return array_values(array_filter($providers, is_string(...)));
    }

    public function hash(): ?string
    {
        $hash = is_file($this->path) ? hash_file('sha256', $this->path) : false;

        return $hash === false ? null : $hash;
    }
}
