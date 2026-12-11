<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        // These switches had one sensible value, now fixed in code.
        foreach ([
            'hide_info_banner',
            'enable_activity_timeline',
            'enable_login_audit_user_bridge',
            'enable_publishing_studio_user_bridge',
            'enable_agent_bridge_user_bridge',
            'enable_security_access_user_bridge',
            'enable_content_ownership_user_bridge',
            'enable_support_actions_user_bridge',
        ] as $key) {
            $this->migrator->deleteIfExists('admin.' . $key);
        }
    }
};
