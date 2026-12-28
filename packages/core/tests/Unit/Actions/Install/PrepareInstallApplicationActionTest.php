<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\Patches\ViteThemeInputPatch;
use Capell\Core\Support\Install\RemembersInstallPatchDecision;
use Capell\Core\Support\Patching\Patch;
use Capell\Core\Support\Patching\PatchStatus;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    PrepareInstallApplicationAction::clearFake();
});

afterEach(function (): void {
    PrepareInstallApplicationAction::clearFake();
});

it('applies applicable install patches through the action entrypoint', function (): void {
    $applied = false;
    $registry = new InstallPatchRegistry;
    $registry->register(function (InstallPatchContext $context) use (&$applied): Patch {
        return prepareInstallApplicationTestPatch(
            label: 'Apply test patch',
            status: PatchStatus::Applicable,
            apply: function () use (&$applied): void {
                $applied = true;
            },
        );
    });
    app()->instance(InstallPatchRegistry::class, $registry);

    $reporter = prepareInstallApplicationTestReporter();
    $manualChanges = [];

    PrepareInstallApplicationAction::run(
        inputData: prepareInstallApplicationTestInput(),
        hasFilamentAdminPanelProvider: false,
        interactive: false,
        useFreshDemoDefaults: false,
        reporter: $reporter,
        confirmPatch: static fn (InstallPatchConfirmation $confirmation): never => throw new RuntimeException('Confirmation should not be requested.'),
        recordManualInstallChange: function (string $message) use (&$manualChanges): void {
            $manualChanges[] = $message;
        },
    );

    expect($reporter->steps)->toBe(['Applying install guide patch: Apply test patch'])
        ->and($applied)->toBeTrue()
        ->and($reporter->errors)->toBe([])
        ->and($manualChanges)->toBe([]);
});

it('reports skipped confirmation without applying the patch', function (): void {
    $applied = false;
    $registry = new InstallPatchRegistry;
    $registry->register(
        function (InstallPatchContext $context) use (&$applied): Patch {
            return prepareInstallApplicationTestPatch(
                label: 'Confirm test patch',
                status: PatchStatus::Applicable,
                apply: function () use (&$applied): void {
                    $applied = true;
                },
            );
        },
        new InstallPatchConfirmation(
            label: 'Apply the test patch?',
            skippedMessage: '→ Test patch skipped.',
        ),
    );
    app()->instance(InstallPatchRegistry::class, $registry);

    $reporter = prepareInstallApplicationTestReporter();

    PrepareInstallApplicationAction::run(
        inputData: prepareInstallApplicationTestInput(),
        hasFilamentAdminPanelProvider: false,
        interactive: true,
        useFreshDemoDefaults: false,
        reporter: $reporter,
        confirmPatch: static fn (InstallPatchConfirmation $confirmation): bool => false,
        recordManualInstallChange: static function (string $message): void {},
    );

    expect($applied)->toBeFalse()
        ->and($reporter->steps)->toBe([])
        ->and($reporter->reports)->toBe(['→ Test patch skipped.'])
        ->and($reporter->errors)->toBe([]);
});

it('says what is left to do when the admin theme is only named in a comment and cannot be added', function (): void {
    $originalBasePath = app()->basePath();
    $site = sys_get_temp_dir() . '/capell-prepare-install-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($site);
    File::put($site . '/vite.config.js', "// resources/css/filament/admin/theme.css\nexport default { input: entries() };");
    app()->setBasePath($site);
    $registry = new InstallPatchRegistry;
    $registry->register(static fn (InstallPatchContext $context): Patch => new ViteThemeInputPatch);

    app()->instance(InstallPatchRegistry::class, $registry);
    $manualChanges = [];

    try {
        PrepareInstallApplicationAction::run(
            inputData: prepareInstallApplicationTestInput(),
            hasFilamentAdminPanelProvider: true,
            interactive: false,
            useFreshDemoDefaults: false,
            reporter: prepareInstallApplicationTestReporter(),
            confirmPatch: static fn (InstallPatchConfirmation $confirmation): bool => true,
            recordManualInstallChange: function (string $message) use (&$manualChanges): void {
                $manualChanges[] = $message;
            },
        );
    } finally {
        app()->setBasePath($originalBasePath);
        File::deleteDirectory($site);
    }

    expect(implode(' ', $manualChanges))->toContain((new ViteThemeInputPatch)->label());
});

it('records and reports failed patch application', function (): void {
    $registry = new InstallPatchRegistry;
    $registry->register(static fn (InstallPatchContext $context): Patch => prepareInstallApplicationTestPatch(
        label: 'Failing test patch',
        status: PatchStatus::Applicable,
        apply: static fn (): never => throw new RuntimeException('Patch write failed.'),
    ));
    app()->instance(InstallPatchRegistry::class, $registry);

    $reporter = prepareInstallApplicationTestReporter();
    $manualChanges = [];

    PrepareInstallApplicationAction::run(
        inputData: prepareInstallApplicationTestInput(),
        hasFilamentAdminPanelProvider: false,
        interactive: false,
        useFreshDemoDefaults: false,
        reporter: $reporter,
        confirmPatch: static fn (InstallPatchConfirmation $confirmation): never => throw new RuntimeException('Confirmation should not be requested.'),
        recordManualInstallChange: function (string $message) use (&$manualChanges): void {
            $manualChanges[] = $message;
        },
    );

    expect($manualChanges)->toBe(['Failing test patch: Patch write failed.'])
        ->and($reporter->steps)->toBe(['Applying install guide patch: Failing test patch'])
        ->and($reporter->errors)->toBe([
            '⚠ Failing test patch was not applied automatically. Manual changes may be required.',
            'Patch write failed.',
        ]);
});

