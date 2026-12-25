<?php

namespace App\View\Composers\Admin;

use App\Services\New\AdminRoleService;
use Illuminate\View\View;

class SystemSettingsInlineMenuComposer
{
    public function compose(View $view): void
    {
        $view->with('isMasterAdmin', auth('admin')->user()?->admin_role_id === AdminRoleService::SUPER_ADMIN_ROLE_ID);
    }
}
