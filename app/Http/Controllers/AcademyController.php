<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\CveArticle;
use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use App\Services\LabArchetypeResolver;
use App\Services\LabTriggerService;
use App\Services\LabUrlService;
use App\Services\PageLocalization;
use App\Services\WidgetRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AcademyController extends Controller
{
    public function landing(): View
    {
        $categoriesCount = Category::count();
        $labsCount = Lab::count();
        $cvesCount = CveArticle::published()->count();
        $learnersCount = User::count();

        $featuredCategories = Category::withCount('labs')
            ->orderBy('sort_order')
            ->limit(6)
            ->get();

        $hotCves = CveArticle::published()
            ->with(['category:id,title', 'lab:id,category_id,title,href'])
            ->orderByDesc('is_hot')
            ->orderByDesc('cve_year')
            ->orderByDesc('cvss_score')
            ->limit(4)
            ->get();

        $topLeaders = $this->computeLeaderboard()->take(5)->values();

        return view('home', [
            'categoriesCount' => $categoriesCount,
            'labsCount' => $labsCount,
            'cvesCount' => $cvesCount,
            'learnersCount' => $learnersCount,
            'featuredCategories' => $featuredCategories,
            'hotCves' => $hotCves,
            'topLeaders' => $topLeaders,
        ]);
    }

    public function allLabs(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $difficulty = strtoupper(trim((string) $request->query('difficulty', 'ALL')));
        $status = strtoupper(trim((string) $request->query('status', 'ALL')));
        $categoryFilter = trim((string) $request->query('category', 'ALL'));

        if (! in_array($difficulty, ['ALL', 'APPRENTICE', 'PRACTITIONER', 'EXPERT'], true)) {
            $difficulty = 'ALL';
        }
        if (! in_array($status, ['ALL', 'SOLVED', 'UNSOLVED'], true)) {
            $status = 'ALL';
        }

        $user = Auth::user();
        $solvedMap = $user ? $user->solvedLabIdMap() : [];

        $allCategories = Category::with('labs')->orderBy('sort_order')->get();
        $totalLabs = 0;
        $solvedTotal = 0;
        $difficultyTotals = ['APPRENTICE' => 0, 'PRACTITIONER' => 0, 'EXPERT' => 0];

        foreach ($allCategories as $cat) {
            foreach ($cat->labs as $lab) {
                $totalLabs++;
                if (isset($difficultyTotals[$lab->difficulty])) {
                    $difficultyTotals[$lab->difficulty]++;
                }
                if (isset($solvedMap[strtolower($lab->id)])) {
                    $solvedTotal++;
                }
            }
        }

        $qLower = mb_strtolower($search);
        $visibleCount = 0;
        $filteredCategories = [];

        foreach ($allCategories as $cat) {
            if ($categoryFilter !== '' && $categoryFilter !== 'ALL' && $cat->id !== $categoryFilter) {
                continue;
            }

            $matchingLabs = $cat->labs->filter(function (Lab $lab) use ($difficulty, $status, $qLower, $cat, $solvedMap): bool {
                $isSolved = isset($solvedMap[strtolower($lab->id)]);
                if ($difficulty !== 'ALL' && $lab->difficulty !== $difficulty) {
                    return false;
                }
                if ($status === 'SOLVED' && ! $isSolved) {
                    return false;
                }
                if ($status === 'UNSOLVED' && $isSolved) {
                    return false;
                }
                if ($qLower !== '') {
                    $inTitle = str_contains(mb_strtolower($lab->title), $qLower)
                        || str_contains(mb_strtolower($lab->localizedTitle()), $qLower)
                        || str_contains(mb_strtolower($cat->title), $qLower)
                        || str_contains(mb_strtolower($cat->localizedTitle()), $qLower);
                    $inDesc = str_contains(mb_strtolower($lab->description_html), $qLower)
                        || str_contains(mb_strtolower($lab->localizedDescriptionHtml()), $qLower);
                    if (! $inTitle && ! $inDesc) {
                        return false;
                    }
                }

                return true;
            })->values();

            if ($matchingLabs->isNotEmpty()) {
                $visibleCount += $matchingLabs->count();
                $clone = clone $cat;
                $clone->setRelation('labs', $matchingLabs);
                $filteredCategories[] = $clone;
            }
        }

        return view('all-labs', [
            'allCategories' => $allCategories,
            'categories' => $filteredCategories,
            'search' => $search,
            'difficulty' => $difficulty,
            'status' => $status,
            'categoryFilter' => $categoryFilter,
            'totalLabs' => $totalLabs,
            'visibleCount' => $visibleCount,
            'solvedTotal' => $solvedTotal,
            'difficultyTotals' => $difficultyTotals,
            'solvedMap' => $solvedMap,
        ]);
    }

    public function dashboard(): View
    {
        /** @var User|null $user */
        $user = Auth::user();
        $solvedMap = $user ? $user->solvedLabIdMap() : [];

        $categories = Category::with('labs:id,category_id,title,href,difficulty,sort_order')
            ->orderBy('sort_order')
            ->get();

        $categoryStats = [];
        foreach ($categories as $cat) {
            $total = $cat->labs->count();
            $solved = 0;
            foreach ($cat->labs as $lab) {
                if (isset($solvedMap[strtolower($lab->id)])) {
                    $solved++;
                }
            }
            $categoryStats[] = [
                'id' => $cat->id,
                'title' => $cat->localizedTitle(),
                'topic_route' => $cat->topic_route,
                'total' => $total,
                'solved' => $solved,
                'pct' => $total > 0 ? (int) round(($solved / $total) * 100) : 0,
            ];
        }

        $recentSolves = collect();
        $points = 0;
        $userRank = null;
        if ($user) {
            $recentSolves = $user->labSessions()
                ->with('lab.category')
                ->where('solved', true)
                ->orderByDesc('solved_at')
                ->limit(10)
                ->get();

            $leaders = $this->computeLeaderboard();
            $found = $leaders->firstWhere('user_id', $user->id);
            if ($found) {
                $points = $found['points'];
                $userRank = $found['rank'];
            }
        }

        $recentCves = CveArticle::published()
            ->with('category:id,title')
            ->orderByDesc('is_hot')
            ->orderByDesc('published_at')
            ->limit(4)
            ->get();

        return view('dashboard', [
            'user' => $user,
            'categoryStats' => $categoryStats,
            'recentSolves' => $recentSolves,
            'points' => $points,
            'userRank' => $userRank,
            'recentCves' => $recentCves,
        ]);
    }

    public function leaderboard(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $categoryId = trim((string) $request->query('category', 'ALL'));

        $leaders = $this->computeLeaderboard($categoryId !== 'ALL' ? $categoryId : null);

        $currentUserEntry = Auth::check()
            ? $leaders->firstWhere('user_id', Auth::id())
            : null;

        if ($search !== '') {
            $q = mb_strtolower($search);
            $leaders = $leaders->filter(
                static fn (array $row): bool => str_contains(mb_strtolower($row['name']), $q)
            )->values();
        }

        $categories = Category::orderBy('sort_order')->get(['id', 'title']);

        return view('leaderboard', [
            'leaders' => $leaders,
            'currentUserEntry' => $currentUserEntry,
            'search' => $search,
            'categoryId' => $categoryId,
            'categories' => $categories,
        ]);
    }

    public function launchMysteryLab(Request $request, LabUrlService $urlService): RedirectResponse
    {
        $level = strtoupper((string) $request->query('level', 'ANY'));
        $category = (string) $request->query('category', 'ANY');

        $levelMap = ['0' => 'APPRENTICE', '1' => 'PRACTITIONER', '2' => 'EXPERT'];
        if (isset($levelMap[$level])) {
            $level = $levelMap[$level];
        }

        $query = Lab::query();
        if (in_array($level, ['APPRENTICE', 'PRACTITIONER', 'EXPERT'], true)) {
            $query->where('difficulty', $level);
        }
        if ($category !== '' && $category !== 'ANY' && $category !== '-1') {
            $query->where('category_id', $category);
        }

        $lab = $query->inRandomOrder()->first() ?? Lab::inRandomOrder()->firstOrFail();

        /** @var int $userId */
        $userId = (int) Auth::id();
        $locale = app()->getLocale();
        $session = LabSession::forUserAndLab($userId, $lab->id, 'light', $locale);
        $session->setMysteryMode(true, false);
        $session->setInitialHost($request->getHttpHost());

        $target = $urlService->launchRedirectTarget($session, ['mystery' => 1], $request);

        return $urlService->isSubdomainMode() ? redirect()->away($target) : redirect($target);
    }

    public function launchLab(Request $request, string $labId, LabUrlService $urlService): RedirectResponse
    {
        $lab = Lab::find(strtolower($labId));
        if (! $lab) {
            abort(404);
        }

        /** @var int $userId */
        $userId = (int) Auth::id();
        $locale = app()->getLocale();
        $session = LabSession::forUserAndLab($userId, $lab->id, 'light', $locale);
        if ($session->isMystery()) {
            $session->setMysteryMode(false, false);
        }
        $session->setInitialHost($request->getHttpHost());

        $target = $urlService->launchRedirectTarget($session, [], $request);

        return $urlService->isSubdomainMode() ? redirect()->away($target) : redirect($target);
    }

    public function labControl(
        Request $request,
        string $token,
        LabUrlService $urlService,
        LabArchetypeResolver $archetypeResolver
    ): View {
        $session = LabSession::findByToken($token);
        if (! $session || ! $session->lab) {
            abort(404);
        }
        if ((int) $session->user_id !== (int) Auth::id()) {
            abort(403, __('academy.labs.forbidden_instance'));
        }

        return view('lab-env.control', [
            'session' => $session,
            'lab' => $session->lab,
            'archetype' => $archetypeResolver->meta($session->lab),
            'instanceUrl' => $urlService->launchRedirectTarget($session, [], $request),
            'absoluteUrl' => $urlService->absoluteBaseUrl($session, $request),
            'urlMode' => $urlService->isSubdomainMode() ? 'subdomain' : 'path',
        ]);
    }

    public function resetLabSession(Request $request, string $token, LabUrlService $urlService): RedirectResponse
    {
        $session = LabSession::findByToken($token);
        if (! $session || ! $session->lab) {
            abort(404);
        }
        if ((int) $session->user_id !== (int) Auth::id()) {
            abort(403, __('academy.labs.forbidden_instance'));
        }

        $locale = app()->getLocale();
        $session->resetState('light', true, $locale);
        $session->setInitialHost($request->getHttpHost());

        if ($request->input('return_to') === 'detail') {
            return redirect($session->lab->href)
                ->with('status', __('academy.labs.reset_flash'));
        }

        $target = $urlService->launchRedirectTarget($session, [], $request);

        return $urlService->isSubdomainMode() ? redirect()->away($target) : redirect($target);
    }

    public function renewLabSession(Request $request, string $token, LabUrlService $urlService): RedirectResponse
    {
        $session = LabSession::findByToken($token);
        if (! $session || ! $session->lab) {
            abort(404);
        }
        if ((int) $session->user_id !== (int) Auth::id()) {
            abort(403, __('academy.labs.forbidden_instance'));
        }

        $session->renewTtl();

        if ($request->input('return_to') === 'detail') {
            return redirect($session->lab->href)
                ->with('status', __('academy.labs.renew_flash', ['minutes' => LabSession::ttlMinutes()]));
        }

        $target = $urlService->launchRedirectTarget($session, [], $request);

        return $urlService->isSubdomainMode() ? redirect()->away($target) : redirect($target);
    }

    public function resetLabById(Request $request, string $labId, LabUrlService $urlService): RedirectResponse
    {
        $lab = Lab::find(strtolower($labId));
        if (! $lab) {
            abort(404);
        }

        /** @var int $userId */
        $userId = (int) Auth::id();
        $locale = app()->getLocale();
        $session = LabSession::forUserAndLab($userId, $lab->id, 'light', $locale);
        $session->resetState('light', true, $locale);
        $session->setInitialHost($request->getHttpHost());

        if ($request->input('return_to') === 'detail') {
            return redirect($lab->href)
                ->with('status', __('academy.labs.reset_flash'));
        }

        $target = $urlService->launchRedirectTarget($session, [], $request);

        return $urlService->isSubdomainMode() ? redirect()->away($target) : redirect($target);
    }

    public function renewLabById(Request $request, string $labId, LabUrlService $urlService): RedirectResponse
    {
        $lab = Lab::find(strtolower($labId));
        if (! $lab) {
            abort(404);
        }

        /** @var int $userId */
        $userId = (int) Auth::id();
        $locale = app()->getLocale();
        $session = LabSession::forUserAndLab($userId, $lab->id, 'light', $locale);
        $session->renewTtl();

        if ($request->input('return_to') === 'detail') {
            return redirect($lab->href)
                ->with('status', __('academy.labs.renew_flash', ['minutes' => LabSession::ttlMinutes()]));
        }

        $target = $urlService->launchRedirectTarget($session, [], $request);

        return $urlService->isSubdomainMode() ? redirect()->away($target) : redirect($target);
    }

    public function submitLabFlag(Request $request, string $labId, LabTriggerService $triggerService): RedirectResponse
    {
        $lab = Lab::find(strtolower($labId));
        if (! $lab) {
            abort(404);
        }

        /** @var int $userId */
        $userId = (int) Auth::id();
        $session = LabSession::where('user_id', $userId)
            ->where('lab_id', strtolower($lab->id))
            ->first();

        if (! $session || $session->isExpired()) {
            return redirect($lab->href)
                ->with('flag_error', __('academy.labs.flag_no_session'));
        }

        $answer = (string) $request->input('answer', '');
        $res = $triggerService->submitFlag($lab, $session, $answer);

        if (! $res['ok']) {
            return redirect($lab->href)
                ->with('flag_error', $res['error']);
        }

        return redirect($lab->href)
            ->with('flag_success', __('academy.labs.flag_solved_flash'));
    }

    public function widgets(Request $request, WidgetRenderer $renderer): JsonResponse
    {
        $items = $request->json()->all();
        if (! is_array($items)) {
            $items = [];
        }

        $out = [];
        foreach ($items as $w) {
            if (! is_array($w)) {
                continue;
            }
            $wid = (string) ($w['widgetId'] ?? '');
            $labId = $w['additionalData']['widget-lab-id'] ?? null;
            $largeView = ($w['additionalData']['widget-large-view'] ?? '') === 'true';

            $out[] = [
                'WidgetId' => $wid,
                'Html' => $renderer->render($wid, is_string($labId) ? $labId : null, $largeView),
                'ScriptSrc' => '',
            ];
        }

        return response()->json($out)->header('Cache-Control', 'no-store');
    }

    public function sessionInfo(): JsonResponse
    {
        return response()->json(['status' => 'ok'])->header('Cache-Control', 'no-store');
    }

    public function resolvePage(Request $request): View|Response
    {
        $urlService = app(LabUrlService::class);
        if ($subdomainToken = $urlService->extractTokenFromHost((string) $request->getHost())) {
            $tail = ltrim($request->getPathInfo(), '/');

            return app(LabEnvironmentController::class)->handleByToken($request, $subdomainToken, $tail !== '' ? $tail : null);
        }

        $cleanPath = '/'.ltrim(rtrim($request->getPathInfo(), '/'), '/');
        if ($cleanPath === '//') {
            $cleanPath = '/';
        }

        // 1. Check Lab Detail Pages in MySQL
        $lab = Lab::with('category')->where('href', $cleanPath)->first();
        if ($lab && $lab->category) {
            return $this->renderLabDetail($lab, $lab->category);
        }

        // 2. Check /web-security/* Learning Material Views ONLY (corporate routes removed -> 404)
        $routes = config('academy_routes', []);
        $withoutIndex = preg_replace('/\/index\.html$/i', '', $cleanPath) ?: $cleanPath;
        $matchedView = $routes[$cleanPath]
            ?? $routes[$cleanPath.'/index.html']
            ?? $routes[$withoutIndex]
            ?? ($cleanPath === '/web-security-academy' ? ($routes['/web-security'] ?? null) : null);

        if ($matchedView && view()->exists($matchedView)) {
            $rendered = view($matchedView)->render();
            if (app()->getLocale() === 'id') {
                $rendered = PageLocalization::translateRenderedHtml($matchedView, $rendered);
            }
            $rendered = $this->sanitizeAcademyHtml($rendered);

            return response($rendered, 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        // 3. Dynamic Owner-created Category Topic Pages (/web-security/<custom-topic>)
        if (str_starts_with($cleanPath, '/web-security')) {
            $dynamicCategory = Category::with('labs')
                ->whereIn('topic_route', [$cleanPath, $withoutIndex])
                ->first();

            if ($dynamicCategory) {
                $user = Auth::user();
                $solvedMap = $user ? $user->solvedLabIdMap() : [];
                $relatedCves = CveArticle::published()
                    ->where('category_id', $dynamicCategory->id)
                    ->orderByDesc('is_hot')
                    ->orderByDesc('cvss_score')
                    ->limit(6)
                    ->get();

                return view('category-topic', [
                    'category' => $dynamicCategory,
                    'solvedMap' => $solvedMap,
                    'relatedCves' => $relatedCves,
                ]);
            }
        }

        abort(404);
    }

    private function renderLabDetail(Lab $lab, Category $category): View
    {
        $user = Auth::user();
        $solvedMap = $user ? $user->solvedLabIdMap() : [];
        $isSolved = isset($solvedMap[strtolower($lab->id)]);

        $rawDescriptionHtml = $lab->localizedDescriptionHtml();
        $cleanDescriptionHtml = preg_replace(
            '/<div class="component-solution expandable-container">[\s\S]*$/i',
            '',
            $rawDescriptionHtml
        ) ?? $rawDescriptionHtml;
        $cleanDescriptionHtml = $this->sanitizeAcademyHtml($cleanDescriptionHtml);

        $hintSections = [];
        $otherSections = [];
        $isIdLocale = app()->getLocale() === 'id';
        $rawSections = is_array($lab->sections) ? $lab->sections : [];
        $localizedSections = $lab->localizedSections();
        foreach ($localizedSections as $idx => $sec) {
            $origTitle = (string) ($rawSections[$idx]['title'] ?? ($sec['title'] ?? ''));
            if (preg_match('/community/i', $origTitle)) {
                continue;
            }
            $title = (string) ($sec['title'] ?? $origTitle);
            $bodyHtml = $this->normalizeSectionBody((string) ($sec['bodyHtml'] ?? ''));
            $displayTitle = $title;
            if ($isIdLocale && $displayTitle === $origTitle) {
                $displayTitle = match (true) {
                    preg_match('/^hint$/i', trim($origTitle)) === 1 => 'Petunjuk',
                    preg_match('/^tip$/i', trim($origTitle)) === 1 => 'Tips',
                    preg_match('/^passwords$/i', trim($origTitle)) === 1 => 'Daftar Kata Sandi',
                    preg_match('/^solution$/i', trim($origTitle)) === 1 => 'Solusi',
                    default => $title,
                };
            }
            if (preg_match('/\b(hint|tip)\b/i', $origTitle)) {
                $hintSections[] = [
                    'title' => $displayTitle,
                    'normalizedBodyHtml' => $bodyHtml,
                ];
            } else {
                $otherSections[] = [
                    'title' => $displayTitle,
                    'iconClass' => 'icon-bulb',
                    'normalizedBodyHtml' => $bodyHtml,
                ];
            }
        }

        $topicView = 'partials.topic-navs.'.$category->id;
        $topicAsideHtml = view()->exists($topicView) ? view($topicView)->render() : '';
        if ($topicAsideHtml !== '' && app()->getLocale() === 'id') {
            $topicAsideHtml = PageLocalization::translateTopicNavHtml($category->id, $topicAsideHtml);
            $topicAsideHtml = str_replace(
                'Back to all topics',
                e(__('academy.labs.back_to_topics')),
                $topicAsideHtml
            );
        }
        if ($topicAsideHtml !== '') {
            $topicAsideHtml = $this->sanitizeAcademyHtml($topicAsideHtml);
        }

        $pathSegments = array_values(array_filter(explode('/', $lab->href)));
        $breadcrumbs = [
            ['href' => '/web-security', 'name' => __('academy.labs.breadcrumb_academy')],
            ['href' => $category->topic_route, 'name' => $category->localizedTitle()],
        ];
        if (count($pathSegments) >= 4) {
            $subSlug = $pathSegments[2];
            $words = explode('-', $subSlug);
            $words[0] = ucfirst($words[0]);
            $breadcrumbs[] = [
                'href' => '/'.implode('/', array_slice($pathSegments, 0, 3)),
                'name' => implode(' ', $words),
            ];
        }
        $breadcrumbs[] = ['href' => $lab->href, 'name' => __('academy.labs.breadcrumb_lab')];

        $relatedCves = CveArticle::published()
            ->where(function ($q) use ($lab, $category) {
                $q->where('lab_id', $lab->id)
                    ->orWhere('category_id', $category->id);
            })
            ->orderByDesc('is_hot')
            ->orderByDesc('cvss_score')
            ->limit(4)
            ->get();

        $activeSession = $user
            ? LabSession::where('user_id', $user->id)->where('lab_id', strtolower($lab->id))->first()
            : null;
        $urlService = app(LabUrlService::class);
        $hasValidActiveSession = $activeSession && ! empty($activeSession->instance_token) && ! $activeSession->isExpired();
        $instanceUrl = $hasValidActiveSession
            ? $urlService->launchRedirectTarget($activeSession)
            : null;
        $absoluteInstanceUrl = $hasValidActiveSession
            ? $urlService->absoluteBaseUrl($activeSession, request())
            : null;
        $archetype = app(LabArchetypeResolver::class)->meta($lab);
        $nextLab = $lab->nextInCategory();

        $enDescSource = (string) ($lab->description_html ?? '');
        $providedCredentials = [];
        foreach (['wiener:peter', 'carlos:montoya', 'administrator:admin'] as $credPair) {
            if (stripos($enDescSource, $credPair) !== false) {
                $providedCredentials[] = $credPair;
            }
        }

        $hasAuthWordlists = stripos($enDescSource, 'auth-lab-usernames') !== false
            || stripos($enDescSource, 'auth-lab-passwords') !== false;
        $candidateUsernamesText = '';
        $candidatePasswordsText = '';
        if ($hasAuthWordlists) {
            $uFile = resource_path('views/pages/web-security__authentication__auth-lab-usernames.blade.php');
            if (is_file($uFile) && preg_match('/<code class="code-scrollable">([\s\S]*?)<\/code>/i', (string) file_get_contents($uFile), $um)) {
                $candidateUsernamesText = trim($um[1]);
            }
            $pFile = resource_path('views/pages/web-security__authentication__auth-lab-passwords.blade.php');
            if (is_file($pFile) && preg_match('/<code class="code-scrollable">([\s\S]*?)<\/code>/i', (string) file_get_contents($pFile), $pm)) {
                $candidatePasswordsText = trim($pm[1]);
            } else {
                $candidatePasswordsText = implode("\n", LabSession::CANDIDATE_PASSWORDS);
            }
        }

        return view('lab-detail', [
            'lab' => $lab,
            'category' => $category,
            'isSolved' => $isSolved,
            'activeSession' => $activeSession,
            'instanceUrl' => $instanceUrl,
            'absoluteInstanceUrl' => $absoluteInstanceUrl,
            'providedCredentials' => $providedCredentials,
            'hasAuthWordlists' => $hasAuthWordlists,
            'candidateUsernamesText' => $candidateUsernamesText,
            'candidatePasswordsText' => $candidatePasswordsText,
            'archetype' => $archetype,
            'nextLab' => $nextLab,
            'cleanDescriptionHtml' => $cleanDescriptionHtml,
            'hintSections' => $hintSections,
            'otherSections' => $otherSections,
            'topicAsideHtml' => $topicAsideHtml,
            'breadcrumbs' => $breadcrumbs,
            'relatedCves' => $relatedCves,
        ]);
    }

    private function normalizeSectionBody(string $bodyHtml): string
    {
        $trimmed = trim($bodyHtml);
        $trimmed = preg_replace('/<iframe(?![^>]*\bloading=)/i', '<iframe loading="lazy"', $trimmed) ?? $trimmed;
        $trimmed = $this->sanitizeAcademyHtml($trimmed);
        if (str_starts_with($trimmed, '<div class="content">')) {
            return $trimmed;
        }

        return '<div class="content">'.$trimmed.'</div>';
    }

    private function sanitizeAcademyHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $brand = (string) (config('app.name') ?: 'SecDevLab');

        // 1. Rewrite legacy account href & external portswigger.net/web-security links to local routes, and clean YouTube embed origin
        $html = str_replace('origin=https://portswigger.net&amp;', '', $html);
        $html = str_replace('origin=https://portswigger.net&', '', $html);
        $html = preg_replace(
            '/\bhref=(["\'])\/users\/your-account\1/i',
            'href=$1/users/youraccount/personaldetails$1',
            $html
        ) ?? $html;

        $html = preg_replace(
            '/\bhref=(["\'])https?:\/\/(?:www\.)?portswigger\.net(\/web-security\/(?!certification)[^"\']*)\1/i',
            'href=$1$2$1',
            $html
        ) ?? $html;

        // 2. Unwrap dead internal links (/burp/*, /bappstore/*, /research/*, /blog/*, /certificate*, /web-security/certification*)
        //    and external commercial/sandbox portswigger(.net|-labs.net) links to plain inner HTML (preserving github.com/PortSwigger/*)
        $html = preg_replace_callback(
            '/<a\b[^>]*\bhref=["\'](?:\/(?:burp|bappstore|research|blog|certificate)(?:[\/#?][^"\']*)?|\/web-security\/certification(?:[\/#?][^"\']*)?|https?:\/\/(?:[a-z0-9-]+\.)*portswigger(?:-labs)?\.net(?:[\/#?][^"\']*)?)["\'][^>]*>([\s\S]*?)<\/a>/i',
            static fn (array $m): string => $m[1],
            $html
        ) ?? $html;

        // 2b. Ensure any lab launch anchor opens in a new tab
        if (stripos($html, '/academy/labs/launch/') !== false || stripos($html, '/mystery-lab-challenge/launch') !== false) {
            $html = preg_replace_callback(
                '/<a\b(?![^>]*\btarget=)([^>]*\bhref=["\']\/(?:academy\/labs\/launch\/|web-security\/mystery-lab-challenge\/launch)[^"\']*["\'][^>]*)>/i',
                static fn (array $m): string => '<a'.$m[1].' target="_blank" rel="noopener">',
                $html
            ) ?? $html;
        }

        // 3. Clean <title> legacy "Web Security Academy" / "Akademi Keamanan Web" segments
        if (stripos($html, '<title>') !== false) {
            $html = preg_replace_callback(
                '/<title>([\s\S]*?)<\/title>/i',
                static function (array $m) use ($brand): string {
                    $rawTitle = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $parts = array_map('trim', explode('|', $rawTitle));
                    $cleaned = [];
                    $seen = [];
                    foreach ($parts as $part) {
                        if ($part === '') {
                            continue;
                        }
                        if (preg_match('/^(?:Web Security Academy|Akademi Keamanan Web)$/i', $part) === 1) {
                            continue;
                        }
                        $part = preg_replace('/\b(?:Web Security Academy|Akademi Keamanan Web)\b/iu', $brand, $part) ?? $part;
                        $key = mb_strtolower($part);
                        if (! isset($seen[$key])) {
                            $seen[$key] = true;
                            $cleaned[] = $part;
                        }
                    }
                    if ($cleaned === []) {
                        $cleaned[] = $brand;
                    } elseif (! isset($seen[mb_strtolower($brand)])) {
                        $cleaned[] = $brand;
                    }

                    return '<title>'.e(implode(' | ', $cleaned)).'</title>';
                },
                $html
            ) ?? $html;
        }

        // 4. Clean breadcrumb <span itemprop="name">Web Security Academy</span> -> SecDevLab
        if (stripos($html, 'itemprop=') !== false) {
            $html = preg_replace(
                '/(<span\b[^>]*\bitemprop=["\']name["\'][^>]*>)\s*(?:Web Security Academy|Akademi Keamanan Web)\s*(<\/span>)/iu',
                '$1'.e($brand).'$2',
                $html
            ) ?? $html;
        }

        return $html;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function computeLeaderboard(?string $categoryId = null)
    {
        $users = User::all(['id', 'name', 'role', 'created_at']);
        $sessionsQuery = LabSession::with('lab:id,category_id,difficulty')
            ->where('solved', true);

        if ($categoryId) {
            $sessionsQuery->whereHas('lab', static fn ($q) => $q->where('category_id', $categoryId));
        }

        $sessionsByUser = $sessionsQuery->get()->groupBy('user_id');

        $rows = [];
        foreach ($users as $u) {
            $userSessions = $sessionsByUser->get($u->id, collect());
            $app = 0;
            $prac = 0;
            $exp = 0;
            $lastSolve = null;

            foreach ($userSessions as $s) {
                $diff = $s->lab?->difficulty ?? 'APPRENTICE';
                if ($diff === 'EXPERT') {
                    $exp++;
                } elseif ($diff === 'PRACTITIONER') {
                    $prac++;
                } else {
                    $app++;
                }
                if ($s->solved_at && ($lastSolve === null || $s->solved_at->gt($lastSolve))) {
                    $lastSolve = $s->solved_at;
                }
            }

            $points = ($app * User::DIFFICULTY_POINTS['APPRENTICE'])
                + ($prac * User::DIFFICULTY_POINTS['PRACTITIONER'])
                + ($exp * User::DIFFICULTY_POINTS['EXPERT']);

            $rows[] = [
                'user_id' => $u->id,
                'name' => $u->name,
                'role' => $u->role,
                'solved_total' => $app + $prac + $exp,
                'apprentice' => $app,
                'practitioner' => $prac,
                'expert' => $exp,
                'points' => $points,
                'last_solved_at' => $lastSolve,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($b['points'] !== $a['points']) {
                return $b['points'] <=> $a['points'];
            }
            if ($b['solved_total'] !== $a['solved_total']) {
                return $b['solved_total'] <=> $a['solved_total'];
            }
            if ($a['last_solved_at'] && $b['last_solved_at']) {
                return $a['last_solved_at']->timestamp <=> $b['last_solved_at']->timestamp;
            }
            if ($a['last_solved_at'] !== null) {
                return -1;
            }
            if ($b['last_solved_at'] !== null) {
                return 1;
            }

            return strcmp($a['name'], $b['name']);
        });

        foreach ($rows as $idx => &$row) {
            $row['rank'] = $idx + 1;
        }
        unset($row);

        return collect($rows);
    }
}
