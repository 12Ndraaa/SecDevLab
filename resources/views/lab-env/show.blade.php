<!DOCTYPE html>
<html lang="{{ $labUiLocale ?? app()->getLocale() }}" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="/content/images/logos/secdevlab-favicon.png?v={{ @filemtime(public_path('content/images/logos/secdevlab-favicon.png')) ?: '1' }}">
    <link href="/content/fonts/fonts.css?v={{ @filemtime(public_path('content/fonts/fonts.css')) ?: '1' }}" rel="stylesheet">
    <link href="/content/lab-workbench.css?v={{ @filemtime(public_path('content/lab-workbench.css')) ?: '2' }}" rel="stylesheet">
    <title>{{ $isMystery && !$revealMystery && !$autoSolved ? __('academy.workbench.mystery_title') : $lab->localizedTitle($labUiLocale ?? app()->getLocale()) }} | {{ config('app.name') ?: 'SecDevLab' }}</title>
</head>
<body class="lw-archetype--{{ $archetype }}">
@php
    $activeLabLocale = $labUiLocale ?? app()->getLocale();
    $brandName = config('app.name') ?: 'SecDevLab';
    $localizedLabTitle = $lab->localizedTitle($activeLabLocale);
    $localizedCategoryTitle = $lab->category?->localizedTitle($activeLabLocale);
    $hideSpoilers = $isMystery && !$revealMystery && !$autoSolved;
    $categoryTag = $hideSpoilers ? '???' : strtoupper($lab->category_id);
