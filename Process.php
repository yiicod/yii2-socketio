<?php

namespace hyperia\socketio;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Yii;

/**
 * Class Process
 * Runs every client event in a separate "php yii socketio/process" process,
 * with a limit of parallel processes.
 *
 * The limit can be set (first match wins):
 *  - by the "parallel" property, e.g. in Yii::$container definitions,
 *  - by the env variable SOCKET_IO_PARALLEL,
 *  - by the legacy env variable SOCKET_IO.PARALLEL,
 *  - otherwise DEFAULT_PARALLEL is used.
 *
 * @package hyperia\socketio
 */
class Process
{
    public const DEFAULT_PARALLEL = 10;

    /**
     * @var SymfonyProcess[]
     */
    private static array $_inWork = [];

    /**
     * @var string|null
     */
    public $yiiAlias;

    /**
     * Max number of parallel processes. Null = env variable or DEFAULT_PARALLEL.
     *
     * @var int|null
     */
    public ?int $parallel = null;

    /**
     * Max run time of one process in seconds. Longer running process is killed.
     *
     * @var float
     */
    public float $timeout = 10;

    /**
     * How long to wait (in microseconds) between checks when all slots are taken.
     *
     * @var int
     */
    public int $waitInterval = 10000;

    /**
     * @return int
     */
    public function getParallelEnv(): int
    {
        if (null !== $this->parallel && $this->parallel > 0) {
            return $this->parallel;
        }

        foreach (['SOCKET_IO_PARALLEL', 'SOCKET_IO.PARALLEL'] as $name) {
            $value = (int)getenv($name);
            if ($value > 0) {
                return $value;
            }
        }

        return self::DEFAULT_PARALLEL;
    }

    /**
     * Run process. If more then limit then wait and try run process on more time.
     *
     * @param string $handle
     * @param array $data
     *
     * @return SymfonyProcess
     */
    public function run(string $handle, array $data): SymfonyProcess
    {
        $this->inWork();

        while (count(self::$_inWork) >= $this->getParallelEnv()) {
            usleep($this->waitInterval);

            $this->inWork();
        }

        return $this->push($handle, $data);
    }

    /**
     * Remove finished processes and kill processes running over the timeout
     */
    private function inWork(): void
    {
        foreach (self::$_inWork as $i => $process) {
            try {
                // isRunning() does not check the timeout, checkTimeout() stops the process when exceeded
                $process->checkTimeout();
            } catch (ProcessTimedOutException $e) {
                Yii::error(sprintf(
                    'Socket.io process killed after %ss timeout: %s',
                    $this->timeout,
                    $process->getCommandLine()
                ), 'socket.io');
            }

            if (false === $process->isRunning()) {
                unset(self::$_inWork[$i]);
            }
        }
    }

    /**
     * Create cmd process and push to queue.
     *
     * @param string $handle
     * @param array $data
     *
     * @return SymfonyProcess
     */
    private function push(string $handle, array $data): SymfonyProcess
    {
        $cmd = 'php';
        $arguments = [
            'yii',
            'socketio/process',
            $handle,
            json_encode($data)
        ];

        if (is_null($this->yiiAlias)) {
            if (file_exists(Yii::getAlias('@app/yii'))) {
                $this->yiiAlias = '@app';
            } elseif (file_exists(Yii::getAlias('@app/../yii'))) {
                $this->yiiAlias = '@app/../';
            }
        }

        $process = new SymfonyProcess(
            array_merge([$cmd], $arguments),
            Yii::getAlias($this->yiiAlias)
        );
        $process->setTimeout($this->timeout);
        $process->start();

        self::$_inWork[] = $process;

        return $process;
    }
}
