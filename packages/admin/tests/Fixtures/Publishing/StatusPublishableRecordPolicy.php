<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Publishing;

use Capell\Tests\Fixtures\Models\User;

final class StatusPublishableRecordPolicy
{
    public function view(User $user): bool
    {
        return $user->isGlobalAdmin();
    }

    public function update(User $user): bool
    {
        return $this->view($user);
    }
}
