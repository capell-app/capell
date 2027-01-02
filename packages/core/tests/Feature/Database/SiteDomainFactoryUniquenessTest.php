<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Faker\Provider\Base;

beforeEach(function (): void {
    $this->originalFaker = resolve(Generator::class);
});

afterEach(function (): void {
    app()->instance(Generator::class, $this->originalFaker);
});

it('gives two sites addresses of their own when the generator repeats itself, as it can from one test to the next', function (): void {
    $addresses = array_map(static function (): string {
        // A new generator, as the next test has: it does not know what the last one gave out.
        $generator = FakerFactory::create('en_US');
        $generator->addProvider(new class($generator) extends Base
        {
            public function domainName(): string
            {
                return 'pinned.example';
            }
        });
        app()->instance(Generator::class, $generator);

        return (string) Site::factory()->withTranslations(siteDomainData: ['scheme' => 'https', 'path' => null])->createOne()->siteDomains()->sole()->domain;
    }, [1, 2]);

    expect(array_unique($addresses))->toHaveCount(2);
});
