<?php

namespace Tests\Feature;

use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A flag must reward the exploit, never the ordinary use of a lab.
 */
class LabFlagIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $learner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
        $this->learner = User::factory()->create();
    }

    /** @return array{0: string, 1: LabSession} */
    private function open(Lab|string $lab): array
    {
        $lab = $lab instanceof Lab ? $lab : Lab::where('href', 'like', '%/'.$lab)->firstOrFail();
        $session = LabSession::forUserAndLab($this->learner->id, $lab->id, 'light', 'en');
        $session->setInitialHost('127.0.0.1:4173');

        return ['/lab/'.$session->instance_token, $session];
    }

    private function assertFlag(bool $expected, LabSession $session, string $why): void
    {
        $this->assertSame($expected, $session->fresh()->isFlagCaptured(), $why);
    }

    public function test_host_and_cache_labs_need_a_foreign_host(): void
    {
        foreach (Lab::whereIn('category_id', ['http-host-header-attacks', 'web-cache-poisoning'])->get() as $lab) {
            [$url, $session] = $this->open($lab);
            $this->withHeaders(['X-Forwarded-Host' => '127.0.0.1:4173'])->get($url)->assertOk();
            $this->flushHeaders();
            $this->post($url.'/_workbench/probe', ['probeHost' => '', 'cb' => '1234'])->assertOk();
            $this->post($url.'/_workbench/probe', ['probeHost' => 'hello', 'cb' => '1234'])->assertOk();
            $this->assertFlag(false, $session, "harmless probe on {$lab->href}");

            $this->post($url.'/_workbench/probe', ['probeHost' => empty($lab->profile['hasAdminPanel']) ? 'exploit-server.local' : '192.168.0.1', 'cb' => '1234'])->assertOk();
            $this->assertFlag(true, $session, "exploit on {$lab->href}");
        }

        [$url, $session] = $this->open('lab-host-header-authentication-bypass');
        $session->resetState('light', false, 'en');
        $this->post($url.'/_workbench/probe', ['probeHost' => 'example.com'])->assertOk();
        $this->assertFlag(false, $session, 'an external host does not open the local admin panel');
    }

    public function test_information_disclosure_labs_need_their_own_leak(): void
    {
        [$url, $session] = $this->open('lab-infoleak-in-error-messages');
        $page = $this->get($url)->assertOk()->getContent();
        $this->assertStringNotContainsString($url.'/.git/HEAD', $page);
        $this->assertStringNotContainsString($url.'/backup', $page);
        $this->get($url.'/.git/HEAD');
        $this->get($url.'/backup');
        $this->assertFlag(false, $session, 'other leaks on the error message lab');
        $this->get($url.'/product?productId="example"');
        $this->assertFlag(true, $session, 'stack trace');

        [$url, $session] = $this->open('lab-infoleak-in-version-control-history');
        $leak = $this->get($url.'/.git/HEAD')->assertSee('my-account')->getContent();
        $this->assertFlag(false, $session, 'reading .git is only the first step');
        preg_match('/adm_[a-f0-9]{12}/', $leak, $m);
        $this->post($url.'/login', ['username' => 'administrator', 'password' => $m[0]]);
        $this->assertFlag(true, $session, 'admin login with the leaked password');

        [$url, $session] = $this->open('lab-infoleak-authentication-bypass');
        $this->get($url.'/.git/HEAD');
        $this->assertFlag(false, $session, '.git on the authentication bypass lab');
        $this->get($url.'/admin/delete?username=carlos', ['X-Custom-IP-Authorization' => '127.0.0.1'])->assertOk();
        $this->assertFlag(true, $session, 'custom IP header');
    }

    public function test_cache_deception_default_form_value_and_plain_paths_are_harmless(): void
    {
        foreach (Lab::where('category_id', 'web-cache-deception')->get() as $lab) {
            [$url, $session] = $this->open($lab);
            preg_match('/name="probePath" value="([^"]*)"/', $this->get($url.'/inspector')->getContent(), $m);
            $this->post($url.'/_workbench/probe', ['probePath' => html_entity_decode($m[1])]);
            $this->post($url.'/_workbench/probe', ['probePath' => '/my-account/abc']);
            $this->post($url.'/exploit-server', ['formAction' => 'DELIVER_TO_VICTIM', 'responseBody' => '<a href="/my-account">x</a>']);
            $this->assertFlag(false, $session, "plain path on {$lab->href}");
        }

        foreach (['/my-account/abc.js', '/my-account;abc.js', '/resources/..%2fmy-account', '/my-account%23%2f%2e%2e%2fresources', '/my-account;%2f%2e%2e%2frobots.txt'] as $path) {
            [$url, $session] = $this->open('lab-wcd-exploiting-path-mapping');
            $session->resetState('light', false, 'en');
            $this->post($url.'/_workbench/probe', ['probePath' => $path]);
            $this->assertFlag(true, $session, $path);
        }
    }

    public function test_reset_link_and_two_factor_need_the_real_bypass(): void
    {
        foreach (['lab-password-reset-broken-logic', 'lab-password-reset-poisoning-via-middleware', 'lab-race-conditions-single-endpoint', 'lab-host-header-basic-password-reset-poisoning'] as $slug) {
            [$url, $session] = $this->open($slug);
            $token = $session->secret('forgot_password_token');
            $form = $this->get($url.'/my-account?temp-forgot-password-token='.$token)->getContent();
            $this->assertStringContainsString('name="username" value="wiener"', $form);
            $this->assertFlag(false, $session, "own reset link on {$slug}");
            $this->post($url.'/forgot-password', ['temp-forgot-password-token' => $token, 'username' => 'carlos', 'new-password-1' => 'x', 'new-password-2' => 'x']);
            $this->assertFlag(true, $session, "reset for carlos on {$slug}");
        }

        [$url, $session] = $this->open('lab-2fa-simple-bypass');
        $this->post($url.'/login', ['username' => 'carlos', 'password' => 'montoya'])->assertSee('name="mfa-code"', false);
        $this->post($url.'/login2', ['mfa-code' => '0000']);
        $this->assertFlag(false, $session, 'password alone does not bypass 2FA');
        $this->get($url.'/my-account');
        $this->assertFlag(true, $session, 'skipping the code page');

        [$url, $session] = $this->open('lab-2fa-broken-logic');
        $this->post($url.'/login2', ['mfa-code' => '1234']);
        $this->assertFlag(false, $session, 'own code');
        $this->withUnencryptedCookies(['verify' => 'carlos'])->post($url.'/login2', ['mfa-code' => '1234']);
        $this->assertFlag(true, $session, 'code checked for carlos');
        $this->unencryptedCookies = [];

        [$url, $session] = $this->open('lab-2fa-bypass-using-a-brute-force-attack');
        $this->post($url.'/login', ['username' => 'carlos', 'password' => 'montoya']);
        $this->get($url.'/my-account');
        $this->assertFlag(false, $session, 'this lab needs the code');
        $this->post($url.'/login2', ['mfa-code' => '1234']);
        $this->assertFlag(true, $session, 'code for carlos');
    }

    public function test_honest_shopping_and_email_changes_give_no_flag(): void
    {
        foreach (Lab::whereIn('category_id', ['business-logic-vulnerabilities', 'race-conditions'])->get() as $lab) {
            [$url, $session] = $this->open($lab);
            $this->post($url.'/cart', ['price' => '1337', 'quantity' => '11', 'coupon' => 'PROMO20']);
            $this->post($url.'/cart/checkout');
            $this->travel(5)->seconds();
            $this->post($url.'/my-account/change-email', ['email' => 'me@example.com']);
            $this->assertFlag($lab->href === '/web-security/race-conditions/lab-race-conditions-multi-endpoint', $session, "honest use of {$lab->href}");
        }

        foreach (Lab::where('category_id', 'cross-site-request-forgery-csrf')->get() as $lab) {
            [$url, $session] = $this->open($lab);
            $this->post($url.'/my-account/change-email', ['email' => 'me@example.com']);
            $this->assertFlag(false, $session, "own email change on {$lab->href}");
        }

        [$url, $session] = $this->open('lab-logic-flaws-inconsistent-security-controls');
        $this->post($url.'/my-account/change-email', ['email' => 'me@dontwannacry.com']);
        $this->assertFlag(true, $session, 'company email domain');
    }

    public function test_coupon_labs_show_their_codes_and_need_reuse(): void
    {
        [$url, $session] = $this->open('lab-logic-flaws-flawed-enforcement-of-business-rules');
        $this->get($url.'/cart')->assertSee('NEWCUST5')->assertSee('SIGNUP30');
        foreach (['NEWCUST5', 'NEWCUST5', 'SIGNUP30'] as $code) {
            $this->post($url.'/cart', ['price' => '1337', 'quantity' => '1', 'coupon' => $code]);
            $this->assertFlag(false, $session, "{$code} applied honestly");
        }
        $this->post($url.'/cart/coupon', ['coupon' => 'NEWCUST5']);
        $this->assertFlag(true, $session, 'alternating codes');

        [$url, $session] = $this->open('lab-race-conditions-limit-overrun');
        $this->get($url.'/cart')->assertSee('PROMO20');
        $this->post($url.'/cart/coupon', ['coupon' => 'PROMO20']);
        $this->travel(5)->seconds();
        $this->post($url.'/cart/coupon', ['coupon' => 'PROMO20'])->assertSee('Coupon already applied');
        $this->assertFlag(false, $session, 'sequential reuse');
        $this->travel(5)->seconds();
        $this->post($url.'/cart/coupon', ['coupon' => 'PROMO20']);
        $this->post($url.'/cart/coupon', ['coupon' => 'PROMO20']);
        $this->assertFlag(true, $session, 'parallel reuse');
    }

    public function test_other_race_labs_reward_parallel_requests(): void
    {
        foreach (['lab-race-conditions-single-endpoint' => '/my-account/change-email', 'lab-race-conditions-exploiting-time-sensitive-vulnerabilities' => '/forgot-password'] as $slug => $path) {
            [$url, $session] = $this->open($slug);
            $this->post($url.$path, ['email' => 'a@example.com', 'username' => 'wiener']);
            $this->assertFlag(false, $session, "one request on {$slug}");
            $this->post($url.$path, ['email' => 'b@example.com', 'username' => 'carlos']);
            $this->assertFlag(true, $session, "two requests on {$slug}");
        }
    }

    public function test_ssrf_lab_shows_the_admin_response_for_the_official_parameter(): void
    {
        [$url] = $this->open('lab-basic-ssrf-against-localhost');
        $this->post($url.'/product/stock', ['productId' => '9', 'stockApi' => 'http://localhost/admin'])
            ->assertSee('Admin Interface Reached')
            ->assertSee('/admin/delete?username=carlos');
    }

    public function test_mystery_mode_hides_lab_identity_until_revealed(): void
    {
        foreach (Lab::with('category')->get()->groupBy('category_id')->map->first() as $lab) {
            [$url, $session] = $this->open($lab);
            $session->setMysteryMode(true);
            $hidden = html_entity_decode($this->get($url)->assertOk()->getContent());
            foreach ([$lab->id, $lab->localizedTitle('en'), $lab->href, '// '.strtoupper($lab->category_id)] as $spoiler) {
                $this->assertStringNotContainsString($spoiler, $hidden, $lab->href);
            }
            if ($lab->category_id !== 'jwt') { // the token tool itself has to say JWT
                $this->assertStringNotContainsStringIgnoringCase($lab->category->title, $hidden, $lab->href);
            }
            $this->assertStringContainsString($lab->localizedTitle('en'), html_entity_decode($this->get($url.'?mystery=1&reveal=1')->getContent()));
        }
    }
}
