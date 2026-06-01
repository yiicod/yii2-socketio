<?php

namespace hyperia\socketio\drivers;

use Predis\Client;
use yii\helpers\ArrayHelper;

/**
 * @todo Implement username and password
 *
 * Class RedisDriver
 *
 * @package hyperia\socketio\drivers
 */
class RedisDriver
{
    public $hostname = 'localhost';

    public $port = 6379;

    public $password;
    /**
     * @var
     */
    protected $connection;

    /**
     * Get predis connection
     *
     * @return Client
     */
    public function getConnection(bool $reset = false): ?Client
    {
        if (null === $this->connection || true === $reset) {
            $this->connection = new Client(ArrayHelper::merge([
                'scheme' => 'tcp',
                'read_write_timeout' => 0,
            ], [
                'host' => $this->hostname,
                'port' => $this->port,
                'password' => $this->password,
            ]));
        }

        return $this->connection;
    }

    public function getUrl(): string
    {
        return 'redis://' . $this->hostname . ':' . $this->port;
    }
}
