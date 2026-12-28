<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Media;
use Capell\Core\Models\PageRoleRestriction;
use Capell\Core\Support\Media\CustomPathGenerator;
use Capell\Core\Support\Media\MediaModel;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use Spatie\Permission\Models\Role;

it('resolves the configured media model only when the class exists', function (): void {
    config(['capell.media.model' => null]);

    expect(MediaModel::class())->toBe(Media::class)
        ->and(MediaModel::instance())->toBeInstanceOf(Media::class);

    config(['capell.media.model' => 'Missing\\MediaModel']);

    expect(MediaModel::class())->toBe(Media::class);

    config(['capell.media.model' => Media::class]);

    expect(MediaModel::class())->toBe(Media::class)
        ->and(MediaModel::query()->getModel())->toBeInstanceOf(Media::class);
});

it('builds deterministic media paths from collection, model type, name, and id', function (): void {
    config(['media-library.prefix' => 'uploads']);

    $media = new Media([
        'collection_name' => 'hero_images',
        'model_type' => 'App\\Models\\MarketingPage',
        'name' => 'Launch Hero Image',
    ]);
    $media->id = 42;

    $generator = new class extends CustomPathGenerator
    {
        public function basePathFor(SpatieMedia $media): string
        {
            return $this->getBasePath($media);
        }
    };

    expect($generator->basePathFor($media))
        ->toBe('uploads/hero_images/marketing-page/launch-hero-image-42/');
});

it('gives a stored page role restriction its page type and role', function (): void {
    $blueprint = Blueprint::factory()->page()->create();
    $role = Role::create(['name' => 'editor', 'guard_name' => 'web']);
    $blueprint->syncRoleRestrictions([$role->id]);

    $restriction = PageRoleRestriction::query()->where('role_id', $role->id)->sole();

    expect($restriction->restrictable?->is($blueprint))->toBeTrue()
        ->and($restriction->role?->name)->toBe('editor');
});
