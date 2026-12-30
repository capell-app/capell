<?php

declare(strict_types=1);

/** @return ReflectionClass<object>|null a class of this monorepo that the example imports under this name */
function docsExampleClass(string $example, string $name): ?ReflectionClass
{
    if (preg_match('/^use (Capell\\\\(?:\w+\\\\)*' . preg_quote($name, '/') . ');/m', $example, $import) !== 1) {
        return null;
    }

    if (! class_exists($import[1]) && ! interface_exists($import[1])) {
        return null;
    }

    $class = new ReflectionClass($import[1]);

    return str_starts_with((string) $class->getFileName(), dirname(__DIR__, 2) . '/packages/') ? $class : null;
}

/**
 * What a developer who copies the example runs into: a method the class does not have, or an interface half written.
 *
 * @return list<string>
 */
function docsExampleFaults(string $guide): array
{
    preg_match_all('/^```php\n(.*?)^```/ms', $guide, $examples);
    $faults = [];

    foreach ($examples[1] as $example) {
        preg_match_all('/[(,]\s*\??([A-Z]\w*)\s+\$(\w+)(?=\s*[,)=])/', $example, $parameters, PREG_SET_ORDER);

        foreach ($parameters as [, $type, $variable]) {
            $class = docsExampleClass($example, $type);

            if (! $class instanceof ReflectionClass) {
                continue;
            }

            if ($class->hasMethod('__call')) {
                continue;
            }

            preg_match_all('/\$' . $variable . '\s*\??->(\w+)\(/', $example, $calls);

            foreach ($calls[1] as $method) {
                if (! $class->hasMethod($method)) {
                    $faults[] = $type . '::' . $method;
                }
            }
        }

        preg_match_all('/class \w+ implements ([\w\\\\, \n]+?)\s*\{/', $example, $implementations);

        foreach (explode(',', implode(',', $implementations[1])) as $name) {
            $interface = docsExampleClass($example, trim($name));

            if (! $interface instanceof ReflectionClass) {
                continue;
            }

            foreach ($interface->getMethods() as $method) {
                if (preg_match('/function ' . $method->getName() . '\(/', $example) !== 1) {
                    $faults[] = trim($name) . '::' . $method->getName();
                }
            }
        }
    }

    return array_values(array_unique($faults));
}

/** @return array<string, string> path => contents */
function docsExampleGuides(): array
{
    $root = dirname(__DIR__, 2);
    $guides = [];

    foreach ([
        $root . '/README.md',
        ...(glob($root . '/packages/*/README.md') ?: []),
        ...(glob($root . '/{docs,packages/*/docs}/{,*/,*/*/}*.md', GLOB_BRACE) ?: []),
    ] as $file) {
        $guides[substr($file, strlen($root) + 1)] = (string) file_get_contents($file);
    }

    return $guides;
}

it('shows only examples that call methods the classes have and write every method an interface asks for', function (): void {
    $guides = docsExampleGuides();

    expect($guides)->toHaveKeys(['docs/packages/extension-examples.md', 'packages/admin/docs/event-registry.md'])
        ->and(array_filter(array_map(docsExampleFaults(...), $guides)))->toBe([]);
});

it('names the addresses that widgets and fragments are really fetched from', function (): void {
    $old = array_filter(docsExampleGuides(), static fn (string $guide): bool => preg_match('~/_capell/(?:widgets|fragments)/~', $guide) === 1);

    expect(array_keys($old))->toBe([]);
});

it('loads the scripts that Vite builds as modules', function (): void {
    // Bug caught: Vite moves shared code to a file of its own, and a browser refuses the import in a script that is no module.
    $classic = array_filter(docsExampleGuides(), static fn (string $guide): bool => preg_match('/classicScript\((?:(?!Script\(|style\().)*?ViteResourceSourceData/s', $guide) === 1);

    expect(array_keys($classic))->toBe([]);
});

it('finds a method that does not exist and an interface half written', function (string $code, array $faults): void {
    expect(docsExampleFaults("```php\n" . $code . "\n```\n"))->toBe($faults);
})->with([
    'an invented method' => [
        "use Capell\\Core\\Support\\Subscriber\\SubscriberManager;\n\nfunction boot(SubscriberManager \$manager): void\n{\n    \$manager->listen('page.saved');\n}",
        ['SubscriberManager::listen'],
    ],
    'an interface half written' => [
        "use Capell\\Core\\Support\\Subscriber\\Contracts\\ValidatingSubscriber;\n\nclass Guard implements ValidatingSubscriber\n{\n    public function validate(string \$event, object \$context): bool\n    {\n        return true;\n    }\n}",
        ['ValidatingSubscriber::handle'],
    ],
    'a class of another package' => [
        "use Acme\\Shop\\Basket;\n\nfunction pay(Basket \$basket): void\n{\n    \$basket->pay();\n}",
        [],
    ],
]);
