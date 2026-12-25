@extends('layouts.academy')

@section('title', __('academy.labs.lab_prefix').$lab->localizedTitle().' | '.config('app.name'))

@section('sidebar_left')
@if (!empty($topicAsideHtml))
    {!! $topicAsideHtml !!}
@else
    <aside class="nav-lhs" id="tree-nav">
        <nav class="nav-lhs-scrollable">
            <a class="nav-back" href="/web-security/all-topics">&larr; {{ __('academy.labs.back_to_topics') }}</a>
            <input type="checkbox" id="nav-main-id">
            <label class="nav-label" for="nav-main-id"><span class="icon-arrow-head-down"></span></label>
            <h3>{{ $category->localizedTitle() }}</h3>
            <ul>
                <li><a href="{{ $category->topic_route }}">{{ $category->localizedTitle() }}</a></li>
                <li><a href="/web-security/all-labs#{{ $category->id }}">{{ __('academy.labs.view_all_category_labs', ['category' => $category->localizedTitle()]) }}</a></li>
            </ul>
        </nav>
    </aside>
@endif
@endsection

@section('breadcrumbs')
<ul class="breadcrumb-list" itemscope itemtype="http://schema.org/BreadcrumbList">
    @foreach ($breadcrumbs as $idx => $bc)
        <li itemprop="itemListElement" itemscope itemtype="http://schema.org/ListItem">
            <a itemprop="item" href="{{ $bc['href'] }}"><span itemprop="name">{{ $bc['name'] }}</span></a>
            <meta itemprop="position" content="{{ $idx + 1 }}" />
        </li>
    @endforeach
</ul>
@endsection

@section('content')
<h1 class="heading-2">{{ __('academy.labs.lab_prefix') }}{{ $lab->localizedTitle() }}</h1>

<div class="vla-badge-row" style="margin-bottom:16px">
    @include('partials.widgets.lab-info', ['lab' => $lab, 'isSolved' => $isSolved])
    @if (!empty($archetype))
        <span class="vla-badge vla-badge--accent">{{ $archetype['short'] }}</span>
    @endif
</div>

{!! $cleanDescriptionHtml !!}

@foreach ($hintSections as $s)
    <div class="component-solution expandable-container">
        <details>
            <summary><h4><span class="icon-erlenmeyer"></span> {{ $s['title'] }}</h4></summary>
            {!! $s['normalizedBodyHtml'] !!}
        </details>
    </div>
@endforeach

@if (session('flag_success'))
    <div class="vla-alert vla-alert--success" style="margin-bottom:12px">{{ session('flag_success') }}</div>
@endif
@if (session('flag_error'))
    <div class="vla-alert vla-alert--error" style="margin-bottom:12px">{{ session('flag_error') }}</div>
@endif
@if (session('status'))
    <div class="vla-alert vla-alert--success" style="margin-bottom:12px">{{ session('status') }}</div>
@endif

<div class="vla-instance-bar">
    <div>
        <div class="vla-badge-row" style="margin-bottom:6px">
            <span class="vla-badge vla-badge--accent">{{ __('academy.labs.isolated_target') }}</span>
            @if (!empty($providedCredentials))
                <span class="vla-mono-chip" id="provided-lab-creds">{{ __('academy.labs.test_creds_label') }} {{ implode(', ', $providedCredentials) }}</span>
            @endif
            @if (!empty($instanceUrl) && !empty($activeSession))
                <span class="vla-mono-chip">{{ __('academy.labs.token_label') }} {{ substr($activeSession->instance_token, 0, 12) }}&hellip;</span>
                <span class="vla-badge vla-badge--solved">{{ __('academy.labs.ttl_label') }} {{ $activeSession->remainingLabel() }}</span>
            @else
                <span class="vla-muted-sm">{{ __('academy.labs.assigns_token_desc') }}</span>
            @endif
        </div>
        @if (!empty($archetype))
            <div class="vla-muted-sm"><strong>{{ $archetype['label'] }}</strong>: {{ $archetype['description'] }}</div>
        @endif
        @if (!empty($absoluteInstanceUrl))
            <div class="vla-muted-sm" style="margin-top:6px;word-break:break-all">
                <strong>{{ __('academy.labs.target_url_label') }}</strong>
                <code id="active-target-url" class="vla-mono" style="user-select:all">{{ $absoluteInstanceUrl }}</code>
            </div>
        @endif
    </div>

    <div class="vla-btn-group">
        <a class="button-orange" href="/academy/labs/launch/{{ $lab->id }}" target="_blank" rel="noopener">
            <span class="vla-icon" aria-hidden="true">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M9 3h6M10 3v5l-5.5 9.5A2 2 0 0 0 6.2 20.5h11.6a2 2 0 0 0 1.7-3L14 8V3"/></svg>
            </span>
            <span>{{ !empty($instanceUrl) ? __('academy.labs.open_instance') : __('academy.labs.access_lab') }}</span>
        </a>

        @if (!empty($activeSession))
            <form method="POST" action="/academy/labs/{{ $lab->id }}/reset" class="vla-inline-form">
                @csrf
                <input type="hidden" name="return_to" value="detail">
                <button type="submit" class="vla-btn vla-btn--outline vla-btn--sm">{{ __('academy.labs.reset_instance') }}</button>
            </form>
            <form method="POST" action="/academy/labs/{{ $lab->id }}/renew" class="vla-inline-form">
                @csrf
                <input type="hidden" name="return_to" value="detail">
                <button type="submit" class="vla-btn vla-btn--outline vla-btn--sm">{{ __('academy.labs.renew_ttl') }}</button>
            </form>
        @endif

        @if ($isSolved && !empty($nextLab))
            <a class="vla-btn vla-btn--outline vla-btn--sm" href="{{ $nextLab->href }}">{{ __('academy.labs.next_lab_btn') }} &rarr;</a>
        @endif
    </div>
