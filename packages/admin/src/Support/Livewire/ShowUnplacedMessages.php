<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Drawer\Utils;
use Throwable;

/**
 * An action names its message after its own argument, such as `email`, while the field in a box is
 * called `mountedActions.0.data.email`. Such a message used to reach nobody: the box stayed open and
 * said nothing. It is shown under the field of that name when the open box has one, and as a notice
 * when it has none, so no box can refuse in silence.
 */
final class ShowUnplacedMessages
{
    /** Livewire's exception hook. Livewire itself puts the messages on the screen; this only gives them a place there. */
    public static function handle(mixed $component, Throwable $throwable): void
    {
        if (! $throwable instanceof ValidationException || ! $component instanceof Component || ! $component instanceof HasSchemas) {
            return;
        }

        $messages = $throwable->validator->errors();
        $homeless = [];

        foreach ($messages->getMessages() as $key => $lines) {
            // A path that starts at one of the screen's own properties is a field's own path.
            if (Utils::hasProperty($component, $key)) {
                continue;
            }

            $path = self::fieldPath($component, $key);

            foreach ($lines as $line) {
                if ($path === null) {
                    $homeless[] = $line;
                } else {
                    // Beside the name the action used, which callers may look for.
                    $messages->add($path, $line);
                }
            }
        }

        // Outside a panel there is nowhere for a notice to appear.
        if ($homeless === [] || ! Filament::getCurrentPanel() instanceof Panel) {
            return;
        }

        self::closeWhatHasNoWindow($component);

        Notification::make()
            ->title(__('capell-admin::message.action_refused'))
            ->body(e(implode(' ', array_unique($homeless))))
            ->danger()
            ->persistent()
            ->send();
    }

    private static function fieldPath(Component&HasSchemas $component, string $key): ?string
    {
        // An open box hides the form behind it.
        $name = $component instanceof HasActions && method_exists($component, 'getMountedActionSchemaName')
            ? $component->getMountedActionSchemaName()
            : null;
        $schema = $component->getSchema($name ?? 'form');

        if (! $schema instanceof Schema) {
            return null;
        }

        $path = $schema->getStatePath() . '.' . $key;

        foreach ($schema->getFlatFields() as $field) {
            if ($field instanceof Field && $field->getStatePath() === $path) {
                return $path;
            }
        }

        return null;
    }

    /** A button without a window would otherwise stay pressed. */
    private static function closeWhatHasNoWindow(Component $component): void
    {
        if ($component instanceof HasActions
            && method_exists($component, 'getMountedAction')
            && method_exists($component, 'mountedActionShouldOpenModal')
            && method_exists($component, 'unmountAction')
            && $component->getMountedAction() instanceof Action
            && ! $component->mountedActionShouldOpenModal()) {
            $component->unmountAction(false);
        }
    }
}
