<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Support\ProblemReports\ErrorMessageCleaner;
use Capell\Core\Support\ProblemReports\PublicCode;
use Composer\InstalledVersions;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What a person can take with them when an installation stops: a short text for a public form on GitHub and the
 * address that opens that form with it. Nothing is sent from here. The text holds the versions, the kind of
 * database, the step and those words of the error that are known to be technical, and nothing else.
 */
final readonly class InstallHelp
{
    public const string ISSUE_URL = 'https://github.com/capell-app/capell/issues/new';

    /** The issue form in .github/ISSUE_TEMPLATE; the text goes into its field "report". */
    public const string ISSUE_TEMPLATE = 'install_help.yml';

    /** Where the installation stopped, when it was not at a step of the install plan. */
    public const string BEFORE_FIRST_STEP = 'before-first-step';

    public const string AFTER_LAST_STEP = 'after-last-step';

    public const string OUT_OF_MEMORY = 'out-of-memory';

    public const string SETUP_CREATE_PAGES = 'guided-setup-create-pages';

    public const string SETUP_PUBLISH = 'guided-setup-publish';

    public const string SETUP_LOGO = 'guided-setup-logo';

    private const int LONGEST_ERROR = 600;

    private const int MOST_LINES = 8;

    /** Words of Composer, npm and the installer. Never add a word a site, person, server or database could be called. */
    private const string INSTALL_WORDS = <<<'WORDS'
        * -> artisan authentication build Capell check code command composer composer.json configure
        conflict conflicts constraints curl cut dependencies dependency do download downloaded enable error
        exit ext-bcmath ext-ctype ext-curl ext-dom ext-exif ext-fileinfo ext-gd ext-iconv ext-imagick
        ext-intl ext-json ext-libxml ext-mbstring ext-openssl ext-pcntl ext-pdo ext-pdo_mysql ext-pdo_pgsql
        ext-pdo_sqlite ext-simplexml ext-sodium ext-sqlite3 ext-tokenizer ext-xml ext-xmlreader
        ext-xmlwriter ext-zip ext-zlib extension extra failure Filament find frontend getaddrinfo http
        install installable installation installed installer its known Laravel Livewire matches migration
        migrations network nodename nor npm off output package packages panel panels
        php_network_getaddresses preset problem provided provider refused repository request require
        requirement requirements requires resolution satisfiable satisfy selected servname set single step
        stopped system temporary that tree uncaught unsuccessful update versions writing your
        WORDS;

    private function __construct(public string $title, public string $report) {}

    public static function for(string $step, string $error): self
    {
        $step = self::step($step);
        $unknown = (string) __('capell-core::install_help.development_version');
        $filament = InstalledVersions::isInstalled('filament/filament') ? InstalledVersions::getPrettyVersion('filament/filament') : null;

        $facts = [
            'Capell' => PublicCode::capellVersion() ?? $unknown,
            'PHP' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'Laravel' => PublicCode::version(app()->version()) ?? $unknown,
            'Filament' => PublicCode::version($filament) ?? $unknown,
            (string) __('capell-core::install_help.database') => self::database(),
            (string) __('capell-core::install_help.step') => $step,
            (string) __('capell-core::install_help.error') => self::error($error),
        ];

        return new self(
            title: (string) __('capell-core::install_help.title', ['step' => $step]),
            report: implode("\n", array_map(
                static fn (string $name, string $fact): string => sprintf('- %s: %s', $name, $fact),
                array_keys($facts),
                $facts,
            )),
        );
    }

    public static function formUrl(): string
    {
        return self::ISSUE_URL . '?template=' . self::ISSUE_TEMPLATE;
    }

    /** Opens the form with exactly the title and text above. */
    public function url(): string
    {
        return self::formUrl() . '&' . http_build_query(['title' => $this->title, 'report' => $this->report], encoding_type: PHP_QUERY_RFC3986);
    }

    /** For the console: the whole text before the address, so that a person knows what they would make public. */
    public function toText(): string
    {
        return implode("\n", [
            __('capell-core::install_help.heading'),
            __('capell-core::install_help.check'),
            '',
            ...array_map(static fn (string $line): string => '  ' . $line, explode("\n", $this->report)),
            '',
            __('capell-core::install_help.open'),
            $this->url(),
        ]);
    }

    /** The key of a step, without the name of a package that not everybody can know. */
    private static function step(string $step): string
    {
        $key = Str::before($step, ':');
        $package = str_contains($step, ':') ? Str::after($step, ':') : null;

        if (preg_match('~^[a-z]+(?:-[a-z]+)*$~', $key) !== 1) {
            return (string) __('capell-core::install_help.unknown');
        }

        return match (true) {
            $package === null => $key,
            PublicCode::isPackage($package) => $key . ':' . $package,
            default => $key . ' ' . __('capell-core::install_help.other_package'),
        };
    }

    private static function database(): string
    {
        $name = config('database.default');
        $connection = is_string($name) ? config('database.connections.' . $name) : null;

        try {
            $driver = is_array($connection) ? (new ConfigurationUrlParser)->parseConfiguration($connection)['driver'] ?? null : null;
        } catch (InvalidArgumentException) {
            // An address that cannot be read may be just what stopped the installation.
            $driver = null;
        }

        return match ($driver) {
            'mysql' => 'MySQL',
            'mariadb' => 'MariaDB',
            'pgsql' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            'sqlsrv' => 'SQL Server',
            default => (string) __('capell-core::install_help.unknown'),
        };
    }

    private static function error(string $error): string
    {
        if (trim($error) === '') {
            return (string) __('capell-core::install_help.no_error');
        }

        $cleaner = new ErrorMessageCleaner(preg_split('~\s+~', trim(self::INSTALL_WORDS)) ?: []);
        // A database message repeats the statement with its values, over several lines; a trace holds what
        // functions were called with. The rest of the text is left out from there on.
        $error = preg_split('~\s\((?:Connection|SQL|Host|Database)\s?:|\R\s*(?:#\d+\s|Stack trace:|\[stacktrace\])~iu', mb_substr(mb_convert_encoding($error, 'UTF-8', 'UTF-8'), 0, 8000))[0] ?? '';
        $lines = [];

        foreach (preg_split('~\R~u', $error) ?: [] as $line) {
            $cleaned = $cleaner->clean((string) preg_replace('~^[\s*-]+~u', '', $line));

            if (self::says($cleaned)) {
                $lines[] = $cleaned;
            }

            // The next line would hold the rest of the value, with nothing left to show that it is one.
            if ($cleaner->valueMayGoOn($line)) {
                break;
            }
        }

        $text = Str::limit(implode("\n  ", array_slice(array_values(array_unique($lines)), 0, self::MOST_LINES)), self::LONGEST_ERROR, '…', preserveWords: true);

        return $text === '' ? (string) __('capell-core::install_help.error_left_out') : $text;
    }

    /** Whether enough of a line is left to help anybody. */
    private static function says(string $line): bool
    {
        $words = preg_split('~\s+~', $line, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $removed = count(array_filter($words, static fn (string $word): bool => str_contains($word, ErrorMessageCleaner::REMOVED)));

        return count($words) - $removed >= 2 && $removed <= intdiv(count($words), 2);
    }
}
