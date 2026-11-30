# Replacing a page's view

A host application sometimes needs a Capell or package admin page to look different, such as an order details page laid out the way its staff already work. Copying the page class to change its Blade view would also copy its authorisation, record loading and actions, and the copy would drift from Capell's.

Register a replacement view instead. Only the view changes: the page class still mounts, checks the policy, loads its record, runs its header actions and saves.

```php
use Capell\Admin\Facades\CapellAdmin;
use Capell\ShopAdmin\Filament\Resources\ShopOrders\Pages\ViewShopOrder;

// In a service provider's boot() method.
CapellAdmin::replacePageView(ViewShopOrder::class, 'admin.orders.show');

// Or only in one panel, when the page class serves several.
CapellAdmin::replacePageView(ViewShopOrder::class, 'admin.orders.show', panel: 'admin');
```

The view renders as the page, so `$this` is the page component. Use it to reach what the page already loaded and the actions it already authorised:

```blade
<x-filament-panels::page>
    <h2>{{ $this->getRecord()->reference }}</h2>

    {{ $this->infolist }}
</x-filament-panels::page>
```

A View page shows its record through `$this->infolist`; an Edit page uses `$this->form`. Wrap the view in `<x-filament-panels::page>` to keep the heading, breadcrumbs, header actions and action modals. Leave it out only when the view renders those itself.

## Rules

- The page matches by its exact class. A subclass of the page keeps its own view. A replacement for a named panel wins over one for every panel.
- `replacePageView()` refuses a class that is not a Filament page, and a page that chooses its view in its own `getView()` or `render()` method, because the replacement would be ignored there.
- The view must exist when the page renders. The page still mounts and checks access first, so a user without access gets the usual 403 or 404; for anyone else a missing view stops the page with Laravel's "View not found" error rather than falling back to the stock view.
- Data the view shows comes from the page. Do not query models in the view that the page's policy has not cleared, and do not show fields the page hides from the current user.
