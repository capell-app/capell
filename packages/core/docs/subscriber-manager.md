# Subscriber Manager

> **Who is this for?**
> Package developers and advanced applications that need fine-grained, repeatable event subscriptions in Capell Core—particularly for validation gates and stateful listeners.

> **TL;DR:**
> Use `SubscriberManager` to register class-based subscribers that listen to core events. Call `notifySubscribers()` to invoke all listeners, or `validateWithSubscribers()` to short-circuit on validation failures.

---

## When to use this

`SubscriberManager` is a lower-level subscription API for the [events in the table below](#available-events). To react to a saved or deleted page, a new site or a theme's colours, [listen to the Laravel event](#react-to-a-saved-page) instead: the manager does not send those.

- **Use `SubscriberManager`** when you need:
    - **Validation gates**: Subscribers that return `false` to block an operation.
    - **Repeatable subscriptions**: Multiple independent subscribers listening to the same event.
    - **Class-based subscribers**: Structured, testable listener classes (not one-off closures).
    - **State tracking**: Subscribers that need to accumulate results or side effects.

- **Use the simpler `CapellAdmin` event registry** (see [`extending-capell.md` §5](./extending-capell.md#event-registry-callbacks--subscribers)) when you need:
    - Lightweight admin-panel lifecycle hooks (`afterSave`, `beforeDelete`, etc.).
    - One-off callback functions.
    - No validation logic.

---

## How it's wired

### Registration & Discovery

`SubscriberManager` is bound in the container by `CapellServiceProvider`:

```php
$this->singleton(SubscriberManager::class);
```

There is no automatic discovery; subscribers are registered explicitly via package service providers or `CapellCore::subscriberManager()->subscribe(SubscriberClass::class)`.

### Dispatch

An event is a name and an object, passed to:

```php
$manager->notifySubscribers('page.published', $eventInstance);
// or
$manager->validateWithSubscribers('validateCustomType', $blueprint);
```

This happens inside Actions and domain code, not Laravel's event dispatcher. **`SubscriberManager` is orthogonal to Laravel's events**: a subscriber hears none of the events in `packages/core/src/Events`.

### File Paths

- Manager: `packages/core/src/Support/Subscriber/SubscriberManager.php`
- Contracts: `packages/core/src/Support/Subscriber/Contracts/{Subscriber,ValidatingSubscriber}.php`
- Event names: `packages/core/src/Enums/ListenerEnum.php` and `packages/admin/src/Enums/ListenerEnum.php`

---

## Public API

```php
public function subscribe(string $subscriber): void
```

Register a subscriber class. Must implement `Subscriber` or `ValidatingSubscriber`.

```php
public function unsubscribe(string $subscriber): void
```

Deregister a subscriber class.

```php
public function getSubscribers(): array
```

Return array of registered subscriber class names.

```php
public function hasSubscriber(string $subscriber): bool
```

Check if a subscriber is registered.

```php
public function notifySubscribers(string|BackedEnum $event, object $context): void
```

Invoke all subscribers with the event name and context object. Resolves each subscriber from the container and calls `handle()`.

```php
public function validateWithSubscribers(string|BackedEnum $event, object $context): bool
```

Invoke validation subscribers. Returns `false` as soon as any `ValidatingSubscriber` returns `false`; returns `true` otherwise. Plain `Subscriber` instances are skipped.

---

## Available Events

| Event name               | Context                                  | When it is sent                                                 |
| ------------------------ | ---------------------------------------- | --------------------------------------------------------------- |
| `plugin.installed`       | `PackageData`                            | After a package is installed                                    |
| `plugin.uninstalled`     | `PackageData`                            | After a package is uninstalled                                  |
| `page.published`         | `PagePublishedNow`                       | After a page is published                                       |
| `page.publish_scheduled` | `PagePublishScheduled`                   | After a date to publish is set                                  |
| `page.unpublished`       | `PageUnpublished`                        | After a page is taken off the site                              |
| `page.archived`          | `PageArchived`                           | After a page is archived                                        |
| `page.rolled_back`       | `PageRolledBack`                         | After an earlier version is restored                            |
| `afterSave`              | The `EditPage` or `EditLayout` component | After a page or layout is saved in its admin form               |
| `loadedLayout`           | The page being shown                     | When a visitor's page has been found and its layout is loaded   |
| `siteTreeRebuilt`        | The `AdminTools` component               | After **Rebuild site** in the Tools menu                        |
| `validateCustomType`     | `Blueprint`                              | Before a type is deleted; a validating subscriber can refuse it |

Event names are passed as strings (e.g., `'page.published'`) or as backed enum values. An extension can send its own.

---

## Example: Class-Based Subscriber

### Step 1: Implement the Subscriber interface

```php
<?php

declare(strict_types=1);

namespace App\Subscribers;

use Capell\Core\Data\PackageData;
use Capell\Core\Support\Subscriber\Contracts\Subscriber;

final class LogPackageInstallSubscriber implements Subscriber
{
    public function handle(string $event, object $context): void
    {
        if ($event !== 'plugin.installed' || ! $context instanceof PackageData) {
            return;
        }

        logger()->info('Package installed', ['package' => $context->name]);
    }
}
```

### Step 2: Register in a service provider

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use App\Subscribers\LogPackageInstallSubscriber;
use Capell\Core\Support\Subscriber\SubscriberManager;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $manager = resolve(SubscriberManager::class);
        $manager->subscribe(LogPackageInstallSubscriber::class);
    }
}
```

### Step 3: Use a validating subscriber to refuse a deletion

```php
<?php

declare(strict_types=1);

namespace App\Subscribers;

use Capell\Core\Models\Blueprint;
use Capell\Core\Support\Subscriber\Contracts\ValidatingSubscriber;

final class KeepServiceTypeSubscriber implements ValidatingSubscriber
{
    public function handle(string $event, object $context): void
    {
        // Called for the events that are only announced.
    }

    public function validate(string $event, object $context): bool
    {
        if ($event !== 'validateCustomType' || ! $context instanceof Blueprint) {
            return true;
        }

        // Editors cannot delete the type this application depends on.
        return $context->key !== 'service';
    }
}
```

When the admin is about to delete a type, Capell asks every validating subscriber. If one returns `false`, the type stays. Nothing asks them before a page is saved, so this cannot refuse a save.

## React to a saved page

`PageSaved`, `PageDeleted`, `SiteCreated`, `SiteReplicated` and `ThemeColorsUpdated` are Laravel events. Listen to them in a service provider:

```php
use Capell\Core\Events\PageSaved;
use Illuminate\Support\Facades\Event;

Event::listen(PageSaved::class, function (PageSaved $event): void {
    logger()->info('Page saved', ['page_id' => $event->page->getKey()]);
});
```

One save can send `PageSaved` more than once, so make what the listener does safe to repeat.

---

## Gotchas

1. **Event name != class name.** The context is an object (e.g., `PagePublishedNow`), but event names are strings (e.g., `'page.published'`). Your subscriber must check both the string and optionally type-guard the object.

2. **No automatic injection.** Subscribers are resolved from the container but do not receive constructor dependencies automatically in `handle()`. Inject them in `__construct()` and store as properties, or resolve them manually inside `handle()`.

3. **Validation subscribers only.** `ValidatingSubscriber` is the only interface that short-circuits. Plain `Subscriber` instances are not called by `validateWithSubscribers()`.

4. **Order is insertion order.** Subscribers execute in the order they were registered. If you need a specific order, register them in that order.

5. **Enum values.** Event names can be `BackedEnum` constants (e.g., `ListenerEnum::PagePublished`). The manager extracts the string value automatically.

---

## Related guides

- [Extending Capell: Event Registry (§5)](./extending-capell.md#event-registry-callbacks--subscribers) — simpler callback-style API for admin lifecycle events.
- [Admin event registry](../../admin/docs/event-registry.md) — admin-layer event subscriptions (higher-level).
- [Content management](./content-management.md) — domain context where `SubscriberManager` is typically dispatched from.
