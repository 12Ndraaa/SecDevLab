<?php

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use App\Services\WidgetRenderer;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
        $this->fakeCveApis();
    }

    public function test_login_is_limited_per_ip_and_email_with_a_friendly_message(): void
    {
        User::factory()->create(['email' => 'victim@example.test', 'password' => 'correct-horse']);
        $login = fn (string $password, string $email = 'victim@example.test') => $this->post('/users', [
            'email' => $email, 'password' => $password, 'returnurl' => '/cve',
        ]);

        for ($i = 0; $i < 10; $i++) {
            $login('wrong')->assertRedirect();
        }

        $blocked = $login('correct-horse')->assertStatus(429)->assertHeader('Retry-After');
        $blocked->assertSee('Too many attempts')->assertSee('victim@example.test')->assertDontSee('correct-horse');
        $blocked->assertSee('name="returnurl" value="/cve"', false);
        $this->assertGuest();

        // Upper case is the same account, another account is not blocked.
        $login('correct-horse', 'VICTIM@example.test')->assertStatus(429);
        $login('wrong', 'someone-else@example.test')->assertRedirect();

        $this->withSession(['locale' => 'id']);
        $login('correct-horse')->assertStatus(429)->assertSee('Terlalu banyak percobaan');

        $this->travel(61)->seconds();
        $login('correct-horse')->assertRedirect('/cve');
        $this->assertAuthenticated();
    }

    public function test_one_ip_cannot_spray_many_accounts_and_the_limit_uses_the_address_from_the_proxy(): void
    {
        $login = fn (int $i, string $ip) => $this->withServerVariables(['CLIENT_IP' => $ip])
            ->withHeader('X-Real-IP', '198.51.100.'.$i)
            ->post('/users', ['email' => "user{$i}@example.test", 'password' => 'Password1']);

        for ($i = 0; $i < 60; $i++) {
            $login($i, '203.0.113.7')->assertRedirect();
        }
        $login(61, '203.0.113.7')->assertStatus(429);
        $login(62, '203.0.113.8')->assertRedirect();
    }

    public function test_registration_is_limited_per_ip_with_a_friendly_message(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/users/register', ['name' => 'Bot', 'email' => 'not-an-email'])->assertRedirect();
        }

        $this->post('/users/register', [
            'name' => 'Bot', 'email' => 'bot@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass',
        ])->assertStatus(429)->assertSee('Too many attempts')->assertSee('action="/users/register"', false);
        $this->assertDatabaseMissing('users', ['email' => 'bot@example.test']);
    }

    public function test_locale_switch_is_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->post('/preferences/locale', ['locale' => 'id'])->assertRedirect();
        }
        $this->post('/preferences/locale', ['locale' => 'id'])->assertStatus(429);
    }

    public function test_flag_guessing_is_limited_per_lab_session_on_both_forms_but_labs_stay_open(): void
    {
        $user = User::factory()->create();
        [$lab, $other] = Lab::where('category_id', 'cross-site-scripting')->take(2)->get()->all();
        $session = LabSession::forUserAndLab($user->id, $lab->id, 'light', 'en');
        $session->workbench_state = ['_flag_captured' => true];
        $session->save();
        $lab1 = '/lab/'.$session->instance_token;
        $this->actingAs($user);

        for ($i = 0; $i < 10; $i++) {
            $this->post($lab1.'/submit-solution', ['answer' => 'SDL{typo'.$i.'}'])->assertOk()->assertDontSee('Too many wrong flags');
            $this->post("/academy/labs/{$lab->id}/submit-flag", ['answer' => 'SDL{typo'.$i.'}'])->assertSessionHas('flag_error');
        }

        $this->post($lab1.'/submit-solution', ['answer' => $session->ctfFlag()])->assertSee('Too many wrong flags');
        $this->post("/academy/labs/{$lab->id}/submit-flag", ['answer' => $session->ctfFlag()]);
        $this->assertStringContainsString('Too many wrong flags', session('flag_error'));
        $this->assertFalse((bool) $session->fresh()->solved);

        // The lab itself and the user's other labs keep working.
        $this->get($lab1)->assertOk();
        $second = LabSession::forUserAndLab($user->id, $other->id, 'light', 'en');
        $second->workbench_state = ['_flag_captured' => true];
        $second->save();
        $this->post("/academy/labs/{$other->id}/submit-flag", ['answer' => $second->ctfFlag()])->assertSessionHas('flag_success');

        $this->travel(61)->seconds();
        $this->post($lab1.'/submit-solution', ['answer' => $session->ctfFlag()]);
        $this->assertTrue((bool) $session->fresh()->solved);
    }

    public function test_brute_forcing_a_login_inside_a_lab_is_not_limited(): void
    {
        $lab = Lab::where('category_id', 'authentication')->firstOrFail();
        $session = LabSession::forUserAndLab(User::factory()->create()->id, $lab->id, 'light', 'en');

        for ($i = 0; $i < 70; $i++) {
            $this->assertNotSame(429, $this->post("/lab/{$session->instance_token}/login", ['username' => 'carlos', 'password' => "guess{$i}"])->status());
        }
    }

    public function test_platform_pages_send_security_headers(): void
    {
        $owner = User::where('role', User::ROLE_OWNER)->firstOrFail();
        $expected = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];

        $pages = ['/', '/users', '/users/register', '/web-security/all-labs', '/web-security/sql-injection', '/web-security/hall-of-fame', '/cve', '/up', '/web-security/not-a-page', '/owner'];
        foreach ($pages as $page) {
            $response = $this->get($page);
            foreach ($expected as $name => $value) {
                $this->assertSame($value, $response->headers->get($name), "{$name} on {$page}");
            }
            $csp = (string) $response->headers->get('Content-Security-Policy');
            foreach (["default-src 'self'", "script-src 'none'", "object-src 'none'", "base-uri 'self'", "form-action 'self'", "frame-ancestors 'none'", "font-src 'self'", "img-src 'self' data:", 'frame-src https://www.youtube.com', "style-src 'self' 'unsafe-inline'"] as $directive) {
                $this->assertStringContainsString($directive, $csp, $page);
            }
            $this->assertFalse($response->headers->has('Strict-Transport-Security'), 'HSTS must not be sent over plain HTTP');
        }

        $this->actingAs($owner)->get('/owner')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
        $this->withServerVariables(['HTTPS' => 'on'])->get('https://localhost/users')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_labs_keep_their_own_headers_and_stay_frameable(): void
    {
        $lab = Lab::where('category_id', 'clickjacking')->firstOrFail();
        $session = LabSession::forUserAndLab(User::factory()->create()->id, $lab->id, 'light', 'en');

        $response = $this->get('/lab/'.$session->instance_token)->assertOk();
        $this->assertFalse($response->headers->has('X-Frame-Options') && $response->headers->get('X-Frame-Options') === 'DENY');
        $this->assertFalse($response->headers->has('Permissions-Policy'));
        $this->assertStringNotContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function hostileUrls(): array
    {
        return [
            'absolute' => ['https://evil.com'],
            'protocol relative' => ['//evil.com'],
            'backslash' => ['/\\evil.com'],
            'backslash later' => ['/a/..\\\\evil.com'],
            'tab' => ["/\t/evil.com"],
            'newline' => ["/\n/evil.com"],
            'script' => ['javascript:alert(1)'],
            'array' => [['/cve']],
        ];
    }

    #[DataProvider('hostileUrls')]
    public function test_redirect_parameters_only_accept_local_paths(mixed $url): void
    {
        User::factory()->create(['email' => 'learner@example.test', 'password' => 'correct-horse']);

        foreach (['/users', '/users/register'] as $page) {
            $this->get($page.'?'.http_build_query(['returnurl' => $url]))->assertOk()->assertDontSee('name="returnurl"', false);
        }

        $this->from('/cve')->post('/preferences/locale', ['locale' => 'en', 'redirect_to' => $url])->assertRedirect('/cve');
        $this->post('/users', ['email' => 'learner@example.test', 'password' => 'correct-horse', 'returnurl' => $url])
            ->assertRedirect('/web-security/dashboard');
    }

    public function test_safe_local_paths_still_work_and_a_foreign_referer_is_ignored(): void
    {
        $this->post('/preferences/locale', ['locale' => 'en', 'redirect_to' => '/cve?search=a%5Cb&page=2'])->assertRedirect('/cve?search=a%5Cb&page=2');
        $this->from('https://evil.com/form')->post('/preferences/locale', ['locale' => 'en'])->assertRedirect('/');
        $this->from('http://localhost.evil.com/form')->post('/preferences/locale', ['locale' => 'en'])->assertRedirect('/');
    }

    public function test_array_parameters_do_not_crash_public_pages(): void
    {
        foreach (['/web-security/all-labs?search[]=x', '/web-security/hall-of-fame?category[]=x', '/users?returnurl[]=x'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->post('/users', ['email' => ['a'], 'password' => ['b']])->assertSessionHasErrors('email');
    }

    public function test_a_learner_cannot_become_owner_or_reach_any_owner_route(): void
    {
        $this->post('/users/register', [
            'name' => 'Mallory', 'email' => 'mallory@example.test', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass',
            'role' => 'owner', 'is_owner' => 1, 'id' => 1,
        ])->assertRedirect();
        $mallory = User::where('email', 'mallory@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_USER, $mallory->role);
        $mallory->fill(['role' => 'owner'])->save();
        $this->assertSame(User::ROLE_USER, $mallory->fresh()->role);

        $lab = Lab::firstOrFail();
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'owner')) {
                continue;
            }
            $url = '/'.strtr($route->uri(), ['{user}' => $mallory->id, '{lab}' => $lab->id, '{category}' => $lab->category_id]);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->actingAs($mallory)->call($method, $url, ['role' => 'owner'])->assertForbidden();
                $checked++;
            }
        }
        $this->assertGreaterThan(15, $checked);
        $this->assertSame(User::ROLE_USER, $mallory->fresh()->role);
    }
}
