<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Filament\Actions\Concerns\KeepsNewerSavesOfRecordInWindow;
use Closure;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A window over a list that edits a record the row belongs to, such as the theme of a site. It keeps what somebody
 * else saved in that record meanwhile.
 */
final class EditRelatedAction extends Action
{
    use KeepsNewerSavesOfRecordInWindow;

    private ?Closure $related = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNewerSaves();
        $this->successNotificationTitle(__('filament-actions::edit.single.notifications.saved.title'));
        $this->after(static function (self $action): void {
            $action->success();
        });
        $this->fillForm(static fn (self $action): array => $action->editedRecord()?->attributesToArray() ?? []);
        $this->action(static function (self $action, array $data): void {
            $action->editedRecord()?->update($data);
        });
    }

    /** @param  Closure  $related  gives the record that is edited, or null; given what every closure of an action is */
    public function related(Closure $related): static
    {
        $this->related = $related;

        return $this;
    }

    protected function editedRecord(): ?Model
    {
        $record = $this->evaluate($this->related);

        return $record instanceof Model && $record->exists ? $record : null;
    }
}
