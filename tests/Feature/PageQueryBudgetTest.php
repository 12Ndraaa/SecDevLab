<?php

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use App\Services\WidgetRenderer;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PageQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
        $this->fakeCveApis();
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function publicPages(): array
    {
        return [
            'all labs' => ['/web-security/all-labs', 2],
            'hall of fame' => ['/web-security/hall-of-fame', 4],
            'hall of fame, one category' => ['/web-security/hall-of-fame?category=jwt', 4],
            'home' => ['/', 4],
            'cve list' => ['/cve', 2],
            'learning paths' => ['/web-security/learning-paths', 2],
        ];
    }

    #[DataProvider('publicPages')]
    public function test_shared_page_data_is_read_from_the_database_once(string $url, int $firstVisitBudget): void
    {
        $this->assertLessThanOrEqual($firstVisitBudget, $this->countQueries($url), "First visit of {$url}");
        $this->assertSame(0, $this->countQueries($url), "Second visit of {$url}");
        // The CISA feed arrives after the first response, so only the third visit reads it from the local copy.
        $this->assertSame(0, $this->countQueries($url), "Third visit of {$url}");
    }

    public function test_hall_of_fame_shows_a_solve_a_reset_and_a_rename_at_once(): void
    {
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $learner = User::factory()->create(['name' => 'Speedy Learner']);
        $lab = Lab::where('category_id', 'jwt')->where('difficulty', 'EXPERT')->firstOrFail();

        $points = fn (string $query = ''): ?string => preg_match(
            '/<strong>Speedy \w+<\/strong><\/td>.*?(\d+) pts/s',
            $this->get('/web-security/hall-of-fame'.$query)->assertOk()->getContent(),
            $m
        ) === 1 ? $m[1] : null;

        $before = $points();
        $session = LabSession::forUserAndLab($learner->id, $lab->id, 'light', 'en');
        $session->solved = true;
        $session->solved_at = now();
        $session->save();
        $this->assertSame('0', $before);
        $this->assertSame('50', $points());
        $this->assertSame('50', $points('?category=jwt'));
        $this->assertSame('0', $points('?category=clickjacking'));

        $this->actingAs($owner)->post("/owner/users/{$learner->id}/reset-progress")->assertRedirect();
        $this->assertSame('0', $points());

        $learner->update(['name' => 'Speedy Renamed']);
        $this->get('/web-security/hall-of-fame')->assertSee('Speedy Renamed')->assertDontSee('Speedy Learner');
    }

    public function test_catalog_pages_show_an_owner_edit_at_once(): void
    {
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $lab = Lab::where('category_id', 'jwt')->firstOrFail();
        $this->get('/web-security/all-labs')->assertSee($lab->title);

        $lab->update(['title' => 'Freshly renamed JWT lab']);
        $this->get('/web-security/all-labs')->assertSee('Freshly renamed JWT lab');

        $this->actingAs($owner)->delete("/owner/labs/{$lab->id}")->assertRedirect();
        $this->get('/web-security/all-labs')->assertDontSee('href="'.$lab->href.'"', false);
    }

    private function countQueries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();

        return count(DB::getQueryLog());
    }
}
