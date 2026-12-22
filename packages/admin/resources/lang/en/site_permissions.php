<?php

declare(strict_types=1);

return [
    'assignments' => 'Site access',
    'add_person' => 'Add person',
    'review' => 'Review access changes',
    'review_description' => 'Review who will gain or lose roles on this site before saving.',
    'additions' => 'Roles to add',
    'revocations' => 'Roles to remove',
    'grant' => 'Give :user the :role role.',
    'revoke' => 'Remove the :role role from :user.',
    'unavailable_member' => 'Unavailable member (ID: :id)',
    'access_lost' => 'This user will lose access to this site.',
    'own_access_lost' => 'You will lose access to this site.',
    'own_role_removed' => 'One of your own roles will be removed.',
    'account_wide_notice' => 'The :roles role does not open any site by itself, and stops applying on a site where this person has a site role. Choose every role they need on each site.',
    'account_wide_review' => ':user also holds :roles without a site. That role will not apply on this site, so add any role they still need here.',
    'account_roles_help' => 'A role decides what this person can do, not which sites they can open. Only a super admin can open every site. Give anyone else site access as well.',
    'add_site' => 'Add a site',
    'site_roles_help' => 'These roles apply on this site only.',
    'create_section_description' => 'Choose the sites this person can work on and what they can do there. Change this later from Sites, under Manage site permissions.',
    'give_access' => 'Give site access',
    'give_access_description' => 'Add roles for :name on one or more sites. Roles they already have stay as they are.',
    'access_given' => 'Site access added',
    'access_refused' => 'Site access was not changed',
    'no_site_yet_description' => ':name has a role but no site, so they see no pages when they sign in. Choose the sites they can work on.',
    'none' => 'No changes.',
    'confirm_revocations' => 'I have reviewed these access changes and confirm any role removals.',
    'review_required' => 'Review and confirm the access changes before removing any roles.',
    'user_not_available' => 'You can only change site access for people who already have it. To add someone new, invite them from the Users page.',
    'stale' => 'Site access, users or roles have changed. Close this form and review the current assignments before saving again.',
];
