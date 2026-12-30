<?php

declare(strict_types=1);

use Capell\Admin\Contracts\ValidationSubscriber;
use Capell\Admin\Enums\ListenerEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\Subscriber\SubscriberManager;

it('lets a validation subscriber of the admin refuse to delete a type', function (): void {
    $guard = new class implements ValidationSubscriber
    {
        public function handle(string $event, object $context): void {}

        public function validate(string $event, object $context): bool
        {
            return ! $context instanceof Blueprint || $context->key !== 'service';
        }
    };

    $manager = new SubscriberManager;
    $manager->subscribe($guard::class);

    expect($manager->validateWithSubscribers(ListenerEnum::ValidateCustomType, new Blueprint(['key' => 'service'])))->toBeFalse()
        ->and($manager->validateWithSubscribers(ListenerEnum::ValidateCustomType, new Blueprint(['key' => 'article'])))->toBeTrue();
});
