<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Override;

/** Without an icon only a link to add one stands in the form; the box appears once there is something in it. */
class IconPicker extends \Guava\IconPicker\Forms\Components\IconPicker
{
    protected string $view = 'capell-admin::components.forms.icon-picker';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The vendor adds an icon-must-be-registered rule. Existing sites store icons from sets the
        // host application may not register (the default social links use the `fab` brand set), so
        // enforcing it would block saving them. Keep the vendor placeholder and field setup only.
        $this->rules = [];

        $this->label(__('capell-admin::form.icon'));
        $this->closeOnSelect();
    }
}
