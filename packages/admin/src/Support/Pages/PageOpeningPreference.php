<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Enums\PageOpeningChoice;
use Capell\Admin\Support\Preferences\AdminUserPreferenceStore;
use Illuminate\Contracts\Auth\Authenticatable;

/** Nothing in Capell asks this any more: a click on a page always opens its details. It stays for released versions of extensions that name it. */
final class PageOpeningPreference
{
    public const string KEY = 'pages.open-in';

    /** @var array<string, PageOpeningChoice|null> */
    private array $read = [];

    public function __construct(private readonly AdminUserPreferenceStore $store) {}

    public function of(?Authenticatable $user): ?PageOpeningChoice
    {
        if (! $user instanceof Authenticatable) {
            return null;
        }

        $person = $this->person($user);

        if (! array_key_exists($person, $this->read)) {
            $stored = $this->store->get($user, self::KEY);
            $this->read[$person] = is_string($stored) ? PageOpeningChoice::tryFrom($stored) : null;
        }

        return $this->read[$person];
    }

    /** Null takes the choice back. */
    public function choose(?Authenticatable $user, ?PageOpeningChoice $choice): void
    {
        if (! $user instanceof Authenticatable) {
            return;
        }

        $this->store->put($user, self::KEY, $choice?->value);
        unset($this->read[$this->person($user)]);
    }

    /** Takes the choice back when it is in force already, as a tick box does. */
    public function toggle(?Authenticatable $user, PageOpeningChoice $choice): ?PageOpeningChoice
    {
        $this->choose($user, $this->of($user) === $choice ? null : $choice);

        return $this->of($user);
    }

    private function person(Authenticatable $user): string
    {
        return $user::class . ':' . $user->getAuthIdentifier();
    }
}
