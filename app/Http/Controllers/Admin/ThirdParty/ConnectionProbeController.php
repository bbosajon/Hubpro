<?php

namespace App\Http\Controllers\Admin\ThirdParty;

use App\Http\Controllers\BaseController;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ConnectionProbeController extends BaseController
{
    public function index(?Request $request, ?string $type = null): View
    {
        return view('admin-views.third-party.connection-probe');
    }
}
