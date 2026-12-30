<?php

declare(strict_types=1);

return [
    // What was not done. One group for each thing an action does to a record.
    'deleted' => [
        'not' => '“:name” was not deleted',
        'not_unnamed' => 'It was not deleted',
        'none' => 'None of the :total was deleted',
        'some' => 'Deleted :count of :total',
        'done' => 'Deleted: :names.',
        'left' => 'Not deleted: :names.',
    ],
    'deleted_for_good' => [
        'not' => '“:name” was not deleted for good',
        'not_unnamed' => 'It was not deleted for good',
        'none' => 'None of the :total was deleted for good',
        'some' => 'Deleted :count of :total for good',
        'done' => 'Deleted for good: :names.',
        'left' => 'Not deleted for good: :names.',
    ],
    'restored' => [
        'not' => '“:name” was not restored',
        'not_unnamed' => 'It was not restored',
        'none' => 'None of the :total was restored',
        'some' => 'Restored :count of :total',
        'done' => 'Restored: :names.',
        'left' => 'Not restored: :names.',
    ],
    'copied' => [
        'not' => '“:name” was not copied',
        'not_unnamed' => 'It was not copied',
        'none' => 'None of the :total was copied',
        'some' => 'Copied :count of :total',
        'done' => 'Copied: :names.',
        'left' => 'Not copied: :names.',
    ],
    'changed' => [
        'not' => '“:name” was not changed',
        'not_unnamed' => 'It was not changed',
        'none' => 'None of the :total was changed',
        'some' => 'Changed :count of :total',
        'done' => 'Changed: :names.',
        'left' => 'Not changed: :names.',
    ],

    'name' => '“:name”',
    'and_more' => '{1}:names and 1 more|[2,*]:names and :count more',
    'action_stopped' => '“:action” did not finish',
    'not_opened' => '“:action” could not be opened',
    'not_saved' => 'Not saved',
    'not_done' => 'That did not work',

    'nothing_changed' => 'Nothing was changed.',
    'maybe_changed' => 'Part of it may already be done, so look before you try again.',
    'open_system_health' => 'Open System health',
    'denied_count' => '{1}You do not have the right to do this to 1 of them. Ask an administrator.|[2,*]You do not have the right to do this to :count of them. Ask an administrator.',

    // Why, and what to do next.
    'reason' => [
        'fault' => 'Something went wrong in Capell, reference :reference. Try again. If it happens again, give this reference to the person who looks after your site.',
        'denied' => 'You do not have the right to do this. Ask an administrator.',
        'gone' => 'It is no longer there. Someone else may have deleted it. Reload the list.',
        'in_use' => 'Something else still uses it. Remove it there first, then try again.',
        'busy' => 'Someone else was changing the same thing at that moment. Wait a few seconds, then try again.',
        'unexplained' => 'A rule of this site or of an extension stopped it and gave no reason. Ask the person who looks after your site.',
    ],
];
