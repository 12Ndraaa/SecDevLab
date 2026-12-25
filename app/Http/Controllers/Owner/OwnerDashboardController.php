<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use Illuminate\View\View;

class OwnerDashboardController extends Controller
{
    public function index(): View
    {
        return view('owner.dashboard', [
            'stats' => [
                'users' => User::count(),
                'owners' => User::where('role', User::ROLE_OWNER)->count(),
                'categories' => Category::count(),
                'labs' => Lab::count(),
                'total_solves' => LabSession::where('solved', true)->count(),
            ],
            'recentSolves' => LabSession::with(['user:id,name', 'lab:id,title,difficulty'])
                ->where('solved', true)
                ->orderByDesc('solved_at')
                ->limit(6)
                ->get(),
        ]);
    }
}
