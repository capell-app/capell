<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Enums\TableLayoutEnum;
use Capell\Admin\Filament\Contracts\HasTableLayoutPreference;
use Capell\Admin\Support\Preferences\AdminUserPreferenceStore;
use Illuminate\Support\Facades\Auth;

/**
 * Remembers each person's rows-or-cards choice for one table page in the
 * admin user preference store. Pages set the preference key and default.
 *
 * @phpstan-require-implements HasTableLayoutPreference
 */
trait RemembersTableLayout
{
    public ?string $tableLayout = null;

    abstract protected function tableLayoutPreferenceKey(): string;

    public function tableLayout(): TableLayoutEnum
    {
        if ($this->tableLayout === null) {
            $stored = resolve(AdminUserPreferenceStore::class)->get(Auth::user(), $this->tableLayoutPreferenceKey());
            $layout = is_string($stored) ? TableLayoutEnum::tryFrom($stored) : null;
            $this->tableLayout = ($layout ?? $this->defaultTableLayout())->value;
        }

        return TableLayoutEnum::tryFrom($this->tableLayout) ?? $this->defaultTableLayout();
    }

    public function switchTableLayout(): void
    {
        $layout = $this->tableLayout()->other();
        $this->tableLayout = $layout->value;
        resolve(AdminUserPreferenceStore::class)->put(Auth::user(), $this->tableLayoutPreferenceKey(), $layout->value);

        // Rebuild the table so the new columns render in this response.
        $this->table = $this->table($this->makeTable());
        $this->flushCachedTableRecords();
    }

    protected function defaultTableLayout(): TableLayoutEnum
    {
        return TableLayoutEnum::Grid;
    }
}
