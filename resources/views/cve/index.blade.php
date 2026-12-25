@extends('layouts.academy')

@section('title', __('academy.cve.title').' | '.config('app.name'))

@section('content')
<div class="vla-section-head" style="margin-top:0">
    <div>
        <h1 style="margin-bottom:6px">{{ __('academy.cve.title') }}</h1>
        <p class="vla-muted" style="margin:0">{{ __('academy.cve.subtitle') }}</p>
    </div>
</div>

@if ($degraded)
    <div class="vla-alert vla-alert--error" role="status">{{ __('academy.cve.degraded') }}</div>
@endif

<form method="GET" action="/cve" class="vla-filter-card">
    <div class="vla-filter-row">
        <input type="search" name="search" maxlength="100" aria-label="{{ __('academy.cve.search_placeholder') }}" value="{{ $search }}" placeholder="{{ __('academy.cve.search_placeholder') }}">
        <select name="severity" aria-label="{{ __('academy.cve.all_severities') }}">
            <option value="ALL">{{ __('academy.cve.all_severities') }}</option>
            @foreach (\App\Services\PublicCveService::SEVERITIES as $sev)
                <option value="{{ $sev }}" @selected($severity === $sev)>{{ $sev }}</option>
            @endforeach
        </select>
        <select name="category" aria-label="{{ __('academy.cve.all_categories') }}">
            <option value="ALL">{{ __('academy.cve.all_categories') }}</option>
            @foreach ($categories as $cat)
                <option value="{{ $cat->id }}" @selected($categoryId === $cat->id)>{{ $cat->localizedTitle() }}</option>
            @endforeach
        </select>
        <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.84rem;font-weight:600;cursor:pointer">
            <input type="checkbox" name="hot" style="flex:none;width:auto;min-width:0" value="1" @checked($hotOnly)> {{ __('academy.cve.hot_only') }}
        </label>
        <button type="submit" class="vla-btn vla-btn--primary vla-btn--sm">{{ __('academy.cve.filter') }}</button>
        @if ($search !== '' || $severity || $categoryId || $hotOnly)
            <a href="/cve" class="vla-btn vla-btn--outline vla-btn--sm">{{ __('academy.cve.reset') }}</a>
        @endif
    </div>
</form>

<div class="vla-grid vla-grid--2">
    @forelse ($articles as $cve)
        @include('cve._card', ['category' => $categories->get($cve['category_id'])])
    @empty
        <div class="vla-card" style="grid-column:1 / -1">
            <p class="vla-muted">{{ __($degraded ? 'academy.cve.unavailable' : 'academy.cve.empty') }}</p>
        </div>
    @endforelse
</div>

<div class="vla-pagination">
    {{ $articles->links() }}
</div>
@endsection
