<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WidgetRenderer;
use App\Support\WakingMySqlConnector;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use PDO;
use PDOException;
use Tests\TestCase;

class SleepingDatabaseTest extends TestCase
{
    use RefreshDatabase;

    /** A connector whose server refuses the first $refusals connections. */
    private function connector(int $refusals, string $error = 'SQLSTATE[HY000] [2002] Connection refused'): WakingMySqlConnector
    {
        return new class($refusals, $error) extends WakingMySqlConnector
        {
            public int $attempts = 0;

            public function __construct(private int $refusals, private string $error) {}

            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
            {
                if (++$this->attempts <= $this->refusals) {
                    throw new PDOException($this->error);
                }

                return new PDO('sqlite::memory:');
            }
        };
    }

    public function test_mysql_connections_use_the_waking_connector(): void
    {
        $this->assertInstanceOf(WakingMySqlConnector::class, app('db.factory')->createConnector(['driver' => 'mysql']));
    }

    public function test_a_connection_waits_until_the_sleeping_database_is_awake(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $connector = $this->connector(refusals: 12); // 6 seconds, the longest wake-up seen on Railway

        $this->assertInstanceOf(PDO::class, $connector->createConnection('mysql:', [], []));
        $this->assertSame(13, $connector->attempts);
    }

    public function test_a_dead_database_still_fails_after_a_limited_wait(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $start = Carbon::now();

        try {
            $this->connector(refusals: PHP_INT_MAX)->createConnection('mysql:', [], []);
            $this->fail('The connection error was swallowed.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('Connection refused', $e->getMessage());
        }
        $this->assertEqualsWithDelta(10, $start->diffInSeconds(Carbon::now()), 1);
    }

    public function test_a_wrong_password_fails_at_once(): void
    {
        Sleep::fake();
        $connector = $this->connector(PHP_INT_MAX, 'SQLSTATE[HY000] [1045] Access denied for user');

        try {
            $connector->createConnection('mysql:', [], []);
            $this->fail('The connection error was swallowed.');
        } catch (PDOException) {
            $this->assertSame(1, $connector->attempts);
        }
    }

    public function test_home_and_dashboard_work_for_every_role_with_an_empty_and_a_filled_disk_cache(): void
    {
        WidgetRenderer::clearRuntimeCache();
        $this->seed([UserSeeder::class, CatalogSeeder::class]);
        $this->fakeCveApis();
        $path = storage_path('framework/testing/page-cache');
        config(['cache.stores.file.path' => $path, 'cache.local' => 'file']);

        try {
            foreach ([User::ROLE_USER, User::ROLE_OWNER] as $role) {
                $user = User::factory()->create();
                $user->role = $role;
                $user->save();

                foreach (['/', '/web-security/dashboard'] as $url) {
                    File::deleteDirectory($path);
                    Cache::forgetDriver('file');
                    foreach (['empty', 'filled', 'filled again'] as $state) {
                        $this->assertSame(200, $this->actingAs($user)->get($url)->status(), "{$role} on {$url} with {$state} cache");
                    }
                    $this->assertDirectoryExists($path);
                }
            }
        } finally {
            File::deleteDirectory($path);
        }
    }
}
