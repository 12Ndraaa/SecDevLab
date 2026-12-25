<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use App\Services\PublicCveService;
use App\Services\WidgetRenderer;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicCveTest extends TestCase
{
    use RefreshDatabase;

    private const BANNER = 'Public CVE data is busy right now';

    protected function setUp(): void
    {
        parent::setUp();
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
    }

    public function test_list_shows_newest_first_with_get_filters_and_pagination(): void
    {
        config(['services.nvd.api_key' => 'test-key']);
        $this->fakeCveApis();

        $html = $this->get('/cve?search=shop&category=sql-injection&severity=high')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'CVE-2024-10025'), strpos($html, 'CVE-2024-10039'));
        $this->assertStringNotContainsString('CVE-2024-10024', $html);
        $this->assertStringContainsString('Acme Shop: SQL injection (CWE-89)', $html);
        $this->assertStringContainsString('category=sql-injection&amp;severity=high&amp;page=2', $html);
        $this->assertStringNotContainsString(self::BANNER, $html);
        $this->assertStringNotContainsString('<script', strtolower($html));

        Http::assertSent(static fn (Request $r): bool => $r->hasHeader('apiKey', 'test-key')
            && $r['cweId'] === 'CWE-89' && $r['cvssV3Severity'] === 'HIGH' && $r['keywordSearch'] === 'shop');
        Http::assertNotSent(static fn (Request $r): bool => ! str_contains($r->url(), 'nvd.nist.gov') && $r->hasHeader('apiKey'));

        // The last page is the short one.
        $last = $this->get('/cve?page=3')->assertOk()->getContent();
        $this->assertStringContainsString('CVE-2024-10009', $last);
        $this->assertStringContainsString('CVE-2024-10000', $last);
        $this->assertStringNotContainsString('CVE-2024-10010', $last);

        $this->get('/cve?page=99999999')->assertOk();
        $this->get('/cve?search[]=x&category[]=y&severity=bogus&page[]=1')->assertOk();
    }

    public function test_list_is_cached_for_six_hours_and_falls_back_to_old_data(): void
    {
        $down = false;
        Http::fake(function () use (&$down) {
            return $down ? Http::response('', 429) : null;
        });
        $this->fakeCveApis();

        $this->get('/cve')->assertOk();
        $sent = Http::recorded()->count();
        $this->get('/cve')->assertOk()->assertSee('CVE-2024-10039');
        $this->assertSame($sent, Http::recorded()->count());

        $down = true;
        $this->travel(7)->hours();
        $this->get('/cve')->assertOk()->assertSee('CVE-2024-10039')->assertSee(self::BANNER);
    }

    /** @return array<string, array{int}> */
    public static function outages(): array
    {
        return ['rate limited' => [429], 'forbidden' => [403], 'server error' => [503], 'timeout' => [0]];
    }

    #[DataProvider('outages')]
    public function test_outage_never_breaks_a_page(int $status): void
    {
        Http::fake(['*' => $status === 0 ? Http::failedConnection('timed out') : Http::response('', $status)]);

        $this->get('/cve')->assertOk()->assertSee(self::BANNER);
        $this->get('/cve?hot=1')->assertOk()->assertSee(self::BANNER);
        $this->get('/cve/CVE-2024-31445')->assertStatus(503)->assertSee(self::BANNER);

        foreach (['/', '/', '/web-security/sql-injection/lab-retrieve-hidden-data'] as $path) {
            $this->get($path)->assertOk()->assertDontSee('/cve/CVE-', false);
        }
    }

    public function test_detail_uses_circl_and_links_labs(): void
    {
        $this->fakeCveApis();

        $this->get('/cve/cve-2024-31445')->assertOk();
        $html = $this->get('/cve/CVE-2024-31445')->assertOk()->getContent();
        $this->assertStringContainsString('Cacti SQL injection (authenticated) in automation_get_new_graphs_sql()', $html);
        $this->assertStringContainsString('/web-security/sql-injection/lab-retrieve-hidden-data', $html);
        $this->assertStringContainsString('ACTIVELY EXPLOITED', $html);
        $this->assertStringContainsString('Apply the vendor update.', $html);
        $this->assertStringContainsString('https://example.test/cacti', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertCount(1, Http::recorded(static fn (Request $r): bool => str_contains($r->url(), 'circl.lu')));
    }

    public function test_detail_falls_back_to_nvd_and_unknown_ids_are_404(): void
    {
        $this->fakeCveApis();

        $this->get('/cve/CVE-2024-10039')->assertOk()->assertSee('Acme Shop: SQL injection (CWE-89)')->assertSee('NVD');
        $this->get('/cve/CVE-2024-99999')->assertNotFound();
        $this->get('/cve/not-a-cve')->assertNotFound();
    }

    public function test_hot_filter_reads_cisa_kev(): void
    {
        $this->fakeCveApis();

        $html = $this->get('/cve?hot=1')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'CVE-2023-0001'), strpos($html, 'CVE-2024-31445'));
        $this->assertStringContainsString('ACTIVELY EXPLOITED', $html);

        $this->get('/cve?hot=1&category=os-command-injection')->assertOk()->assertSee('CVE-2023-0001')->assertDontSee('CVE-2024-31445');
    }

    public function test_id_search_respects_the_other_filters(): void
    {
        $this->fakeCveApis();
        $card = 'href="/cve/CVE-2024-10039"';

        $this->get('/cve?search=cve-2024-10039')->assertOk()->assertSee($card, false);
        $this->get('/cve?search=CVE-2024-10039&severity=HIGH&category=sql-injection')->assertOk()->assertSee($card, false);
        $this->get('/cve?search=CVE-2024-10039&severity=HIGH&hot=1')->assertOk()->assertDontSee($card, false);
        $this->get('/cve?search=CVE-2024-10039&severity=LOW')->assertOk()->assertDontSee($card, false);
        $this->get('/cve?search=CVE-2024-10039&category=jwt')->assertOk()->assertDontSee($card, false);
    }

    public function test_embedded_cards_fill_in_after_the_first_visit(): void
    {
        $this->fakeCveApis();
        $lab = '/web-security/sql-injection/lab-retrieve-hidden-data';

        $this->get($lab)->assertOk()->assertDontSee('/cve/CVE-', false);
        $this->get($lab)->assertOk()->assertSee('/cve/CVE-2024-10039', false)->assertDontSee('CVE-2024-10035');

        $this->get('/')->assertOk();
        $this->get('/')->assertOk()->assertSee('Cacti SQL Injection Vulnerability');
    }

    public function test_every_mapped_category_exists_and_local_importer_is_gone(): void
    {
        $map = (new \ReflectionClassConstant(PublicCveService::class, 'CATEGORY_MAP'))->getValue();
        $this->assertEqualsCanonicalizing(Category::pluck('id')->all(), array_keys($map));

        $this->assertFalse(Schema::hasTable('cve_articles'));
        $this->assertArrayNotHasKey('cve:sync-trickest', Artisan::all());
        $owner = User::where('role', 'owner')->firstOrFail();
        $this->actingAs($owner)->get('/owner/cves')->assertNotFound();
    }
}
