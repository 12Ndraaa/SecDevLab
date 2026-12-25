<?php

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use App\Services\LearningPathService;
use App\Services\WidgetRenderer;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LearningPathTest extends TestCase
{
    use RefreshDatabase;

    private const ANSWERS = ['experience' => 'basics', 'goal' => 'bug-bounty', 'topic' => 'client-side'];

    protected function setUp(): void
    {
        parent::setUp();
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
        $this->fakeCveApis();
    }

    private function register(array $extra = []): User
    {
        $this->post('/users/register', [
            'name' => 'Newbie', 'email' => 'newbie@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', ...$extra,
        ])->assertRedirect();

        return User::where('email', 'newbie@example.test')->firstOrFail();
    }

    private function learner(?string $track = null): User
    {
        return User::factory()->create(['learning_track' => $track]);
    }

    private function solve(User $user, Lab $lab): void
    {
        LabSession::forUserAndLab($user->id, $lab->id, 'light', 'en')->forceFill(['solved' => true, 'solved_at' => now()])->save();
    }

    public function test_a_new_user_goes_from_register_through_the_questions_to_a_path(): void
    {
        $this->post('/users/register', [
            'name' => 'Newbie', 'email' => 'newbie@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass',
        ])->assertRedirect('/onboarding');

        $page = $this->get('/onboarding')->assertOk()->assertSee('Build my learning path')->assertSee('Skip for now');
        foreach (LearningPathService::QUESTIONS as $question => $answers) {
            foreach ($answers as $answer) {
                $page->assertSee('name="'.$question.'" value="'.$answer.'"', false);
            }
        }

        $this->post('/onboarding', self::ANSWERS)->assertRedirect('/web-security/learning-paths');
        $user = User::where('email', 'newbie@example.test')->firstOrFail();
        $this->assertSame('client-side', $user->learning_track);
        $this->assertSame(self::ANSWERS, $user->onboarding_answers);
        $this->assertNotNull($user->onboarding_completed_at);

        $this->get('/web-security/dashboard')->assertOk()->assertSee('My learning path')->assertSee('Client-Side Hunter')->assertSee('0 / ');
        $this->get('/web-security/learning-paths')->assertOk()->assertSee('Client-Side Hunter')->assertSee('Next quest');

        $this->post('/users/logout');
        $this->post('/users', ['email' => 'newbie@example.test', 'password' => 'secret-pass'])->assertRedirect('/web-security/dashboard');
    }

    public function test_skipping_ends_the_onboarding_and_opens_the_page_the_user_wanted(): void
    {
        $this->post('/users/register', [
            'name' => 'Newbie', 'email' => 'newbie@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass', 'returnurl' => '/cve?page=2',
        ])->assertRedirect('/onboarding?returnurl=%2Fcve%3Fpage%3D2');
        $this->get('/onboarding?returnurl=%2Fcve%3Fpage%3D2')->assertSee('name="returnurl" value="/cve?page=2"', false);

        $this->post('/onboarding', ['skip' => 1, 'returnurl' => '/cve?page=2'])->assertRedirect('/cve?page=2');
        $user = User::where('email', 'newbie@example.test')->firstOrFail();
        $this->assertNotNull($user->onboarding_completed_at);
        $this->assertNull($user->learning_track);
        $this->get('/web-security/dashboard')->assertSee('Fill in the 30-second questionnaire');

        $this->post('/onboarding', ['skip' => 1, 'returnurl' => '//evil.com'])->assertRedirect('/web-security/dashboard');
        $this->post('/users/logout');
        $this->post('/users', ['email' => 'newbie@example.test', 'password' => 'secret-pass'])->assertRedirect('/web-security/dashboard');
    }

    public function test_the_first_login_of_a_learner_opens_the_onboarding_but_an_owner_or_older_user_is_left_alone(): void
    {
        $login = fn (User $user) => $this->post('/users', ['email' => $user->email, 'password' => 'password']);

        $new = User::factory()->create(['onboarding_completed_at' => null]);
        $login($new)->assertRedirect('/onboarding');
        $this->post('/users/logout');

        $owner = User::factory()->create(['onboarding_completed_at' => null]);
        $owner->role = User::ROLE_OWNER;
        $owner->save();
        $login($owner)->assertRedirect('/web-security/dashboard');
        $this->post('/users/logout');

        $login(User::factory()->create())->assertRedirect('/web-security/dashboard');
        $this->get('/web-security/dashboard')->assertSee('Fill in the 30-second questionnaire');
    }

    public function test_the_migration_marks_existing_users_so_they_are_not_forced(): void
    {
        $migration = require database_path('migrations/2026_12_25_000002_add_learning_path_to_users_table.php');
        $migration->down();
        DB::table('users')->insert(['name' => 'Old', 'email' => 'old@example.test', 'password' => bcrypt('password'), 'role' => 'user']);
        $migration->up();

        $old = User::where('email', 'old@example.test')->firstOrFail();
        $this->assertNotNull($old->onboarding_completed_at);
        $this->assertNull($old->learning_track);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function badAnswers(): array
    {
        return [
            'nothing' => [[]],
            'one missing' => [['experience' => 'basics', 'goal' => 'bug-bounty']],
            'unknown answer' => [['topic' => 'hacked'] + self::ANSWERS],
            'answer of another question' => [['topic' => 'basics'] + self::ANSWERS],
            'array' => [['topic' => ['client-side']] + self::ANSWERS],
        ];
    }

    #[DataProvider('badAnswers')]
    public function test_invalid_answers_are_rejected(array $answers): void
    {
        $user = $this->learner();

        $this->actingAs($user)->from('/onboarding')->post('/onboarding', $answers)->assertRedirect('/onboarding')->assertSessionHasErrors();
        $this->assertNull($user->fresh()->learning_track);
        $this->assertNull($user->fresh()->onboarding_answers);
        $this->get('/onboarding')->assertOk()->assertSee('Please answer all three questions.');
    }

    public function test_the_path_fields_cannot_be_mass_assigned(): void
    {
        $user = $this->register(['learning_track' => 'advanced-mastery', 'onboarding_completed_at' => '2020-01-01']);
        $this->assertNull($user->learning_track);
        $this->assertNull($user->onboarding_completed_at);

        $this->post('/onboarding', ['learning_track' => 'advanced-mastery', 'role' => 'owner'] + self::ANSWERS);
        $this->assertSame('client-side', $user->fresh()->learning_track);
        $this->assertSame(self::ANSWERS, $user->fresh()->onboarding_answers);
        $this->assertSame(User::ROLE_USER, $user->fresh()->role);
    }

    public function test_guests_cannot_save_a_path(): void
    {
        $this->get('/onboarding')->assertRedirect('/users?returnurl=%2Fonboarding');
        foreach (['/onboarding', '/web-security/learning-paths'] as $url) {
            $this->post($url, self::ANSWERS + ['track' => 'foundations'])->assertRedirectContains('/users');
        }
        $this->get('/web-security/learning-paths')->assertOk()->assertSee('Web Security Foundations')->assertSee('/users/register', false);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function recommendations(): array
    {
        return [
            'beginner who mixes' => ['beginner', 'bug-bounty', 'mixed', 'foundations'],
            'fundamentals first' => ['advanced', 'fundamentals', 'server-side', 'foundations'],
            'beginner with a favourite' => ['beginner', 'bug-bounty', 'client-side', 'client-side'],
            'injection fan' => ['basics', 'bug-bounty', 'server-side', 'server-exploitation'],
            'api focus' => ['basics', 'api-auth', 'mixed', 'auth-api-logic'],
            'auth topic' => ['basics', 'bug-bounty', 'auth-api', 'auth-api-logic'],
            'bug bounty mix' => ['basics', 'bug-bounty', 'mixed', 'server-exploitation'],
            'expert mix' => ['advanced', 'bug-bounty', 'mixed', 'advanced-mastery'],
            'advanced goal' => ['basics', 'advanced', 'client-side', 'advanced-mastery'],
            'beginner is not thrown into expert labs' => ['beginner', 'advanced', 'mixed', 'foundations'],
        ];
    }

    #[DataProvider('recommendations')]
    public function test_the_answers_choose_the_track(string $experience, string $goal, string $topic, string $track): void
    {
        $this->assertSame($track, LearningPathService::recommend(['experience' => $experience, 'goal' => $goal, 'topic' => $topic]));
    }

    public function test_every_track_has_three_filled_stages_without_duplicate_labs(): void
    {
        foreach (array_keys(LearningPathService::TRACKS) as $track) {
            $path = LearningPathService::progress($track, []);
            $this->assertCount(3, $path['stages'], $track);
            $ids = [];
            foreach ($path['stages'] as $stage) {
                $this->assertGreaterThanOrEqual(5, $stage['total'], $track);
                array_push($ids, ...array_map(fn (Lab $lab): string => $lab->id, $stage['labs']));
            }
            $this->assertSame($ids, array_values(array_unique($ids)), $track);
            $this->assertCount($path['total'], $ids);
        }

        // A typo in a category id would silently shorten a stage.
        $used = array_merge(...array_map(fn (array $stages): array => array_merge(...array_map(fn (array $rules): array => array_merge(...array_values($rules)), $stages)), array_values(LearningPathService::TRACKS)));
        $this->assertSame([], array_values(array_diff($used, Lab::distinct()->pluck('category_id')->all())), 'unknown category in a track');
    }

    public function test_progress_and_next_quest_follow_the_solved_labs(): void
    {
        $user = $this->learner('client-side');
        [$first, $second, $third] = LearningPathService::progress('client-side', [])['stages'][0]['labs'];
        $total = LearningPathService::progress('client-side', [])['total'];
        $next = fn (string $url): string => preg_match('/<a[^>]+href="([^"]+)"[^>]*data-next-quest/', $this->actingAs($user)->get($url)->assertOk()->getContent(), $m) ? $m[1] : 'none';

        foreach (['/web-security/dashboard', '/web-security/learning-paths'] as $url) {
            $this->assertSame($first->href, $next($url));
        }

        // The second lab is solved first: it counts, but the first one stays the next quest.
        $this->solve($user, $second);
        $this->assertSame($first->href, $next('/web-security/dashboard'));
        $this->solve($user, $first);
        foreach (['/web-security/dashboard', '/web-security/learning-paths'] as $url) {
            $this->assertSame($third->href, $next($url));
            $this->actingAs($user)->get($url)->assertSee("2 / {$total}")->assertSee('width:'.intdiv(200, $total).'%', false);
        }
        $this->assertSame(2, substr_count($this->get('/web-security/learning-paths')->getContent(), 'sdl-quest is-solved'));

        // A solved lab outside the track does not count.
        $this->solve($user, Lab::where('category_id', 'jwt')->firstOrFail());
        $this->get('/web-security/dashboard')->assertSee("2 / {$total}");
    }

    public function test_only_a_finished_path_shows_100_percent(): void
    {
        $labs = array_merge(...array_column(LearningPathService::progress('foundations', [])['stages'], 'labs'));
        $solved = array_fill_keys(array_map(fn (Lab $lab): string => strtolower($lab->id), $labs), true);

        $done = LearningPathService::progress('foundations', $solved);
        $this->assertSame([100, null], [$done['pct'], $done['next']]);

        array_pop($solved);
        $almost = LearningPathService::progress('foundations', $solved);
        $this->assertLessThan(100, $almost['pct']);
        $this->assertSame(end($labs)->id, $almost['next']->id);

        $user = $this->learner('foundations');
        foreach ($labs as $lab) {
            $this->solve($user, $lab);
        }
        foreach (['/web-security/dashboard', '/web-security/learning-paths'] as $url) {
            $this->actingAs($user)->get($url)->assertOk()->assertSee('Path complete')->assertDontSee('data-next-quest', false);
        }
    }

    public function test_a_learner_can_view_and_switch_to_another_track_and_retake_the_questions(): void
    {
        $user = $this->learner('client-side');
        $this->actingAs($user)->get('/web-security/learning-paths?track=advanced-mastery')->assertOk()->assertSee('Use this path');
        $this->assertSame('client-side', $user->fresh()->learning_track);

        $this->post('/web-security/learning-paths', ['track' => 'advanced-mastery'])->assertRedirect('/web-security/learning-paths');
        $this->assertSame('advanced-mastery', $user->fresh()->learning_track);

        foreach (['hacked', ['foundations'], ''] as $bad) {
            $this->post('/web-security/learning-paths', ['track' => $bad])->assertSessionHasErrors('track');
        }
        $this->assertSame('advanced-mastery', $user->fresh()->learning_track);
        $this->get('/web-security/learning-paths?track=hacked')->assertOk();
        $this->get('/web-security/learning-paths?track[]=x')->assertOk();

        $this->get('/web-security/dashboard')->assertSee('href="/onboarding"', false);
        $this->post('/onboarding', ['skip' => 1])->assertRedirect('/web-security/dashboard');
        $this->assertSame('advanced-mastery', $user->fresh()->learning_track);
        $this->post('/onboarding', self::ANSWERS);
        $this->assertSame('client-side', $user->fresh()->learning_track);
    }

    public function test_pages_are_bilingual_linked_in_the_navbar_and_keep_the_topic_guides(): void
    {
        $user = $this->learner('client-side');
        $this->actingAs($user)->withSession(['locale' => 'id']);
        $this->get('/onboarding')->assertSee('Buat Jalur Belajar Saya')->assertSee('Batal');
        $this->get('/web-security/dashboard')->assertSee('Jalur Belajar Saya')->assertSee('Lanjut Lab Berikutnya');
        $page = $this->get('/web-security/learning-paths')->assertSee('Lanjut Misi Berikutnya')->assertSee('Ulangi Kuesioner');
        $this->assertMatchesRegularExpression('#<nav class="vla-nav"[\s\S]*?href="/web-security/learning-paths" class="is-active">Jalur Belajar<[\s\S]*?</nav>#', $page->getContent());
        $page->assertSee('href="/web-security/learning-paths/sql-injection"', false);
        $this->get('/web-security/learning-paths/sql-injection')->assertOk();
        $this->assertStringNotContainsString('<script', $page->getContent());

        foreach (['en', 'id'] as $locale) {
            foreach (['/onboarding', '/web-security/learning-paths', '/web-security/dashboard'] as $url) {
                $this->withSession(['locale' => $locale])->get($url)->assertDontSee('academy.paths.')->assertDontSee('academy.onboarding.');
            }
        }
    }

    public function test_the_path_page_needs_one_query_for_the_solved_labs(): void
    {
        $user = $this->learner('client-side');
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        };

        $count('/web-security/learning-paths');
        $this->assertSame(0, $count('/web-security/learning-paths'), 'guest');
        $this->actingAs($user);
        $this->assertLessThanOrEqual(1, $count('/web-security/learning-paths'), 'learner');
    }
}
