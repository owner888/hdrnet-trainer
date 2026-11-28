<?php
declare(strict_types=1);

use MyPHP\App;

/**
 * Non-blocking line-streaming child process for macOS and Windows.
 * Polls stdout/stderr on the MyPHP run loop so live training logs and
 * @@JSON progress events update the GPU UI smoothly without blocking.
 */
final class StreamProcess
{
    private const float POLL_INTERVAL = 0.033;

    /** @var resource */
    private $proc;
    /** @var array{0: resource, 1: resource, 2: resource} */
    private array $pipes;
    private string $outBuf = '';
    private string $errBuf = '';
    private bool $ended = false;
    private bool $killed = false;

    /**
     * @param list<string> $argv
     * @param ?array<string, string> $env
     * @param Closure(string, bool): void $onLine ($line, $isStderr)
     * @param Closure(int, bool): void $onExit ($exitCode, $wasKilled)
     */
    public static function start(
        array $argv,
        Closure $onLine,
        Closure $onExit,
        ?string $cwd = null,
        ?array $env = null,
    ): self {
        return new self($argv, $onLine, $onExit, $cwd, $env);
    }

    /**
     * @param list<string> $argv
     * @param ?array<string, string> $env
     * @param Closure(string, bool): void $onLine
     * @param Closure(int, bool): void $onExit
     */
    private function __construct(
        array $argv,
        private Closure $onLine,
        private Closure $onExit,
        ?string $cwd,
        ?array $env,
    ) {
        $mergedEnv = null;
        if ($env !== null) {
            $mergedEnv = array_merge(getenv() ?: [], $env);
        }
        $options = PHP_OS_FAMILY === 'Windows' ? ['bypass_shell' => true] : [];
        $proc = @proc_open(
            $argv,
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $cwd,
            $mergedEnv,
            $options,
        );
        if ($proc === false) {
            throw new RuntimeException('Failed to start process: ' . ($argv[0] ?? ''));
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
        fclose($this->pipes[0]);
        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);
        // Let the caller store this handle before a fast command can invoke onExit.
        App::after(self::POLL_INTERVAL, $this->poll(...));
    }

    public function running(): bool
    {
        return !$this->ended;
    }

    public function kill(): void
    {
        if ($this->ended) {
            return;
        }
        $this->killed = true;
        $this->ended = true;
        if (PHP_OS_FAMILY === 'Windows') {
            $status = proc_get_status($this->proc);
            $pid = (int)($status['pid'] ?? 0);
            if ($pid > 0) {
                @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
            }
        }
        @proc_terminate($this->proc);
        $this->close();
        ($this->onExit)(-1, true);
    }

    private function poll(): void
    {
        if ($this->ended) {
            return;
        }
        $this->drainPipe($this->pipes[1], $this->outBuf, false);
        $this->drainPipe($this->pipes[2], $this->errBuf, true);

        $status = proc_get_status($this->proc);
        if ($status['running']) {
            App::after(self::POLL_INTERVAL, $this->poll(...));
            return;
        }

        // Final drain after exit
        $this->drainPipe($this->pipes[1], $this->outBuf, false, true);
        $this->drainPipe($this->pipes[2], $this->errBuf, true, true);

        $exitCode = (int)$status['exitcode'];
        $this->ended = true;
        $this->close();
        ($this->onExit)($exitCode, $this->killed);
    }

    /** @param resource $pipe */
    private function drainPipe($pipe, string &$buf, bool $isErr, bool $flushRemainder = false): void
    {
        if (is_resource($pipe)) {
            $chunk = stream_get_contents($pipe);
            if (is_string($chunk) && $chunk !== '') {
                $buf .= str_replace("\r\n", "\n", $chunk);
            }
        }
        while (($pos = strpos($buf, "\n")) !== false) {
            $line = rtrim(substr($buf, 0, $pos), "\r");
            $buf = substr($buf, $pos + 1);
            if ($line !== '') {
                ($this->onLine)($line, $isErr);
            }
        }
        if ($flushRemainder && $buf !== '') {
            $line = rtrim($buf, "\r");
            $buf = '';
            if ($line !== '') {
                ($this->onLine)($line, $isErr);
            }
        }
    }

    private function close(): void
    {
        foreach ($this->pipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        @proc_close($this->proc);
    }
}