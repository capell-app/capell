<?php

declare(strict_types=1);

use Capell\Core\Actions\Properties\BuildAgentToolManifestAction;
use Capell\Core\Contracts\Agent\AgentPageSearch;
use Capell\Core\Data\Agent\AgentSearchResultData;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Taxonomy;
use Capell\Core\Models\Term;
use Capell\Core\Support\Agent\AgentSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;

/*
 * Pins the stable Agent Schema v1 contract (packages/core/docs/agent-schema.md).
 * A failure here means a client-visible change: additive changes extend these lists,
 * anything else needs Agent Schema v2 and /agent/v2. Never edit a list just to pass.
 */

function agentSchemaV1Domain(): SiteDomain
{
    $domain = SiteDomain::factory()->default()->create();
    $page = Page::factory()->site($domain->site)->withTranslations($domain->language, data: ['title' => 'Contract page', 'content' => '<p>Contract search text</p>'])->published()->create();
    $set = PropertySet::factory()->create(['key' => 'contract.details']);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $page->blueprint_id, 'property_set_id' => $set->id]);
    $definition = PropertyDefinition::factory()->create([
        'property_set_id' => $set->id, 'key' => 'colour', 'type' => PropertyType::Text, 'semantic' => null, 'agent_visible' => true,
    ]);
    PagePropertyValue::factory()->create([
        'page_id' => $page->id, 'site_id' => $domain->site_id, 'property_definition_id' => $definition->id, 'value_text' => 'Green',
    ]);
    $taxonomy = Taxonomy::factory()->create(['site_id' => $domain->site_id, 'key' => 'contract-brands']);
    Term::factory()->create(['taxonomy_id' => $taxonomy->id]);
    app()->instance(AgentPageSearch::class, new class implements AgentPageSearch
    {
        public function search(string $query, int $siteId, ?int $languageId, int $page = 1): LengthAwarePaginatorContract
        {
            return new LengthAwarePaginator([new AgentSearchResultData('https://agent.test/contract', 'Contract page', 'Contract search text')], 1, 10, $page);
        }
    });

    return $domain;
}

/** @param list<string> $itemKeys */
function assertAgentSchemaV1Envelope(mixed $json, array $itemKeys): void
{
    expect($json)->toBeArray()
        ->and(array_keys($json))->toBe(['capellAgentSchema', 'data', 'links'])
        ->and($json['capellAgentSchema'])->toBe(1)
        ->and(array_keys($json['links']))->toBe(['next', 'previous'])
        ->and($json['data'])->not->toBeEmpty();

    foreach ($json['data'] as $item) {
        expect(array_keys($item))->toBe($itemKeys);
    }
}

it('is version 1', function (): void {
    expect(AgentSchema::VERSION)->toBe(1)
        ->and(AgentSchema::CONTEXT_URL)->toBe('https://capell.app/agent-schema/version');
});

it("pins every public read endpoint's envelope, item keys and version header", function (string $path, array $itemKeys): void {
    $domain = agentSchemaV1Domain();

    $response = $this->getJson($domain->full_url . $path)->assertOk()->assertHeader('X-Capell-Agent-Schema', '1');

    assertAgentSchemaV1Envelope($response->json(), $itemKeys);
})->with([
    'pages' => ['/agent/v1/pages?set=contract.details', ['url', 'title', 'properties']],
    'navigation' => ['/agent/v1/navigation', ['url', 'title']],
    'taxonomies' => ['/agent/v1/taxonomies', ['key', 'name', 'hierarchical']],
    'terms' => ['/agent/v1/taxonomies/contract-brands/terms', ['slug', 'name', 'parent', 'properties']],
    'search' => ['/agent/v1/search?q=Contract', ['url', 'title', 'snippet']],
]);

it('answers search with 503 when no search provider is installed', function (): void {
    $domain = SiteDomain::factory()->default()->create();

    $this->getJson($domain->full_url . '/agent/v1/search?q=anything')->assertStatus(503);
});

it('pins the public tool manifest', function (): void {
    $manifest = BuildAgentToolManifestAction::run(hasInlineData: true);

    expect(array_keys($manifest))->toBe(['capellAgentSchema', 'tools', 'messages'])
        ->and($manifest['capellAgentSchema'])->toBe(1)
        ->and(array_keys($manifest['messages']))->toBe(['confirmForm']);
});

it('keeps the browser bridge on the same version as the server', function (): void {
    $bridge = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/js/agent-bridge.js');

    expect($bridge)->toContain('capellAgentSchema !== ' . AgentSchema::VERSION);
});

it('documents v1 as stable', function (): void {
    $doc = (string) file_get_contents(dirname(__DIR__, 4) . '/packages/core/docs/agent-schema.md');

    expect($doc)->toContain('Status: stable (v1)')->not->toContain('draft of the Capell Agent Schema');
});
