<div class="vla-badge-row" style="justify-content:space-between">
    <span class="vla-muted-sm">{{ __('academy.paths.progress', ['solved' => $path['solved'], 'total' => $path['total']]) }}</span>
    <strong class="vla-mono">{{ $path['pct'] }}%</strong>
</div>
<div class="dashboard-bar-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $path['pct'] }}" aria-label="{{ __("academy.paths.tracks.{$path['track']}.name") }}">
    <div class="dashboard-bar-fill vla-fill-total" style="width:{{ $path['pct'] }}%"></div>
</div>
<p class="sdl-path-next">
    @if ($path['next'])
        <span class="vla-muted-sm">{{ __('academy.paths.up_next') }}:</span> <strong>{{ $path['next']->localizedTitle() }}</strong>
    @else
        <strong>{{ __('academy.paths.complete') }}</strong>
    @endif
</p>
