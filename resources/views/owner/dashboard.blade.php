@extends('layouts.academy')

@section('title', __('academy.owner.title').' | '.config('app.name'))

@section('content')
<div class="vla-section-head" style="margin-top:0">
    <div>
        <h1 style="margin-bottom:6px">{{ __('academy.owner.title') }}</h1>
        <p class="vla-muted" style="margin:0">{{ __('academy.owner.subtitle') }}</p>
    </div>
    <form method="POST" action="/owner/backup">
        @csrf
        <button type="submit" class="vla-btn vla-btn--outline">{{ __('academy.owner.download_backup') }}</button>
    </form>
</div>

@include('owner._nav')

<div class="vla-grid vla-grid--3" style="margin-bottom:24px">
    <div class="vla-stat-box">
        <div class="vla-stat-box__num">{{ $stats['categories'] }}</div>
        <div class="vla-stat-box__label">{{ __('academy.owner.stat_categories') }}</div>
    </div>
    <div class="vla-stat-box">
        <div class="vla-stat-box__num">{{ $stats['labs'] }}</div>
        <div class="vla-stat-box__label">{{ __('academy.owner.stat_labs') }}</div>
    </div>
    <div class="vla-stat-box">
        <div class="vla-stat-box__num">{{ $stats['users'] }}</div>
        <div class="vla-stat-box__label">{{ __('academy.owner.stat_users', ['solves' => $stats['total_solves']]) }}</div>
    </div>
</div>

<div class="vla-card">
    <h3>{{ __('academy.owner.recent_learner_activity') }}</h3>
    @if ($recentSolves->isEmpty())
        <p class="vla-muted-sm">{{ __('academy.owner.no_completed_labs') }}</p>
    @else
        <ul style="padding-left:18px;margin:0">
            @foreach ($recentSolves as $s)
                <li style="margin-bottom:8px">
                    <strong>{{ $s->user?->name ?? __('academy.common.role_user') }}</strong> {{ __('academy.owner.user_solved') }}
                    <a href="{{ $s->lab?->href ?? '#' }}">{{ $s->lab?->title ?? $s->lab_id }}</a>
                    <span class="vla-muted-sm">({{ $s->solved_at?->translatedFormat('d M H:i') }})</span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
@endsection
