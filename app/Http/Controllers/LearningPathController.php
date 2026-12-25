<?php

namespace App\Http\Controllers;

use App\Services\LearningPathService;
use App\Support\LocalUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class LearningPathController extends Controller
{
    public function onboarding(Request $request): View
    {
        return view('learning-path.onboarding', [
            'questions' => LearningPathService::QUESTIONS,
            'user' => $request->user(),
            'returnUrl' => LocalUrl::path($request->query('returnurl'), ''),
        ]);
    }

    public function saveOnboarding(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($request->has('skip')) {
            $user->forceFill(['onboarding_completed_at' => $user->onboarding_completed_at ?? now()])->save();

            return redirect(LocalUrl::path($request->input('returnurl'), '/web-security/dashboard'));
        }

        $answers = $request->validate(array_map(
            static fn (array $allowed): array => ['required', Rule::in($allowed)],
            LearningPathService::QUESTIONS
        ));
        $track = LearningPathService::recommend($answers);
        $user->forceFill([
            'learning_track' => $track,
            'onboarding_answers' => $answers,
            'onboarding_completed_at' => now(),
        ])->save();

        return redirect('/web-security/learning-paths')
            ->with('status', __('academy.paths.created', ['track' => __("academy.paths.tracks.{$track}.name")]));
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $track = $request->query('track');
        if (! isset(LearningPathService::TRACKS[$track])) {
            $track = $user->learning_track ?? 'foundations';
        }

        $solvedMap = $user ? $user->solvedLabIdMap() : [];

        return view('learning-path.index', [
            'user' => $user,
            'path' => LearningPathService::progress($track, $solvedMap),
            'solvedMap' => $solvedMap,
        ]);
    }

    public function chooseTrack(Request $request): RedirectResponse
    {
        $data = $request->validate(['track' => ['required', Rule::in(array_keys(LearningPathService::TRACKS))]]);
        $user = $request->user();
        $user->forceFill([
            'learning_track' => $data['track'],
            'onboarding_completed_at' => $user->onboarding_completed_at ?? now(),
        ])->save();

        return redirect('/web-security/learning-paths')
            ->with('status', __('academy.paths.created', ['track' => __("academy.paths.tracks.{$data['track']}.name")]));
    }
}
