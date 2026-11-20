<?php

namespace EcoFlow;

use InvalidArgumentException;
use Throwable;

class ExportManager
{
    /**
     * Registrierte Export-Writer.
     *
     * Jeder Writer muss eine öffentliche Methode write(array $row): void
     * bereitstellen.
     */
    private array $writers = [];

    /**
     * Registriert einen Writer.
     */
    public function addWriter(object $writer): void
    {
        if (!method_exists($writer, 'write')) {
            throw new InvalidArgumentException(
                sprintf(
                    'Der Writer %s besitzt keine write()-Methode.',
                    $writer::class
                )
            );
        }

        $this->writers[] = $writer;
    }

    /**
     * Übergibt einen Messpunkt an alle registrierten Writer.
     *
     * Fehler eines einzelnen Writers werden abgefangen, damit andere
     * Exportformate weiterhin geschrieben werden können.
     *
     * Rückgabeformat:
     *
     * [
     *     'CsvWriter' => null,
     *     'JsonWriter' => null,
     *     'JsonLinesWriter' => RuntimeException(...),
     * ]
     *
     * null bedeutet: Writer war erfolgreich.
     * Throwable bedeutet: Writer ist fehlgeschlagen.
     */
    public function write(array $row): array
    {
        $results = [];

        foreach ($this->writers as $writer) {
            $name = $this->getWriterName($writer);

            try {
                $writer->write($row);
                $results[$name] = null;
            } catch (Throwable $exception) {
                $results[$name] = $exception;
            }
        }

        return $results;
    }

    /**
     * Anzahl registrierter Writer.
     */
    public function count(): int
    {
        return count($this->writers);
    }

    /**
     * Anzahl erfolgreicher Writer eines Exportdurchlaufs.
     */
    public function successfulCount(array $results): int
    {
        return count(
            array_filter(
                $results,
                static fn (mixed $result): bool => $result === null
            )
        );
    }

    /**
     * Liefert nur fehlgeschlagene Writer.
     */
    public function failures(array $results): array
    {
        return array_filter(
            $results,
            static fn (mixed $result): bool => $result instanceof Throwable
        );
    }

    /**
     * Erzeugt einen lesbaren Namen für Logs und Diagnoseausgaben.
     */
    private function getWriterName(object $writer): string
    {
        $parts = explode('\\', $writer::class);

        return end($parts) ?: $writer::class;
    }
}