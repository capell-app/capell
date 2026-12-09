<?php

declare(strict_types=1);

use Filament\Pages\Page;
use Livewire\Livewire;

require_once dirname(__DIR__, 6) . '/tests/Support/DomQuery.php';

it('renders the dispatch import button without leaking Blade directives', function (array $blockingErrors, int $described): void {
    $component = new class extends Page
    {
        public string $step = 'validate';

        /** @var array<string, mixed> */
        public array $validationSummary = [];

        public string $confirmation = '';

        public string $confirmationExpected = 'Example site';

        protected string $view = 'capell-admin::components.pages.import-pages';

        public function confirmationMatches(): bool
        {
            return false;
        }
    };

    $html = Livewire::test($component::class, ['validationSummary' => ['blocking_errors' => $blockingErrors]])->html();
    $xpath = domXPath($html);
    $button = domElement($xpath, '//button[@*[name()="wire:click"]="dispatchImport"]');

    expect(trim(domText($button)))->toBe(__('capell-admin::exchanger.dispatch_button'))
        ->and(domCount($xpath, '//button[@aria-describedby="import-dispatch-blocked-helper"]'))->toBe($described);
})->with([
    'ready' => [[], 0],
    'blocked' => [['Resolve the conflict first.'], 1],
]);
