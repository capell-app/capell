<?php

declare(strict_types=1);

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;

/** @param  list<array<string, mixed>>  $blocks */
function pageBuiltFromBlocks(Blueprint $type, array $blocks): Page
{
    $page = Page::factory()->withTranslations(Language::factory()->create(), contentStructure: ContentStructure::Blocks)->createOne(['blueprint_id' => $type->getKey()]);
    $page->refresh()->translations()->get()->each(static fn (Translation $words): bool => $words->update(['content' => $blocks]));

    return $page->refresh();
}

function storedPageWords(Page $page): string
{
    return (string) json_encode($page->refresh()->translations()->firstOrFail()->content);
}

it('keeps the blocks of a page that gets a type with plain text', function (): void {
    $blocks = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $plain = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = pageBuiltFromBlocks($blocks, [['type' => 'content', 'data' => ['content' => '<p>Hello</p>']], ['type' => 'gallery', 'data' => ['heading' => 'Our work']]]);

    $page->update(['blueprint_id' => $plain->getKey()]);

    expect($page->refresh()->content_structure)->toBe(ContentStructure::Blocks)
        ->and($page->translations()->firstOrFail()->content)->toBeArray()
        ->and(storedPageWords($page))->toContain('gallery');
});

it('keeps the blocks of every page when their type turns to plain text', function (): void {
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = pageBuiltFromBlocks($type, [['type' => 'gallery', 'data' => ['heading' => 'Our work']]]);
    $textOnly = pageBuiltFromBlocks($type, [['type' => 'content', 'data' => ['content' => '<p>Hello</p>']]]);

    $type->update(['meta' => [...($type->meta ?? []), 'content_structure' => ContentStructure::Html->value]]);

    expect(Page::query()->findOrFail($page->getKey())->content_structure)->toBe(ContentStructure::Blocks)
        ->and(Page::query()->findOrFail($textOnly->getKey())->content_structure)->toBe(ContentStructure::Html);
});
