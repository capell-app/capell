<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasLabel;

/** The buttons that save a page. Every editor of a page uses these, with these words. */
enum SaveButtonEnum: string implements HasLabel
{
    /** The page is live and so is the change, at once. */
    case Save = 'save';

    /** Puts the page, or the draft of a live page, in front of visitors. */
    case Publish = 'publish';

    /** Keeps the changes where visitors do not see them. */
    case SaveDraft = 'save-draft';

    /** Saves the draft and asks somebody who may publish it to look at it. */
    case SendForReview = 'send-for-review';

    public function getLabel(): string
    {
        return (string) match ($this) {
            self::Save => __('capell-admin::page_saving.save'),
            self::Publish => __('capell-admin::page_saving.publish'),
            self::SaveDraft => __('capell-admin::page_saving.save_draft'),
            self::SendForReview => __('capell-admin::page_saving.send_for_review'),
        };
    }
}