function prepareInstallApplicationTestInput(): InstallInputData
{
    return new InstallInputData(
        siteUrl: 'https://example.test',
        packages: ['capell-app/core'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );
}

function prepareInstallApplicationTestPatch(string $label, PatchStatus $status, Closure $apply): Patch
{
    return new readonly class($label, $status, $apply) implements Patch
    {
        public function __construct(
            private string $label,
            private PatchStatus $status,
            private Closure $apply,
        ) {}

        public function id(): string
        {
            return 'prepare-install-application-test';
        }

        public function group(): string
        {
            return 'testing';
        }

        public function label(): string
        {
            return $this->label;
        }

        public function description(): string
        {
            return 'A test patch.';
        }

        public function docUrl(): ?string
        {
            return null;
        }

        public function defaultEnabled(): bool
        {
            return true;
        }

        public function probe(): PatchStatus
        {
            return $this->status;
        }

        public function reason(): ?string
        {
            return null;
        }

        public function apply(): void
        {
            ($this->apply)();
        }
    };
}

it('prepares required patches for newly discovered foundation dependencies without overriding optional patch choices', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage(name: 'vendor/theme');
    CapellCore::getPackage('vendor/theme')->requirements = ['capell-app/admin'];
    CapellCore::registerPackage(name: 'capell-app/admin');
    $requiredApplied = false;
    $optionalApplied = false;
    $registry = new InstallPatchRegistry;
    $registry->register(function (InstallPatchContext $context) use (&$requiredApplied): ?Patch {
        return $context->hasPackage('capell-app/admin') ? prepareInstallApplicationTestPatch(
            label: 'Required user model',
            status: PatchStatus::Applicable,
            apply: function () use (&$requiredApplied): void {
                $requiredApplied = true;
            },
        ) : null;
    });
    $registry->register(function (InstallPatchContext $context) use (&$optionalApplied): Patch {
        return prepareInstallApplicationTestPatch(
            label: 'Optional panel theme',
            status: PatchStatus::Applicable,
            apply: function () use (&$optionalApplied): void {
                $optionalApplied = true;
            },
        );
    }, new InstallPatchConfirmation('Apply optional theme?'));
    app()->instance(InstallPatchRegistry::class, $registry);
    $input = new InstallInputData(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        extraPackages: ['vendor/theme'],
    );

    PrepareInstallApplicationAction::run(
        inputData: $input,
        hasFilamentAdminPanelProvider: false,
        interactive: false,
        useFreshDemoDefaults: false,
        reporter: prepareInstallApplicationTestReporter(),
        confirmPatch: static fn (InstallPatchConfirmation $confirmation): never => throw new RuntimeException('No optional confirmations during package discovery.'),
        recordManualInstallChange: static function (string $message): void {},
        requiredPatchesOnly: true,
    );

    expect($requiredApplied)->toBeTrue()->and($optionalApplied)->toBeFalse();
});

/** @return ProgressReporter&object{steps: array<int, string>, reports: array<int, string>, errors: array<int, string>} */
function prepareInstallApplicationTestReporter(): ProgressReporter
{
    return new class implements ProgressReporter
    {
        /** @var array<int, string> */
        public array $steps = [];

        /** @var array<int, string> */
        public array $reports = [];

        /** @var array<int, string> */
        public array $errors = [];

        #[Override]
        public function step(string $label): void
        {
            $this->steps[] = $label;
        }

        #[Override]
        public function report(string $line): void
        {
            $this->reports[] = $line;
        }

        #[Override]
        public function error(string $line): void
        {
            $this->errors[] = $line;
        }
    };
}

it('remembers only answers the user actually gave', function (?bool $answer, bool $applied, array $remembered): void {
    $patch = new class implements Patch, RemembersInstallPatchDecision
    {
        public bool $applied = false;

        /** @var list<bool> */
        public array $remembered = [];

        #[Override]
        public function id(): string
        {
            return 'remembering-test';
        }

        #[Override]
        public function group(): string
        {
            return 'testing';
        }

        #[Override]
        public function label(): string
        {
            return 'Remembering test patch';
        }

        #[Override]
        public function description(): string
        {
            return 'A test patch.';
        }

        #[Override]
        public function docUrl(): ?string
        {
            return null;
        }

        #[Override]
        public function defaultEnabled(): bool
        {
            return true;
        }

        #[Override]
        public function probe(): PatchStatus
        {
            return PatchStatus::Applicable;
        }

        #[Override]
        public function reason(): ?string
        {
            return null;
        }

        #[Override]
        public function apply(): void
        {
            $this->applied = true;
        }

        #[Override]
        public function rememberDecision(bool $accepted): void
        {
            $this->remembered[] = $accepted;
        }

        #[Override]
        public function declined(): bool
        {
            return false;
        }
    };
    $registry = new InstallPatchRegistry;
    $registry->register(static fn (InstallPatchContext $context): Patch => $patch, new InstallPatchConfirmation(label: 'Apply the remembering patch?'), key: 'remembering-test');

    app()->instance(InstallPatchRegistry::class, $registry);

    PrepareInstallApplicationAction::run(
        inputData: prepareInstallApplicationTestInput(),
        hasFilamentAdminPanelProvider: false,
        interactive: true,
        useFreshDemoDefaults: false,
        reporter: prepareInstallApplicationTestReporter(),
        confirmPatch: static fn (InstallPatchConfirmation $confirmation): ?bool => $answer,
        recordManualInstallChange: static function (string $message): void {},
    );

    expect($patch->applied)->toBe($applied)
        ->and($patch->remembered)->toBe($remembered);
})->with([
    'not asked' => [null, false, []],
    'declined' => [false, false, [false]],
    'accepted' => [true, true, [true]],
]);
