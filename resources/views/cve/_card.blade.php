<article class="vla-card vla-card-hover">
    <div class="vla-badge-row" style="margin-bottom:10px">
        @if ($cve['severity'])
            <span class="vla-badge {{ \App\Services\PublicCveService::severityBadgeClass($cve['severity']) }} vla-mono">{{ $cve['severity'] }} {{ $cve['cvss'] !== null ? number_format($cve['cvss'], 1) : '' }}</span>
        @endif
        @if ($cve['hot'])
            <span class="vla-badge vla-badge--orange">{{ __('academy.cve.hot_badge') }}</span>
        @endif
        <span class="vla-mono-chip">{{ $cve['cve_id'] }}</span>
        <span class="vla-muted-sm vla-mono">{{ $cve['published'] }}</span>
    </div>

    <h3 style="margin-bottom:8px;font-size:1.06rem;overflow-wrap:anywhere"><a href="/cve/{{ $cve['cve_id'] }}">{{ $cve['title'] }}</a></h3>

    @if ($cve['product'] !== '')
        <div class="vla-muted-sm" style="margin-bottom:8px;overflow-wrap:anywhere">
            <strong>{{ __('academy.cve.affected_product') }}:</strong> {{ \Illuminate\Support\Str::limit($cve['product'], 90) }}
        </div>
    @endif

    <p class="vla-muted-sm" style="margin:0 0 14px;overflow-wrap:anywhere">{{ \Illuminate\Support\Str::limit($cve['summary'], 165) }}</p>

    <div class="vla-badge-row" style="justify-content:space-between">
        @if ($category)
            <a href="/web-security/all-labs#{{ $category->id }}" class="vla-badge vla-badge--accent">{{ $category->localizedTitle() }}</a>
        @else
            <span class="vla-badge vla-badge--muted">{{ __('academy.cve.uncategorized') }}</span>
        @endif
        <a href="/cve/{{ $cve['cve_id'] }}" class="vla-btn vla-btn--outline vla-btn--sm">{{ __('academy.cve.read_article') }} &rarr;</a>
    </div>
</article>
