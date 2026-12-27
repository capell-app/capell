<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Search;

use Capell\Admin\Data\Search\AdminSearchEntryData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Support\AdminSurfaceLookup;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Answers everyday questions in the admin search box, such as "How do I add a page?". The answer is shown under the
 * question, and opening it goes to the screen where it is done. Text is in the `search_questions` language file.
 */
final class BuildQuestionSearchEntriesAction
{
    use AsFake;
    use AsObject;

    /** Each question, its answer and the words that find it, by the screen that has the answer. */
    private const array PAGES = [
        ['capell-admin::search_questions.pages.add_page.question', 'capell-admin::search_questions.pages.add_page.answer', 'capell-admin::search_questions.pages.add_page.words'],
        ['capell-admin::search_questions.pages.find_page.question', 'capell-admin::search_questions.pages.find_page.answer', 'capell-admin::search_questions.pages.find_page.words'],
        ['capell-admin::search_questions.pages.move_page.question', 'capell-admin::search_questions.pages.move_page.answer', 'capell-admin::search_questions.pages.move_page.words'],
        ['capell-admin::search_questions.pages.remove_page.question', 'capell-admin::search_questions.pages.remove_page.answer', 'capell-admin::search_questions.pages.remove_page.words'],
        ['capell-admin::search_questions.pages.change_content.question', 'capell-admin::search_questions.pages.change_content.answer', 'capell-admin::search_questions.pages.change_content.words'],
        ['capell-admin::search_questions.pages.publish.question', 'capell-admin::search_questions.pages.publish.answer', 'capell-admin::search_questions.pages.publish.words'],
        ['capell-admin::search_questions.pages.change_address.question', 'capell-admin::search_questions.pages.change_address.answer', 'capell-admin::search_questions.pages.change_address.words'],
        ['capell-admin::search_questions.pages.restore_version.question', 'capell-admin::search_questions.pages.restore_version.answer', 'capell-admin::search_questions.pages.restore_version.words'],
    ];

    private const array MEDIA = [
        ['capell-admin::search_questions.media.upload.question', 'capell-admin::search_questions.media.upload.answer', 'capell-admin::search_questions.media.upload.words'],
        ['capell-admin::search_questions.media.describe_image.question', 'capell-admin::search_questions.media.describe_image.answer', 'capell-admin::search_questions.media.describe_image.words'],
        ['capell-admin::search_questions.media.find_usage.question', 'capell-admin::search_questions.media.find_usage.answer', 'capell-admin::search_questions.media.find_usage.words'],
        ['capell-admin::search_questions.media.delete_used_file.question', 'capell-admin::search_questions.media.delete_used_file.answer', 'capell-admin::search_questions.media.delete_used_file.words'],
    ];

    private const array USERS = [
        ['capell-admin::search_questions.users.invite.question', 'capell-admin::search_questions.users.invite.answer', 'capell-admin::search_questions.users.invite.words'],
        ['capell-admin::search_questions.users.invitation_missing.question', 'capell-admin::search_questions.users.invitation_missing.answer', 'capell-admin::search_questions.users.invitation_missing.words'],
        ['capell-admin::search_questions.users.change_role.question', 'capell-admin::search_questions.users.change_role.answer', 'capell-admin::search_questions.users.change_role.words'],
        ['capell-admin::search_questions.users.remove_access.question', 'capell-admin::search_questions.users.remove_access.answer', 'capell-admin::search_questions.users.remove_access.words'],
    ];

    private const array SETTINGS = [
        ['capell-admin::search_questions.settings.what_changes.question', 'capell-admin::search_questions.settings.what_changes.answer', 'capell-admin::search_questions.settings.what_changes.words'],
        ['capell-admin::search_questions.settings.visitor_impact.question', 'capell-admin::search_questions.settings.visitor_impact.answer', 'capell-admin::search_questions.settings.visitor_impact.words'],
        ['capell-admin::search_questions.settings.undo_change.question', 'capell-admin::search_questions.settings.undo_change.answer', 'capell-admin::search_questions.settings.undo_change.words'],
        ['capell-admin::search_questions.settings.hidden_settings.question', 'capell-admin::search_questions.settings.hidden_settings.answer', 'capell-admin::search_questions.settings.hidden_settings.words'],
    ];

    /**
     * @param  list<string>  $screenUrls  the screens this person can open; questions about any other screen are left out
     * @return list<AdminSearchEntryData>
     */
    public function handle(array $screenUrls): array
    {
        $names = $this->names();
        $smallWords = (string) __('capell-admin::search_questions.small_words');
        $entries = [];

        foreach ([
            [AdminSurfaceLookup::resourceIfRegistered(ResourceEnum::Page), self::PAGES],
            [AdminSurfaceLookup::resourceIfRegistered(ResourceEnum::Media), self::MEDIA],
            [AdminSurfaceLookup::resourceIfRegistered(ResourceEnum::User), self::USERS],
            [SettingsPage::class, self::SETTINGS],
        ] as [$screen, $questions]) {
            $url = $this->url($screen);
            if ($url === null) {
                continue;
            }

            if (! in_array($url, $screenUrls, true)) {
                continue;
            }

            foreach ($questions as [$question, $answer, $words]) {
                $entries[] = new AdminSearchEntryData(
                    label: (string) __($question),
                    url: $url,
                    keywords: [(string) __($words), $smallWords],
                    about: (string) __($answer, $names),
                );
            }
        }

        return $entries;
    }

    /** @param  class-string<resource>|class-string<Page>|null  $screen */
    private function url(?string $screen): ?string
    {
        $panel = Filament::getCurrentPanel();

        if ($screen === null || $panel === null || ! in_array($screen, [...$panel->getResources(), ...$panel->getPages()], true)) {
            return null;
        }

        return $screen::getUrl();
    }

    /** @return array<string, string> the buttons and fields the answers name, as the screens show them */
    private function names(): array
    {
        return [
            'alt_text' => (string) __('capell-admin::media.alt_text'),
            'decorative' => (string) __('capell-admin::media.decorative'),
            'delete' => (string) __('capell-admin::button.delete'),
            'delete_selected' => (string) __('filament-actions::delete.multiple.label'),
            'delete_unused' => (string) __('capell-admin::bulk_actions.media_delete_unused'),
            'edit' => (string) __('capell-admin::generic.permalink_action_edit'),
            'edit_user' => (string) __('capell-admin::button.edit_user'),
            'publish_panel' => (string) __('capell-admin::publish_panel.title'),
            'history' => (string) __('capell-admin::event-sourcing.version_history'),
            'invite' => (string) __('capell-admin::invitations.action.label'),
            'more' => (string) __('capell-admin::media.more'),
            'new_page' => (string) __('capell-admin::button.new_page'),
            'parent_page' => (string) __('capell-admin::form.parent_page'),
            'publish' => (string) __('capell-admin::button.publish'),
            'resend' => (string) __('capell-admin::invitations.resend.label'),
            'restore' => (string) __('capell-admin::event-sourcing.rollback_action'),
            'schedule' => (string) __('capell-admin::button.schedule'),
            'upload_files' => (string) __('capell-admin::media.upload_files'),
            'used_on' => (string) __('capell-admin::media.usage_heading'),
        ];
    }
}
