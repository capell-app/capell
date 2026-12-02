<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Support\Auth\TemporaryAdminPassword;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;

/** Records a person's first sign-in, which protects their password from the Cloud bootstrap. */
final readonly class RecordFirstSignIn
{
    public function __construct(private TemporaryAdminPassword $temporaryAdminPassword) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof Model) {
            $this->temporaryAdminPassword->recordSignIn($event->user);
        }
    }
}
