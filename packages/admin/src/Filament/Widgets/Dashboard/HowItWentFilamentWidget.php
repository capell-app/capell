<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\ResolveFirstPublishedSiteAction;
use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Admin\Actions\ProblemReports\PrepareHowItWentMessageAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Enums\HowItWentAnswerEnum;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Models\Site;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Attributes\Locked;
use Override;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Asks once, after the first publish, how it went. Capell sends nothing: the person sees the whole message and
 * sends it from their own GitHub account or mail program. An answer or "Not now" closes it for everybody.
 */
final class HowItWentFilamentWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** The issue form in .github/ISSUE_TEMPLATE; its one field is called "report". */
    public const string ISSUE_TEMPLATE = 'how_it_went.yml';

    /** The address on capell.app's contact page, for people without a GitHub account. */
    public const string CONTACT_EMAIL = 'hello@capell.app';

    public const int LONGEST_NOTE = 1000;

    #[Locked]
    public ?string $answer = null;

    public string $note = '';

    #[Locked]
    public ?string $messageTitle = null;

    #[Locked]
    public ?string $messageBody = null;

    /** Counts each preparation, so the fields show the new text and not the one edited before. */
    #[Locked]
    public int $preparation = 0;

    #[Locked]
    public bool $answered = false;

    protected static string $settingsKey = '';

    /**
     * Who may manage the site decides, not the name of a role.
     *
     * @var list<string>
     */
    protected static array $rolesConfigKeys = [];

    protected string $view = 'capell-admin::widgets.dashboard.how-it-went';

    protected int|string|array $columnSpan = 'full';

    /** Renders with the page so the dashboard never shows an empty placeholder card while it loads. */
    protected static bool $isLazy = false;

    #[Override]
    public static function canView(): bool
    {
        if (! config('capell-admin.dashboard.ask_how_it_went', true)) {
            return false;
        }

        try {
            return ! AdminSettings::instance()->how_it_went_closed && self::mayAnswer();
        } catch (MissingSettings) {
            return false;
        }
    }

    public function choose(string $answer): void
    {
        abort_unless(self::mayAnswer(), 403);

        $this->answer = HowItWentAnswerEnum::tryFrom($answer)?->value;
        $this->messageTitle = null;
        $this->messageBody = null;
    }

    public function prepare(): void
    {
        abort_unless(self::mayAnswer(), 403);

        $answer = HowItWentAnswerEnum::tryFrom((string) $this->answer);

        if ($answer === null) {
            return;
        }

        $this->validate(
            ['note' => ['string', 'max:' . self::LONGEST_NOTE]],
            attributes: ['note' => (string) __('capell-admin::how_it_went.note')],
        );

        $message = PrepareHowItWentMessageAction::run($answer, $this->note);
        $this->messageTitle = $message->title;
        $this->messageBody = $message->body;
        $this->preparation++;
    }

    /** The person took the message to GitHub, to their mail program or to the clipboard. The text stays on the screen. */
    public function markAnswered(): void
    {
        $this->close();
        $this->answered = true;
    }

    public function notNow(): void
    {
        $this->close();
        $this->redirect(Filament::getUrl() ?? url('/'), navigate: true);
    }

    private static function mayAnswer(): bool
    {
        $actor = auth()->user();

        return $actor instanceof Authenticatable && ResolveFirstPublishedSiteAction::run($actor) instanceof Site;
    }

    private function close(): void
    {
        abort_unless(self::mayAnswer(), 403);

        // Saving is refused while the upgrade has not added a setting yet, and the question would come back.
        PersistMissingSettingsDefaultsAction::run(AdminSettings::class);
        AdminSettings::instance()->fill(['how_it_went_closed' => true])->save();
    }
}
