@extends('layouts.academy')

@section('title', __('academy.paths.title').' | '.config('app.name'))

@section('content')
@php($isMine = $user && $user->learning_track === $path['track'])
<div class="vla-section-head" style="margin-top:0">
    <div>
        <h1 style="margin-bottom:6px">{{ __('academy.paths.title') }}</h1>
        <p class="vla-muted" style="margin:0">{{ __('academy.paths.subtitle') }}</p>
    </div>
    @auth
        <a href="/onboarding" class="vla-btn vla-btn--outline">{{ __($user->learning_track ? 'academy.paths.retake' : 'academy.onboarding.submit') }}</a>
    @endauth
</div>

<section class="vla-card sdl-path-card">
    <span class="vla-badge {{ $isMine ? 'vla-badge--accent' : 'vla-badge--muted' }}">{{ __($isMine ? 'academy.paths.mine' : 'academy.paths.viewing') }}</span>
    <h2>{{ __("academy.paths.tracks.{$path['track']}.name") }}</h2>
    <p class="vla-muted">{{ __("academy.paths.tracks.{$path['track']}.desc") }}</p>
    @include('learning-path.progress')
    <div class="vla-btn-group" style="margin-top:14px">
        @if ($path['next'])
            <a href="{{ $path['next']->href }}" class="vla-btn vla-btn--primary" data-next-quest>{{ __('academy.paths.next_quest') }} →</a>
        @endif
        @guest
            <a href="/users/register" class="vla-btn vla-btn--outline">{{ __('academy.nav.register') }}</a>
        @elseif (! $isMine)
            <form method="POST" action="/web-security/learning-paths" class="vla-inline-form">
                @csrf
                <button type="submit" name="track" value="{{ $path['track'] }}" class="vla-btn vla-btn--outline">{{ __('academy.paths.use') }}</button>
            </form>
        @endguest
    </div>
    @guest
        <p class="vla-muted-sm" style="margin:10px 0 0">{{ __('academy.paths.guest') }}</p>
    @endguest
</section>

@foreach ($path['stages'] as $number => $stage)
    <details class="vla-card vla-card--compact sdl-stage" @if ($number === ($path['next_stage'] ?? 0)) open @endif>
        <summary>
            <span class="vla-step-num">{{ $number + 1 }}</span>
            <strong>{{ __('academy.paths.stage', ['number' => $number + 1]) }}: {{ __("academy.paths.stages.{$number}") }}</strong>
            <span class="vla-badge {{ $stage['total'] > 0 && $stage['solved'] === $stage['total'] ? 'vla-badge--solved' : 'vla-badge--muted' }}">{{ $stage['solved'] }} / {{ $stage['total'] }}</span>
        </summary>
        <ol class="sdl-quests">
            @foreach ($stage['labs'] as $lab)
                @php($isSolved = isset($solvedMap[strtolower($lab->id)]))
                <li class="sdl-quest {{ $isSolved ? 'is-solved' : ($lab === $path['next'] ? 'is-next' : '') }}">
                    <span class="sdl-quest__mark" aria-hidden="true">{{ $isSolved ? '✓' : '' }}</span>
                    <div class="sdl-quest__text">
                        <a href="{{ $lab->href }}">{{ $lab->localizedTitle() }}</a>
                        <span class="vla-muted-sm">{{ $lab->category->localizedTitle() }} · {{ __('academy.difficulty.'.$lab->difficulty) }}</span>
                    </div>
                    <span class="vla-badge {{ $isSolved ? 'vla-badge--solved' : 'vla-badge--muted' }}">{{ __($isSolved ? 'academy.common.solved' : 'academy.common.not_solved') }}</span>
                </li>
            @endforeach
        </ol>
    </details>
@endforeach

<div class="vla-section-head">
    <h2>{{ __('academy.paths.tracks_title') }}</h2>
</div>
<div class="vla-grid vla-grid--3">
    @foreach (\App\Services\LearningPathService::TRACKS as $track => $stages)
        <a href="/web-security/learning-paths?track={{ $track }}" class="vla-card vla-card--compact vla-card-hover sdl-track {{ $track === $path['track'] ? 'is-current' : '' }}" @if ($track === $path['track']) aria-current="true" @endif>
            <strong>{{ __("academy.paths.tracks.{$track}.name") }}</strong>
            <span class="vla-muted-sm">{{ __("academy.paths.tracks.{$track}.desc") }}</span>
            @if ($user?->learning_track === $track)
                <span class="vla-badge vla-badge--accent">{{ __('academy.paths.mine') }}</span>
            @endif
        </a>
    @endforeach
</div>

<div class="vla-learning-content" style="margin-top:32px">
    @include('partials.widgets.learning-paths')
</div>
@endsection
