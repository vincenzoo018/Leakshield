<?php

namespace App\Http\Controllers\LeakShield;

use App\Models\LeakShield\Folder;
use App\Services\LeakShield\LeakShieldAccess;
use App\Services\LeakShield\LeakShieldPresenter;
use App\Services\LeakShield\LeakShieldStats;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends LeakShieldController
{
    public function index(Request $request, LeakShieldStats $stats): Response
    {
        return Inertia::render('leakshield/Dashboard', [
            'stats'   => $stats->dashboard(),
            // Quick scan for the Security Analyst
            'folders' => LeakShieldAccess::can($request->user(), 'scan')
                ? Folder::where('is_active', true)->orderBy('id')->get()->map(fn (Folder $f) => LeakShieldPresenter::folder($f))->values()
                : [],
        ]);
    }
}
