<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use App\Services\WidgetRenderer;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerPanelAndLeaderboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
    }

    public function test_owner_routes_enforce_strict_role_authorization(): void
    {
        $this->get('/owner')->assertRedirect('/users?returnurl='.urlencode('/owner'));

        $learner = User::where('role', User::ROLE_USER)->firstOrFail();
        $this->actingAs($learner)->get('/owner')->assertForbidden();
        $this->actingAs($learner)->get('/owner/categories')->assertForbidden();
        $this->actingAs($learner)->get('/owner/labs')->assertForbidden();
        $this->actingAs($learner)->get('/owner/users')->assertForbidden();

        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $this->actingAs($owner)->get('/owner')->assertOk()->assertSee('Owner Control Panel');
    }

    public function test_owner_crud_for_category_lab_and_user_progress_reset_plus_leaderboard_and_certificate(): void
    {
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $learner = User::where('role', User::ROLE_USER)->firstOrFail();

        // 1. Owner creates a Category
        $this->actingAs($owner)->post('/owner/categories', [
            'id' => 'custom-api-flaws',
            'title' => 'Custom API Flaws',
            'topic_route' => '/web-security/api-testing',
            'sort_order' => 99,
        ])->assertRedirect('/owner/categories');
        $this->assertDatabaseHas('categories', ['id' => 'custom-api-flaws', 'title' => 'Custom API Flaws']);

        // 2. Owner creates a Lab inside that Category
        $this->actingAs($owner)->post('/owner/labs', [
            'category_id' => 'custom-api-flaws',
            'title' => 'Custom API Parameter Bypass',
            'href' => '/web-security/api-testing/lab-custom-api-bypass',
            'difficulty' => 'PRACTITIONER',
            'sort_order' => 1,
            'description_html' => 'Exploit custom API parameter flaw.',
            'hint_text' => 'Try submitting the official token.',
            'solution_text' => 'Submit custom_api_bypass_token.',
            'theme' => 'ecommerce',
            'solution_payloads' => 'custom_api_bypass_token',
            'has_my_account' => '1',
        ])->assertRedirect('/owner/labs');

        $customLab = Lab::where('href', '/web-security/api-testing/lab-custom-api-bypass')->firstOrFail();
        $this->assertSame(1, Category::findOrFail('custom-api-flaws')->lab_count);

        // 4. Learner exploits an Apprentice SQLi lab + the custom Practitioner lab -> Leaderboard remains 0 pts until SDL{...} flags are submitted -> 35 pts
        $sqliLab = Lab::where('category_id', 'sql-injection')->where('difficulty', 'APPRENTICE')->firstOrFail();
        $sqliLaunch = $this->actingAs($learner)->get("/academy/labs/launch/{$sqliLab->id}");
        $sqliUrl = (string) parse_url((string) $sqliLaunch->headers->get('Location'), PHP_URL_PATH);
        $sqliSession = LabSession::findByToken(substr($sqliUrl, 5));
        $this->actingAs($learner)->get($sqliUrl.'?category='.urlencode("Gifts' OR 1=1--"))->assertOk();

        $customLaunch = $this->actingAs($learner)->get("/academy/labs/launch/{$customLab->id}");
        $customUrl = (string) parse_url((string) $customLaunch->headers->get('Location'), PHP_URL_PATH);
        $this->actingAs($learner)->get($customUrl.'?search=custom_api_bypass_token')->assertOk();

        // Owner updates custom lab with hyphenated / brace custom payload -> captures flag first, requires submit to solve
        $this->actingAs($owner)->put("/owner/labs/{$customLab->id}", [
            'category_id' => 'custom-api-flaws',
            'title' => 'Custom API Parameter Bypass',
            'href' => '/web-security/api-testing/lab-custom-api-bypass',
            'difficulty' => 'PRACTITIONER',
            'sort_order' => 1,
            'description_html' => 'Exploit custom API parameter flaw.',
            'theme' => 'ecommerce',
            'solution_payloads' => 'FLAG{hyphen-bypass-2026}',
            'has_my_account' => '1',
        ])->assertRedirect('/owner/labs');
        $resetCustom = $this->actingAs($learner)->post("/academy/labs/{$customLab->id}/reset");
        $resetCustomUrl = (string) parse_url((string) $resetCustom->headers->get('Location'), PHP_URL_PATH);
        $this->assertNotSame($customUrl, $resetCustomUrl);
        $resetCustomSession = LabSession::findByToken(substr($resetCustomUrl, 5));
        $customCaptured = $this->actingAs($learner)->get($resetCustomUrl.'?search='.urlencode('FLAG{hyphen-bypass-2026}'))->assertOk()->getContent();
        $this->assertStringContainsString('id="notification-flagcaptured"', $customCaptured);
        $this->assertStringContainsString('notification-labsolved-hidden', $customCaptured);

        // Before flag submission: Leaderboard still has 0 solved points for learner
        $lbBeforeSubmit = $this->actingAs($learner)->get('/web-security/hall-of-fame')->assertOk()->getContent();
        $this->assertStringNotContainsString('35 pts', $lbBeforeSubmit);

        // Submit both SDL{...} flags (one via Tab 1 Lab Detail endpoint, one via Tab 2 Workbench endpoint)
        $this->actingAs($learner)->post("/academy/labs/{$sqliLab->id}/submit-flag", ['answer' => $sqliSession->ctfFlag()])->assertRedirect($sqliLab->href);
        $customSolved = $this->actingAs($learner)->post($resetCustomUrl.'/submit-solution', ['answer' => $resetCustomSession->ctfFlag()])->assertOk()->getContent();
        $this->assertStringContainsString('class="notification-labsolved"', $customSolved);

        // 1 Apprentice (10 pts) + 1 Practitioner (25 pts) = 35 pts
        $lbHtml = $this->actingAs($learner)->get('/web-security/hall-of-fame')->assertOk()->getContent();
        $this->assertStringContainsString('Demo Learner', $lbHtml);
        $this->assertStringContainsString('35 pts', $lbHtml);
        $this->assertStringNotContainsString('<script', strtolower($lbHtml));

        // Certificate feature removed -> 404, while Dashboard & Account track solved labs without /certificate links
        $this->actingAs($learner)->get('/certificate')->assertNotFound();
        $this->actingAs($learner)->get('/certificate?mode=report')->assertNotFound();

        $dashHtml = $this->actingAs($learner)->get('/web-security/dashboard')->assertOk()->getContent();
        $this->assertStringContainsString('35', $dashHtml);
        $this->assertStringContainsString('Custom API Parameter Bypass', $dashHtml);
        $this->assertStringNotContainsString('/certificate', $dashHtml);

        $accHtml = $this->actingAs($learner)->get('/users/youraccount/personaldetails')->assertOk()->getContent();
        $this->assertStringContainsString('Custom API Parameter Bypass', $accHtml);
        $this->assertStringNotContainsString('/certificate', $accHtml);

        // 5. Owner resets learner's progress -> leaderboard drops back to 0 pts
        $this->actingAs($owner)->post("/owner/users/{$learner->id}/reset-progress")->assertRedirect();
        $this->assertSame(0, LabSession::where('user_id', $learner->id)->where('solved', true)->count());

        $lbAfterReset = $this->actingAs($owner)->get('/leaderboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('35 pts', $lbAfterReset);

        // 6. Owner deletes Lab, Category
        $this->actingAs($owner)->delete("/owner/labs/{$customLab->id}")->assertRedirect('/owner/labs');
        $this->actingAs($owner)->delete('/owner/categories/custom-api-flaws')->assertRedirect('/owner/categories');
        $this->assertDatabaseMissing('categories', ['id' => 'custom-api-flaws']);
    }

    public function test_owner_user_management_guards_and_all_owner_views_render_without_js(): void
    {
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();

        // All owner pages render cleanly without <script>
        foreach (['/owner', '/owner/categories', '/owner/categories/create', '/owner/labs', '/owner/labs/create', '/owner/users', '/owner/users/create'] as $url) {
            $res = $this->actingAs($owner)->get($url);
            $res->assertOk("Failed owner view {$url}");
            $this->assertStringNotContainsString('<script', strtolower($res->getContent()));
        }

        // Self-demote & self-delete protections
        $this->actingAs($owner)->put("/owner/users/{$owner->id}", [
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'user',
        ])->assertSessionHasErrors('role');

        $this->actingAs($owner)->delete("/owner/users/{$owner->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'role' => 'owner']);

        // Owner creates, updates, and deletes another user
        $this->actingAs($owner)->post('/owner/users', [
            'name' => 'Student Two',
            'email' => 'Student2@SecDevLab.Local',
            'password' => 'secret123',
            'role' => 'user',
        ])->assertRedirect('/owner/users');

        $created = User::where('email', 'student2@secdevlab.local')->firstOrFail();
        $this->actingAs($owner)->get("/owner/users/{$created->id}/edit")->assertOk();
        $this->actingAs($owner)->put("/owner/users/{$created->id}", [
            'name' => 'Student Two Updated',
            'email' => 'student2@secdevlab.local',
            'role' => 'owner',
        ])->assertRedirect('/owner/users');
        $this->assertSame('owner', $created->fresh()->role);

        $this->actingAs($owner)->delete("/owner/users/{$created->id}")->assertRedirect('/owner/users');
        $this->assertDatabaseMissing('users', ['id' => $created->id]);

        // Print stylesheet & light-only contrast rules check
        $css = file_get_contents(public_path('content/academy-modern.css'));
        $this->assertStringContainsString('@media print', $css);
        $this->assertStringContainsString('[data-theme="light"]', $css);
        $this->assertStringNotContainsString('[data-theme="dark"]', $css);
        $this->assertStringContainsString('.container-cards-white-medium-space-between', $css);

        // Dynamic Owner-created category topic route renders 200 OK instead of 404
        $this->actingAs($owner)->post('/owner/categories', [
            'id' => 'cloud-misconfig',
            'title' => 'Cloud Misconfigurations',
            'topic_route' => '/web-security/cloud-misconfig',
            'sort_order' => 101,
        ])->assertRedirect('/owner/categories');
        $this->get('/web-security/cloud-misconfig')->assertOk()->assertSee('Cloud Misconfigurations');

        // Uppercase email login & /\ open redirect defense
        $this->post('/users/logout')->assertRedirect('/users');
        $this->post('/users', [
            'email' => 'User@SecDevLab.Local',
            'password' => 'user12345',
            'returnurl' => '/\\evil.example',
        ])->assertRedirect('/onboarding');
    }

    public function test_only_the_owner_can_download_a_backup_without_secrets(): void
    {
        $this->seed();
        $this->post('/owner/backup')->assertRedirectContains('/users');

        $learner = User::factory()->create(['name' => 'Backup Learner', 'email' => 'backup@example.test']);
        $lab = Lab::firstOrFail();
        LabSession::create([
            'user_id' => $learner->id, 'lab_id' => $lab->id, 'instance_token' => 'live-token-must-stay-private',
            'expires_at' => now()->addHour(), 'solved' => true, 'solved_at' => '2026-01-02 03:04:05', 'carlos_secret' => 'lab-secret-must-stay-private', 'executable_exts' => LabSession::DEFAULT_EXECUTABLE_EXTS,
        ]);
        $unsolved = Lab::whereKeyNot($lab->id)->firstOrFail();
        LabSession::create(['user_id' => $learner->id, 'lab_id' => $unsolved->id, 'instance_token' => 'another-token', 'expires_at' => now()->addHour(), 'carlos_secret' => 'x', 'executable_exts' => LabSession::DEFAULT_EXECUTABLE_EXTS]);

        $this->actingAs($learner)->post('/owner/backup')->assertForbidden();

        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $this->actingAs($owner);
        foreach (['en' => 'Download Backup (JSON)', 'id' => 'Unduh Backup (JSON)'] as $locale => $label) {
            $this->withSession(['locale' => $locale])->get('/owner')->assertOk()
                ->assertSee($label)->assertSee('method="POST" action="/owner/backup"', false)->assertSee('name="_token"', false);
        }

        $this->travelTo('2026-12-25 10:00:00');
        $response = $this->post('/owner/backup')->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Disposition', 'attachment; filename="secdevlab-backup-2026-12-25.json"')
            ->assertHeader('Cache-Control', 'no-store, private');

        $backup = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['exported_at', 'app_name', 'users', 'solved_labs', 'categories', 'labs'], array_keys($backup));
        $this->assertSame('SecDevLab', $backup['app_name']);
        $this->assertStringStartsWith('2026-12-25T10:00:00', $backup['exported_at']);
        $this->assertCount(User::count(), $backup['users']);
        $row = collect($backup['users'])->firstWhere('email', 'backup@example.test');
        $this->assertSame(['id', 'name', 'email', 'role', 'learning_track', 'onboarding_completed_at', 'created_at'], array_keys($row));
        $this->assertCount(1, $backup['solved_labs']);
        $this->assertSame(['user_id', 'lab_id', 'solved_at'], array_keys($backup['solved_labs'][0]));
        $this->assertSame([$learner->id, $lab->id], [$backup['solved_labs'][0]['user_id'], $backup['solved_labs'][0]['lab_id']]);
        $this->assertStringStartsWith('2026-01-02T03:04:05', $backup['solved_labs'][0]['solved_at']);
        $this->assertCount(31, $backup['categories']);
        $this->assertSame(['id', 'title', 'topic_route'], array_keys($backup['categories'][0]));
        $this->assertCount(273, $backup['labs']);
        $this->assertSame(['id', 'category_id', 'href', 'title', 'difficulty'], array_keys($backup['labs'][0]));

        foreach (['"password"', 'remember_token', $learner->password, $owner->password, $learner->remember_token, 'must-stay-private', 'another-token'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, stripslashes($response->getContent()));
        }
    }
}
