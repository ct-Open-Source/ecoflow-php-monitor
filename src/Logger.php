<?php

namespace EcoFlow;

use RuntimeException;

class Logger
{
    private string $directory;

    private bool $console;

    public function __construct(bool $console = true)
    {
        $this->console = $console;

        $this->directory = __DIR__ . '/../logs';

        if (!is_dir($this->directory)) {
            $created = mkdir(
                $this->directory,
                0777,
                true
            );

            if (!$created && !is_dir($this->directory)) {
                throw new RuntimeException(
                    sprintf(
                        'Log-Verzeichnis konnte nicht erstellt werden: %s',
                        $this->directory
                    )
                );
            }
        }
    }

    public function info(string $message): void
    {
        $this->write('INFO', $message);
    }

    public function warning(string $message): void
    {
        $this->write('WARN', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    /**
     * Liefert die Logdatei für den aktuellen Kalendertag.
     *
     * Dadurch erfolgt der Wechsel um Mitternacht automatisch.
     */
    private function getLogFilename(): string
    {
        return $this->directory
            . '/'
            . date('Y-m-d')
            . '.log';
    }

    private function write(string $level, string $message): void
    {
        $line = sprintf(
            '[%s] %-5s %s',
            date('Y-m-d H:i:s'),
            $level,
            $message
        );

        $written = file_put_contents(
            $this->getLogFilename(),
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );

        if ($written === false) {
            throw new RuntimeException(
                'Logdatei konnte nicht geschrieben werden.'
            );
        }

        if ($this->console) {
            echo $line . PHP_EOL;
        }
    }
}