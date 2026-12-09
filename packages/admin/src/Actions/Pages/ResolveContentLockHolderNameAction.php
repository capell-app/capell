<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The name editors see for whoever holds a content lock: their name, else their email, else
 * "another user", so a bare user id is never shown.
 */
final class ResolveContentLockHolderNameAction
{
    use AsFake;
    use AsObject;

    public function handle(?Authenticatable $user): string
    {
        if ($user instanceof Model) {
            foreach (['name', 'email'] as $attribute) {
                $value = $user->getAttribute($attribute);

                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
            }
        }

        return (string) __('capell-admin::generic.another_user');
    }
}
