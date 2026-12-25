@extends('layouts.academy')

@section('title', ($cve ? $cveId.' - '.$cve['title'] : $cveId).' | '.config('app.name'))

@section('content')
<ul class="breadcrumb-list" style="margin-bottom:14px">
    <li><a href="/">{{ __('academy.nav.home') }}</a></li>
    <li><a href="/cve">{{ __('academy.nav.cve') }}</a></li>
    <li>{{ $cveId }}</li>
</ul>

@if ($degraded)
    <div class="vla-alert vla-alert--error" role="status">{{ __('academy.cve.degraded') }}</div>
@endif

@if (! $cve)
<div class="vla-card">
    <h1 style="margin-bottom:12px">{{ $cveId }}</h1>
    <p class="vla-muted">{{ __('academy.cve.unavailable') }}</p>
    <a href="/cve" class="vla-btn vla-btn--outline vla-btn--sm">{{ __('academy.cve.back_to_list') }}</a>
</div>
@else
<div class="vla-card" style="margin-bottom:20px">
    <div class="vla-badge-row" style="margin-bottom:12px">
        @if ($cve['severity'])
            <span class="vla-badge {{ \App\Services\PublicCveService::severityBadgeClass($cve['severity']) }} vla-mono">{{ $cve['severity'] }}</span>
        @endif
        @if ($cve['hot'])
            <span class="vla-badge vla-badge--orange">{{ __('academy.cve.hot_badge') }}</span>
        @endif
        <span class="vla-mono-chip">{{ $cveId }}</span>
        <span class="vla-muted-sm vla-mono">{{ $cve['published'] }}</span>
        <span class="vla-badge vla-badge--muted">{{ __('academy.cve.source_label') }}: {{ $cve['source'] }}</span>
    </div>

    <h1 style="margin-bottom:12px;overflow-wrap:anywhere">{{ $cve['title'] }}</h1>

    <div class="vla-grid vla-grid--3" style="margin-top:16px">
        <div class="vla-card vla-card--compact" style="background:var(--vla-surface-2);box-shadow:none">
            <div class="vla-muted-sm">{{ __('academy.cve.affected_product') }}</div>
            <strong style="overflow-wrap:anywhere">{{ $cve['product'] ?: '-' }}</strong>
        </div>
        <div class="vla-card vla-card--compact" style="background:var(--vla-surface-2);box-shadow:none">
            <div class="vla-muted-sm">{{ __('academy.cve.related_category') }}</div>
            @if ($category)
                <a href="{{ $category->topic_route }}"><strong>{{ $category->localizedTitle() }}</strong></a>
            @else
                <strong>{{ __('academy.cve.uncategorized') }}</strong>
            @endif
        </div>
        <div class="vla-card vla-card--compact" style="background:var(--vla-surface-2);box-shadow:none">
            <div class="vla-muted-sm">{{ __('academy.cve.cvss_score') }}</div>
            <strong class="vla-mono">{{ $cve['cvss'] !== null ? number_format($cve['cvss'], 1).' / 10.0' : '-' }}</strong>
        </div>
    </div>
</div>

<div class="vla-grid vla-grid--2">
    <div class="vla-card" style="overflow-wrap:anywhere">
        <h2>{{ __('academy.cve.summary') }}</h2>
        <div style="white-space:pre-line">{{ $cve['summary'] ?: '-' }}</div>

        <h2 style="margin-top:24px">{{ __('academy.cve.technical_analysis') }}</h2>
        <ul style="padding-left:18px;margin:0">
            @foreach ($cve['weaknesses'] as $weakness)
                <li>{{ $weakness }}</li>
            @endforeach
            @if ($cve['vector'] !== '')
                <li>{{ __('academy.cve.vector') }}: <code>{{ $cve['vector'] }}</code></li>
            @endif
            @foreach ($cve['affected'] as $affected)
                <li>{{ __('academy.cve.affected_versions') }}: {{ $affected }}</li>
            @endforeach
        </ul>

        <h2 style="margin-top:24px">{{ __('academy.cve.mitigation') }}</h2>
        <p>{{ $cve['mitigation'] ?: __('academy.cve.no_mitigation') }}</p>
    </div>

    <div>
        <div class="vla-card" style="margin-bottom:20px">
            <h2>{{ __('academy.cve.practice_labs') }}</h2>
            @if ($relatedLabs->isNotEmpty())
                <ul style="padding-left:18px;margin:10px 0 0">
                    @foreach ($relatedLabs as $rl)
                        <li style="margin-bottom:10px">
                            <span class="{{ $rl->difficulty_class }}">{{ $rl->difficultyLabel() }}</span>
                            <a href="{{ $rl->href }}"><strong>{{ $rl->localizedTitle() }}</strong></a>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="vla-muted-sm">{{ __('academy.cve.no_linked_labs') }} <a href="/web-security/all-labs">{{ __('academy.nav.all_labs') }}</a>.</p>
            @endif
        </div>

        <div class="vla-card">
            <h2>{{ __('academy.cve.references') }}</h2>
            @if ($cve['references'] !== [])
                <ul style="padding-left:18px;margin:0;word-break:break-all">
                    @foreach ($cve['references'] as $ref)
                        <li style="margin-bottom:6px"><a href="{{ $ref }}" rel="noopener noreferrer" target="_blank">{{ $ref }}</a></li>
                    @endforeach
                </ul>
            @else
                <p class="vla-muted-sm">{{ __('academy.cve.no_references') }}</p>
            @endif
        </div>
    </div>
</div>
@endif
@endsection