</div>

@auth
<form id="academy-flag-submit-form" class="vla-filter-card" method="POST" action="/academy/labs/{{ $lab->id }}/submit-flag" style="margin-top:12px">
    @csrf
    <div class="vla-filter-row" style="align-items:center">
        <label for="academy-flag-input" style="font-weight:700;margin:0;white-space:nowrap">{{ __('academy.labs.flag_panel_title') }}:</label>
        <input type="text" id="academy-flag-input" name="answer" placeholder="{{ __('academy.labs.flag_placeholder') }}" class="vla-mono" style="flex:1 1 240px;min-width:0;margin:0" required>
        <button type="submit" class="vla-btn vla-btn--primary vla-btn--sm">{{ __('academy.labs.flag_submit_btn') }}</button>
    </div>
</form>
@endauth

@if (!empty($hasAuthWordlists))
    <div class="component-solution expandable-container" id="auth-wordlist-drawer" style="margin-top:12px">
        <details>
            <summary><h4><span class="icon-erlenmeyer"></span> {{ __('academy.labs.wordlist_drawer_title') }}</h4></summary>
            <div class="content">
                <div class="vla-grid vla-grid--2" style="gap:16px">
                    <div>
                        <strong style="display:block;margin-bottom:6px">{{ __('academy.labs.candidate_usernames') }}</strong>
                        <code class="code-scrollable" style="max-height:220px;overflow-y:auto;user-select:all">{{ $candidateUsernamesText }}</code>
                    </div>
                    <div>
                        <strong style="display:block;margin-bottom:6px">{{ __('academy.labs.candidate_passwords') }}</strong>
                        <code class="code-scrollable" style="max-height:220px;overflow-y:auto;user-select:all">{{ $candidatePasswordsText }}</code>
                    </div>
                </div>
            </div>
        </details>
    </div>
@endif

@foreach ($otherSections as $s)
    <div class="component-solution expandable-container">
        <details>
            <summary><h4><span class="{{ $s['iconClass'] }}"></span> {{ $s['title'] }}</h4></summary>
            {!! $s['normalizedBodyHtml'] !!}
        </details>
    </div>
@endforeach

@if ($relatedCves !== [])
    <div class="highlightedarea" style="margin-top:24px">
        <h4 style="margin-bottom:10px">{{ __('academy.cve.title') }} ({{ $category->localizedTitle() }})</h4>
        <ul style="margin:0;padding-left:18px">
            @foreach ($relatedCves as $cve)
                <li style="margin-bottom:6px;overflow-wrap:anywhere">
                    <span class="vla-badge {{ \App\Services\PublicCveService::severityBadgeClass($cve['severity']) }}">{{ $cve['cve_id'] }}</span>
                    <a href="/cve/{{ $cve['cve_id'] }}">{{ $cve['title'] }}</a>
                </li>
            @endforeach
        </ul>
    </div>
@endif

@include('partials.widget', ['id' => 'academy-registration-footer'])
@endsection
