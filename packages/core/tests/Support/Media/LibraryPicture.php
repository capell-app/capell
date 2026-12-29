<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support\Media;

use Capell\Core\Contracts\Media\MediaContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Schema;

/** A picture in the library of a package that brings its own media model: it belongs to no page. */
final class LibraryPicture extends Model implements MediaContract
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'fixture_library_pictures';

    protected $guarded = [];

    /** What such a package does when it starts. */
    public static function install(): void
    {
        Schema::dropIfExists('fixture_library_pictures');
        Schema::create('fixture_library_pictures', static function (TableBlueprint $table): void {
            $table->id();
            $table->string('disk')->default('public');
            $table->string('visibility')->default('public');
            $table->string('path');
            $table->string('name')->nullable();
            $table->string('type')->default('image/jpeg');
            $table->string('alt')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        config()->set('filesystems.disks.public.visibility', 'public');
        config()->set('capell.media.model', self::class);
    }

    public function getUrl(string $conversion = ''): string
    {
        return 'https://example.test/library/' . $this->getPath();
    }

    public function getFullUrl(string $conversion = ''): string
    {
        return $this->getUrl($conversion);
    }

    public function getAvailableFullUrl(array $conversions): string
    {
        return $this->getUrl();
    }

    public function getSrcset(): string
    {
        return '';
    }

    public function hasResponsiveImages(): bool
    {
        return false;
    }

    public function hasConversion(string $conversion): bool
    {
        return false;
    }

    public function getName(): string
    {
        return $this->getPath();
    }

    public function getPath(): string
    {
        return (string) $this->getAttribute('path');
    }

    public function getMimeType(): string
    {
        return (string) $this->getAttribute('type');
    }

    public function getWidth(): int
    {
        return 1600;
    }

    public function getHeight(): int
    {
        return 900;
    }

    public function getCustomProperty(string $key, mixed $default = null): mixed
    {
        return $key === 'alt' ? $this->getAttribute('alt') ?? $default : $default;
    }
}
