<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;

/** What an action was to do to a record, so its message can say what did or did not happen. */
enum ActionOutcomeEnum: string
{
    case Deleted = 'deleted';
    case DeletedForGood = 'deleted_for_good';
    case Restored = 'restored';
    case Copied = 'copied';
    case Changed = 'changed';

    public static function of(Action $action): self
    {
        return match (true) {
            $action instanceof ForceDeleteAction, $action instanceof ForceDeleteBulkAction => self::DeletedForGood,
            $action instanceof DeleteAction, $action instanceof DeleteBulkAction => self::Deleted,
            $action instanceof RestoreAction, $action instanceof RestoreBulkAction => self::Restored,
            $action instanceof ReplicateAction => self::Copied,
            default => self::Changed,
        };
    }

    /**
     * Each sentence stands here in full, so the check for unused words can see it.
     *
     * @param  'not'|'not_unnamed'|'none'|'some'|'done'|'left'  $line
     * @param  array<string, int|string>  $replace
     */
    public function says(string $line, array $replace = []): string
    {
        return (string) match ($this->value . '.' . $line) {
            'deleted.not' => __('capell-admin::outcome.deleted.not', $replace),
            'deleted.not_unnamed' => __('capell-admin::outcome.deleted.not_unnamed', $replace),
            'deleted.none' => __('capell-admin::outcome.deleted.none', $replace),
            'deleted.some' => __('capell-admin::outcome.deleted.some', $replace),
            'deleted.done' => __('capell-admin::outcome.deleted.done', $replace),
            'deleted.left' => __('capell-admin::outcome.deleted.left', $replace),
            'deleted_for_good.not' => __('capell-admin::outcome.deleted_for_good.not', $replace),
            'deleted_for_good.not_unnamed' => __('capell-admin::outcome.deleted_for_good.not_unnamed', $replace),
            'deleted_for_good.none' => __('capell-admin::outcome.deleted_for_good.none', $replace),
            'deleted_for_good.some' => __('capell-admin::outcome.deleted_for_good.some', $replace),
            'deleted_for_good.done' => __('capell-admin::outcome.deleted_for_good.done', $replace),
            'deleted_for_good.left' => __('capell-admin::outcome.deleted_for_good.left', $replace),
            'restored.not' => __('capell-admin::outcome.restored.not', $replace),
            'restored.not_unnamed' => __('capell-admin::outcome.restored.not_unnamed', $replace),
            'restored.none' => __('capell-admin::outcome.restored.none', $replace),
            'restored.some' => __('capell-admin::outcome.restored.some', $replace),
            'restored.done' => __('capell-admin::outcome.restored.done', $replace),
            'restored.left' => __('capell-admin::outcome.restored.left', $replace),
            'copied.not' => __('capell-admin::outcome.copied.not', $replace),
            'copied.not_unnamed' => __('capell-admin::outcome.copied.not_unnamed', $replace),
            'copied.none' => __('capell-admin::outcome.copied.none', $replace),
            'copied.some' => __('capell-admin::outcome.copied.some', $replace),
            'copied.done' => __('capell-admin::outcome.copied.done', $replace),
            'copied.left' => __('capell-admin::outcome.copied.left', $replace),
            'changed.not' => __('capell-admin::outcome.changed.not', $replace),
            'changed.not_unnamed' => __('capell-admin::outcome.changed.not_unnamed', $replace),
            'changed.none' => __('capell-admin::outcome.changed.none', $replace),
            'changed.some' => __('capell-admin::outcome.changed.some', $replace),
            'changed.done' => __('capell-admin::outcome.changed.done', $replace),
            'changed.left' => __('capell-admin::outcome.changed.left', $replace),
        };
    }
}
