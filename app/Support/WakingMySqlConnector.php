<?php

namespace App\Support;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Railway puts an idle MySQL service to sleep. It refuses connections for about five seconds while it
 * wakes up, and Laravel retries only once without a pause.
 */
class WakingMySqlConnector extends MySqlConnector
{
    private const WAIT_SECONDS = 10;

    public function createConnection($dsn, array $config, array $options)
    {
        $deadline = now()->addSeconds(self::WAIT_SECONDS);

        while (true) {
            try {
                return $this->createPdoConnection($dsn, $config['username'] ?? null, $config['password'] ?? null, $options);
            } catch (Throwable $e) {
                // Laravel counts a wrong password (1045) as a lost connection, but waiting does not cure it.
                $waitHelps = $this->causedByLostConnection($e) && ! str_contains($e->getMessage(), '[1045]');
                if (! $waitHelps || now()->gte($deadline)) {
                    throw $e;
                }
                Sleep::for(500)->milliseconds();
            }
        }
    }
}
