<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install\Patches;

use Capell\Core\Support\Install\FilamentThemeViteConfig;
use Capell\Core\Support\Patching\FilePatchPlan;
use Capell\Core\Support\Patching\JavascriptComments;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Support\Patching\ReviewableFilePatch;
use Override;
use RuntimeException;

final class ViteThemeInputPatch implements ReviewableFilePatch
{
    use PlansFilePatch;

    private const string THEME_PATH = 'resources/css/filament/admin/theme.css';

    private const string VITE_CONFIG_PATH = 'vite.config.js';

    #[Override]
    public function id(): string
    {
        return 'vite-theme-input-patch';
    }

    #[Override]
    public function group(): string
    {
        return 'themes';
    }

    #[Override]
    public function label(): string
    {
        return __('capell-core::install.patches.vite_theme_input_label');
    }

    #[Override]
    public function description(): string
    {
        return __('capell-core::install.patches.vite_theme_input_description');
    }

    #[Override]
    public function docUrl(): string
    {
        return 'https://filamentphp.com/docs/5.x/styling/overview#creating-a-custom-theme';
    }

    #[Override]
    public function defaultEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function probe(): PatchStatus
    {
        $viteConfigPath = base_path(self::VITE_CONFIG_PATH);

        if (! is_file($viteConfigPath)) {
            return PatchStatus::Unsupported;
        }

        $contents = file_get_contents($viteConfigPath);

        if (! is_string($contents)) {
            return PatchStatus::Unsupported;
        }

        // A comment builds nothing, so a theme that is only named in one still has to be added.
        if (str_contains(JavascriptComments::blank($contents), self::THEME_PATH) || FilamentThemeViteConfig::buildsAdminTheme()) {
            return PatchStatus::AlreadyApplied;
        }

        return $this->endOfInputs($contents) === null
            ? PatchStatus::Customised
            : PatchStatus::Applicable;
    }

    #[Override]
    public function reason(): ?string
    {
        return null;
    }

    protected function plan(): FilePatchPlan
    {
        throw_if($this->probe() !== PatchStatus::Applicable, RuntimeException::class, 'The Vite theme input patch is not applicable.');

        $viteConfigPath = base_path(self::VITE_CONFIG_PATH);
        $contents = file_get_contents($viteConfigPath);

        throw_unless(is_string($contents), RuntimeException::class, 'Could not read vite.config.js.');

        $end = $this->endOfInputs($contents);

        throw_if($end === null, RuntimeException::class, 'Could not register the Filament theme in vite.config.js.');

        $separator = $contents[$end - 1] === ',' ? ' ' : ', ';
        $updatedContents = substr_replace($contents, $separator . "'" . self::THEME_PATH . "'", $end, 0);

        return new FilePatchPlan(
            $viteConfigPath,
            self::VITE_CONFIG_PATH,
            $contents,
            $updatedContents,
            text: true,
            safeAfter: "'" . self::THEME_PATH . "'",
        );
    }

    /** The offset just after the last entry of Laravel's input array, or null when there is no such array. */
    private function endOfInputs(string $contents): ?int
    {
        if (preg_match('/\binput\s*:\s*\[([^\]]*)\]/', JavascriptComments::blank($contents), $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        [$entries, $start] = $matches[1];

        // The first closing bracket is not the end of the list when an entry has brackets, such as 'pages/[id].js'.
        if (str_contains($entries, '[')) {
            return null;
        }

        return preg_match('/[\'"]resources\/(?:css|js)\//', $entries) === 1
            ? $start + strlen(rtrim($entries))
            : null;
    }
}
