<?php

namespace EcoFlow;

use JsonException;
use RuntimeException;

class JsonWriter
{
    private string $filename;

    public function __construct(string $filename)
    {
        $this->filename = $filename;
    }

    /**
     * Schreibt den aktuellen Messpunkt sicher nach latest.json.
     *
     * Zuerst wird eine temporäre Datei im gleichen Verzeichnis erzeugt.
     * Erst wenn diese vollständig geschrieben wurde, ersetzt sie die
     * bisherige latest.json.
     */
    public function write(array $row): void
    {
        try {
            $json = json_encode(
                $row,
                JSON_PRETTY_PRINT
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'latest.json konnte nicht als JSON erzeugt werden.',
                0,
                $exception
            );
        }

        $directory = dirname($this->filename);

        $temporaryFilename = sprintf(
            '%s/.latest-%s.tmp',
            $directory,
            bin2hex(random_bytes(8))
        );

        $written = file_put_contents(
            $temporaryFilename,
            $json,
            LOCK_EX
        );

        if ($written === false) {
            throw new RuntimeException(
                sprintf(
                    'Temporäre JSON-Datei konnte nicht geschrieben werden: %s',
                    $temporaryFilename
                )
            );
        }

        /*
         * Unter Windows kann rename() eine vorhandene Zieldatei
         * nicht in jeder Umgebung direkt überschreiben.
         *
         * Die alte latest.json wird daher erst entfernt, nachdem
         * die temporäre Datei vollständig geschrieben wurde.
         */
        if (is_file($this->filename)) {
            if (!unlink($this->filename)) {
                @unlink($temporaryFilename);

                throw new RuntimeException(
                    sprintf(
                        'Bestehende JSON-Datei konnte nicht ersetzt werden: %s',
                        $this->filename
                    )
                );
            }
        }

        if (!rename($temporaryFilename, $this->filename)) {
            @unlink($temporaryFilename);

            throw new RuntimeException(
                sprintf(
                    'Temporäre JSON-Datei konnte nicht veröffentlicht werden: %s',
                    $this->filename
                )
            );
        }
    }
}