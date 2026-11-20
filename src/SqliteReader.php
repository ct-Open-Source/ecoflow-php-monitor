<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : SqliteReader
|
| Lesender Zugriff auf die SQLite-Messdatenbank.
|
*/

namespace EcoFlow;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use RuntimeException;

class SqliteReader
{
    private const TIMEZONE = 'Europe/Berlin';

    private string $filename;

    private PDO $database;

    public function __construct(string $filename)
    {
        $this->filename = $filename;

        $this->database = $this->openDatabase();
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * Liefert die allgemeine Datenbankübersicht.
     */
    public function getOverview(): array
    {
        $statement = $this->database->query(
            'SELECT
                COUNT(*) AS measurementCount,
                MIN("timestamp") AS firstTimestamp,
                MIN("datetime") AS firstDatetime,
                MAX("timestamp") AS lastTimestamp,
                MAX("datetime") AS lastDatetime
             FROM "measurements"'
        );

        $result = $statement->fetch();

        if ($result === false) {
            throw new RuntimeException(
                'SQLite-Datenbankübersicht konnte nicht gelesen werden.'
            );
        }

        return [
            'measurementCount' => (int) $result['measurementCount'],
            'firstTimestamp' => $result['firstTimestamp'] === null
                ? null
                : (int) $result['firstTimestamp'],
            'firstDatetime' => $result['firstDatetime'],
            'lastTimestamp' => $result['lastTimestamp'] === null
                ? null
                : (int) $result['lastTimestamp'],
            'lastDatetime' => $result['lastDatetime'],
        ];
    }

    /**
     * Liefert alle Messpunkte eines Zeitbereichs.
     *
     * Der Endzeitpunkt ist inklusive.
     */
    public function getMeasurementsBetween(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        $this->validateTimestampRange(
            $fromTimestamp,
            $toTimestamp
        );

        $statement = $this->database->prepare(
            'SELECT *
             FROM "measurements"
             WHERE "timestamp" >= :fromTimestamp
               AND "timestamp" <= :toTimestamp
             ORDER BY "timestamp" ASC'
        );

        $statement->execute([
            ':fromTimestamp' => $fromTimestamp,
            ':toTimestamp' => $toTimestamp,
        ]);

        return $statement->fetchAll();
    }

    /**
     * Liefert alle Messpunkte eines lokalen Kalendertags.
     */
    public function getMeasurementsForDay(string $date): array
    {
        [$fromTimestamp, $toTimestamp] =
            $this->getDayTimestampRange($date);

        return $this->getMeasurementsBetween(
            $fromTimestamp,
            $toTimestamp
        );
    }

    /**
     * Liefert eine Übersicht für einen lokalen Kalendertag.
     *
     * Keine Energieauswertung.
     */
    public function getDayOverview(string $date): array
    {
        [$fromTimestamp, $toTimestamp] =
            $this->getDayTimestampRange($date);

        $statement = $this->database->prepare(
            'SELECT
                COUNT(*) AS measurementCount,
                MIN("timestamp") AS firstTimestamp,
                MIN("datetime") AS firstDatetime,
                MAX("timestamp") AS lastTimestamp,
                MAX("datetime") AS lastDatetime
             FROM "measurements"
             WHERE "timestamp" >= :fromTimestamp
               AND "timestamp" <= :toTimestamp'
        );

        $statement->execute([
            ':fromTimestamp' => $fromTimestamp,
            ':toTimestamp' => $toTimestamp,
        ]);

        $result = $statement->fetch();

        if ($result === false) {
            throw new RuntimeException(
                'SQLite-Tagesübersicht konnte nicht gelesen werden.'
            );
        }

        return [
            'date' => $date,
            'measurementCount' => (int) $result['measurementCount'],
            'firstTimestamp' => $result['firstTimestamp'] === null
                ? null
                : (int) $result['firstTimestamp'],
            'firstDatetime' => $result['firstDatetime'],
            'lastTimestamp' => $result['lastTimestamp'] === null
                ? null
                : (int) $result['lastTimestamp'],
            'lastDatetime' => $result['lastDatetime'],
        ];
    }

    /**
     * Liefert nur interne Zeitlücken zwischen zwei gespeicherten Punkten.
     *
     * Randlücken am Beginn oder Ende des angefragten Bereichs sind bewusst
     * nicht enthalten. Dafür gibt es findGapsIncludingBoundaries().
     */
    public function findGaps(
        int $fromTimestamp,
        int $toTimestamp,
        int $expectedIntervalSeconds = 60
    ): array {
        $this->validateGapParameters(
            $fromTimestamp,
            $toTimestamp,
            $expectedIntervalSeconds
        );

        $rows = $this->getMeasurementsBetween(
            $fromTimestamp,
            $toTimestamp
        );

        $gaps = [];

        $previousRow = null;

        foreach ($rows as $row) {
            if ($previousRow === null) {
                $previousRow = $row;

                continue;
            }

            $previousTimestamp = (int) $previousRow['timestamp'];
            $currentTimestamp = (int) $row['timestamp'];

            $difference = $currentTimestamp - $previousTimestamp;

            if ($difference > $expectedIntervalSeconds) {
                $gaps[] = [
                    'type' => 'internal',
                    'previousTimestamp' => $previousTimestamp,
                    'previousDatetime' => $previousRow['datetime'],
                    'nextTimestamp' => $currentTimestamp,
                    'nextDatetime' => $row['datetime'],
                    'gapSeconds' => $difference,
                    'missingSlots' => max(
                        0,
                        intdiv(
                            $difference,
                            $expectedIntervalSeconds
                        ) - 1
                    ),
                ];
            }

            $previousRow = $row;
        }

        return $gaps;
    }

    /**
     * Liefert interne sowie offene Randlücken eines Zeitbereichs.
     *
     * Mögliche Typen:
     *
     * - leading  : Beginn des Bereichs bis erster Messpunkt
     * - internal : Lücke zwischen zwei Messpunkten
     * - trailing : letzter Messpunkt bis Ende des Bereichs
     * - no_data  : im ganzen Bereich existiert kein Messpunkt
     *
     * Die Methode dokumentiert nur Lücken. Sie ergänzt, interpoliert oder
     * verändert keine Messwerte.
     */
    public function findGapsIncludingBoundaries(
        int $fromTimestamp,
        int $toTimestamp,
        int $expectedIntervalSeconds = 60
    ): array {
        $this->validateGapParameters(
            $fromTimestamp,
            $toTimestamp,
            $expectedIntervalSeconds
        );

        $rows = $this->getMeasurementsBetween(
            $fromTimestamp,
            $toTimestamp
        );

        $rangeEndExclusive = $toTimestamp + 1;

        if ($rows === []) {
            return [
                [
                    'type' => 'no_data',
                    'startTimestamp' => $fromTimestamp,
                    'startDatetime' => $this->formatTimestamp(
                        $fromTimestamp
                    ),
                    'endTimestamp' => $toTimestamp,
                    'endDatetime' => $this->formatTimestamp(
                        $toTimestamp
                    ),
                    'gapSeconds' => $rangeEndExclusive - $fromTimestamp,
                    'missingSlots' => intdiv(
                        $rangeEndExclusive - $fromTimestamp,
                        $expectedIntervalSeconds
                    ),
                ],
            ];
        }

        $gaps = [];

        $firstRow = $rows[0];
        $firstTimestamp = (int) $firstRow['timestamp'];

        /*
         * Beispiel Tagesbeginn 00:00 bis erster Messpunkt 06:16:
         * Die Slots von 00:00 bis 06:15 fehlen.
         */
        if ($firstTimestamp > $fromTimestamp) {
            $gaps[] = [
                'type' => 'leading',
                'startTimestamp' => $fromTimestamp,
                'startDatetime' => $this->formatTimestamp(
                    $fromTimestamp
                ),
                'endTimestamp' => $firstTimestamp,
                'endDatetime' => $firstRow['datetime'],
                'gapSeconds' => $firstTimestamp - $fromTimestamp,
                'missingSlots' => intdiv(
                    $firstTimestamp - $fromTimestamp,
                    $expectedIntervalSeconds
                ),
            ];
        }

        $previousRow = null;

        foreach ($rows as $row) {
            if ($previousRow === null) {
                $previousRow = $row;

                continue;
            }

            $previousTimestamp = (int) $previousRow['timestamp'];
            $currentTimestamp = (int) $row['timestamp'];

            $difference = $currentTimestamp - $previousTimestamp;

            if ($difference > $expectedIntervalSeconds) {
                $gaps[] = [
                    'type' => 'internal',
                    'startTimestamp' => $previousTimestamp,
                    'startDatetime' => $previousRow['datetime'],
                    'endTimestamp' => $currentTimestamp,
                    'endDatetime' => $row['datetime'],
                    'gapSeconds' => $difference,
                    'missingSlots' => max(
                        0,
                        intdiv(
                            $difference,
                            $expectedIntervalSeconds
                        ) - 1
                    ),
                ];
            }

            $previousRow = $row;
        }

        $lastRow = $rows[array_key_last($rows)];
        $lastTimestamp = (int) $lastRow['timestamp'];

        /*
         * Der Tagesbereich endet exklusiv um 00:00:00 des Folgetags.
         *
         * Beispiel:
         * Letzter Messpunkt 21:16, Tagesende 24:00.
         * Fehlende Slots: 21:17 bis 23:59.
         */
        $trailingSlots = max(
            0,
            intdiv(
                $rangeEndExclusive - $lastTimestamp,
                $expectedIntervalSeconds
            ) - 1
        );

        if ($trailingSlots > 0) {
            $gaps[] = [
                'type' => 'trailing',
                'startTimestamp' => $lastTimestamp,
                'startDatetime' => $lastRow['datetime'],
                'endTimestamp' => $toTimestamp,
                'endDatetime' => $this->formatTimestamp(
                    $toTimestamp
                ),
                'gapSeconds' => $rangeEndExclusive - $lastTimestamp,
                'missingSlots' => $trailingSlots,
            ];
        }

        return $gaps;
    }

    public function getSnapshotFreshnessSummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'snapshotFreshness',
            $fromTimestamp,
            $toTimestamp
        );
    }

    public function getPv1FreshnessSummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'pv1DataFreshness',
            $fromTimestamp,
            $toTimestamp
        );
    }

    public function getPv2FreshnessSummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'pv2DataFreshness',
            $fromTimestamp,
            $toTimestamp
        );
    }

    public function getGridFreshnessSummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'gridDataFreshness',
            $fromTimestamp,
            $toTimestamp
        );
    }

    public function getPv1QualitySummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'pv1DataQuality',
            $fromTimestamp,
            $toTimestamp
        );
    }

    public function getPv2QualitySummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'pv2DataQuality',
            $fromTimestamp,
            $toTimestamp
        );
    }

    public function getGridQualitySummary(
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        return $this->getGroupedCount(
            'gridDataQuality',
            $fromTimestamp,
            $toTimestamp
        );
    }

    private function openDatabase(): PDO
    {
        if (!is_file($this->filename)) {
            throw new RuntimeException(
                sprintf(
                    'SQLite-Datenbankdatei wurde nicht gefunden: %s',
                    $this->filename
                )
            );
        }

        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException(
                'PDO-SQLite ist in dieser PHP-Installation nicht verfügbar.'
            );
        }

        try {
            $database = new PDO(
                'sqlite:' . $this->filename,
                null,
                null,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );

            $database->exec(
                'PRAGMA busy_timeout = 5000'
            );

            /*
             * Diese Verbindung darf ausschließlich lesen.
             */
            $database->exec(
                'PRAGMA query_only = ON'
            );

            return $database;
        } catch (PDOException $exception) {
            throw new RuntimeException(
                sprintf(
                    'SQLite-Datenbank konnte nicht geöffnet werden: %s',
                    $this->filename
                ),
                0,
                $exception
            );
        }
    }

    private function getDayTimestampRange(string $date): array
    {
        $timezone = new DateTimeZone(
            self::TIMEZONE
        );

        $start = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $date,
            $timezone
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $start === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
        ) {
            throw new RuntimeException(
                sprintf(
                    'Ungültiges Datum. Erwartet wird YYYY-MM-DD, erhalten: %s',
                    $date
                )
            );
        }

        $nextDay = $start->modify(
            '+1 day'
        );

        return [
            $start->getTimestamp(),
            $nextDay->getTimestamp() - 1,
        ];
    }

    private function getGroupedCount(
        string $column,
        int $fromTimestamp,
        int $toTimestamp
    ): array {
        $allowedColumns = [
            'snapshotFreshness',
            'pv1DataFreshness',
            'pv2DataFreshness',
            'gridDataFreshness',
            'pv1DataQuality',
            'pv2DataQuality',
            'gridDataQuality',
        ];

        if (!in_array($column, $allowedColumns, true)) {
            throw new RuntimeException(
                sprintf(
                    'Nicht erlaubtes Diagnosefeld: %s',
                    $column
                )
            );
        }

        $this->validateTimestampRange(
            $fromTimestamp,
            $toTimestamp
        );

        $statement = $this->database->prepare(
            sprintf(
                'SELECT
                    "%1$s" AS "value",
                    COUNT(*) AS "count"
                 FROM "measurements"
                 WHERE "timestamp" >= :fromTimestamp
                   AND "timestamp" <= :toTimestamp
                 GROUP BY "%1$s"
                 ORDER BY "value" ASC',
                $column
            )
        );

        $statement->execute([
            ':fromTimestamp' => $fromTimestamp,
            ':toTimestamp' => $toTimestamp,
        ]);

        $summary = [];

        foreach ($statement->fetchAll() as $row) {
            $key = $row['value'] ?? 'null';

            $summary[$key] = (int) $row['count'];
        }

        return $summary;
    }

    private function validateTimestampRange(
        int $fromTimestamp,
        int $toTimestamp
    ): void {
        if ($fromTimestamp > $toTimestamp) {
            throw new RuntimeException(
                'Der Startzeitpunkt darf nicht nach dem Endzeitpunkt liegen.'
            );
        }
    }

    private function validateGapParameters(
        int $fromTimestamp,
        int $toTimestamp,
        int $expectedIntervalSeconds
    ): void {
        $this->validateTimestampRange(
            $fromTimestamp,
            $toTimestamp
        );

        if ($expectedIntervalSeconds <= 0) {
            throw new RuntimeException(
                'Das erwartete Intervall muss größer als null sein.'
            );
        }
    }

    private function formatTimestamp(int $timestamp): string
    {
        return date(
            'Y-m-d H:i:s',
            $timestamp
        );
    }
}