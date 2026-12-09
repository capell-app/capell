<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Core\Contracts\Pageable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class PageEditorScratchDraftInputData extends Data
{
    /**
     * @param  Model&Pageable<covariant Model>  $page  A page, or another pageable record such as a blog article
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly Model&Pageable $page,
        public readonly ?Authenticatable $user,
        public readonly string $locale,
        public readonly array $payload,
        public readonly string $context = 'page-editor',
        public readonly ?string $expectedRevision = null,
    ) {}
}
