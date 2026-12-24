<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\EmbeddedAbilityGate;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Core\Support\Permissions\EmbeddedUserQuestions;
use Capell\Core\Support\Permissions\NoRoleTemplatePermissions;

/*
 * The embedded role store answers from Capell's own table. Referencing a Spatie
 * permission class here would read or write the host's role tables.
 */
arch('the embedded role store never references Spatie permission classes')
    ->expect([
        EmbeddedUserAccess::class,
        EmbeddedUserQuestions::class,
        EmbeddedAbilityGate::class,
        RoleAssignment::class,
        RoleTemplate::class,
        RoleTemplatePermissions::class,
        NoRoleTemplatePermissions::class,
        InstallMode::class,
        DeveloperTools::class,
    ])
    ->not->toUse('Spatie\Permission');
