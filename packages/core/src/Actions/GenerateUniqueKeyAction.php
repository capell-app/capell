<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Support\Slug\SlugGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class GenerateUniqueKeyAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $model, string $var = 'name'): string
    {
        $name = $model->getAttribute($var);
        throw_unless($name, InvalidArgumentException::class, sprintf('Model must have a %s to generate a unique key.', $var));

        $base = SlugGenerator::slug((string) $name);
        $key = $base;

        // A deleted record still holds its key, and may be restored.
        while ($model->newQuery()->withoutGlobalScope(SoftDeletingScope::class)->where('key', $key)->exists()) {
            $key = $this->next($key);
        }

        return $key;
    }

    /** "default", "default-2", "default-3": letters, numbers and dashes only, as the forms ask of a key. */
    private function next(string $key): string
    {
        return preg_match('/^(.+)-(\d{1,9})$/', $key, $matches) === 1
            ? sprintf('%s-%d', $matches[1], (int) $matches[2] + 1)
            : $key . '-2';
    }
}
