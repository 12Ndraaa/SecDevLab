<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** Fakes 40 NVD entries (oldest first, like the real API), one CIRCL record, and two CISA KEV entries. */
    protected function fakeCveApis(): void
    {
        $nvdEntry = static fn (string $id): array => ['cve' => [
            'id' => $id,
            'published' => '2024-05-14T15:15:00.000',
            'descriptions' => [['lang' => 'en', 'value' => "SQL injection in Acme Shop reported as {$id}."]],
            'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 8.8, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N']]]],
            'weaknesses' => [['description' => [['lang' => 'en', 'value' => 'CWE-89']]]],
            'affected' => [['affectedData' => [['vendor' => 'Acme', 'product' => 'Shop']]]],
            'references' => [['url' => 'https://example.test/advisory'], ['url' => 'javascript:alert(1)']],
        ]];

        Http::fake([
            'services.nvd.nist.gov/*' => static function (Request $request) use ($nvdEntry) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                if (isset($query['cveId'])) {
                    $found = $query['cveId'] === 'CVE-2024-10039' ? [$nvdEntry($query['cveId'])] : [];

                    return Http::response(['totalResults' => count($found), 'vulnerabilities' => $found]);
                }
                $start = (int) ($query['startIndex'] ?? 0);
                $ids = range($start, min(39, $start + (int) $query['resultsPerPage'] - 1));

                return Http::response([
                    'totalResults' => 40,
                    'vulnerabilities' => array_map(static fn (int $i): array => $nvdEntry('CVE-2024-'.(10000 + $i)), $ids),
                ]);
            },
            'vulnerability.circl.lu/api/cve/CVE-2024-31445' => Http::response([
                'cveMetadata' => ['datePublished' => '2024-05-13T14:00:00Z'],
                'containers' => ['cna' => [
                    'title' => 'Cacti SQL injection (authenticated) in automation_get_new_graphs_sql()',
                    'descriptions' => [['lang' => 'en', 'value' => 'Cacti has a SQL injection flaw.']],
                    'affected' => [['vendor' => 'Cacti', 'product' => 'cacti', 'versions' => [['version' => '< 1.2.27', 'status' => 'affected']]]],
                    'problemTypes' => [['descriptions' => [['cweId' => 'CWE-89', 'description' => 'CWE-89: SQL Injection']]]],
                    'metrics' => [['cvssV3_1' => ['baseScore' => 8.8, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N']]],
                    'references' => [['url' => 'https://example.test/cacti'], ['url' => 'javascript:alert(1)']],
                ]],
            ]),
            'vulnerability.circl.lu/*' => Http::response('{}'),
            'www.cisa.gov/*' => Http::response(['vulnerabilities' => [
                ['cveID' => 'CVE-2023-0001', 'vendorProject' => 'OldCorp', 'product' => 'Router', 'vulnerabilityName' => 'OldCorp Router Command Injection', 'dateAdded' => '2023-01-01', 'shortDescription' => 'Old flaw.', 'requiredAction' => 'Patch it.', 'cwes' => ['CWE-78']],
                ['cveID' => 'CVE-2024-31445', 'vendorProject' => 'Cacti', 'product' => 'Cacti', 'vulnerabilityName' => 'Cacti SQL Injection Vulnerability', 'dateAdded' => '2026-01-01', 'shortDescription' => 'Exploited flaw.', 'requiredAction' => 'Apply the vendor update.', 'cwes' => ['CWE-89']],
            ]]),
        ]);
    }
}
