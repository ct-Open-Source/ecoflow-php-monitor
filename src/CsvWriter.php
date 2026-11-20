<?php

namespace EcoFlow;

use RuntimeException;

class CsvWriter
{
    private string $filename;

    private bool $headerWritten = false;

    private FieldDefinition $fields;

    public function __construct(string $filename)
    {
        $this->fields = new FieldDefinition();

        $this->setFilename($filename);
    }

    /**
     * Wechselt die Ausgabedatei, etwa beim Tageswechsel.
     */
    public function setFilename(string $filename): void
    {
        /*
         * Beim ersten Aufruf ist $filename noch nicht initialisiert.
         * Deshalb darf die Property nur nach isset() gelesen werden.
         */
        if (isset($this->filename) && $filename === $this->filename) {
            return;
        }

        $this->filename = $filename;

        /*
         * Existiert bereits eine nicht leere Datei, enthält sie
         * normalerweise schon ihre CSV-Überschrift.
         */
        $this->headerWritten = is_file($filename)
            && filesize($filename) > 0;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * Schreibt einen Messpunkt als Excel-kompatible CSV-Zeile.
     */
    public function write(array $row): void
    {
        $fp = fopen($this->filename, 'a');

        if ($fp === false) {
            throw new RuntimeException(
                sprintf(
                    'CSV-Datei konnte nicht geöffnet werden: %s',
                    $this->filename
                )
            );
        }

        try {
            if (!$this->headerWritten) {
                $headerWritten = fputcsv(
                    $fp,
                    $this->fields->csvHeader(),
                    ';'
                );

                if ($headerWritten === false) {
                    throw new RuntimeException(
                        sprintf(
                            'CSV-Header konnte nicht geschrieben werden: %s',
                            $this->filename
                        )
                    );
                }

                $this->headerWritten = true;
            }

            $values = [];

            /*
             * Zeit immer als erste Spalte.
             */
            $values[] = date(
                'd.m.Y H:i:s',
                (int) $row['timestamp']
            );

            /*
             * Exportfelder folgen exakt der Reihenfolge aus fields.php.
             */
            foreach ($this->fields->exportFields() as $fieldName => $definition) {
                $value = $row[$fieldName] ?? null;

                $values[] = $this->formatValue(
                    $value,
                    $definition
                );
            }

            $written = fputcsv(
                $fp,
                $values,
                ';'
            );

            if ($written === false) {
                throw new RuntimeException(
                    sprintf(
                        'CSV-Zeile konnte nicht geschrieben werden: %s',
                        $this->filename
                    )
                );
            }
        } finally {
            fclose($fp);
        }
    }

    /**
     * Formatiert Rohwerte für deutsches Excel.
     */
    private function formatValue(
        mixed $value,
        array $definition
    ): mixed {
        if ($value === null) {
            return '';
        }

        return match ($definition['type']) {
            'float' => number_format(
                (float) $value,
                $definition['decimals'] ?? 2,
                ',',
                ''
            ),

            'int' => (int) $value,

            default => $value,
        };
    }
}