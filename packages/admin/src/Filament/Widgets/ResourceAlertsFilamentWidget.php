<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Data\MessageData;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasBlankPlaceholder;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use TypeError;

abstract class ResourceAlertsFilamentWidget extends Widget implements CapellFilamentWidgetContract, HasActions, HasForms
{
    use GatedByRoleAndSettings;
    use HasBlankPlaceholder;
    use InteractsWithActions;
    use InteractsWithForms;

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected static string $settingsKey = '';

    protected string $view = 'capell-admin::components.widgets.alerts';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = 'full';

    /**
     * @return Collection<string, MessageData>
     */
    abstract protected function buildAlerts(): Collection;

    /**
     * Whether the widget has an alert for the record. A record page leaves an
     * empty alerts widget out, so it does not hold an empty row above the form;
     * the page asks again on every render, so an alert a save raises appears.
     */
    public static function showsForRecord(Model $record): bool
    {
        $widget = resolve(static::class);

        if (! $widget instanceof self) {
            return true;
        }

        try {
            if (property_exists($widget, 'record')) {
                // A copy, so mounting the widget cannot change the editor's own record.
                $widget->record = clone $record;
            }

            if (method_exists($widget, 'mount')) {
                $widget->mount();
            }
        } catch (TypeError) {
            // A widget typed for another kind of record cannot be asked, so it is mounted as before.
            return true;
        }

        return $widget->buildAlerts()->isNotEmpty();
    }

    /**
     * @return Collection<string, MessageData>
     */
    #[Computed]
    public function alerts(): Collection
    {
        return $this->buildAlerts();
    }

    #[On('refresh-alerts')]
    public function refreshAlerts(): void
    {
        unset($this->alerts);
    }
}
