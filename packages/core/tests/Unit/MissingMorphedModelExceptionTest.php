<?php

declare(strict_types=1);

use Capell\Core\Exceptions\MissingMorphedModelException;

describe('MissingMorphedModelException', function (): void {
    it('names the morph type and suggests nothing when there is no suggestion', function (?string $suggestion): void {
        $exception = new MissingMorphedModelException('article', $suggestion);

        expect($exception->getMessage())
            ->toContain('article')
            ->not->toContain('did you mean');
    })->with([
        'none given' => [null],
        'empty string' => [''],
    ]);

    it('names the suggestion beside the morph type when one is provided', function (): void {
        $exception = new MissingMorphedModelException('categry', 'category');

        expect($exception->getMessage())
            ->toContain('categry')
            ->toContain('category');
    });
});
