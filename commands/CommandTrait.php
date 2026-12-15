<?php

namespace hyperia\socketio\commands;

use Predis\Connection\ConnectionException;
use Symfony\Component\Process\Process;
use Throwable;
use Yii;
use yii\helpers\ArrayHelper;
use yii\helpers\Console;
use yii\helpers\Json;
use hyperia\socketio\Broadcast;

trait CommandTrait
{
    /**
     * @var string
     */
    public $server = 'localhost:1212';

    /**
     * [
     *     key => 'path to key',
     *     cert => 'path to cert',
     * ]
     *
     * @var array
     */
    public $ssl = [];

    /**
     * @var string
     */
    public $allowedOrigins = '*';

    /*
     * @var string
     */
    public $allowedMethods = '*';

    /**
     * @var int
     */
    public $speedLimit = 3;

    /**
     * Max delay in seconds between redis reconnect attempts (delay doubles from 1s up to this value)
     *
     * @var int
     */
    public $reconnectMaxDelay = 30;

    /**
     * Process job by id and connection
     */
    public function actionProcess(string $handler, $data): void
    {
        Broadcast::process($handler, @json_decode($data, true) ?? []);
    }

    /**
     * @return Process
     */
    public function nodejs(): Process
    {
        // Automatically send every new message to available log routes
        Yii::getLogger()->flushInterval = 1;

        $cmd = sprintf('%s/%s', realpath(dirname(__FILE__) . '/../server'), 'index.js');

        $args = array_filter([
            'server' => $this->server,
            'pub' => json_encode(array_filter([
                'host' => Broadcast::getDriver()->hostname,
                'port' => Broadcast::getDriver()->port,
                'password' => Broadcast::getDriver()->password,
                'url' => Broadcast::getDriver()->getUrl()
            ])),
            'sub' => json_encode(array_filter([
                'host' => Broadcast::getDriver()->hostname,
                'port' => Broadcast::getDriver()->port,
                'password' => Broadcast::getDriver()->password,
                'url' => Broadcast::getDriver()->getUrl()
            ])),
            'allowedOrigins' => $this->allowedOrigins,
            'allowedMethods' => $this->allowedMethods,
            'channels' => implode(',', Broadcast::channels()),
            'nsp' => Broadcast::getManager()->nsp,
            'ssl' => empty($this->ssl) ? null : json_encode($this->ssl),
            'speedLimit' => $this->speedLimit,
            'runtime' => Yii::getAlias('@runtime/logs'),
        ], 'strlen');
        $processArguments = ['node', $cmd];

        foreach ($args as $key => $value) {
            $processArguments[] = '-' . $key . '=' . $value;
        }

        return new Process($processArguments);
    }

    /**
     * Predis proccess
     */
    public function predis(): bool
    {
        $delay = 1;
        $pubSubLoop = function () use (&$delay) {
            $client = Broadcast::getDriver()->getConnection(true);

            // Initialize a new pubsub consumer.
            $pubSub = $client->pubSubLoop();

            $channels = array_map(function ($channel) {
                return $channel . '.io';
            }, Broadcast::channels());

            // Subscribe to your channels
            $pubSub->subscribe(...ArrayHelper::merge(['control_channel'], $channels));

            // Start processing the pubsup messages. Open a terminal and use redis-cli
            // to push messages to the channels. Examples:
            //   ./redis-cli PUBLISH notifications "this is a test"
            //   ./redis-cli PUBLISH control_channel quit_loop
            foreach ($pubSub as $message) {
                switch ($message->kind) {
                    case 'subscribe':
                        $this->output("Subscribed to {$message->channel}\n");
                        // Connected again, next reconnect starts with the shortest delay
                        $delay = 1;
                        break;
                    case 'message':
                        if ('control_channel' == $message->channel) {
                            if ('quit_loop' == $message->payload) {
                                $this->output("Aborting pubsub loop...\n", Console::FG_RED);
                                $pubSub->unsubscribe();
                            } else {
                                $this->output("Received an unrecognized command: {$message->payload}\n", Console::FG_RED);
                            }
                        } else {
                            try {
                                $payload = Json::decode($message->payload);
                                $data = $payload['data'] ?? [];

                                Broadcast::on($payload['name'], $data);
                            } catch (Throwable $e) {
                                // One broken message must not stop the whole listener
                                Yii::error(sprintf(
                                    'Socket.io message on "%s" failed: %s, payload: %s',
                                    $message->channel,
                                    $e->getMessage(),
                                    $message->payload
                                ), 'socket.io');
                            }
                        }
                        break;
                }
            }

            // Always unset the pubSub consumer instance when you are done! The
            // class destructor will take care of cleanups and prevent protocol
            // desynchronizations between the client and the server.
            unset($pubSub);
        };

        // Auto reconnect on redis timeout / connection loss, with growing delay
        while (true) {
            try {
                $pubSubLoop();
                break;
            } catch (ConnectionException $e) {
                $message = sprintf('Redis connection lost: %s. Reconnecting in %ds.', $e->getMessage(), $delay);
                Yii::warning($message, 'socket.io');
                $this->output($message . "\n", Console::FG_RED);

                sleep($delay);
                $delay = min($delay * 2, max(1, (int)$this->reconnectMaxDelay));
            }
        }

        return true;
    }
}
