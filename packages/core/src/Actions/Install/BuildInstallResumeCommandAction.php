<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\InstallSiteUrl;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildInstallResumeCommandAction
{
    use AsFake;
    use AsObject;

    /**
     * Only these options are replayed. Anything else, including options added later and every
     * credential, licence key, token, API key or database setting, is dropped until it is reviewed
     * and added here. Destructive (--force) and preview-only (--plan) options are deliberately absent.
     */
    private const array VALUE_OPTIONS = [
        '--site-name', '--url', '--site-type', '--packages', '--theme', '--admin-email', '--panel',
    ];

    private const array FLAG_OPTIONS = [
        '--no-interaction', '--demo',
    ];

    /**
     * Replay only reviewed options from the install command's parsed input. Non-console runs
     * fall back to the packages and address recorded in their input.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function handle(InstallInputData $input, ?array $options = null): string
    {
        if ($options !== null) {
            return $this->fromOptions($options);
        }

        $urlOption = InstallSiteUrl::validationError($input->siteUrl) === null
            ? ' --url=' . escapeshellarg(InstallSiteUrl::publicUrl($input->siteUrl))
            : '';

        return 'php artisan capell:install --no-interaction' . $urlOption
            . (InstallMode::isEmbedded() && $input->adminPanel !== null
                ? ' --panel=' . escapeshellarg(Str::after($input->adminPanel, base_path() . DIRECTORY_SEPARATOR))
                : ' --packages=' . escapeshellarg(implode(',', array_unique([...$input->packages, ...$input->extraPackages]))));
    }

    /** @param array<string, mixed> $options */
    public function fromOptions(array $options): string
    {
        $arguments = [];
        foreach (self::FLAG_OPTIONS as $option) {
            if (($options[ltrim($option, '-')] ?? false) === true) {
                $arguments[] = $option;
            }
        }

        foreach (self::VALUE_OPTIONS as $option) {
            $value = $options[ltrim($option, '-')] ?? null;
            foreach (is_array($value) ? $value : [$value] as $entry) {
                if (is_string($entry) && ! $this->carriesCredentials($option, $entry)) {
                    $arguments[] = $option . '=' . $entry;
                }
            }
        }

        return trim('php artisan capell:install ' . implode(' ', array_map(escapeshellarg(...), $arguments)));
    }

    private function carriesCredentials(string $option, string $value): bool
    {
        if ($option !== '--url') {
            return false;
        }

        $parts = parse_url($value);

        return is_array($parts) && (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']));
    }
}
