<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * A role template given to a person in an embedded install, on one site or,
 * with no site, on every site. The host's own role tables are never used.
 *
 * @property int $id
 * @property string $assignable_type
 * @property int|string $assignable_id
 * @property RoleTemplate $template
 * @property int|null $site_id
 */
final class RoleAssignment extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'capell_role_assignments';

    /** @var list<string> */
    protected $fillable = [
        'assignable_type',
        'assignable_id',
        'template',
        'site_id',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'template' => RoleTemplate::class,
            'site_id' => 'integer',
        ];
    }
}
