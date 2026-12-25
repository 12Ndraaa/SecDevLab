<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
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

    public function backup(): JsonResponse
    {
        return response()->json([
            'exported_at' => now()->toIso8601String(),
            'app_name' => config('app.name'),
            // Explicit columns: password hashes, session tokens and lab secrets must never leave the database.
            'users' => User::orderBy('id')->get(['id', 'name', 'email', 'role', 'learning_track', 'onboarding_completed_at', 'created_at']),
            'solved_labs' => LabSession::where('solved', true)->orderBy('id')->get(['user_id', 'lab_id', 'solved_at']),
            'categories' => Category::orderBy('sort_order')->get(['id', 'title', 'topic_route']),
            'labs' => Lab::orderBy('category_id')->orderBy('sort_order')->get(['id', 'category_id', 'href', 'title', 'difficulty']),
        ], 200, [
            'Content-Disposition' => 'attachment; filename="secdevlab-backup-'.now()->toDateString().'.json"',
            'Cache-Control' => 'no-store, private',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
