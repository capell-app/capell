<?php

declare(strict_types=1);

/*
 * Questions the admin search answers, by the screen that has the answer. `words` are what people type when they
 * put it another way; they are not shown. `small_words` may appear in any question without changing what it asks.
 * Names such as :new_page are filled with the button's own text, so an answer always matches the screen.
 */
return [
    'group' => 'Questions',
    'small_words' => 'how do does can could should i we you my our a an the this that it is are to in on of for from with what where when why get someone something',
    'pages' => [
        'add_page' => [
            'question' => 'How do I add a page?',
            'answer' => 'On Pages, select :new_page, then give it a title and choose its type. It stays a draft until you publish it.',
            'words' => 'create make new write start pages',
        ],
        'find_page' => [
            'question' => 'How do I find a page?',
            'answer' => 'Type part of its title in this search box. On Pages, you can also filter the list, for example to see only drafts.',
            'words' => 'look search filter list lost missing pages',
        ],
        'move_page' => [
            'question' => 'How do I move a page under another page?',
            'answer' => 'Open the page, change its :parent_page and save. Its address changes to match, and the old address sends people to the new one unless automatic redirects are off.',
            'words' => 'parent child sub-page subpage below beneath nest put inside organise order pages',
        ],
        'remove_page' => [
            'question' => 'How do I remove a page?',
            'answer' => 'Open the page, then :more and :delete. Visitors can no longer open it. To bring it back, filter Pages by Deleted records.',
            'words' => 'delete bin trash rid hide take down off unpublish pages',
        ],
        'change_content' => [
            'question' => 'How do I change what visitors see?',
            'answer' => 'Open the page, change the words or images, then select :publish. Visitors see your changes only after that.',
            'words' => 'edit update text words content picture image page website site homepage customers',
        ],
        'publish' => [
            'question' => 'How do I publish my changes?',
            'answer' => 'Open the page and select :publish. To put a draft live later, open the arrow beside :publish, select :schedule and choose a date and time.',
            'words' => 'go going put live online save schedule later date time draft page visible show',
        ],
        'change_address' => [
            'question' => 'How do I change a page’s web address?',
            'answer' => 'Open the page and select :edit beside the address under the title. The old address then sends people to the new one, unless automatic redirects are off.',
            'words' => "url link slug edit rename name permalink redirect page's",
        ],
        'restore_version' => [
            'question' => 'How do I get back an earlier version of a page?',
            'answer' => 'Open the page, select :history in the :publish_panel panel, then :restore beside the version you want. What you have now stays in the list too.',
            'words' => 'undo old older previous revision revisions history restore revert go mistake changes',
        ],
    ],
    'media' => [
        'upload' => [
            'question' => 'How do I add an image or file?',
            'answer' => 'On Media, select :upload_files and choose your files, or drop them anywhere on that screen.',
            'words' => 'upload put insert use page new photo photos picture pictures images files video pdf document logo',
        ],
        'describe_image' => [
            'question' => 'How do I describe an image for people who cannot see it?',
            'answer' => 'Open the image on Media and say what it shows in :alt_text. If it adds nothing to the page, open :more and turn on :decorative.',
            'words' => 'alt text alternative description accessibility accessible blind screen reader photo picture caption',
        ],
        'find_usage' => [
            'question' => 'How do I see where a file is used?',
            'answer' => 'Open the file on Media. :used_on lists the pages and other places that use it.',
            'words' => 'usage using image photo picture which page pages find unused',
        ],
        'delete_used_file' => [
            'question' => 'Can I delete a file that pages use?',
            'answer' => 'No, a file in use is kept. Take it off those pages first, then select it on Media and choose :delete_unused.',
            'words' => 'how remove bin trash rid image images photo photos picture pictures files used unused media',
        ],
    ],
    'users' => [
        'invite' => [
            'question' => 'How do I give someone access?',
            'answer' => 'On Users, select :invite, enter their name and email address and choose what they can do. We email them a link to choose their own password.',
            'words' => 'invite add new user person people team staff member colleague editor account login log sign',
        ],
        'invitation_missing' => [
            'question' => 'Their invitation has not arrived. What now?',
            'answer' => 'Ask them to look in their spam folder. If it is not there, open the menu beside their name on Users and select :resend. Their earlier link stops working.',
            'words' => "invite invited email resend send again lost expired link did didn't not received receive never got",
        ],
        'change_role' => [
            'question' => 'How do I change what someone can do?',
            'answer' => 'On Users, select :edit_user beside the person and change their role.',
            'words' => 'role roles permission permissions rights access allowed user person people editor admin make',
        ],
        'remove_access' => [
            'question' => 'How do I stop someone signing in?',
            'answer' => 'On Users, tick the person in the list and choose :delete_selected. They can no longer sign in, and the pages they changed stay as they are.',
            'words' => 'remove delete block user person people account access login log sign left leaver staff member',
        ],
    ],
    'settings' => [
        'what_changes' => [
            'question' => 'What can I change in Settings?',
            'answer' => 'How the admin works, which images pages may use, and what the dashboard and reports show. A site’s own name, address and languages are under Sites.',
            'words' => 'options preferences configure setup name email language',
        ],
        'visitor_impact' => [
            'question' => 'Will a settings change affect visitors?',
            'answer' => 'Some settings change what visitors see straight away. Read the note under a setting before you save it.',
            'words' => 'setting live website site safe break see customers options',
        ],
        'undo_change' => [
            'question' => 'How do I undo a settings change?',
            'answer' => 'Put the old value back and save. Make a note of a value before you change anything important.',
            'words' => 'setting reverse revert restore reset back mistake old previous options',
        ],
        'hidden_settings' => [
            'question' => 'Why can I not see some settings?',
            'answer' => 'Your role decides which settings you can change. Ask the person who looks after your site if you need one you cannot see.',
            'words' => "setting missing hidden find can't cannot permission access gone options",
        ],
    ],
];