@endphp
<div id="academyLabHeader"
     class="sdl-command-header"
     @unless ($hideSpoilers) data-lab-id="{{ strtolower($lab->id) }}" @endunless
     data-archetype="{{ $archetype }}"
     data-instance-token="{{ $session->instance_token }}"
     data-auto-solved="{{ $autoSolved ? 'true' : 'false' }}">

    <section id="notification-labsolved" class="{{ $autoSolved ? 'notification-labsolved' : 'notification-labsolved-hidden' }}">
        <div class="sdl-solved-inner">
            <h4>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
                <span>{{ __('academy.workbench.congrats_title') }}</span>
            </h4>
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span>{{ __('academy.workbench.progress_saved', ['brand' => $brandName]) }}</span>
                @if (!$isMystery || $revealMystery || $autoSolved)
                    <a class="lw-btn" href="{{ $lab->href }}">{{ __('academy.workbench.continue_learning') }} &rarr;</a>
                    @if (!empty($nextLab))
                        <a class="lw-btn lw-btn--primary" href="{{ $nextLab->href }}">{{ __('academy.workbench.next_lab') }} &rarr;</a>
                    @endif
                @endif
            </div>
        </div>
    </section>

    <section class="sdl-command-bar">
        <input type="checkbox" id="lw-mobile-menu" class="lw-mobile-toggle-input">
        <div class="sdl-command-bar__top">
            <a class="sdl-command-brand" href="/" aria-label="{{ $brandName }}">
                <img src="/content/images/logos/secdevlab-logo-wide-light.png?v={{ @filemtime(public_path('content/images/logos/secdevlab-logo-wide-light.png')) ?: '1' }}" alt="{{ $brandName }}" class="sdl-command-brand__logo" height="28">
                <span class="lw-sr-only">{{ $brandName }}</span>
            </a>

            <div class="sdl-command-title">
                <h2 id="banner-lab-title">{{ $isMystery && !$revealMystery && !$autoSolved ? __('academy.workbench.mystery_title') : $localizedLabTitle }}</h2>
            </div>

            <div class="sdl-action-group sdl-command-bar__pills">
                @unless ($hideSpoilers)
                    <span class="lw-pill lw-pill--{{ $archetypeMeta['tone'] }} lw-hide-mobile">{{ $archetypeMeta['short'] }}</span>
                @endunless
                @if ($lab->category && (!$isMystery || $revealMystery || $autoSolved))
                    <a class="lw-pill lw-hide-mobile" href="{{ $lab->category->topic_route }}">{{ $localizedCategoryTitle }}</a>
                @endif
                <div class="widgetcontainer-lab-status {{ $autoSolved ? 'is-solved' : 'is-notsolved' }}" id="env-status-widget">
                    <span>{{ __('academy.workbench.status_lab') }}</span>
                    <p id="env-status-text">{{ $autoSolved ? __('academy.workbench.status_solved') : __('academy.workbench.status_not_solved') }}</p>
                </div>
                @if ($academySolved && !$autoSolved)
                    <span class="lw-pill lw-pill--emerald lw-hide-mobile">{{ __('academy.workbench.academy_solved_pill') }}</span>
                @endif
                <label for="lw-mobile-menu" class="lw-mobile-toggle-label" aria-label="{{ __('academy.nav.toggle_nav') }}">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                    <span>{{ __('academy.nav.menu') }}</span>
                </label>
            </div>
        </div>

        <div class="sdl-command-meta">
            <div class="sdl-telemetry-group">
                <details class="ps-inline-details">
                    <summary class="lw-token-chip" title="{{ __('academy.workbench.token_summary_title') }}">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span>{{ __('academy.labs.token_label') }} {{ substr((string) $session->instance_token, 0, 12) }}&hellip;</span>
                    </summary>
                    <div class="ps-inline-details__panel ps-inline-details__panel--left">
                        <div style="font-weight:700;margin-bottom:6px;color:var(--lw-heading)">{{ __('academy.workbench.token_popover_title') }}</div>
                        <div class="lw-mono" style="font-size:0.78rem;word-break:break-all;margin-bottom:8px">{{ $session->instance_token }}</div>
                        <div style="font-weight:700;margin-bottom:4px;color:var(--lw-heading)">{{ __('academy.workbench.target_url_popover') }}</div>
                        <div class="lw-mono" style="font-size:0.78rem;word-break:break-all">{{ $baseUrl }}</div>
                    </div>
                </details>

                <span class="lw-token-chip">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span>{{ __('academy.labs.ttl_label') }} {{ $session->remainingLabel($activeLabLocale) }}</span>
                </span>

                <span class="lw-pill">{{ __('academy.workbench.mode_isolated', ['mode' => strtoupper($urlMode)]) }}</span>
            </div>

            <div class="sdl-action-group">
                @if ($isMystery && !$revealMystery)
                    <a class="lw-btn lw-btn--primary" href="{{ $basePath !== '' ? $basePath : '/' }}?mystery=1&amp;reveal=1">{{ __('academy.workbench.reveal_objective') }}</a>
                @endif

                <details class="ps-inline-details">
                    <summary id="submitSolution" class="lw-btn lw-btn--primary">{{ __('academy.workbench.submit_solution') }}</summary>
                    <div id="submit-solution-modal" class="ps-inline-details__panel">
                        <form method="POST" action="{{ $basePath }}/submit-solution" class="lw-form">
                            <label for="solution-answer-input">{{ __('academy.workbench.submit_prompt') }}</label>
                            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px">
                                <input type="text" name="answer" id="solution-answer-input" placeholder="{{ __('academy.workbench.submit_placeholder') }}" class="lw-mono" style="flex:1 1 180px;min-width:0;margin:0" required>
                                <button type="submit" class="lw-btn lw-btn--primary">{{ __('academy.workbench.submit_btn') }}</button>
                            </div>
                        </form>
                    </div>
                </details>

                @if (!empty($profile['hasExploitServer']))
                    <a id="exploit-link" class="lw-btn lw-btn--accent" href="{{ $basePath }}/exploit-server">{{ __('academy.workbench.go_exploit_server') }}</a>
                @endif

                @if (!empty($profile['hasEmailClient']))
                    <a id="email-link" class="lw-btn lw-btn--accent" href="{{ $basePath }}/email">{{ __('academy.workbench.email_client') }}</a>
                @endif

                <form method="POST" action="{{ $basePath }}/_reset" style="display:inline;margin:0">
                    <button type="submit" class="lw-btn">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        <span>{{ __('academy.workbench.reset_1click') }}</span>
                    </button>
                </form>

                <form method="POST" action="{{ $basePath }}/_renew" style="display:inline;margin:0">
                    <button type="submit" class="lw-btn" title="{{ __('academy.labs.renew_ttl') }}">
                        <span>{{ __('academy.workbench.renew_1click') }}</span>
                    </button>
                </form>

                <form method="POST" action="{{ $basePath }}/_locale" style="display:inline;margin:0">
                    <div class="lw-pill-switch" role="group" aria-label="{{ __('academy.workbench.switch_language') }}">
                        <button type="submit" name="ui_locale" value="en" class="{{ $activeLabLocale === 'en' ? 'is-active' : '' }}">EN</button>
                        <button type="submit" name="ui_locale" value="id" class="{{ $activeLabLocale === 'id' ? 'is-active' : '' }}">ID</button>
                    </div>
                </form>

                @if (!$isMystery || $revealMystery || $autoSolved)
                    <a class="lw-btn" href="{{ $lab->href }}">{{ __('academy.workbench.back_desc') }} &rarr;</a>
                @endif
            </div>
        </div>
    </section>
