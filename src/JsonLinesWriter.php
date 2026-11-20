<?php

namespace EcoFlow;

use RuntimeException;

class JsonLinesWriter
{
    private string $filename;

    public function __construct(string $filename)
    {
        $this->filename = $filename;
    }

    /**
     * Wechselt die Tagesdatei, etwa beim Tageswechsel.
     */
    public function setFilename(string $filename): void
    {
        $this->filename = $filename;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * Fügt einen vollständigen Messpunkt als einzelne JSON-Zeile an.
     */
    public function write(array $row): void
    {
        try {
            $json = json_encode(
                $row,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            throw new RuntimeException(
                'JSONL-Datensatz konnte nicht erzeugt werden.',
                0,
                $exception
            );
        }

        $written = file_put_contents(
            $this->filename,
            $json . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );

        if ($written === false) {
            throw new RuntimeException(
                sprintf(
                    'JSONL-Datei konnte nicht geschrieben werden: %s',
                    $this->filename
                )
            );
        }
    }
}