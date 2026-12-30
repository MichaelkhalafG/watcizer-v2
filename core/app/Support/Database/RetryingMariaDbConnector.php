<?php

namespace App\Support\Database;

use Illuminate\Database\Connectors\MariaDbConnector;

/** Laravel's MariaDb connector with the connect tried again on a "could not reach / no room" error (ConnectRetry, item 2). */
class RetryingMariaDbConnector extends MariaDbConnector
{
    /**
     * @param  string  $dsn
     * @param  array<string, mixed>  $config
     * @param  array<int, mixed>  $options
     */
    public function createConnection($dsn, array $config, array $options): \PDO
    {
        // what Laravel's own createConnection() passes: the configured strings (an empty one when unset)
        $username = is_string($config['username'] ?? null) ? $config['username'] : '';
        $password = is_string($config['password'] ?? null) ? $config['password'] : '';

        return ConnectRetry::run(fn (): \PDO => $this->createPdoConnection($dsn, $username, $password, ShopReads::options($options)));
    }
}