</div>

<main class="lw-shell">
    @php
        $adminRouteSegment = match (true) {
            str_contains($lab->href, 'unpredictable-url') => $session->unpredictableAdminSubRoute(),
            str_contains($lab->href, 'lab-unprotected-admin-functionality') => 'administrator-panel',
            default => 'admin',
        };
    @endphp
    @if (str_contains($lab->href, 'unpredictable-url'))
        <!-- Admin panel endpoint: {{ $basePath }}/{{ $session->unpredictableAdminSubRoute() }} -->
    @endif
    @php($onLanding = $activeView === $defaultLandingView && rtrim(request()->getPathInfo(), '/') === rtrim((string) parse_url($basePath, PHP_URL_PATH), '/'))
    <nav class="lw-subnav" aria-label="{{ __('academy.workbench.nav_aria') }}">
        <div class="lw-subnav__links">
            <a href="{{ $basePath !== '' ? $basePath : '/' }}" class="{{ $onLanding ? 'is-active' : '' }}">{{ __('academy.workbench.nav_home') }}</a>
            @if ($archetype === 'storefront' || !empty($profile['hasCategoryFilter']) || !empty($profile['hasStockCheck']))
                <a href="{{ $basePath }}/shop" class="{{ ! $onLanding && $activeView === 'shop' ? 'is-active' : '' }}">{{ __('academy.workbench.nav_storefront') }}</a>
            @endif
            @if ($defaultLandingView === 'blog' || (!empty($profile['hasComments']) && $archetype !== 'editorial'))
                <a href="{{ $basePath }}/blog" class="{{ ! $onLanding && in_array($activeView, ['blog', 'post'], true) ? 'is-active' : '' }}">Blog</a>
            @endif
            @if ($archetype === 'http-inspector' && $defaultLandingView !== 'http-inspector')
                <a href="{{ $basePath }}/inspector" class="{{ ! $onLanding && $activeView === 'http-inspector' ? 'is-active' : '' }}">HTTP Inspector</a>
            @endif
            @if (!empty($profile['hasLiveChat']))
                <a href="{{ $basePath }}/chat" class="{{ ! $onLanding && $activeView === 'chat' ? 'is-active' : '' }}">{{ __('academy.workbench.nav_live_chat') }}</a>
            @endif
            @if (!empty($profile['hasAdminPanel']) && ($session->isAdminUnlocked() || str_contains($cookieHeader, 'Admin=true')))
                <a href="{{ $basePath }}/{{ $adminRouteSegment }}" class="{{ ! $onLanding && $activeView === 'admin' ? 'is-active' : '' }}">{{ __('academy.workbench.nav_admin_panel') }}</a>
            @endif
            @if (!empty($profile['hasMyAccount']) || str_contains($lab->href, 'version-control-history'))
                <a href="{{ $basePath }}/my-account" class="{{ ! $onLanding && in_array($activeView, ['my-account', 'login', 'account', 'media-portal'], true) ? 'is-active' : '' }}">{{ __('academy.workbench.nav_my_account') }}</a>
            @endif
            @if (!empty($profile['hasCart']))
                <a href="{{ $basePath }}/cart" class="{{ ! $onLanding && $activeView === 'cart' ? 'is-active' : '' }}">{{ __('academy.workbench.nav_my_cart') }}</a>
            @endif
            @if ($lab->category_id === 'graphql-api-vulnerabilities')
                <a href="{{ $basePath }}/graphql" class="{{ ! $onLanding && $activeView === 'graphql' ? 'is-active' : '' }}">{{ __('academy.workbench.nav_graphql') }}</a>
            @elseif ($lab->category_id === 'api-testing')
                <a href="{{ $basePath }}/api" class="{{ ! $onLanding && $activeView === 'api-explorer' ? 'is-active' : '' }}">{{ __('academy.workbench.nav_api') }}</a>
            @endif
        </div>
        <div class="lw-muted lw-mono" style="font-size:0.78rem">
            {{ $hideSpoilers ? '' : $archetypeMeta['prompt'] }}
        </div>
    </nav>

    @if (!empty($submitSolutionError))
        <div class="lw-alert lw-alert--error">{{ $submitSolutionError }}</div>
    @endif

    @if (!empty($flagCaptured) && !$autoSolved)
        <div id="notification-flagcaptured" class="lw-alert lw-alert--info" style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap">
            <div>
                <div style="font-weight:700;color:var(--lw-heading);margin-bottom:4px">{{ __('academy.workbench.flag_captured_title') }}</div>
                <div style="font-size:0.85rem;margin-bottom:6px">{{ __('academy.workbench.flag_captured_sub') }}</div>
                <code id="captured-ctf-flag" class="lw-mono" style="display:inline-block;padding:5px 10px;border-radius:6px;background:var(--lw-surface);border:1px solid var(--lw-border);font-weight:700;font-size:0.9rem;user-select:all">{{ $ctfFlag }}</code>
            </div>
            <form method="POST" action="{{ $basePath }}/submit-solution" class="lw-form" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0">
                <input type="text" name="answer" aria-label="{{ __('academy.workbench.submit_flag_btn') }}" placeholder="{{ __('academy.workbench.submit_flag_placeholder') }}" class="lw-mono" style="width:240px;max-width:100%;margin:0" required>
                <button type="submit" class="lw-btn lw-btn--primary">{{ __('academy.workbench.submit_flag_btn') }}</button>
            </form>
        </div>
    @endif

    @if ($exfiltrated && empty($flagCaptured) && !$autoSolved && !empty($profile['requiresMultiStep']))
        <div class="lw-alert lw-alert--warning">
            {{ __('academy.workbench.step1_banner', ['next' => !empty($profile['requiresLoginAfterExfil']) ? __('academy.workbench.step1_next_login') : __('academy.workbench.step1_next_submit')]) }}
        </div>
    @endif

    @if ($activeView === 'admin')
        <div class="lw-workbench-banner">
            <div>
                <span class="lw-pill lw-pill--danger">{{ __('academy.workbench.admin_pill') }}</span>
                <h2 style="margin:6px 0 2px;color:var(--lw-heading)">{{ __('academy.workbench.admin_title') }}</h2>
                <p class="lw-muted" style="margin:0">{{ __('academy.workbench.admin_sub') }}</p>
            </div>
        </div>
        <div class="lw-card">
            @if ($adminDeleteCarlos)
                <div class="lw-alert lw-alert--success">{{ __('academy.workbench.user_deleted_msg', ['user' => 'carlos']) }}</div>
            @else
                <div class="lw-table-wrap">
                    <table class="lw-table">
                        <thead><tr><th>{{ __('academy.workbench.col_username') }}</th><th>{{ __('academy.workbench.col_action') }}</th></tr></thead>
                        <tbody>
                            <tr>
                                <td><strong>carlos</strong></td>
                                <td><a class="lw-btn lw-btn--primary" href="{{ $basePath }}/{{ $adminRouteSegment }}/delete?username=carlos">{{ __('academy.workbench.delete_btn') }}</a></td>
                            </tr>
                            <tr>
                                <td><strong>wiener</strong></td>
                                <td><a class="lw-btn" href="{{ $basePath }}/{{ $adminRouteSegment }}/delete?username=wiener">{{ __('academy.workbench.delete_btn') }}</a></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

    @elseif ($activeView === 'email')
        <div class="lw-workbench-banner">
            <div>
                <span class="lw-pill lw-pill--info">{{ __('academy.workbench.email_pill') }}</span>
                <h2 style="margin:6px 0 2px;color:var(--lw-heading)">{{ __('academy.workbench.email_title') }}</h2>
                <p class="lw-muted" style="margin:0">{{ __('academy.workbench.email_sub') }}</p>
            </div>
        </div>
        <div class="lw-card">
            <div class="lw-table-wrap">
                <table class="lw-table">
                    <thead><tr><th>{{ __('academy.workbench.col_from') }}</th><th>{{ __('academy.workbench.col_subject') }}</th><th>{{ __('academy.workbench.col_body') }}</th></tr></thead>
                    <tbody>
                        <tr>
                            <td class="lw-mono">no-reply@secdevlab.local</td>
                            <td>{{ __('academy.workbench.email_subject') }}</td>
                            <td>
                                <a class="lw-mono" href="{{ $basePath }}/my-account?temp-forgot-password-token={{ $forgotToken }}">
                                    {{ $baseUrl }}/my-account?temp-forgot-password-token={{ $forgotToken }}
                                </a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    @elseif ($activeView === 'exploit-server')
        <div class="lw-workbench-banner">
            <div>
                <span class="lw-pill lw-pill--orange">{{ __('academy.workbench.exploit_pill') }}</span>
                <h2 style="margin:6px 0 2px;color:var(--lw-heading)">{{ __('academy.workbench.exploit_title') }}</h2>
                <p class="lw-muted" style="margin:0">{{ __('academy.workbench.exploit_sub') }}</p>
            </div>
        </div>

        @if ($exploitError !== '')
            <div class="lw-alert lw-alert--error">{{ $exploitError }}</div>
        @endif
        @if ($exploitFeedback !== '')
            <div class="lw-alert lw-alert--success">{{ $exploitFeedback }}</div>
        @endif

        <div class="lw-grid lw-grid--split">
            <div class="lw-card">
                <form method="POST" action="{{ $basePath }}/exploit-server" class="lw-form">
                    <label for="exp-path">{{ __('academy.workbench.file_label') }}</label>
                    <input type="text" id="exp-path" name="responseFile" value="{{ $exploitState['responseFile'] ?? '/exploit' }}" class="lw-mono">
                    <label for="exp-head">{{ __('academy.workbench.head_label') }}</label>
                    <textarea id="exp-head" name="responseHead" rows="3" class="lw-mono">{{ $exploitState['responseHead'] ?? "HTTP/1.1 200 OK\nContent-Type: text/html; charset=utf-8" }}</textarea>
                    <label for="exp-body">{{ __('academy.workbench.body_label') }}</label>
                    <textarea id="exp-body" name="responseBody" rows="7" class="lw-mono" placeholder="{{ __('academy.workbench.exploit_placeholder') }}">{{ $exploitState['responseBody'] ?? '' }}</textarea>
                    <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
                        <button type="submit" name="formAction" value="STORE" class="lw-btn">{{ __('academy.workbench.store_btn') }}</button>
                        <button type="submit" name="formAction" value="DELIVER_TO_VICTIM" class="lw-btn lw-btn--primary">{{ __('academy.workbench.deliver_btn') }}</button>
                        <button type="submit" name="formAction" value="ACCESS_LOG" class="lw-btn">{{ __('academy.workbench.access_log_btn') }}</button>
                    </div>
                </form>
            </div>

            <div class="lw-terminal">
                <div class="lw-terminal__bar">
                    <span class="lw-terminal__dots"><span></span><span></span><span></span></span>
                    <span>EXPLOIT_SERVER_ACCESS_LOG</span>
                </div>
                <div class="lw-terminal__body">{{ !empty($exploitState['accessLog']) ? implode("\n", $exploitState['accessLog']) : __('academy.workbench.access_log_empty') }}</div>
            </div>
        </div>

    @elseif ($activeView === 'chat')
        @include('lab-env.partials.ai-websocket')

    @elseif ($activeView === 'cart' || $activeView === 'shop')
        @include('lab-env.partials.storefront')

    @elseif ($activeView === 'product' || $activeView === 'file-viewer')
        @include('lab-env.partials.diagnostic')

    @elseif (in_array($activeView, ['media-portal', 'upload-result'], true))
        @include('lab-env.partials.media-upload')

    @elseif (in_array($activeView, ['graphql', 'api-explorer'], true))
        @include('lab-env.partials.api-graphql')

    @elseif (in_array($activeView, ['jwt-workbench', 'oauth-workbench'], true))
        @include('lab-env.partials.identity')

    @elseif (in_array($activeView, ['my-account', 'login', 'account'], true))
        @if ($archetype === 'media-upload')
            @include('lab-env.partials.media-upload')
        @else
            @include('lab-env.partials.identity')
        @endif

    @elseif (in_array($activeView, ['blog', 'post', 'dom-workbench', 'clickjacking-workbench', 'ssti-workbench', 'prototype-workbench'], true))
        @include('lab-env.partials.editorial')

    @elseif ($activeView === 'http-inspector')
        @include('lab-env.partials.http-inspector')

    @else
        @include('lab-env.partials.' . $archetype)
    @endif
</main>
</body>
</html>
