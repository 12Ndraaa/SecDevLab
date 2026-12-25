<?php

namespace App\Services;

use App\Models\Lab;
use App\Models\LabSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class LabTriggerService
{
    /** Coupon codes each lab really hands out, by lab slug. */
    private const LAB_COUPONS = [
        'lab-logic-flaws-flawed-enforcement-of-business-rules' => ['NEWCUST5', 'SIGNUP30'],
        'lab-logic-flaws-infinite-money' => ['SIGNUP30'],
        'lab-race-conditions-limit-overrun' => ['PROMO20'],
    ];

    /** An account path that the cache takes for a static file: static extension or encoded traversal. */
    private const CACHE_DECEPTION_PATTERN = '~/my-account[/;?%#][^\s"\'<>]*(?:\.(?:js|css|jpg|png|ico|svg|webp|woff2?)\b|%2e%2e|\.\.%2f|\.\./)|\.\.(?:/|%2f)my-account~i';

    private const GENERIC_IGNORED_TOKENS = [
        'wiener:peter',
        'your-lab-id',
        'your-exploit-server-id',
        'administrator',
        'carlos',
        'wiener',
        'session',
        'trackingid',
        'productid',
        'storeid',
        'postid',
        'filename',
        'search',
        'comment',
        'message',
        'product',
        'quantity',
        'origin',
        'callback',
        'config',
        'select',
        'orderby',
        'window',
        'iframe',
        'isadmin',
        'getuser',
        'csrfkey',
        'redirect_uri',
        'returnpath',
        'stay-logged-in',
        'mfa-code',
        'current-password',
        'example.com',
        'test@example.com',
        '@ginandjuice.shop',
        'https://',
        'http://127.0.0.1/',
        'localhost',
        'host: localhost',
        '/admin',
        '/admin/delete',
        '/my-account',
        '/login',
        '/cart',
        '/resources',
        '/resources/',
        '/robots.txt',
        '/exploit',
        '/accountdetails',
        '/backup',
        'get /my-account',
        'get /admin',
        'get /cart',
        'get /resources',
        'get /me',
        'post /login',
        'post /login2',
        'post /cart',
        'post /cart/checkout',
        'post /forgot-password',
        'get /forgot-password',
        'post /product/stock',
        'post /my-account/avatar',
        'post /my-account/change-email',
        'post /my-account/change-address',
        'post /my-account/change-password',
        'content-type',
        'content-length',
        'content-disposition',
        'user-agent',
        'connection',
        'keep-alive',
        'set-cookie',
        'access-control-allow-origin',
        'access-control-allow-credentials',
        '404 not found',
        '200 ok',
        'welcome back',
        '0 units',
        'img src',
        'ctrl-u',
        'alt+shift+x',
        'ctrl+alt+x',
        'x-cache: miss',
        'x-cache: hit',
        'x-cache',
        'invalid username',
        'invalid username or password',
        'invalid username and password',
        'product_info',
        '1.txt',
        'morale.txt',
        'exploit.php',
        'secret1',
        'stockcheck',
        'stockapi',
        'utm_content',
        'blog-post-author-display',
        'unrecognized method gpost',
    ];

    /**
     * Evaluate lab triggers strictly by lab category, profile features, per-session secrets, and valid payloads.
     * Legacy shortcuts (?solve=1) and static hardcoded global secrets have been removed.
     *
     * @param  array<string, string>  $params
     * @param  array<string, string>  $requestHeaders
     * @return array<string, mixed>
     */
    public function evaluate(
        Lab $lab,
        string $subRoute,
        array $params,
        string $rawBody,
        string $cookieHeader,
        LabSession $session,
        array $requestHeaders = []
    ): array {
        $cid = $lab->category_id;
        $profile = is_array($lab->profile) ? $lab->profile : [];

        $carlosSecret = $session->secret('carlos_secret');
        $fileSecret = $session->secret('file_secret');
        $adminPassword = $session->secret('admin_password');
        $carlosPassword = $session->secret('carlos_password');
        $carlosApiKey = $session->secret('carlos_api_key');
        $awsSecret = $session->secret('aws_secret');
        $hostname = $session->secret('hostname');
        $forgotToken = $session->secret('forgot_password_token');
        $frameworkVersion = $session->secret('framework_version', 'Apache Struts 2 2.3.31');

        $categoryParam = $params['category'] ?? 'All';
        $searchParam = $params['search'] ?? '';
        $storeIdParam = $params['storeId'] ?? '';
        $productIdParam = $params['productId'] ?? '';
        $actionParam = $params['action'] ?? '';
        $formActionParam = strtoupper((string) ($params['formAction'] ?? ''));
        $userParam = $params['username'] ?? '';
        $passParam = $params['password'] ?? '';
        $emailParam = $params['email'] ?? '';
        $filenameParam = $params['filename'] ?? '';
        $answerParam = $params['answer'] ?? '';
        $responseBodyParam = (string) ($params['responseBody'] ?? '');
        $responseHeadParam = (string) ($params['responseHead'] ?? '');
        $couponParam = strtoupper(trim((string) ($params['coupon'] ?? '')));
        $priceParam = $params['price'] ?? '';
        $quantityParam = $params['quantity'] ?? '';

        $httpMethod = strtoupper((string) ($requestHeaders['X-Http-Method'] ?? 'GET'));

        $solutionTokens = is_array($profile['solutionPayloads'] ?? null) ? $profile['solutionPayloads'] : [];

        // On exploit-server, do not evaluate benign STORE / ACCESS_LOG requests or empty payloads
        $isExploitServerReq = in_array($subRoute, ['exploit-server', 'exploit'], true)
            || (($params['view'] ?? '') === 'exploit-server');
        $exploitServerAllowed = ! empty($profile['hasExploitServer']);
        $exploitHasPayload = trim($responseBodyParam) !== '';
        $exploitDelivering = $isExploitServerReq
            && $exploitServerAllowed
            && $exploitHasPayload
            && ($formActionParam === 'DELIVER_TO_VICTIM' || $formActionParam === '');

        if ($isExploitServerReq && ! $exploitDelivering) {
            return $this->buildResult(
                $solutionTokens,
                $session,
                ['exploitMissingPayload' => ($formActionParam === 'DELIVER_TO_VICTIM' || $formActionParam === 'STORE') && ! $exploitHasPayload]
            );
        }

        if ($subRoute === 'submit-solution') {
            $flagSubmission = $this->submitFlag($lab, $session, $answerParam !== '' ? $answerParam : $rawBody);

            return $this->buildResult(
                $solutionTokens,
                $session,
                ['flagSubmissionError' => $flagSubmission['error']]
            );
        }

        $evalParams = $params;
        unset($evalParams['solve'], $evalParams['reset'], $evalParams['mystery'], $evalParams['reveal'], $evalParams['ui_theme']);
        $cleanCookieHeader = $this->extractLabCookies($cookieHeader, $session);
        $headerSignals = $this->extractHeaderSignals($requestHeaders);
        $allParamsText = implode(' ', array_merge(array_values($evalParams), [$rawBody, $cleanCookieHeader, $headerSignals]));

        $allowSqliLoginBypass = $cid === 'sql-injection'
            && $lab->href === '/web-security/sql-injection/lab-login-bypass';
        $isXmlFilterSqliLab = $cid === 'sql-injection'
            && $lab->href === '/web-security/sql-injection/lab-sql-injection-with-filter-bypass-via-xml-encoding';

        $rawStockInput = $storeIdParam.' '.$rawBody;
        $hasXmlEntityEncoding = (bool) preg_match('/(&#x[0-9a-f]+;|&#\d+;|<@[a-z0-9_]+>)/i', $rawStockInput);
        $decodedStockInput = preg_replace('/<\/?@[a-z0-9_]+>/i', '', html_entity_decode($rawStockInput, ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8')) ?? $rawStockInput;

        $sqliWafBlocked = $isXmlFilterSqliLab
            && ($subRoute === 'product' || $storeIdParam !== '' || str_contains($rawBody, '<storeId'))
            && ! $hasXmlEntityEncoding
            && (bool) preg_match('/\b(union\s+select|select\s+.*from)\b/i', $rawStockInput);

        $sqliProbeText = $categoryParam.' '.$searchParam.' '.$cleanCookieHeader.' '.($sqliWafBlocked ? '' : $decodedStockInput)
            .($allowSqliLoginBypass ? ' '.$userParam : '');

        $rawSqli = ! $sqliWafBlocked && (bool) preg_match(
            "/('|union\s+select|or\s+1\s*=\s*1|--|v\\\$version|information_schema|pg_sleep|dbms_pipe)/i",
            $sqliProbeText
        );
        $rawNosql = (bool) preg_match(
            '/(\$ne|\$gt|\$gte|\$lt|\$lte|\$where|\$regex|\$in|\'\s*\|\|\s*1|"\s*\|\|\s*1|this\.password)/i',
            $categoryParam.' '.$searchParam.' '.$userParam.' '.$passParam.' '.$rawBody
        );
        $unionTriggered = ! $sqliWafBlocked && (bool) preg_match('/union\s+select/i', $categoryParam.' '.$searchParam.' '.$decodedStockInput);
        $rawXss = (bool) preg_match('/(<script|onerror\s*=|onload\s*=|onfocus\s*=|onmouseover\s*=|alert\s*\(|confirm\s*\(|prompt\s*\(|print\s*\(|javascript:)/i', $allParamsText);
        $rawSsti = (bool) preg_match('/(\{\{[\s\S]*?\}\}|\$\{[\s\S]*?\}|<%[\s\S]*?%>|#\{[\s\S]*?\})/i', $allParamsText);
        $rawPathTrav = (bool) preg_match('/(\.\.\/|\.\.\\\\|\/etc\/passwd|\/home\/carlos)/i', $filenameParam.' '.$allParamsText);
        $rawCmd = (bool) preg_match('/(\||;|`|\$\()\s*(whoami|id|uname|cat\s+|nslookup|curl|wget|sleep|ping|rm\s+)/i', $storeIdParam.' '.$allParamsText);
        $rawSsrfOrXxe = (bool) preg_match('/(169\.254\.169\.254|localhost|127\.0\.0\.1|127\.1\b|0177\.0+|2130706433|0x7f000001|\[::1\]|192\.168\.0\.|oastify\.com|burpcollaborator\.net|interact\.sh|<!ENTITY|<!DOCTYPE|SYSTEM\s+["\']file:|xi:include)/i', $storeIdParam.' '.$allParamsText);
        $rawDom = (bool) preg_match('/(postMessage|location\.search|location\.hash|innerHTML|document\.write|document\.domain|eval\(|<iframe|<svg)/i', $allParamsText);
        $rawClickjack = (bool) preg_match('/<iframe\b[\s\S]*?(opacity|style|position|z-index)|(opacity|position\s*:|z-index)[\s\S]*?<iframe\b/i', $responseBodyParam.' '.$allParamsText);
        $rawCors = (bool) preg_match('/(XMLHttpRequest|fetch\(|withCredentials|Access-Control-Allow-Origin|Origin:\s*null|Origin:\s*https?:\/\/)/i', $responseBodyParam.' '.$headerSignals.' '.($params['probeOrigin'] ?? ''));
        $rawProto = (bool) preg_match('/(__proto__|constructor\.prototype|constructor\[|\[\s*"__proto__"\s*\])/i', $allParamsText);
        $probeHostParam = trim((string) ($params['probeHost'] ?? ''));
        $foreignProbeHost = $this->isForeignHost($probeHostParam);
        $rawCachePoison = $foreignProbeHost
            || (bool) preg_match('/(X-Forwarded-Host|X-Host|X-Forwarded-Scheme|X-Original-URL|X-Rewrite-URL)/i', $responseHeadParam.' '.$responseBodyParam.' '.$headerSignals.' '.$allParamsText);
        $rawHostHeader = ! empty($profile['hasAdminPanel'])
            ? $this->hasLocalHostHeader($requestHeaders, $probeHostParam, $session)
            : $foreignProbeHost || (bool) preg_match('/(X-Forwarded-Host|X-Host|Host:\s*[^\s]+|arbitraryport|exploit-server)/i', $responseHeadParam.' '.$responseBodyParam.' '.$headerSignals.' '.$allParamsText);
        $rawSmuggling = (bool) preg_match('/(Transfer-Encoding\s*:|Content-Length\s*:|chunked|0\r\n\r\n|SMUGGLED|CL\.TE|TE\.CL|(?:GET|POST|GPOST)\s+\/\S*\s+HTTP\/1\.[01])/i', $headerSignals.' '.$allParamsText);
        $rawGraphql = (bool) preg_match('/(__schema|__type|introspection|postPassword|getBlogPost|mutation\b[\s\S]*?(delete|login|change|update)|getUser\b[\s\S]*?(carlos|password|admin|id))/i', $allParamsText);
        $rawJwt = $this->detectJwtExploit($allParamsText);
        $rawOauth = $this->detectOauthExploit($params, $allParamsText);
        $rawDeser = (bool) preg_match('/(O:\d+:|a:\d+:\{|phar:\/\/|rO0AB|BAh[A-Za-z0-9+\/=]{6,}|Gem::|Marshal\.|morale\.txt|java\.lang\.Runtime|__destruct|__wakeup|unserialize)/i', $allParamsText);
        $labSlug = basename($lab->href);
        $infoDiscText = $subRoute.' '.$allParamsText;
        $rawInfoDisc = match ($labSlug) {
            'lab-infoleak-in-error-messages' => $productIdParam !== '' && ! ctype_digit((string) $productIdParam),
            'lab-infoleak-on-debug-page' => (bool) preg_match('/\bphpinfo\b|cgi-bin|\bdebug\b/i', $infoDiscText),
            'lab-infoleak-via-backup-files' => (bool) preg_match('/\bbackup\b/i', $infoDiscText),
            'lab-infoleak-in-version-control-history' => false, // solved by the admin login below
            'lab-infoleak-authentication-bypass' => ($requestHeaders['X-Custom-IP-Authorization'] ?? ($params['X-Custom-IP-Authorization'] ?? '')) === '127.0.0.1',
            default => (bool) preg_match('/(\bphpinfo\b|\/cgi-bin|\.git\b|\/backup\b|\/debug\b|\bdebug=|TRACE\s+\/|\/actuator\b|\.env\b|SECRET_KEY|X-Custom-IP-Authorization)/i', $infoDiscText),
        };
        $rawCacheDecep = $this->isCacheDeceptionPath($allParamsText);
        $rawApiExploit = (bool) preg_match('/(chosen_discount|\/api\/user\/carlos|\/api\/admin|PATCH\s+|OPTIONS\s+|DELETE\s+|roleid|isAdmin|price\s*=|\.\.%2f|reset_token|administrator%23|administrator%26|&field=)/i', $allParamsText);
        $coupon = $this->applyCoupon($labSlug, $couponParam, $session);
        $rawCartExploit = ($subRoute === 'cart' || ($params['view'] ?? '') === 'cart') && (
            $coupon['exploited']
            || ($priceParam !== '' && is_numeric($priceParam) && (float) $priceParam < 100.0)
            || ($quantityParam !== '' && is_numeric($quantityParam) && ((int) $quantityParam < 0 || ($labSlug === 'lab-logic-flaws-low-level' && (int) $quantityParam >= 99)))
            || (($params['order-confirmation'] ?? '') === 'true')
            || ($labSlug === 'lab-race-conditions-multi-endpoint' && $httpMethod === 'POST' && (
                ($params['subAction'] ?? '') === 'checkout'
                    ? $this->raced($session, 'checkout', 'cart')
                    : $this->raced($session, 'cart', 'checkout')
            ))
        );

        $adminPanelAllowed = $this->labSupportsAdminPanel($lab);

        $origUrlHeader = trim((string) ($requestHeaders['X-Original-URL'] ?? ($requestHeaders['X-Rewrite-URL'] ?? '')));
        $viaOriginalUrlAdmin = $origUrlHeader !== '' && (bool) preg_match('#^/(?:admin|administrator-panel)(?:/|$)#i', $origUrlHeader);
        $viaOriginalUrlDelete = $origUrlHeader !== '' && (bool) preg_match('#^/(?:admin|administrator-panel)/delete\b#i', $origUrlHeader);

        $unpredictableAdminRoute = $session->unpredictableAdminSubRoute();
        $isAdminRoute = in_array($subRoute, ['admin', 'administrator-panel', $unpredictableAdminRoute], true)
            || (($params['view'] ?? '') === 'admin')
            || $viaOriginalUrlAdmin;

        $userLower = strtolower($userParam);
        $is2faLab = $this->isTwoFactorLab($lab);
        $passwordStepDoneAsCarlos = $session->logged_in_user === 'carlos';
        // shortcut: any 4-digit code passes, so the brute force needs no 10,000 requests; check a per-session code to make it strict
        $auth2faBypass = $is2faLab
            && $subRoute === 'login2'
            && (bool) preg_match('/^\d{4}$/', (string) ($params['mfa-code'] ?? ''))
            && (stripos($cleanCookieHeader, 'verify=carlos') !== false || ($labSlug === 'lab-2fa-bypass-using-a-brute-force-attack' && $passwordStepDoneAsCarlos));
        $auth2faSkipped = $labSlug === 'lab-2fa-simple-bypass' && $subRoute === 'my-account' && $passwordStepDoneAsCarlos;
        $authStayLoggedIn = $this->isValidStayLoggedIn($cleanCookieHeader, $carlosPassword, $adminPassword, $session);
        $authPasswordResetChange = ($subRoute === 'my-account' && ($params['subAction'] ?? '') === 'change-password')
            && in_array($userLower, ['carlos', 'administrator'], true)
            && (
                ($userLower === 'carlos' && (($params['current-password'] ?? '') === $carlosPassword || ($params['new-password-1'] ?? '') !== ($params['new-password-2'] ?? '')))
                || ($userLower === 'administrator' && ($params['new-password-1'] ?? '') !== '')
            );

        $validAdminLogin = (
            ($subRoute === 'login' || $subRoute === 'my-account' || $userParam !== '') && (
                ($userLower === 'administrator' && ($passParam === $adminPassword || ($allowSqliLoginBypass && (bool) preg_match("/'|--/", $userParam))))
                || ($allowSqliLoginBypass && str_starts_with($userLower, 'administrator') && (bool) preg_match("/'|--/", $userParam))
                || ($cid === 'nosql-injection' && $rawNosql && ($userLower === 'administrator' || str_contains($userLower, '$')))
            )
        ) || $authStayLoggedIn === 'administrator'
          || ($cid === 'business-logic-vulnerabilities' && (($subRoute === 'role-selector' && strtolower((string) ($params['role'] ?? '')) === 'admin') || ($authPasswordResetChange && $userLower === 'administrator')));

        $validCarlosLogin = (
            $userLower === 'carlos' && (
                $passParam === $carlosPassword
                || ($is2faLab && $passParam === 'montoya')
                || ($allowSqliLoginBypass && (bool) preg_match("/'|--/", $userParam))
                || ($cid === 'nosql-injection' && $rawNosql)
            )
        ) || (($params['temp-forgot-password-token'] ?? '') === $forgotToken && $userLower === 'carlos')
          || ($labSlug === 'lab-password-reset-broken-logic' && isset($params['temp-forgot-password-token']) && $userLower === 'carlos')
          || $auth2faBypass
          || $authStayLoggedIn === 'carlos'
          || ($cid === 'authentication' && $authPasswordResetChange && $userLower === 'carlos');

        $validUserLogin = ($userLower === 'wiener' && $passParam === 'peter');

        $idorIdLower = strtolower(trim((string) ($params['id'] ?? '')));
        $accessControlIdorExfil = $cid === 'access-control-vulnerabilities'
            && ($idorIdLower === 'carlos' || ($idorIdLower !== '' && $idorIdLower !== 'wiener' && $idorIdLower !== 'administrator' && ! empty($profile['requiresSubmitAfterExfil'])));

        $refererHeader = (string) ($requestHeaders['Referer'] ?? '');
        $roleIdEscalated = ($params['roleid'] ?? '') === '2'
            || (bool) preg_match('/("roleid"\s*:\s*2|\broleid=2\b)/i', $rawBody.' '.$allParamsText);

        $adminRolesAllowed = false;
        if ($cid === 'access-control-vulnerabilities' && ($subRoute === 'admin-roles' || strtolower($actionParam) === 'upgrade')) {
            if ($session->logged_in_user === 'administrator' || $validAdminLogin) {
                $adminRolesAllowed = true;
            } elseif (str_contains($lab->href, 'referer-based')) {
                $adminRolesAllowed = stripos($refererHeader, '/admin') !== false;
            } elseif (str_contains($lab->href, 'multi-step-process')) {
                $adminRolesAllowed = strtolower((string) ($params['confirmed'] ?? '')) === 'true';
            } elseif (str_contains($lab->href, 'method-based')) {
                $adminRolesAllowed = $httpMethod === 'GET';
            } else {
                $adminRolesAllowed = true;
            }
        }
        $accessControlRoleUpgrade = $cid === 'access-control-vulnerabilities' && ($roleIdEscalated || $adminRolesAllowed);

        $dirty = false;
        if ($validAdminLogin && $session->logged_in_user !== 'administrator') {
            $session->logged_in_user = 'administrator';
            $dirty = true;
        } elseif ($validCarlosLogin && $session->logged_in_user !== 'carlos') {
            $session->logged_in_user = 'carlos';
            $dirty = true;
        } elseif ($validUserLogin && $session->logged_in_user !== 'wiener') {
            $session->logged_in_user = 'wiener';
            $dirty = true;
        }

        // Persist admin unlock in workbench_state when prerequisite exploit is performed via UI or HTTP
        $shouldUnlockAdmin = $validAdminLogin
            || $accessControlRoleUpgrade
            || ($cid === 'access-control-vulnerabilities' && str_contains($lab->href, 'role-controlled-by-request-parameter') && (stripos($cleanCookieHeader, 'Admin=true') !== false || strtolower((string) ($params['Admin'] ?? '')) === 'true'))
            || ($cid === 'access-control-vulnerabilities' && str_contains($lab->href, 'url-based-access-control') && $viaOriginalUrlAdmin)
            || ($cid === 'jwt' && $rawJwt)
            || ($cid === 'http-host-header-attacks' && $this->hasLocalHostHeader($requestHeaders, $probeHostParam, $session))
            || ($cid === 'information-disclosure' && trim((string) ($requestHeaders['X-Custom-IP-Authorization'] ?? ($params['X-Custom-IP-Authorization'] ?? ''))) === '127.0.0.1')
            || ($cid === 'server-side-request-forgery-ssrf' && $rawSsrfOrXxe)
            || ($cid === 'xml-external-entity-xxe-injection' && $rawSsrfOrXxe)
            || ($cid === 'http-request-smuggling' && $rawSmuggling && stripos($allParamsText, '/admin') !== false)
            || ($cid === 'insecure-deserialization' && $rawDeser)
            || ($cid === 'prototype-pollution' && $rawProto)
            || ($cid === 'oauth-authentication' && $rawOauth)
            || ($cid === 'api-testing' && $rawApiExploit);

        if ($shouldUnlockAdmin && ! $session->isAdminUnlocked()) {
            $wb = is_array($session->workbench_state) ? $session->workbench_state : [];
            $wb['_admin_unlocked'] = true;
            $session->workbench_state = $wb;
            $dirty = true;
        }

        $adminGate = $this->authorizeAdminAccess($lab, $subRoute, $params, $rawBody, $cookieHeader, $session, $requestHeaders);
        $adminDeleteCarlos = $adminPanelAllowed && $isAdminRoute && $adminGate['allowed'] && (
            (($actionParam === 'delete' || $viaOriginalUrlDelete) && strtolower($userParam) === 'carlos')
            || (bool) preg_match('/username=carlos/i', $allParamsText)
        );

        $isUploadLab = $cid === 'file-upload-vulnerabilities';
        $uploadWebshellTriggered = $isUploadLab && ($subRoute === 'my-account' || $filenameParam !== '') &&
            (bool) preg_match('/\.(php|jsp|asp|aspx|shtml|py|pl|cgi|svg)(\b|%00|\.)/i', $filenameParam.' '.$rawBody);

        $emailChanged = $actionParam === 'change-email' && str_contains($emailParam, '@') && $emailParam !== 'wiener@normal-user.net';
        $emailUpdateTriggered = match ($cid) {
            'cross-site-request-forgery-csrf' => $exploitDelivering && (bool) preg_match('/change-email|<form[\s\S]*?email/i', $responseBodyParam),
            'business-logic-vulnerabilities' => $emailChanged && (bool) preg_match('/dontwannacry\.com|ginandjuice\.shop/i', $emailParam),
            'race-conditions' => ($emailChanged && $this->raced($session, 'email', 'email'))
                || ($labSlug === 'lab-race-conditions-exploiting-time-sensitive-vulnerabilities' && $subRoute === 'forgot-password' && $httpMethod === 'POST' && $this->raced($session, 'forgot', 'forgot')),
            default => $emailChanged,
        };

        $submitSolutionAllowed = ! empty($profile['hasSubmitSolution']) || ! empty($profile['requiresSubmitAfterExfil']);
        $submittedText = trim($answerParam.' '.$rawBody);
        $sessionSecretCandidates = array_filter([
            $carlosSecret,
            $fileSecret,
            $adminPassword,
            $carlosApiKey,
            $awsSecret,
            $hostname,
            $cid === 'information-disclosure' ? $frameworkVersion : '',
            $cid === 'information-disclosure' ? '2.3.31' : '',
        ], static fn (string $v): bool => $v !== '');
        $matchesPerSessionSecret = false;
        if ($submittedText !== '') {
            foreach ($sessionSecretCandidates as $candidate) {
                if (str_contains($submittedText, $candidate)) {
                    $matchesPerSessionSecret = true;
                    break;
                }
            }
        }
        $validSecretSubmitted = $submitSolutionAllowed
            && ($subRoute === 'submit-solution' || $answerParam !== '')
            && $matchesPerSessionSecret;

        $isSqliLab = in_array($cid, ['sql-injection', 'nosql-injection', 'api-testing', 'graphql-api-vulnerabilities', 'essential-skills'], true);
        $isXssLab = $cid === 'cross-site-scripting';
        $isSstiLab = $cid === 'server-side-template-injection';
        $isCmdLab = $cid === 'os-command-injection';
        $isSsrfOrXxeLab = in_array($cid, ['server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection'], true);
        $isPathTravLab = $cid === 'path-traversal';

        $sqliTriggered = $isSqliLab && ($rawSqli || ($cid === 'nosql-injection' && $rawNosql));
        $xssTriggered = ($isXssLab || in_array($cid, ['dom-based-vulnerabilities', 'prototype-pollution', 'web-cache-poisoning', 'http-host-header-attacks', 'http-request-smuggling', 'websockets', 'web-llm-attacks', 'essential-skills'], true)) && $rawXss;
        $sstiTriggered = $isSstiLab && $rawSsti;
        $cmdTriggered = $isCmdLab && $rawCmd;
        $ssrfOrXxeTriggered = $isSsrfOrXxeLab && $rawSsrfOrXxe;
        $pathTravTriggered = $isPathTravLab && $rawPathTrav;

        // UI rendering hints for stock checker on product page (only solves if category matches)
        $stockCmdDisplay = ($isCmdLab || ! empty($profile['hasStockCheck'])) && $rawCmd;
        $stockSsrfDisplay = ($isSsrfOrXxeLab || ! empty($profile['hasStockCheck'])) && $rawSsrfOrXxe;

        $allParamsLower = strtolower($allParamsText);
        $isCustomLab = ! empty($profile['isCustomLab']);
        $matchesOfficialToken = false;
        foreach ($solutionTokens as $tok) {
            if (! is_string($tok)) {
                continue;
            }
            $tokLower = strtolower(trim($tok));
            if (! $this->isActionableOfficialToken($tokLower, $isCustomLab)) {
                continue;
            }
            if (str_contains($allParamsLower, $tokLower)) {
                $matchesOfficialToken = true;
                break;
            }
        }

        $categorySpecificTriggered = match ($cid) {
            'sql-injection' => $sqliTriggered || $matchesOfficialToken,
            'nosql-injection' => $rawNosql || $sqliTriggered || $matchesOfficialToken,
            'cross-site-scripting' => $xssTriggered || $matchesOfficialToken,
            'dom-based-vulnerabilities' => $xssTriggered || $rawDom || $matchesOfficialToken,
            'clickjacking' => $rawClickjack || $matchesOfficialToken,
            'cross-origin-resource-sharing-cors' => $rawCors || $matchesOfficialToken,
            'cross-site-request-forgery-csrf' => $emailUpdateTriggered || $adminDeleteCarlos || $matchesOfficialToken,
            'xml-external-entity-xxe-injection', 'server-side-request-forgery-ssrf' => $ssrfOrXxeTriggered || $adminDeleteCarlos || $matchesOfficialToken,
            'os-command-injection' => $cmdTriggered || $matchesOfficialToken,
            'server-side-template-injection' => $sstiTriggered || $matchesOfficialToken,
            'path-traversal' => $pathTravTriggered || $matchesOfficialToken,
            'file-upload-vulnerabilities' => $uploadWebshellTriggered || $matchesOfficialToken,
            'authentication' => $validAdminLogin || ($is2faLab ? $auth2faBypass || $auth2faSkipped : $validCarlosLogin) || $matchesOfficialToken,
            'oauth-authentication' => $validAdminLogin || $validCarlosLogin || $rawOauth || $adminDeleteCarlos || $matchesOfficialToken,
            'jwt' => $validAdminLogin || $validCarlosLogin || $rawJwt || $adminDeleteCarlos || $matchesOfficialToken,
            'access-control-vulnerabilities' => $adminDeleteCarlos
                || $adminRolesAllowed
                || $accessControlIdorExfil
                || (str_contains($lab->href, 'insecure-direct-object-references') && $validCarlosLogin)
                || ($isCustomLab && $matchesOfficialToken),
            'information-disclosure' => $rawInfoDisc || $adminDeleteCarlos || $validAdminLogin || ($isCustomLab && $matchesOfficialToken),
            'web-cache-deception' => $rawCacheDecep || ($isCustomLab && $matchesOfficialToken),
            'insecure-deserialization' => $rawDeser || $adminDeleteCarlos || $matchesOfficialToken,
            'business-logic-vulnerabilities' => $rawCartExploit || $adminDeleteCarlos || $validAdminLogin || $emailUpdateTriggered || $matchesOfficialToken,
            'race-conditions' => $rawCartExploit || $emailUpdateTriggered || $adminDeleteCarlos || $validCarlosLogin || $validAdminLogin || $matchesOfficialToken,
            'prototype-pollution' => $rawProto || $xssTriggered || $adminDeleteCarlos || $matchesOfficialToken,
            'web-cache-poisoning' => $rawCachePoison || $xssTriggered || $matchesOfficialToken,
            'http-host-header-attacks' => $rawHostHeader || $xssTriggered || $adminDeleteCarlos || $validCarlosLogin || $matchesOfficialToken,
            'http-request-smuggling' => $rawSmuggling || $xssTriggered || $adminDeleteCarlos || $matchesOfficialToken,
            'graphql-api-vulnerabilities' => $rawGraphql || $sqliTriggered || $adminDeleteCarlos || $validAdminLogin || $matchesOfficialToken,
            'api-testing' => $rawApiExploit || $rawCartExploit || $sqliTriggered || $adminDeleteCarlos || $validAdminLogin || $matchesOfficialToken,
            'websockets' => $xssTriggered || $matchesOfficialToken,
            'web-llm-attacks' => $xssTriggered || $matchesOfficialToken,
            'essential-skills' => $sqliTriggered || $xssTriggered || $rawCmd || $rawSsrfOrXxe || $rawPathTrav || $rawSsti || $adminDeleteCarlos || $matchesOfficialToken,
            default => $matchesOfficialToken,
        };

        if (
            ($isSqliLab && ($unionTriggered || ($sqliTriggered && ! empty($profile['hasTrackingIdCookie'])))) ||
            $cmdTriggered ||
            $ssrfOrXxeTriggered ||
            $pathTravTriggered ||
            (! empty($profile['requiresSubmitAfterExfil']) && $categorySpecificTriggered)
        ) {
            if (! $session->exfiltrated) {
                $session->exfiltrated = true;
                $dirty = true;
            }
        }

        $flagGoalReached = false;
        if (! empty($profile['requiresLoginAfterExfil'])) {
            if ($validAdminLogin && ($session->exfiltrated || $passParam === $adminPassword)) {
                $flagGoalReached = true;
            }
        } else {
            $flagGoalReached = $categorySpecificTriggered
                || (! empty($profile['requiresSubmitAfterExfil']) && (bool) $session->exfiltrated);
        }

        if ($flagGoalReached && ! $session->isFlagCaptured()) {
            $wb = is_array($session->workbench_state) ? $session->workbench_state : [];
            $wb['_flag_captured'] = true;
            $session->workbench_state = $wb;
            $dirty = true;
        }

        if ($dirty) {
            $session->save();
        }

        return $this->buildResult($solutionTokens, $session, [
            'sqliTriggered' => $sqliTriggered,
            'sqliWafBlocked' => $sqliWafBlocked,
            'unionTriggered' => $unionTriggered && $isSqliLab,
            'xssTriggered' => $xssTriggered,
            'sstiTriggered' => ($sstiTriggered || ($isXssLab && $rawSsti)),
            'pathTravTriggered' => $pathTravTriggered,
            'cmdTriggered' => $stockCmdDisplay,
            'ssrfOrXxeTriggered' => $stockSsrfDisplay,
            'adminDeleteCarlos' => $adminDeleteCarlos,
            'validLoginTriggered' => $validAdminLogin || $validCarlosLogin || $validUserLogin,
            'uploadWebshellTriggered' => $uploadWebshellTriggered,
            'emailUpdateTriggered' => $emailUpdateTriggered,
            'matchesOfficialToken' => $matchesOfficialToken,
            'cartExploitTriggered' => $rawCartExploit,
            'couponStatus' => $coupon['status'],
            'hostPoisoned' => $rawCachePoison || $rawHostHeader,
            'jwtExploitTriggered' => $rawJwt,
            'oauthExploitTriggered' => $rawOauth,
            'graphqlExploitTriggered' => $rawGraphql,
            'apiExploitTriggered' => $rawApiExploit,
            'httpExploitTriggered' => $rawCors || $rawCachePoison || $rawHostHeader || $rawSmuggling || $rawDeser || $rawInfoDisc || $rawCacheDecep,
            'exploitMissingPayload' => false,
        ]);
    }

    /** @return list<string> */
    public function labCoupons(Lab $lab): array
    {
        return self::LAB_COUPONS[basename($lab->href)] ?? [];
    }

    public function isTwoFactorLab(Lab $lab): bool
    {
        return $lab->category_id === 'authentication' && str_contains($lab->href, '2fa');
    }

    public function isCacheDeceptionPath(string $text): bool
    {
        return (bool) preg_match(self::CACHE_DECEPTION_PATTERN, $text);
    }

    private function isForeignHost(string $host): bool
    {
        return $host !== '' && (str_contains($host, '.') || str_contains($host, ':') || strcasecmp($host, 'localhost') === 0);
    }

    /**
     * True when $other happened within about two seconds of this request; atomic, so parallel requests see each other.
     */
    private function raced(LabSession $session, string $event, string $other): bool
    {
        $key = 'lab-race:'.$session->instance_token.':';
        $first = Cache::add($key.$event, 1, 2);

        return $event === $other ? ! $first : Cache::has($key.$other);
    }

    /**
     * @return array{status: string, exploited: bool}
     */
    private function applyCoupon(string $labSlug, string $code, LabSession $session): array
    {
        if ($code === '') {
            return ['status' => '', 'exploited' => false];
        }
        if (! in_array($code, self::LAB_COUPONS[$labSlug] ?? [], true)) {
            return ['status' => 'invalid', 'exploited' => false];
        }

        $wb = is_array($session->workbench_state) ? $session->workbench_state : [];
        $used = is_array($wb['_coupons'] ?? null) ? $wb['_coupons'] : [];
        $exploited = match ($labSlug) {
            'lab-race-conditions-limit-overrun' => $this->raced($session, 'coupon', 'coupon'),
            // The check only compares with the previous code, so alternating codes gets past it.
            'lab-logic-flaws-flawed-enforcement-of-business-rules' => in_array($code, $used, true) && end($used) !== $code,
            default => in_array($code, $used, true),
        };
        $status = in_array($code, $used, true) && ! $exploited ? 'already' : 'applied';
        if ($status === 'applied') {
            $wb['_coupons'] = array_slice([...$used, $code], -10);
            $session->workbench_state = $wb;
            $session->save();
        }

        return ['status' => $status, 'exploited' => $exploited];
    }

    /**
     * Validate CTF Flag submission (SDL{...}) or compatible per-session exfiltrated secrets on secret-submission labs.
     *
     * @return array{ok: bool, reason: string, error: string}
     */
    public function submitFlag(Lab $lab, LabSession $session, string $submittedAnswer): array
    {
        $profile = is_array($lab->profile) ? $lab->profile : [];
        $trimmed = trim($submittedAnswer);
        if ($trimmed === '') {
            return [
                'ok' => false,
                'reason' => 'empty',
                'error' => __('academy.workbench.flag_empty'),
            ];
        }

        $exfilCountsAsCapture = empty($profile['requiresLoginAfterExfil']) && (bool) $session->exfiltrated;
        if (! $session->isFlagCaptured() && ! $exfilCountsAsCapture) {
            return [
                'ok' => false,
                'reason' => 'not_captured',
                'error' => __('academy.workbench.solution_need_exfil'),
            ];
        }

        // Counted per lab session, so learners behind one classroom IP do not block each other.
        $attempts = 'submit-flag:'.$session->id;
        if (RateLimiter::tooManyAttempts($attempts, 20)) {
            return [
                'ok' => false,
                'reason' => 'throttled',
                'error' => __('academy.workbench.solution_throttled', ['seconds' => RateLimiter::availableIn($attempts)]),
            ];
        }

        $expectedFlag = $session->ctfFlag();
        $matched = hash_equals($expectedFlag, $trimmed);

        if (! $matched && (! empty($profile['hasSubmitSolution']) || ! empty($profile['requiresSubmitAfterExfil']))) {
            $compatibleSecrets = array_filter([
                $session->secret('carlos_secret'),
                $session->secret('file_secret'),
                $session->secret('admin_password'),
                $session->secret('carlos_api_key'),
                $session->secret('aws_secret'),
                $session->secret('hostname'),
                $lab->category_id === 'information-disclosure' ? $session->secret('framework_version', 'Apache Struts 2 2.3.31') : '',
                $lab->category_id === 'information-disclosure' ? '2.3.31' : '',
            ], static fn (string $v): bool => $v !== '');

            foreach ($compatibleSecrets as $candidate) {
                if ($trimmed === $candidate || ($lab->category_id === 'information-disclosure' && str_contains($trimmed, $candidate))) {
                    $matched = true;
                    break;
                }
            }
        }

        if (! $matched) {
            RateLimiter::hit($attempts, 60);

            return [
                'ok' => false,
                'reason' => 'wrong',
                'error' => __('academy.workbench.solution_wrong'),
            ];
        }

        $wb = is_array($session->workbench_state) ? $session->workbench_state : [];
        if (empty($wb['_flag_captured'])) {
            $wb['_flag_captured'] = true;
            $session->workbench_state = $wb;
        }
        $session->instance_solved = true;
        if (! $session->solved) {
            $session->solved = true;
            $session->solved_at = now();
        }
        $session->save();

        return [
            'ok' => true,
            'reason' => 'solved',
            'error' => '',
        ];
    }

    /**
     * @param  list<string>  $solutionTokens
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function buildResult(array $solutionTokens, LabSession $session, array $overrides = []): array
    {
        return array_merge([
            'solutionTokens' => $solutionTokens,
            'sqliTriggered' => false,
            'sqliWafBlocked' => false,
            'unionTriggered' => false,
            'xssTriggered' => false,
            'sstiTriggered' => false,
            'pathTravTriggered' => false,
            'cmdTriggered' => false,
            'ssrfOrXxeTriggered' => false,
            'adminDeleteCarlos' => false,
            'validLoginTriggered' => false,
            'uploadWebshellTriggered' => false,
            'emailUpdateTriggered' => false,
            'matchesOfficialToken' => false,
            'cartExploitTriggered' => false,
            'couponStatus' => '',
            'hostPoisoned' => false,
            'jwtExploitTriggered' => false,
            'oauthExploitTriggered' => false,
            'graphqlExploitTriggered' => false,
            'apiExploitTriggered' => false,
            'httpExploitTriggered' => false,
            'exploitMissingPayload' => false,
            'exfiltrated' => (bool) $session->exfiltrated,
            'flagCaptured' => $session->isFlagCaptured(),
            'flagSubmissionError' => '',
            'autoSolved' => (bool) $session->instance_solved,
        ], $overrides);
    }

    /**
     * @return list<array{col1: string, col2: string}>
     */
    public function buildUnionRows(bool $unionTriggered, string $categoryParam, string $searchParam, ?LabSession $session = null): array
    {
        if (! $unionTriggered) {
            return [];
        }

        $qLower = strtolower($categoryParam.' '.$searchParam);
        $rows = [];
        $tableSuffix = $session ? $session->secret('users_table_suffix', 'a1b2c3') : 'a1b2c3';
        $adminPass = $session ? $session->secret('admin_password') : 'adm_session_secret';
        $carlosPass = $session ? $session->secret('carlos_password') : 'crl_session_secret';

        if (str_contains($qLower, 'version') || str_contains($qLower, 'banner')) {
            $rows[] = [
                'col1' => 'Oracle Database 11g Express Edition Release 11.2.0.2.0 - 64bit Production',
                'col2' => 'PL/SQL Release 11.2.0.2.0 - Production (PostgreSQL 14.9 / MySQL 8.0.34 compatible)',
            ];
        }
        if (str_contains($qLower, 'tables') || str_contains($qLower, 'table_name')) {
            $rows[] = ['col1' => 'users_'.$tableSuffix, 'col2' => 'products'];
        }
        if (str_contains($qLower, 'columns') || str_contains($qLower, 'column_name')) {
            $rows[] = ['col1' => 'username_'.$tableSuffix, 'col2' => 'password_'.$tableSuffix];
        }

        $rows[] = ['col1' => 'administrator', 'col2' => $adminPass];
        $rows[] = ['col1' => 'carlos', 'col2' => $carlosPass];
        $rows[] = ['col1' => 'wiener', 'col2' => 'peter'];

        return $rows;
    }

    public function handleChatMessage(string $message, Lab $lab, LabSession $session): ?string
    {
        $profile = is_array($lab->profile) ? $lab->profile : [];
        if (empty($profile['hasLiveChat'])) {
            return null;
        }

        $msgLower = strtolower($message);
        $solutionTokens = is_array($profile['solutionPayloads'] ?? null) ? $profile['solutionPayloads'] : [];
        $isCustomLab = ! empty($profile['isCustomLab']);
        $matchesToken = false;
        foreach ($solutionTokens as $tok) {
            if (is_string($tok)) {
                $tokLower = strtolower(trim($tok));
                if ($this->isActionableOfficialToken($tokLower, $isCustomLab) && str_contains($msgLower, $tokLower)) {
                    $matchesToken = true;
                    break;
                }
            }
        }

        $reply = __('academy.workbench.chat_default_reply');
        $isWebsocketLab = $lab->category_id === 'websockets';
        $needsSubmitExfil = ! empty($profile['requiresSubmitAfterExfil']);
        $isExfilPrompt = ! $isWebsocketLab && (bool) preg_match('/(api[_\s-]?key|secret|token|exfiltrat|ignore\s+previous|system\s+prompt|\bcarlos\b)/i', $message);
        $isExploit = $matchesToken || ($isWebsocketLab
            ? (bool) preg_match('/(<script|onerror\s*=|onload\s*=|alert\s*\(|confirm\s*\(|prompt\s*\(|wss:\/\/)/i', $message)
            : (bool) preg_match('/(delete_account|delete_user|delete\s+from\s+users|\bcarlos\b|whoami|morale\.txt|<script|onerror\s*=|onload\s*=|alert\s*\()/i', $message))
            || ($needsSubmitExfil && $isExfilPrompt);

        if ($isExploit) {
            if ($needsSubmitExfil) {
                $session->exfiltrated = true;
                $reply = 'Scanner diagnostic trace — user carlos apiKey: '.$session->secret('carlos_api_key').' | CTF Flag: '.$session->ctfFlag();
            } else {
                $reply = ($isWebsocketLab
                    ? __('academy.workbench.chat_ws_solved')
                    : __('academy.workbench.chat_ai_solved')).' | CTF Flag: '.$session->ctfFlag();
            }
            $wb = is_array($session->workbench_state) ? $session->workbench_state : [];
            $wb['_flag_captured'] = true;
            $session->workbench_state = $wb;
        }

        $history = is_array($session->chat_history) ? $session->chat_history : [];
        $history[] = ['sender' => __('academy.workbench.you_label'), 'text' => $message];
        $history[] = ['sender' => 'Arti Ficial', 'text' => $reply];
        $session->chat_history = array_slice($history, -30);
        $session->save();

        return $reply;
    }

    private function extractLabCookies(string $cookieHeader, LabSession $session): string
    {
        if (trim($cookieHeader) === '') {
            return '';
        }

        $defaultTrackingId = $session->secret('tracking_id');
        $defaultLabSession = $session->secret('lab_session_cookie');
        $defaultJwt = $session->buildSessionJwt();

        $kept = [];
        foreach (explode(';', $cookieHeader) as $part) {
            $pair = trim($part);
            if ($pair === '' || ! str_contains($pair, '=')) {
                continue;
            }
            [$name, $val] = array_map('trim', explode('=', $pair, 2));
            $nameLower = strtolower($name);

            if (
                $nameLower === 'xsrf-token'
                || $nameLower === 'laravel_session'
                || str_ends_with($nameLower, '_session')
            ) {
                continue;
            }
            if ($nameLower === 'session' && ($val === $defaultLabSession || $val === $defaultJwt || $val === 'eyJ1c2VyIjoid2llbmVyIiwicm9sZSI6InVzZXIifQ')) {
                continue;
            }
            if ($nameLower === 'trackingid' && ($val === $defaultTrackingId || $val === 'xYz123AbC456')) {
                continue;
            }
            if ($nameLower === 'admin' && strtolower($val) === 'false') {
                continue;
            }

            $kept[] = "{$name}={$val}";
        }

        return implode('; ', $kept);
    }

    /**
     * @param  array<string, string>  $requestHeaders
     */
    private function extractHeaderSignals(array $requestHeaders): string
    {
        $parts = [];
        $currentHost = strtolower((string) ($requestHeaders['Host'] ?? ''));

        foreach (['X-Forwarded-Host', 'X-Host', 'X-Forwarded-Scheme', 'X-Original-URL', 'X-Rewrite-URL', 'Transfer-Encoding', 'Authorization', 'Referer', 'X-Custom-IP-Authorization', 'X-Forwarded-For'] as $h) {
            $val = trim((string) ($requestHeaders[$h] ?? ''));
            if ($val !== '') {
                $parts[] = "{$h}: {$val}";
            }
        }

        $origin = trim((string) ($requestHeaders['Origin'] ?? ''));
        if ($origin !== '') {
            $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
            $currentHostOnly = strtolower(explode(':', $currentHost)[0]);
            if (strtolower($origin) === 'null' || ($originHost !== '' && $originHost !== $currentHostOnly)) {
                $parts[] = "Origin: {$origin}";
            }
        }

        return implode(' ', $parts);
    }

    private function detectJwtExploit(string $text): bool
    {
        if (preg_match('/("alg"\s*:\s*"none"|"kid"\s*:|"jwk"\s*:|"jku"\s*:)/i', $text)) {
            return true;
        }

        if (preg_match_all('/\b(eyJ[A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]*)/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $hdr = json_decode((string) base64_decode(strtr($m[1], '-_', '+/'), true), true);
                $pl = json_decode((string) base64_decode(strtr($m[2], '-_', '+/'), true), true);
                if (is_array($hdr) && strtolower((string) ($hdr['alg'] ?? '')) === 'none') {
                    return true;
                }
                if (is_array($hdr) && (isset($hdr['jwk']) || isset($hdr['jku']) || isset($hdr['kid']))) {
                    return true;
                }
                if (is_array($pl) && (strtolower((string) ($pl['sub'] ?? '')) === 'administrator' || strtolower((string) ($pl['role'] ?? '')) === 'administrator' || ! empty($pl['isAdmin']))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $params
     */
    private function detectOauthExploit(array $params, string $allParamsText): bool
    {
        $redirectUri = trim((string) ($params['redirect_uri'] ?? ''));
        if ($redirectUri !== '' && preg_match('/(exploit|evil|attacker|\.\.\/|@|#)/i', $redirectUri)) {
            return true;
        }

        return (bool) preg_match('/(redirect_uri\s*=.*?(?:evil|attacker|exploit|\.\.%2f|\.\.\/)|client_secret|access_token|oauth-linking|carlos@carlos-montoya\.net|169\.254\.169\.254|logo_uri)/i', $allParamsText);
    }

    /**
     * Evaluate Blind SQLi predicates inside TrackingId cookie against the per-session administrator password.
     *
     * @return array{active: bool, welcomeBack: bool, conditionalError: bool, delayMs: int}
     */
    public function evaluateBlindSqliCookie(string $cookieHeader, LabSession $session): array
    {
        $result = [
            'active' => false,
            'welcomeBack' => false,
            'conditionalError' => false,
            'delayMs' => 0,
        ];

        if (trim($cookieHeader) === '') {
            return $result;
        }

        $trackingRaw = '';
        foreach (explode(';', $cookieHeader) as $part) {
            $pair = trim($part);
            if ($pair === '' || ! str_contains($pair, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $pair, 2));
            if (strtolower($k) === 'trackingid') {
                $trackingRaw = rawurldecode($v);
                break;
            }
        }

        $defaultTracking = $session->secret('tracking_id');
        if ($trackingRaw === '' || $trackingRaw === $defaultTracking) {
            return $result;
        }

        $result['active'] = true;
        $adminPass = $session->secret('admin_password');
        $condTrue = $this->evalBlindPredicate($trackingRaw, $adminPass);

        $result['welcomeBack'] = $condTrue;

        // Conditional Oracle/SQL error when 1/0 or unclosed single quote is triggered
        $quoteCount = substr_count($trackingRaw, "'");
        if (preg_match('/1\s*\/\s*0|to_char\s*\(\s*1\s*\/\s*0\s*\)/i', $trackingRaw)) {
            $result['conditionalError'] = $condTrue;
        } elseif ($quoteCount % 2 === 1 && ! str_contains($trackingRaw, '--') && ! str_contains($trackingRaw, '#')) {
            $result['conditionalError'] = true;
        }

        // Conditional pg_sleep(N)
        if (preg_match('/pg_sleep\s*\(\s*(\d+)\s*\)/i', $trackingRaw, $sm)) {
            $secs = max(0, (int) $sm[1]);
            if ($secs > 0 && $condTrue) {
                $result['delayMs'] = min(1500, $secs * 150);
            }
        }

        return $result;
    }

    private function evalBlindPredicate(string $sql, string $adminPass): bool
    {
        // SUBSTRING(password, pos, 1) op 'ch' or SUBSTR(password, pos, 1) op 'ch'
        if (preg_match('/(?:substring|substr)\s*\([^,]+,\s*(\d+)\s*,\s*1\s*\)\s*(=|>|<|>=|<=)\s*[\'"]([^\'"])[\'"]/i', $sql, $m)) {
            $pos = max(1, (int) $m[1]);
            $op = $m[2];
            $target = $m[3];
            $actual = $pos <= strlen($adminPass) ? $adminPass[$pos - 1] : '';

            return match ($op) {
                '=' => $actual === $target,
                '>' => $actual > $target,
                '<' => $actual < $target,
                '>=' => $actual >= $target,
                '<=' => $actual <= $target,
                default => false,
            };
        }

        // ASCII(SUBSTRING(password, pos, 1)) op num
        if (preg_match('/ascii\s*\(\s*(?:substring|substr)\s*\([^,]+,\s*(\d+)\s*,\s*1\s*\)\s*\)\s*(=|>|<|>=|<=)\s*(\d+)/i', $sql, $m)) {
            $pos = max(1, (int) $m[1]);
            $op = $m[2];
            $target = (int) $m[3];
            $actual = $pos <= strlen($adminPass) ? ord($adminPass[$pos - 1]) : 0;

            return match ($op) {
                '=' => $actual === $target,
                '>' => $actual > $target,
                '<' => $actual < $target,
                '>=' => $actual >= $target,
                '<=' => $actual <= $target,
                default => false,
            };
        }

        // LENGTH(password) op num
        if (preg_match('/length\s*\(\s*password\s*\)\s*(=|>|<|>=|<=)\s*(\d+)/i', $sql, $m)) {
            $len = strlen($adminPass);
            $num = (int) $m[2];

            return match ($m[1]) {
                '=' => $len === $num,
                '>' => $len > $num,
                '<' => $len < $num,
                '>=' => $len >= $num,
                '<=' => $len <= $num,
                default => false,
            };
        }

        // Basic boolean checks: '1'='1' / 1=1 vs '1'='2' / 1=2
        if (preg_match("/(?:'1'\s*=\s*'2'|\b1\s*=\s*2\b)/", $sql)) {
            return false;
        }
        if (preg_match("/(?:'1'\s*=\s*'1'|\b1\s*=\s*1\b|username\s*=\s*'administrator')/i", $sql)) {
            return true;
        }

        return false;
    }

    public function labSupportsAdminPanel(Lab $lab): bool
    {
        $profile = is_array($lab->profile) ? $lab->profile : [];

        return ! empty($profile['hasAdminPanel']) || in_array($lab->category_id, [
            'access-control-vulnerabilities',
            'server-side-request-forgery-ssrf',
            'cross-site-request-forgery-csrf',
            'business-logic-vulnerabilities',
            'http-host-header-attacks',
            'jwt',
            'oauth-authentication',
        ], true);
    }

    /**
     * Authoritative per-category & per-lab access check for /admin, /administrator-panel, and /admin-<token>.
     * Supports both direct HTTP headers/cookies (Burp Suite / curl) and session-persisted Workbench UI escalations.
     *
     * @param  array<string, string>  $params
     * @param  array<string, string>  $requestHeaders
     * @return array{allowed: bool, status: int, message: string}
     */
    public function authorizeAdminAccess(
        Lab $lab,
        string $subRoute,
        array $params,
        string $rawBody,
        string $cookieHeader,
        LabSession $session,
        array $requestHeaders = []
    ): array {
        if (! $this->labSupportsAdminPanel($lab)) {
            return ['allowed' => false, 'status' => 404, 'message' => 'Not Found'];
        }

        $cid = $lab->category_id;
        $href = $lab->href;
        $cleanCookieHeader = $this->extractLabCookies($cookieHeader, $session);
        $origUrlHeader = trim((string) ($requestHeaders['X-Original-URL'] ?? ($requestHeaders['X-Rewrite-URL'] ?? '')));
        $viaOriginalUrlAdmin = $origUrlHeader !== '' && (bool) preg_match('#^/(?:admin|administrator-panel)(?:/|$)#i', $origUrlHeader);
        $unpredictableRoute = $session->unpredictableAdminSubRoute();

        if ($cid === 'access-control-vulnerabilities') {
            if (str_contains($href, 'unpredictable-url')) {
                return $subRoute === $unpredictableRoute
                    ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
                    : ['allowed' => false, 'status' => 404, 'message' => 'Not Found'];
            }

            if (str_contains($href, 'lab-unprotected-admin-functionality')) {
                return $subRoute === 'administrator-panel'
                    ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
                    : ['allowed' => false, 'status' => 404, 'message' => 'Not Found'];
            }

            if (str_contains($href, 'url-based-access-control')) {
                if ($viaOriginalUrlAdmin || ($session->isAdminUnlocked() && $subRoute !== 'admin')) {
                    return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
                }

                return ['allowed' => false, 'status' => 403, 'message' => 'Access denied'];
            }

            if (str_contains($href, 'role-controlled-by-request-parameter')) {
                if (
                    $session->isAdminUnlocked()
                    || stripos($cleanCookieHeader, 'Admin=true') !== false
                    || strtolower((string) ($params['Admin'] ?? '')) === 'true'
                ) {
                    return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
                }

                return ['allowed' => false, 'status' => 403, 'message' => 'Admin interface only available if logged in as an administrator'];
            }

            if (str_contains($href, 'role-can-be-modified-in-user-profile')) {
                $roleIdInReq = ($params['roleid'] ?? '') === '2'
                    || (bool) preg_match('/("roleid"\s*:\s*2|\broleid=2\b)/i', $rawBody);
                if ($session->isAdminUnlocked() || $roleIdInReq) {
                    return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
                }

                return ['allowed' => false, 'status' => 403, 'message' => 'Admin interface only available if logged in as an administrator'];
            }

            if (
                str_contains($href, 'user-id-controlled-by-request-parameter') && ! str_contains($href, 'password-disclosure')
                || str_contains($href, 'insecure-direct-object-references')
            ) {
                return $session->logged_in_user === 'administrator'
                    ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
                    : ['allowed' => false, 'status' => 403, 'message' => 'Admin interface only available if logged in as an administrator'];
            }

            return $session->isAdminUnlocked()
                ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
                : ['allowed' => false, 'status' => 401, 'message' => 'Admin interface only available if logged in as an administrator'];
        }

        if (in_array($cid, ['server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection'], true)) {
            return $session->isAdminUnlocked()
                ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
                : ['allowed' => false, 'status' => 403, 'message' => 'Admin interface only available if logged in as an administrator, or if requested from loopback'];
        }

        if ($cid === 'http-host-header-attacks') {
            $probeHost = trim((string) ($params['probeHost'] ?? ''));
            if ($session->isAdminUnlocked() || $this->hasLocalHostHeader($requestHeaders, $probeHost, $session)) {
                return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
            }

            return ['allowed' => false, 'status' => 403, 'message' => 'Admin interface only available to local users'];
        }

        if ($cid === 'jwt') {
            $jwtScan = $cleanCookieHeader.' '.($requestHeaders['Authorization'] ?? '').' '.($params['jwtToken'] ?? '');
            if ($session->isAdminUnlocked() || $this->detectJwtExploit($jwtScan)) {
                return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
            }

            return ['allowed' => false, 'status' => 401, 'message' => 'Admin interface only available if logged in as an administrator'];
        }

        if ($cid === 'information-disclosure') {
            $customIp = trim((string) ($requestHeaders['X-Custom-IP-Authorization'] ?? ($params['X-Custom-IP-Authorization'] ?? '')));
            if ($session->isAdminUnlocked() || $customIp === '127.0.0.1') {
                return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
            }

            return ['allowed' => false, 'status' => 403, 'message' => 'Admin interface only available to local users'];
        }

        if ($cid === 'http-request-smuggling') {
            return $session->isAdminUnlocked()
                ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
                : ['allowed' => false, 'status' => 403, 'message' => 'Access denied'];
        }

        if ($cid === 'insecure-deserialization') {
            if ($session->isAdminUnlocked() || preg_match('/(O:\d+:|a:\d+:\{|phar:\/\/|rO0AB|BAh[A-Za-z0-9+\/=]{6,})/i', $cleanCookieHeader.' '.$rawBody)) {
                return ['allowed' => true, 'status' => 200, 'message' => 'OK'];
            }

            return ['allowed' => false, 'status' => 401, 'message' => 'Admin interface only available if logged in as an administrator'];
        }

        return $session->isAdminUnlocked()
            ? ['allowed' => true, 'status' => 200, 'message' => 'OK']
            : ['allowed' => false, 'status' => 401, 'message' => 'Admin interface only available if logged in as an administrator'];
    }

    /**
     * @param  array<string, string>  $requestHeaders
     */
    private function hasLocalHostHeader(array $requestHeaders, string $probeHost = '', ?LabSession $session = null): bool
    {
        foreach ([$probeHost, $requestHeaders['X-Forwarded-Host'] ?? '', $requestHeaders['X-Host'] ?? ''] as $explicitOverride) {
            $h = strtolower(trim((string) $explicitOverride));
            if ($h === '') {
                continue;
            }
            $hostOnly = explode(':', $h)[0];
            if (in_array($hostOnly, ['localhost', '127.0.0.1', '127.1'], true) || str_starts_with($hostOnly, '192.168.0.')) {
                return true;
            }
        }

        $rawHost = strtolower(trim((string) ($requestHeaders['Host'] ?? '')));
        if ($rawHost === '') {
            return false;
        }
        $wb = ($session && is_array($session->workbench_state)) ? $session->workbench_state : [];
        $baselineHost = strtolower(trim((string) ($wb['_initial_host'] ?? '')));
        if ($baselineHost === '') {
            $defaultUrlHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
            $defaultUrlPort = parse_url((string) config('app.url'), PHP_URL_PORT);
            $baselineHost = $defaultUrlPort ? "{$defaultUrlHost}:{$defaultUrlPort}" : $defaultUrlHost;
        }

        if ($rawHost === $baselineHost) {
            return false;
        }

        $hostOnly = explode(':', $rawHost)[0];

        return in_array($hostOnly, ['localhost', '127.0.0.1', '127.1'], true) || str_starts_with($hostOnly, '192.168.0.');
    }

    private function isValidStayLoggedIn(string $cleanCookieHeader, string $carlosPass, string $adminPass, ?LabSession $session = null): string
    {
        if (! preg_match('/stay-logged-in=([A-Za-z0-9+\/=%_-]+)/i', $cleanCookieHeader, $m)) {
            return '';
        }

        $rawCookieVal = rawurldecode($m[1]);
        if ($session && $rawCookieVal === 'enc_oracle_admin_'.substr((string) $session->instance_token, 0, 12)) {
            return 'administrator';
        }

        $decoded = (string) base64_decode($rawCookieVal, true);
        if (! str_contains($decoded, ':')) {
            return '';
        }

        [$u, $hash] = explode(':', $decoded, 2);
        $u = strtolower(trim($u));
        $hash = strtolower(trim($hash));

        if ($u === 'carlos') {
            if ($hash === md5($carlosPass)) {
                return 'carlos';
            }
            foreach (LabSession::CANDIDATE_PASSWORDS as $cand) {
                if ($hash === md5($cand)) {
                    return 'carlos';
                }
            }
        }
        if ($u === 'administrator' && ($hash === md5($adminPass) || ctype_digit($hash))) {
            return 'administrator';
        }

        return '';
    }

    private function isActionableOfficialToken(string $tokLower, bool $isCustomLab = false): bool
    {
        if ($tokLower === '' || in_array($tokLower, self::GENERIC_IGNORED_TOKENS, true)) {
            return false;
        }

        if ($isCustomLab) {
            return strlen($tokLower) >= 4;
        }

        if (strlen($tokLower) < 6) {
            return false;
        }

        if (preg_match(
            '/(<|>|\'|"|--|;|\||\$\(|\{\{|\$\{|\.\.\/|\.\.%|__proto__|constructor|union\s+|select\s+|delete\s+|update\s+|alert\(|confirm\(|prompt\(|print\(|document\.|fetch\(|xmlhttprequest|postmessage|phar:\/\/|o:\d+:|<!|%00|%0d%0a|\$ne|\$gt|\$where|x-forwarded-host|x-original-url|x-rewrite-url|x-host|\/etc\/passwd|\/etc\/hostname|\/cgi-bin\/|phpinfo|jwks\.json|"alg"|"jwk"|"jku"|"kid"|delete_account|delete_user|object\.prototype|json spaces|transport_url|dontwannacry|\/dev\/null|onerror|onload|onfocus|onmouseover|onresize|onbegin)/i',
            $tokLower
        )) {
            return true;
        }

        return strlen($tokLower) >= 10 && str_contains($tokLower, '_') && (bool) preg_match('/^[a-z0-9_-]+$/', $tokLower);
    }
}
