<?php

namespace Tests\Feature;

use App\Services\WidgetRenderer;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RailwayDeploymentReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
    }

    public function test_healthcheck_endpoint_returns_ok_even_with_forced_https_and_railway_host(): void
    {
        $this->get('/up')->assertOk();

        try {
            URL::forceScheme('https');

            $this->withServerVariables([
                'HTTP_HOST' => 'healthcheck.railway.app',
            ])->get('/up')->assertOk();
        } finally {
            URL::forceScheme(null);
        }
    }

    public function test_reverse_proxy_https_headers_produce_https_pagination_redirects_and_secure_cookies(): void
    {
        $this->fakeCveApis();

        // Simulate Nginx listening on port 8080 behind Railway TLS edge proxy (without X-Forwarded-Port)
        $proxyHeaders = [
            'HTTP_HOST' => 'internal.railway.local',
            'SERVER_PORT' => '8080',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'secdevlab.up.railway.app',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
        ];

        $cveResponse = $this->withServerVariables($proxyHeaders)->get('/cve');
        $cveResponse->assertOk();
        $html = $cveResponse->getContent();
        $this->assertStringContainsString('https://secdevlab.up.railway.app/cve?page=2', $html);
        $this->assertStringNotContainsString('http://secdevlab.up.railway.app', $html);
        $this->assertStringNotContainsString(':8080', $html);

        $cookies = $cveResponse->headers->getCookies();
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertTrue($cookie->isSecure(), "Cookie {$cookie->getName()} should be marked Secure over X-Forwarded-Proto: https");
        }

        $redirectRes = $this->withServerVariables($proxyHeaders)->get('/owner');
        $redirectRes->assertStatus(302);
        $this->assertSame(
            'https://secdevlab.up.railway.app/users?returnurl=%2Fowner',
            $redirectRes->headers->get('Location')
        );

        $prefRes = $this->withServerVariables($proxyHeaders)->post('/preferences/locale', [
            'locale' => 'id',
            'redirect_to' => '/cve',
        ]);
        $prefRes->assertStatus(302);
        $this->assertSame('https://secdevlab.up.railway.app/cve', $prefRes->headers->get('Location'));
    }

    public function test_force_scheme_https_enforces_https_urls_when_enabled(): void
    {
        try {
            URL::forceScheme('https');

            $expectedBase = preg_replace('#^http://#i', 'https://', rtrim((string) config('app.url'), '/'));
            $this->assertSame($expectedBase.'/cve', url('/cve'));

            $this->fakeCveApis();
            $html = $this->get('/cve')->assertOk()->getContent();
            $this->assertStringContainsString($expectedBase.'/cve?page=2', $html);
        } finally {
            URL::forceScheme(null);
        }
    }

    public function test_db_wait_command_succeeds_on_active_db_and_fails_cleanly_on_unreachable_db(): void
    {
        $this->artisan('db:wait', [
            '--timeout' => 2,
            '--sleep' => 0,
        ])->assertExitCode(0);

        config([
            'database.connections.unreachable_test_mysql' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => '1',
                'database' => 'nonexistent',
                'username' => 'nobody',
                'password' => 'badpass',
                'options' => [\PDO::ATTR_TIMEOUT => 1],
            ],
        ]);

        Sleep::fake(syncWithCarbon: true);
        $this->artisan('db:wait', [
            '--connection' => 'unreachable_test_mysql',
            '--timeout' => 1,
            '--sleep' => 1,
        ])->assertExitCode(1);
    }

    public function test_railway_docker_and_nginx_configuration_files_are_valid(): void
    {
        $railwayJson = json_decode((string) file_get_contents(base_path('railway.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('DOCKERFILE', $railwayJson['build']['builder'] ?? null);
        $this->assertSame('/up', $railwayJson['deploy']['healthcheckPath'] ?? null);

        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $this->assertStringContainsString('FROM php:8.3-fpm-bookworm', $dockerfile);
        $this->assertStringContainsString('git', $dockerfile);
        $this->assertStringContainsString('pdo_mysql', $dockerfile);
        $this->assertStringContainsString('ca-certificates', $dockerfile);
        $this->assertStringContainsString('nginx', $dockerfile);

        $startSh = (string) file_get_contents(base_path('docker/start.sh'));
        $this->assertStringNotContainsString("\r", $startSh, 'docker/start.sh must use LF line endings');
        $this->assertStringContainsString('[ -s /proc/net/if_inet6 ]', $startSh);
        $this->assertStringContainsString('php artisan db:wait', $startSh);
        $this->assertStringContainsString('php artisan migrate --force', $startSh);
        $this->assertStringContainsString('php artisan db:seed --force', $startSh);
        $this->assertStringNotContainsString('trickest', $startSh);

        $nginxTpl = (string) file_get_contents(base_path('docker/nginx.conf.template'));
        $this->assertStringContainsString('location = /index.php', $nginxTpl);
        $this->assertStringContainsString('try_files $uri /index.php?$query_string;', $nginxTpl);
        $this->assertStringContainsString('location ~ ^.+/$', $nginxTpl);
        $dotDenyPos = strpos($nginxTpl, 'location ~ ^/\\.(?!well-known)');
        $trailingSlashPos = strpos($nginxTpl, 'location ~ ^.+/$');
        $this->assertNotFalse($dotDenyPos);
        $this->assertNotFalse($trailingSlashPos);
        $this->assertLessThan($trailingSlashPos, $dotDenyPos, 'Dotfile deny block must precede trailing-slash regex so /.git/ and /.env/ are denied directly.');
    }

    public function test_config_resolves_railway_mysql_and_https_env_fallbacks(): void
    {
        $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->useEnvironmentPath(base_path('docker'));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo json_encode([
    'app_url' => config('app.url'),
    'force_https' => config('app.force_https'),
    'generated_url' => url('/cve'),
    'db_default' => config('database.default'),
    'mysql' => [
        'url' => config('database.connections.mysql.url'),
        'host' => config('database.connections.mysql.host'),
        'port' => config('database.connections.mysql.port'),
        'database' => config('database.connections.mysql.database'),
        'username' => config('database.connections.mysql.username'),
        'password' => config('database.connections.mysql.password'),
    ],
    'queue_batching_db' => config('queue.batching.database'),
    'queue_failed_db' => config('queue.failed.database'),
], JSON_THROW_ON_ERROR);
PHP;

        // 1. Standard Railway MySQL addon variables + RAILWAY_PUBLIC_DOMAIN + RAILWAY_ENVIRONMENT
        $env = [
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL' => false,
            'DB_CONNECTION' => false,
            'DB_URL' => false,
            'DB_HOST' => false,
            'DB_PORT' => false,
            'DB_DATABASE' => false,
            'DB_USERNAME' => false,
            'DB_PASSWORD' => false,
            'FORCE_HTTPS' => false,
            'MYSQLHOST' => 'mysql.railway.internal',
            'MYSQLPORT' => '3307',
            'MYSQLDATABASE' => 'railway',
            'MYSQLUSER' => 'railuser',
            'MYSQLPASSWORD' => 'railpass',
            'RAILWAY_ENVIRONMENT' => 'production',
            'RAILWAY_PUBLIC_DOMAIN' => 'secdevlab-prod.up.railway.app/',
        ];

        $proc = new Process([PHP_BINARY, '-r', $script], base_path(), $env);
        $proc->run();
        $this->assertTrue($proc->isSuccessful(), $proc->getErrorOutput());

        $resolved = json_decode($proc->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('https://secdevlab-prod.up.railway.app', $resolved['app_url']);
        $this->assertTrue($resolved['force_https']);
        $this->assertSame('https://secdevlab-prod.up.railway.app/cve', $resolved['generated_url']);
        $this->assertSame('mysql', $resolved['db_default']);
        $this->assertSame('mysql.railway.internal', $resolved['mysql']['host']);
        $this->assertSame('3307', $resolved['mysql']['port']);
        $this->assertSame('railway', $resolved['mysql']['database']);
        $this->assertSame('railuser', $resolved['mysql']['username']);
        $this->assertSame('railpass', $resolved['mysql']['password']);
        $this->assertSame('mysql', $resolved['queue_batching_db']);
        $this->assertSame('mysql', $resolved['queue_failed_db']);

        // 2. MYSQL_URL + explicit FORCE_HTTPS=false override even with https:// APP_URL
        $envUrl = [
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL' => 'https://local-preview.test',
            'DB_CONNECTION' => false,
            'DB_URL' => false,
            'DB_HOST' => false,
            'DB_PASSWORD' => false,
            'FORCE_HTTPS' => 'false',
            'MYSQLHOST' => false,
            'MYSQL_URL' => 'mysql://u:p@db.railway.internal:3306/railway',
            'RAILWAY_ENVIRONMENT' => 'production',
        ];
        $procUrl = new Process([PHP_BINARY, '-r', $script], base_path(), $envUrl);
        $procUrl->run();
        $this->assertTrue($procUrl->isSuccessful(), $procUrl->getErrorOutput());

        $resolvedUrl = json_decode($procUrl->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('mysql', $resolvedUrl['db_default']);
        $this->assertSame('mysql://u:p@db.railway.internal:3306/railway', $resolvedUrl['mysql']['url']);
        $this->assertFalse($resolvedUrl['force_https']);
        $this->assertSame('https://local-preview.test/cve', $resolvedUrl['generated_url']);

        // When APP_URL is http:// and FORCE_HTTPS=false even on Railway, generated_url stays http://
        $envHttpOverride = $envUrl;
        $envHttpOverride['APP_URL'] = 'http://local-preview.test';
        $procHttpOverride = new Process([PHP_BINARY, '-r', $script], base_path(), $envHttpOverride);
        $procHttpOverride->run();
        $this->assertTrue($procHttpOverride->isSuccessful(), $procHttpOverride->getErrorOutput());
        $resolvedHttpOverride = json_decode($procHttpOverride->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($resolvedHttpOverride['force_https']);
        $this->assertSame('http://local-preview.test/cve', $resolvedHttpOverride['generated_url']);

        // 3. Empty DB_PASSWORD="" falls back to MYSQLPASSWORD, empty FORCE_HTTPS="" falls back to RAILWAY_PUBLIC_DOMAIN,
        // and explicit DB_HOST prevents MYSQL_URL from overriding custom DB_* settings
        $envEmpty = [
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL' => '',
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_HOST' => 'custom.mysql.internal',
            'DB_PORT' => '3308',
            'DB_DATABASE' => 'custom_db',
            'DB_USERNAME' => 'custom_user',
            'DB_PASSWORD' => '',
            'FORCE_HTTPS' => '',
            'MYSQLHOST' => 'ignored.railway.internal',
            'MYSQLPASSWORD' => 'fallback-rail-pass',
            'MYSQL_URL' => 'mysql://other:other@ignored.railway.internal:3306/railway',
            'RAILWAY_ENVIRONMENT' => false,
            'RAILWAY_PUBLIC_DOMAIN' => 'secdevlab.up.railway.app/',
        ];
        $procEmpty = new Process([PHP_BINARY, '-r', $script], base_path(), $envEmpty);
        $procEmpty->run();
        $this->assertTrue($procEmpty->isSuccessful(), $procEmpty->getErrorOutput());

        $resolvedEmpty = json_decode($procEmpty->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('https://secdevlab.up.railway.app', $resolvedEmpty['app_url']);
        $this->assertTrue($resolvedEmpty['force_https']);
        $this->assertNull($resolvedEmpty['mysql']['url']);
        $this->assertSame('custom.mysql.internal', $resolvedEmpty['mysql']['host']);
        $this->assertSame('fallback-rail-pass', $resolvedEmpty['mysql']['password']);

        // 4. Password literal "0" is preserved without falsy fallback
        $envZeroPass = [
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PASSWORD' => '0',
            'MYSQLPASSWORD' => 'should-not-override',
        ];
        $procZero = new Process([PHP_BINARY, '-r', $script], base_path(), $envZeroPass);
        $procZero->run();
        $this->assertTrue($procZero->isSuccessful(), $procZero->getErrorOutput());

        $resolvedZero = json_decode($procZero->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('0', $resolvedZero['mysql']['password']);
    }
}
