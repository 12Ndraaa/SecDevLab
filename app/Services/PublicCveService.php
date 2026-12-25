<?php

namespace App\Services;

use App\Models\Category;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PublicCveService
{
    public const SEVERITIES = ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW'];

    public const PER_PAGE = 15;

    public const ID_PATTERN = '/^CVE-\d{4}-\d{4,}$/i';

    private const NVD_URL = 'https://services.nvd.nist.gov/rest/json/cves/2.0';

    private const CIRCL_URL = 'https://vulnerability.circl.lu/api/cve/';

    private const KEV_URL = 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json';

    private const KEV_KEY = 'cve:cisa:kev';

    private const HOUR = 3600;

    /** Expired entries stay this long so an API outage can still show old data. */
    private const STALE_SECONDS = 7 * 86400;

    /**
     * Category => [CWE ids, NVD keyword]. NVD accepts one cweId per request, so the first is queried;
     * the rest only map a CVE back to its category. Keywords cover topics whose CWE NVD rarely assigns.
     */
    private const CATEGORY_MAP = [
        'sql-injection' => [['CWE-89'], ''],
        'cross-site-scripting' => [['CWE-79', 'CWE-80'], ''],
        'cross-site-request-forgery-csrf' => [['CWE-352'], ''],
        'clickjacking' => [['CWE-1021'], ''],
        'dom-based-vulnerabilities' => [['CWE-79'], 'DOM-based'],
        'cross-origin-resource-sharing-cors' => [['CWE-942', 'CWE-346'], ''],
        'xml-external-entity-xxe-injection' => [['CWE-611'], ''],
        'server-side-request-forgery-ssrf' => [['CWE-918'], ''],
        'http-request-smuggling' => [['CWE-444'], ''],
        'os-command-injection' => [['CWE-78', 'CWE-77'], ''],
        'server-side-template-injection' => [['CWE-1336'], ''],
        'path-traversal' => [['CWE-22', 'CWE-23', 'CWE-35', 'CWE-36'], ''],
        'access-control-vulnerabilities' => [['CWE-639', 'CWE-284', 'CWE-285', 'CWE-862', 'CWE-863'], ''],
        'authentication' => [['CWE-287', 'CWE-288', 'CWE-306', 'CWE-307'], ''],
        'websockets' => [[], 'WebSocket'],
        'web-cache-poisoning' => [[], 'cache poisoning'],
        'insecure-deserialization' => [['CWE-502'], ''],
        'information-disclosure' => [['CWE-200', 'CWE-209'], ''],
        'business-logic-vulnerabilities' => [['CWE-841', 'CWE-840'], ''],
        'http-host-header-attacks' => [[], 'Host header'],
        'oauth-authentication' => [[], 'OAuth'],
        'file-upload-vulnerabilities' => [['CWE-434'], ''],
        'jwt' => [['CWE-347'], ''],
        'essential-skills' => [['CWE-20'], ''],
        'prototype-pollution' => [['CWE-1321'], ''],
        'graphql-api-vulnerabilities' => [[], 'GraphQL'],
        'race-conditions' => [['CWE-362', 'CWE-367'], ''],
        'nosql-injection' => [['CWE-943'], ''],
        'api-testing' => [['CWE-915'], ''],
        'web-llm-attacks' => [[], 'prompt injection'],
        'web-cache-deception' => [[], 'cache deception'],
    ];

    /** CWEs of the keyword-only categories above, used for CVE => category only. */
    private const EXTRA_CWE_CATEGORY = [
        'CWE-1385' => 'websockets',
        'CWE-349' => 'web-cache-poisoning',
        'CWE-524' => 'web-cache-deception',
        'CWE-525' => 'web-cache-deception',
        'CWE-644' => 'http-host-header-attacks',
        'CWE-1427' => 'web-llm-attacks',
    ];

    /** True once this request had to fall back to old or missing data. */
    public bool $degraded = false;

    /** @var array<string, string>|null */
    private ?array $categoryTitles = null;

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(string $search = '', ?string $categoryId = null, ?string $severity = null, bool $hot = false, int $page = 1): array
    {
        try {
            if ($hot && $severity === null) {
                return $this->searchKev($search, $categoryId, $page);
            }

            $query = $this->nvdQuery($search, $categoryId, $severity, $hot);
            $result = $this->searchNvd($query, $page);
            // An ID lookup sends no hasKev filter, so only the KEV feed can tell whether it is exploited.
            $byId = isset($query['cveId']);
            $kev = $byId && $hot ? $this->kev() : $this->kevIfReady();
        } catch (HttpClientException) {
            $this->degraded = true;

            return ['items' => [], 'total' => 0];
        }

        foreach ($result['items'] as &$item) {
            $item['hot'] = ($hot && ! $byId) || isset($kev[$item['cve_id']]);
        }
        unset($item);

        if ($byId) {
            $items = array_values(array_filter($result['items'], static fn (array $item): bool => (! $hot || $item['hot'])
                && ($severity === null || $item['severity'] === $severity)
                && ($categoryId === null || $item['category_id'] === $categoryId)));

            return ['items' => $items, 'total' => count($items)];
        }

        return $result;
    }

    /**
     * Null means the CVE does not exist, or that the APIs are down when $degraded is true.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $cveId): ?array
    {
        $cveId = strtoupper($cveId);

        try {
            $cve = $this->cached('cve:detail:'.$cveId, 24 * self::HOUR, fn (): ?array => $this->fetchDetail($cveId));
        } catch (HttpClientException) {
            $this->degraded = true;

            return null;
        }

        if ($cve !== null) {
            $kev = $this->kevIfReady()[$cveId] ?? null;
            $cve['hot'] = $kev !== null;
            $cve['mitigation'] = $kev['mitigation'] ?? '';
        }

        return $cve;
    }

    /**
     * Never waits for the API: a cold cache returns [] and is filled after the response is sent.
     *
     * @return list<array<string, mixed>>
     */
    public function forCategory(string $categoryId, int $limit = 4): array
    {
        $items = $this->cachedOrDeferred(
            'cve:category:'.$categoryId,
            12 * self::HOUR,
            fn (): array => $this->searchNvd($this->nvdQuery('', $categoryId, null, false), 1)['items']
        );

        return array_slice($items ?? [], 0, $limit);
    }

    /**
     * Newest CISA KEV entries. Never waits for the API, like forCategory().
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function latestExploited(int $limit = 4): array
    {
        $kev = $this->kevIfReady();

        return ['items' => array_values(array_slice($kev, 0, $limit)), 'total' => count($kev)];
    }

    /**
     * @param  list<string>  $cwes
     */
    public static function categoryForCwes(array $cwes): ?string
    {
        foreach ($cwes as $cwe) {
            foreach (self::CATEGORY_MAP as $categoryId => [$ids]) {
                if (in_array($cwe, $ids, true)) {
                    return $categoryId;
                }
            }
            if (isset(self::EXTRA_CWE_CATEGORY[$cwe])) {
                return self::EXTRA_CWE_CATEGORY[$cwe];
            }
        }

        return null;
    }

    public static function severityBadgeClass(?string $severity): string
    {
        return in_array($severity, self::SEVERITIES, true) ? 'vla-sev--'.strtolower($severity) : 'vla-sev--info';
    }

    /**
     * @return array{0: list<string>, 1: string}
     */
    private function categoryFilter(?string $categoryId): array
    {
        if ($categoryId === null) {
            return [[], ''];
        }

        // Owner-created categories have no CWE mapping, so search by their title.
        return self::CATEGORY_MAP[$categoryId] ?? [[], $this->categoryTitles()[$categoryId] ?? $categoryId];
    }

    /**
     * @return array<string, string>
     */
    private function nvdQuery(string $search, ?string $categoryId, ?string $severity, bool $hot): array
    {
        if (preg_match(self::ID_PATTERN, $search) === 1) {
            return ['cveId' => strtoupper($search)];
        }

        [$cwes, $keyword] = $this->categoryFilter($categoryId);

        $query = array_filter([
            'cweId' => $cwes[0] ?? '',
            'keywordSearch' => trim($keyword.' '.$search),
            'cvssV3Severity' => $severity ?? '',
        ], static fn (string $value): bool => $value !== '');

        // NVD flags take no value.
        return $query + ['noRejected' => ''] + ($hot ? ['hasKev' => ''] : []);
    }

    /**
     * NVD only sorts oldest first, so pages are read backwards from the end to show the newest first.
     *
     * @param  array<string, string>  $query
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function searchNvd(array $query, int $page): array
    {
        $hash = md5((string) json_encode($query));

        if (isset($query['cveId'])) {
            $items = $this->cached("cve:nvd:list:{$hash}", 6 * self::HOUR, fn (): array => $this->nvdItems($query));

            return ['items' => $items, 'total' => count($items)];
        }

        $total = $this->cached("cve:nvd:total:{$hash}", 6 * self::HOUR, fn (): int => (int) $this->nvd($query + ['resultsPerPage' => 1])['totalResults']);
        $end = $total - ($page - 1) * self::PER_PAGE;
        if ($end <= 0) {
            return ['items' => [], 'total' => $total];
        }

        $start = max(0, $end - self::PER_PAGE);
        $items = $this->cached("cve:nvd:list:{$hash}:{$start}:{$end}", 6 * self::HOUR, fn (): array => array_reverse(
            $this->nvdItems($query + ['resultsPerPage' => $end - $start, 'startIndex' => $start])
        ));

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function searchKev(string $search, ?string $categoryId, int $page): array
    {
        [$cwes, $keyword] = $this->categoryFilter($categoryId);

        $matches = array_filter($this->kev(), static function (array $cve) use ($search, $cwes, $keyword): bool {
            $text = implode(' ', [$cve['cve_id'], $cve['title'], $cve['product'], $cve['summary']]);

            return ($cwes === [] || array_intersect($cwes, $cve['cwes']) !== [])
                && ($keyword === '' || stripos($text, $keyword) !== false)
                && ($search === '' || stripos($text, $search) !== false);
        });

        return [
            'items' => array_values(array_slice($matches, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            'total' => count($matches),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function kev(): array
    {
        return $this->cached(self::KEV_KEY, 12 * self::HOUR, fn (): array => $this->fetchKev());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function kevIfReady(): array
    {
        // The feed is over 1 MB, too much to pull from the database cache on every visit.
        $kev = SharedPageCache::store()->get('shared:'.self::KEV_KEY);
        if ($kev === null) {
            $kev = $this->cachedOrDeferred(self::KEV_KEY, 12 * self::HOUR, fn (): array => $this->fetchKev(), $fresh) ?? [];
            if ($fresh) {
                SharedPageCache::store()->put('shared:'.self::KEV_KEY, $kev, 300);
            }
        }

        return $kev;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fetchKev(): array
    {
        // The feed is about 2 MB and regularly needs more than 10 seconds.
        $entries = $this->get(self::KEV_URL, [], 'vulnerabilities', 30)['vulnerabilities'];
        usort($entries, static fn (array $a, array $b): int => ($b['dateAdded'] ?? '') <=> ($a['dateAdded'] ?? ''));

        $out = [];
        foreach ($entries as $entry) {
            $id = strtoupper((string) ($entry['cveID'] ?? ''));
            $cwes = array_values($entry['cwes'] ?? []);
            $out[$id] = [
                'cve_id' => $id,
                'title' => (string) ($entry['vulnerabilityName'] ?? $id),
                'product' => $this->productName((string) ($entry['vendorProject'] ?? ''), (string) ($entry['product'] ?? '')),
                'severity' => null,
                'cvss' => null,
                'summary' => (string) ($entry['shortDescription'] ?? ''),
                'cwes' => $cwes,
                'category_id' => self::categoryForCwes($cwes),
                'published' => (string) ($entry['dateAdded'] ?? ''),
                'mitigation' => (string) ($entry['requiredAction'] ?? ''),
                'hot' => true,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchDetail(string $cveId): ?array
    {
        try {
            // CIRCL answers unknown ids with 200 and an empty object.
            $record = $this->get(self::CIRCL_URL.$cveId);
            if (isset($record['containers']['cna'])) {
                return $this->fromCveRecord($cveId, $record);
            }
        } catch (HttpClientException) {
            // NVD below is the fallback.
        }

        return $this->nvdItems(['cveId' => $cveId], true)[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function fromCveRecord(string $cveId, array $record): array
    {
        $cna = $record['containers']['cna'];
        $containers = [$cna, ...($record['containers']['adp'] ?? [])];

        $cvss = [];
        $weaknesses = [];
        $references = [];
        foreach ($containers as $container) {
            foreach ($container['metrics'] ?? [] as $metric) {
                $cvss = $cvss ?: ($metric['cvssV3_1'] ?? $metric['cvssV3_0'] ?? $metric['cvssV4_0'] ?? $metric['cvssV2_0'] ?? []);
            }
            foreach ($container['problemTypes'] ?? [] as $type) {
                foreach ($type['descriptions'] ?? [] as $description) {
                    if (isset($description['cweId'])) {
                        $weaknesses[$description['cweId']] ??= (string) ($description['description'] ?? $description['cweId']);
                    }
                }
            }
            array_push($references, ...array_column($container['references'] ?? [], 'url'));
        }

        return $this->normalize($cveId, [
            'title' => (string) ($cna['title'] ?? ''),
            'summary' => $this->english($cna['descriptions'] ?? $cna['rejectedReasons'] ?? []),
            'affected' => $cna['affected'] ?? [],
            'cvss' => $cvss,
            'weaknesses' => $weaknesses,
            'references' => $references,
            'published' => (string) ($record['cveMetadata']['datePublished'] ?? ''),
            'source' => 'CIRCL',
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function nvdItems(array $query, bool $full = false): array
    {
        return array_map(function (array $entry) use ($full): array {
            $cve = $entry['cve'];

            // v3 first, because the severity filter is NVD's cvssV3Severity.
            $metric = [];
            foreach (['cvssMetricV31', 'cvssMetricV30', 'cvssMetricV40', 'cvssMetricV2'] as $version) {
                $metric = $metric ?: ($cve['metrics'][$version][0] ?? []);
            }

            $weaknesses = [];
            foreach ($cve['weaknesses'] ?? [] as $weakness) {
                foreach ($weakness['description'] ?? [] as $description) {
                    if (str_starts_with((string) ($description['value'] ?? ''), 'CWE-')) {
                        $weaknesses[$description['value']] = $description['value'];
                    }
                }
            }

            $item = $this->normalize($cve['id'], [
                'title' => '',
                'summary' => $this->english($cve['descriptions'] ?? []),
                'affected' => $cve['affected'][0]['affectedData'] ?? $this->affectedFromCpe($cve['configurations'] ?? []),
                'cvss' => ($metric['cvssData'] ?? []) + ['baseSeverity' => $metric['baseSeverity'] ?? null],
                'weaknesses' => $weaknesses,
                'references' => array_column($cve['references'] ?? [], 'url'),
                'published' => (string) ($cve['published'] ?? ''),
                'source' => 'NVD',
            ]);

            // Lists only show a summary, so keep their cache entries small.
            return $full ? $item : [
                ...array_diff_key($item, array_flip(['references', 'affected', 'weaknesses', 'vector'])),
                'summary' => Str::limit($item['summary'], 400),
            ];
        }, array_values($this->nvd($query)['vulnerabilities'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalize(string $cveId, array $raw): array
    {
        $cwes = array_keys($raw['weaknesses']);
        $categoryId = self::categoryForCwes($cwes);

        $products = [];
        $affected = [];
        foreach ($raw['affected'] as $entry) {
            $name = $this->productName((string) ($entry['vendor'] ?? ''), (string) ($entry['product'] ?? ''));
            if ($name === '') {
                continue;
            }
            $versions = array_filter(array_map(static fn (array $version): string => match (true) {
                isset($version['lessThan']) => '< '.$version['lessThan'],
                isset($version['lessThanOrEqual']) => '<= '.$version['lessThanOrEqual'],
                default => (string) ($version['version'] ?? ''),
            }, array_filter($entry['versions'] ?? [], static fn (array $v): bool => ($v['status'] ?? 'affected') === 'affected')));
            $products[] = $name;
            $affected[] = trim($name.' '.implode(', ', array_slice($versions, 0, 8)));
        }

        $product = $products[0] ?? '';
        $severity = strtoupper((string) ($raw['cvss']['baseSeverity'] ?? ''));

        return [
            'cve_id' => strtoupper($cveId),
            'title' => $raw['title'] ?: $this->buildTitle($cveId, $product, $cwes, $categoryId, $raw['summary']),
            'product' => $product,
            'affected' => array_slice(array_values(array_unique($affected)), 0, 10),
            'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : null,
            'cvss' => isset($raw['cvss']['baseScore']) ? (float) $raw['cvss']['baseScore'] : null,
            'vector' => (string) ($raw['cvss']['vectorString'] ?? ''),
            'summary' => $raw['summary'],
            'cwes' => $cwes,
            'weaknesses' => array_values($raw['weaknesses']),
            'category_id' => $categoryId,
            'references' => array_values(array_unique(array_filter(
                $raw['references'],
                static fn (mixed $url): bool => is_string($url) && preg_match('#^https?://#i', $url) === 1
            ))),
            'published' => substr($raw['published'], 0, 10),
            'source' => $raw['source'],
        ];
    }

    /**
     * NVD has no title field.
     *
     * @param  list<string>  $cwes
     */
    private function buildTitle(string $cveId, string $product, array $cwes, ?string $categoryId, string $summary): string
    {
        if ($product !== '' && $cwes !== []) {
            $label = $categoryId !== null ? ($this->categoryTitles()[$categoryId] ?? '') : '';
            // Name the CWE that gave the category, which is not always the first one.
            $cwe = collect($cwes)->first(static fn (string $id): bool => self::categoryForCwes([$id]) !== null, $cwes[0]);

            return $product.': '.($label !== '' ? "{$label} ({$cwe})" : $cwe);
        }

        $sentence = preg_match('/^.+?[.!?](?=\s|$)/s', $summary, $m) === 1 ? $m[0] : $summary;

        return $sentence !== '' ? Str::limit($sentence, 140, '…', preserveWords: true) : $cveId;
    }

    private function productName(string $vendor, string $product): string
    {
        $vendor = strcasecmp($vendor, 'n/a') === 0 ? '' : trim($vendor);
        $product = strcasecmp($product, 'n/a') === 0 ? '' : trim($product);

        return $vendor === '' || stripos($product, $vendor) === 0 ? $product : trim($vendor.' '.$product);
    }

    /**
     * @param  array<int, array<string, mixed>>  $configurations
     * @return list<array{vendor: string, product: string}>
     */
    private function affectedFromCpe(array $configurations): array
    {
        $criteria = $configurations[0]['nodes'][0]['cpeMatch'][0]['criteria'] ?? '';
        $parts = explode(':', $criteria);

        return isset($parts[4])
            ? [['vendor' => str_replace('_', ' ', $parts[3]), 'product' => str_replace('_', ' ', $parts[4])]]
            : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $descriptions
     */
    private function english(array $descriptions): string
    {
        foreach ($descriptions as $description) {
            if (str_starts_with((string) ($description['lang'] ?? ''), 'en')) {
                return trim((string) ($description['value'] ?? ''));
            }
        }

        return trim((string) ($descriptions[0]['value'] ?? ''));
    }

    /**
     * @return array<string, string>
     */
    private function categoryTitles(): array
    {
        return $this->categoryTitles ??= SharedPageCache::catalog()->pluck('title', 'id')->all();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function nvd(array $query): array
    {
        return $this->get(self::NVD_URL, $query, 'totalResults');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws HttpClientException
     */
    private function get(string $url, array $query = [], ?string $requiredKey = null, int $timeout = 10): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $downKey = 'cve:down:'.$host;

        // One slow outage must not tie up every PHP worker, so a failed host is skipped for a minute.
        if (Cache::has($downKey)) {
            throw new ConnectionException("{$host} is cooling down after a failure.");
        }

        $apiKey = $url === self::NVD_URL ? (string) config('services.nvd.api_key') : '';

        try {
            $json = Http::timeout($timeout)
                ->connectTimeout(5)
                ->withHeaders(['Accept-Encoding' => 'gzip'] + ($apiKey !== '' ? ['apiKey' => $apiKey] : []))
                ->acceptJson()
                ->retry(2, 300)
                ->get($url, $query)
                ->json();

            if (! is_array($json) || ($requiredKey !== null && ! array_key_exists($requiredKey, $json))) {
                throw new ConnectionException("{$host} returned an unexpected body.");
            }

            return $json;
        } catch (HttpClientException $e) {
            $status = $e instanceof RequestException ? $e->response->status() : 0;
            // Other 4xx answers are about this one query, not about the host. NVD rate limits with 403.
            if ($status === 0 || $status === 403 || $status === 429 || $status >= 500) {
                Cache::put($downKey, true, 60);
            }

            throw $e;
        }
    }

    /**
     * Cache::remember that keeps the expired value and returns it when the refresh fails.
     *
     * @throws HttpClientException when the refresh fails and there is no old value
     */
    private function cached(string $key, int $ttl, Closure $fetch): mixed
    {
        $hit = Cache::get($key);
        if ($hit !== null && $hit['until'] > now()->timestamp) {
            return $hit['data'];
        }

        try {
            $data = $fetch();
        } catch (HttpClientException $e) {
            if ($hit === null) {
                throw $e;
            }
            $this->degraded = true;

            return $hit['data'];
        }

        // Recheck sooner: a missing CVE may get published, and CIRCL has better titles than the NVD fallback.
        $until = now()->timestamp + ($data === null || ($data['source'] ?? '') === 'NVD' ? self::HOUR : $ttl);
        Cache::put($key, ['until' => $until, 'data' => $data], self::STALE_SECONDS);

        return $data;
    }

    /**
     * Returns what is cached right now and refreshes it after the response when it is missing or old.
     */
    private function cachedOrDeferred(string $key, int $ttl, Closure $fetch, ?bool &$fresh = null): mixed
    {
        $hit = Cache::get($key);
        $fresh = $hit !== null && $hit['until'] > now()->timestamp;
        if (! $fresh && Cache::add($key.':refreshing', true, 60)) {
            defer(fn () => rescue(fn () => $this->cached($key, $ttl, $fetch), report: false), $key);
        }

        return $hit['data'] ?? null;
    }
}
