@extends('layouts.academy')

@section('title', __('academy.leaderboard.title').' | '.config('app.name'))

@section('content')
<div class="vla-section-head" style="margin-top:0">
    <div>
        <h1 style="margin-bottom:6px">{{ __('academy.leaderboard.title') }}</h1>
        <p class="vla-muted" style="margin:0">{{ __('academy.leaderboard.subtitle') }}</p>
    </div>
    <a href="/web-security/all-labs" class="vla-btn vla-btn--primary">{{ __('academy.nav.all_labs') }}</a>
</div>

@if ($currentUserEntry)
    <div class="vla-card" style="margin-bottom:20px;border-color:var(--vla-accent)">
        <div class="vla-badge-row" style="justify-content:space-between">
            <div>
                <span class="vla-badge vla-badge--accent">{{ __('academy.leaderboard.your_position') }}</span>
                <strong style="margin-left:10px">#{{ $currentUserEntry['rank'] }} - {{ $currentUserEntry['name'] }}</strong>
            </div>
            <div class="vla-badge-row">
                <span class="vla-badge vla-badge--solved">{{ __('academy.leaderboard.solved_badge', ['count' => $currentUserEntry['solved_total']]) }}</span>
                <span class="vla-badge vla-badge--orange">{{ $currentUserEntry['points'] }} {{ __('academy.common.pts') }}</span>
            </div>
        </div>
    </div>
@endif

<form method="GET" action="/web-security/hall-of-fame" class="vla-filter-card">
    <div class="vla-filter-row">
        <input type="search" name="search" value="{{ $search }}" placeholder="{{ __('academy.leaderboard.search_placeholder') }}">
        <select name="category">
            <option value="ALL">{{ __('academy.cve.all_categories') }}</option>
            @foreach ($categories as $cat)
                <option value="{{ $cat->id }}" @selected($categoryId === $cat->id)>{{ $cat->localizedTitle() }}</option>
            @endforeach
        </select>
        <button type="submit" class="vla-btn vla-btn--primary vla-btn--sm">{{ __('academy.labs.filter') }}</button>
        @if ($search !== '' || $categoryId !== 'ALL')
            <a href="/web-security/hall-of-fame" class="vla-btn vla-btn--outline vla-btn--sm">{{ __('academy.labs.reset') }}</a>
        @endif
    </div>
</form>

<div class="vla-table-wrap">
    <table class="vla-table">
        <thead>
            <tr>
                <th>{{ __('academy.leaderboard.rank') }}</th>
                <th>{{ __('academy.leaderboard.learner') }}</th>
                <th>{{ __('academy.leaderboard.role') }}</th>
                <th>{{ __('academy.leaderboard.solved_total') }}</th>
                <th>{{ __('academy.leaderboard.breakdown') }}</th>
                <th>{{ __('academy.leaderboard.points') }}</th>
                <th>{{ __('academy.leaderboard.last_solve') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($leaders as $row)
                <tr class="{{ Auth::id() === $row['user_id'] ? 'is-highlight' : '' }}">
                    <td><strong>#{{ $row['rank'] }}</strong></td>
                    <td><strong>{{ $row['name'] }}</strong></td>
                    <td><span class="vla-role-pill {{ $row['role'] === 'owner' ? 'vla-role-pill--owner' : 'vla-role-pill--user' }}">{{ strtoupper($row['role'] === 'owner' ? __('academy.common.role_owner') : __('academy.common.role_user')) }}</span></td>
                    <td class="vla-mono"><strong>{{ $row['solved_total'] }}</strong></td>
                    <td>
                        <span class="label-light-green-small">{{ mb_substr(__('academy.difficulty.APPRENTICE'), 0, 1) }}: {{ $row['apprentice'] }}</span>
                        <span class="label-light-blue-small">{{ mb_substr(__('academy.difficulty.PRACTITIONER'), 0, 1) }}: {{ $row['practitioner'] }}</span>
                        <span class="label-purple-small">{{ mb_substr(__('academy.difficulty.EXPERT'), 0, 1) }}: {{ $row['expert'] }}</span>
                    </td>
                    <td><span class="vla-badge vla-badge--accent vla-mono">{{ $row['points'] }} {{ __('academy.common.pts') }}</span></td>
                    <td class="vla-muted-sm">{{ $row['last_solved_at'] ? $row['last_solved_at']->translatedFormat('d M Y H:i') : '-' }}</td>
                </tr>
            @empty
                <tr><td colspan="7">{{ __('academy.leaderboard.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
