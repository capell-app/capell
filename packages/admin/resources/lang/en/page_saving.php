<?php

declare(strict_types=1);

return [
    // The buttons, the same in every editor of a page.
    'save' => 'Save',
    'publish' => 'Publish',
    'save_draft' => 'Save draft',
    'send_for_review' => 'Send for review',
    'save_as_draft' => 'Save as draft',
    'schedule' => 'Schedule',
    'unpublish' => 'Unpublish',
    'save_to' => 'Save to :name',

    // Asked by Save while a workspace is open.
    'save_live_title' => 'Save the live page?',
    'save_to_instead' => 'Visitors see this at once. Save to :name instead?',
    'workspace_not_open' => 'The workspace is not open any more, so nothing was saved. Your changes are still in the form.',

    // The badge beside the name.
    'standing_live' => 'Live',
    'standing_draft' => 'Draft',
    'standing_scheduled' => 'Scheduled',
    'standing_not_live' => 'Not live',

    // The line above the form.
    'waiting' => 'You have changes that are not live',
    'goes_live' => 'Goes live :date',
    'overdue' => 'Was to go live :date, and has not',
    'comes_down' => 'Comes down :date',
    'draft_by' => 'Draft by :name, :time',
    'someone' => 'somebody',
    'discard' => 'Discard',
    'see_live' => 'See the live page',
    'change' => 'Change',
    'cancel' => 'Cancel',
    'today_at' => 'today :time',
    'yesterday_at' => 'yesterday :time',
    'date_at' => ':date, :time',
    'date_format' => 'j F',
    'date_format_year' => 'j F Y',

    // Schedule.
    'goes_live_on' => 'Goes live on',
    'comes_down_on' => 'Comes down on',
    'optional' => 'You can leave this empty.',
    'comes_down_first' => 'Choose a time after the page goes live.',
    'choose_a_date' => 'Choose at least one date.',
    'cancel_schedule_title' => 'Cancel these dates?',
    'cancel_schedule_body' => 'The page stays as it is now until you publish or unpublish it.',
    'scheduled' => 'The dates are set',
    'change_schedule' => 'Change the dates',
    'cancel_schedule' => 'Cancel the dates',
    'schedule_cancelled' => 'The dates are cancelled',
    'live_changed_before_schedule' => 'The live page changed after this draft was started: :changes. Publish the draft yourself, so that you can see what it replaces.',
    'scheduler_stopped' => 'This site has not run its timed tasks lately, so the draft may not go live by itself. Ask whoever looks after the site to check them.',

    // What a save, a discard or a date did.
    'saved_live' => 'Saved. Visitors see your changes now.',
    'draft_saved' => 'Draft saved. Visitors do not see it.',
    'dated_draft_saved' => 'Draft saved. It goes live :date.',
    'unpublish_body' => 'Visitors will no longer see this page.',
    'discard_title' => 'Discard the draft?',
    'discard_body' => 'The draft is deleted for everybody. The live page stays as it is.',
    'discard_body_not_live' => 'The draft is deleted for everybody. The page goes back to how it was last saved.',
    'discarded' => 'The draft was discarded',
    'draft_not_shown' => 'This form cannot show the draft of this page, so it was not saved. Discard the draft first.',

    // Unsaved work.
    'unsaved' => 'You have unsaved work from :time',
    'restore' => 'Continue',
    'restore_body' => 'They take the place of what is in the form now.',
    'unsaved_discard_body' => 'They are deleted. You cannot undo this.',
    'saved_since' => ':name has saved this since. If you continue, your next save replaces that.',
    'saved_since_own' => 'You have saved this since. If you continue, your next save replaces that.',
    'replace_newer_title' => 'Replace what :name saved?',
    'replace_newer_body' => ':name has saved this page since you typed your text. Saving puts your text in its place. The page history still has theirs.',
    'replace_newer' => 'Save mine',
    'kept' => 'Kept for you at :time. Visitors do not see this yet.',
    'not_kept' => 'Not kept yet. Your text is still in this window, so leave it open.',
    'not_kept_too_large' => 'Not kept: there is too much on this page. Save it yourself before you leave.',

    // A draft that was to go live by itself.
    'schedule_stopped_title' => '":page" does not go live by itself any more',
    'schedule_stopped_edited' => ':name changed the draft and may not publish it. Look at it and choose a new date, or publish it.',
    'schedule_stopped_failed' => 'The draft did not go live at its time. The live page is as it was, and the draft is kept. :reason',
    'schedule_not_live' => 'The page was not live any more.',
    'schedule_nobody' => 'The person who chose the date may not publish it any more.',
    'schedule_in_bin' => 'The page was in the bin.',
    'schedule_problem' => 'Something went wrong. Open the draft and publish it.',
    'open_page' => 'Open the page',
];
