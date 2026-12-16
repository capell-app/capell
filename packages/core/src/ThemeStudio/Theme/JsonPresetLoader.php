<?php

declare(strict_types=1);

namespace Capell\Core\ThemeStudio\Theme;

use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Illuminate\Support\Facades\Log;

/**
 * Reads a site's own looks from resources/capell/presets: one JSON file per preset,
 * keyed by its filename. Only public brand tokens are accepted; a file that does
 * not pass is skipped and logged rather than breaking the page.
 */
final class JsonPresetLoader
{
    /**
     * @return list<ThemePresetData>
     */
    public function load(string $directory): array
    {
        $presets = [];

        foreach (glob($directory . '/*.json') ?: [] as $path) {
            $preset = $this->read($path);

            if ($preset instanceof ThemePresetData) {
                $presets[] = $preset;
            }
        }

        return $presets;
    }

    private function read(string $path): ?ThemePresetData
    {
        $key = basename($path, '.json');

        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $key) !== 1) {
            return $this->reject($path, 'the filename must be lowercase words separated by hyphens');
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data)) {
            return $this->reject($path, 'the file is not a JSON object');
        }

        $name = $data['name'] ?? null;
        $description = $data['description'] ?? '';
        $values = $data['values'] ?? null;

        if (! is_string($name) || trim($name) === '' || ! is_string($description) || ! is_array($values)) {
            return $this->reject($path, 'it needs a "name" string and a "values" object');
        }

        foreach ($values as $token => $value) {
            if (! is_string($token) || ! BrandProfileData::supportsToken($token)) {
                return $this->reject($path, sprintf('"%s" is not a public theme token', $token));
            }

            if (! is_string($value) || preg_match('/\A[#A-Za-z0-9 .,%()+-]+\z/', $value) !== 1) {
                return $this->reject($path, sprintf('"%s" does not have a plain text value', $token));
            }
        }

        return new ThemePresetData(
            key: $key,
            name: $name,
            description: $description,
            previewImage: '',
            values: $values,
        );
    }

    private function reject(string $path, string $reason): null
    {
        Log::warning(sprintf('Capell preset %s was skipped: %s.', basename($path), $reason));

        return null;
    }
}
