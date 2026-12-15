<?php

declare(strict_types=1);

namespace NutMonitor;

/**
 * Journalisation minimale sur stdout / stderr (récupérés par supervisord).
 * debug et info vont sur stdout, warning et error sur stderr.
 */
final class Logger
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];

    private readonly int $threshold;

    public function __construct(string $level = 'info')
    {
        $this->threshold = self::LEVELS[$level] ?? self::LEVELS['info'];
    }

    public function debug(string $message): void
    {
        $this->log('debug', $message);
    }

    public function info(string $message): void
    {
        $this->log('info', $message);
    }

    public function warning(string $message): void
    {
        $this->log('warning', $message);
    }

    public function error(string $message): void
    {
        $this->log('error', $message);
    }

    private function log(string $level, string $message): void
    {
        if (self::LEVELS[$level] < $this->threshold) {
            return;
        }
        $line = sprintf("%s [%s] %s\n", date('Y-m-d H:i:s'), strtoupper($level), $message);
        fwrite(self::LEVELS[$level] >= self::LEVELS['warning'] ? STDERR : STDOUT, $line);
    }
}
