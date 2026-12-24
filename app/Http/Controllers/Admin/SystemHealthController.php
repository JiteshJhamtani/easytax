<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemHealth;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SystemHealthController extends Controller
{
    public function __invoke(Request $request, SystemHealth $health): Response
    {
        abort_unless($request->user()->canViewSystemHealth(), 403);

        return response()->view('admin.system-health', ['checks' => $health->checks()])
            ->header('Cache-Control', 'private, no-store');
    }
}
