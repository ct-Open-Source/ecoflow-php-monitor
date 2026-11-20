<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : interval-report.php
|
| Rein lesende Intervall-Diagnose für SQLite-Messdaten.
|
| Untersucht Zeitabstände zwischen aufeinanderfolgenden Messpunkten eines
| lokalen Kalendertags. Es werden keine Daten geschrieben, ergänzt,
| interpoliert oder für die Energieintegration verändert.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\SqliteReader;

const INTERVAL_REPORT_TIMEZONE = 'Europe/Berlin';
const EXPECTED_INTERVAL_SECONDS = 60;

try {
    $date = $argv[1] ?? date('Y-m-d');

    validateDate($date);

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    $rows = $reader->getMeasurementsForDay($date);

    $result = analyzeIntervals($rows);

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow PHP Monitor - Intervall-Diagnose" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datum: ' . formatGermanDate($date) . PHP_EOL;
    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;
    echo 'Erwartetes Intervall: '
        . EXPECTED_INTERVAL_SECONDS
        . ' Sekunden'
        . PHP_EOL;
    echo PHP_EOL;

    echo "Messpunkte und Intervalle" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo 'Messpunkte: ' . $result['measurementCount'] . PHP_EOL;
    echo 'Geprüfte Intervalle: ' . $result['intervalCount'] . PHP_EOL;
    echo PHP_EOL;

    echo "Intervallklassen" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo 'Unter 60 Sekunden: '
        . $result['shortIntervalCount']
        . PHP_EOL;

    echo 'Exakt 60 Sekunden: '
        . $result['regularIntervalCount']
        . PHP_EOL;

    echo 'Über 60 Sekunden (Datenlücken): '
        . $result['longIntervalCount']
        . PHP_EOL;

    echo PHP_EOL;

    if ($result['intervalCount'] === 0) {
        echo "Bewertung" . PHP_EOL;
        echo "------------------------------------------" . PHP_EOL;
        echo 'Für die Intervallprüfung sind mindestens zwei '
            . 'Messpunkte erforderlich.'
            . PHP_EOL;
        echo PHP_EOL;

        exit(0);
    }

    echo "Bewertung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    if ($result['shortIntervalCount'] === 0) {
        echo 'Keine Abstände unter 60 Sekunden erkannt.'
            . PHP_EOL;
    } else {
        echo 'Es wurden Abstände unter 60 Sekunden erkannt. '
            . 'Diese weichen vom festen Minutenraster ab.'
            . PHP_EOL;
    }

    if ($result['longIntervalCount'] === 0) {
        echo 'Keine Datenlücken mit Abständen über 60 Sekunden erkannt.'
            . PHP_EOL;
    } else {
        echo 'Abstände über 60 Sekunden werden neutral als vorhandene '
            . 'Datenlücken dokumentiert.'
            . PHP_EOL;
    }

    echo PHP_EOL;

    printIntervals(
        'Abstände unter 60 Sekunden',
        $result['shortIntervals']
    );

    printIntervals(
        'Datenlücken: Abstände über 60 Sekunden',
        $result['longIntervals']
    );

    echo "Hinweise" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo '- Dieses Skript liest ausschließlich vorhandene '
        . 'SQLite-Messdaten.'
        . PHP_EOL;
    echo '- Die SQLite-Verbindung verwendet PRAGMA query_only = ON.'
        . PHP_EOL;
    echo '- Es werden keine Messwerte ergänzt oder interpoliert.'
        . PHP_EOL;
    echo '- Abstände über 60 Sekunden sind Datenlücken, keine '
        . 'ungültigen Intervalle.'
        . PHP_EOL;
    echo '- Das Skript verändert weder Energieintegration noch '
        . 'Energieintervalle.'
        . PHP_EOL;
    echo '- Ausschließlich exakt 60 Sekunden entsprechen '
        . 'benachbarten Minutenintervallen.'
        . PHP_EOL;
    echo PHP_EOL;
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        PHP_EOL
        . 'FEHLER: '
        . $exception->getMessage()
        . PHP_EOL
        . PHP_EOL
    );

    fwrite(
        STDERR,
        'Aufruf: php interval-report.php YYYY-MM-DD'
        . PHP_EOL
    );

    exit(1);
}

/**
 * Prüft die Abstände zwischen aufeinanderfolgenden Messpunkten.
 */
function analyzeIntervals(array $rows): array
{
    $result = [
        'measurementCount' => count($rows),
        'intervalCount' => 0,

        'shortIntervalCount' => 0,
        'regularIntervalCount' => 0,
        'longIntervalCount' => 0,

        'shortIntervals' => [],
        'longIntervals' => [],
    ];

    if (count($rows) < 2) {
        return $result;
    }

    $previousRow = null;

    foreach ($rows as $currentRow) {
        if (!is_array($currentRow)) {
            throw new RuntimeException(
                'Die Messpunktliste enthält einen ungültigen Eintrag.'
            );
        }

        if ($previousRow === null) {
            $previousRow = $currentRow;

            continue;
        }

        $previousTimestamp = getTimestamp(
            $previousRow,
            'vorherigen'
        );

        $currentTimestamp = getTimestamp(
            $currentRow,
            'aktuellen'
        );

        $intervalSeconds = $currentTimestamp - $previousTimestamp;

        $interval = [
            'previousTimestamp' => $previousTimestamp,
            'previousDatetime' => getDatetime(
                $previousRow,
                $previousTimestamp
            ),
            'currentTimestamp' => $currentTimestamp,
            'currentDatetime' => getDatetime(
                $currentRow,
                $currentTimestamp
            ),
            'intervalSeconds' => $intervalSeconds,
        ];

        $result['intervalCount']++;

        if ($intervalSeconds < EXPECTED_INTERVAL_SECONDS) {
            $result['shortIntervalCount']++;
            $result['shortIntervals'][] = $interval;
        } elseif ($intervalSeconds === EXPECTED_INTERVAL_SECONDS) {
            $result['regularIntervalCount']++;
        } else {
            $result['longIntervalCount']++;
            $result['longIntervals'][] = $interval;
        }

        $previousRow = $currentRow;
    }

    return $result;
}

/**
 * Gibt eine Liste auffälliger Intervalle aus.
 */
function printIntervals(
    string $title,
    array $intervals
): void {
    echo $title . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    if ($intervals === []) {
        echo 'Keine.' . PHP_EOL;
        echo PHP_EOL;

        return;
    }

    echo 'Anzahl: ' . count($intervals) . PHP_EOL;
    echo PHP_EOL;

    foreach ($intervals as $interval) {
        echo '- '
            . formatDatetime($interval['previousDatetime'])
            . ' bis '
            . formatDatetime($interval['currentDatetime'])
            . ' | Abstand: '
            . $interval['intervalSeconds']
            . ' Sekunden'
            . PHP_EOL;
    }

    echo PHP_EOL;
}

/**
 * Liefert einen validen Timestamp aus einem Messpunkt.
 */
function getTimestamp(
    array $row,
    string $description
): int {
    $timestamp = $row['timestamp'] ?? null;

    if (!is_numeric($timestamp)) {
        throw new RuntimeException(
            sprintf(
                'Der Timestamp des %s Messpunkts fehlt oder ist ungültig.',
                $description
            )
        );
    }

    return (int) $timestamp;
}

/**
 * Verwendet bevorzugt das gespeicherte datetime-Feld. Fehlt es, wird
 * der Timestamp in der lokalen Projektzeitzone formatiert.
 */
function getDatetime(
    array $row,
    int $timestamp
): string {
    $datetime = $row['datetime'] ?? null;

    if (is_string($datetime) && $datetime !== '') {
        return $datetime;
    }

    return date(
        'Y-m-d H:i:s',
        $timestamp
    );
}

/**
 * Prüft ein Datum im Format YYYY-MM-DD.
 */
function validateDate(string $date): void
{
    $timezone = new DateTimeZone(
        INTERVAL_REPORT_TIMEZONE
    );

    $parsedDate = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $date,
        $timezone
    );

    $errors = DateTimeImmutable::getLastErrors();

    if (
        $parsedDate === false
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
                'Ungültiges Datum "%s". Erwartet wird YYYY-MM-DD.',
                $date
            )
        );
    }
}

/**
 * Formatiert ein ISO-Datum für die Konsolenausgabe.
 */
function formatGermanDate(string $date): string
{
    $datetime = new DateTimeImmutable(
        $date,
        new DateTimeZone(INTERVAL_REPORT_TIMEZONE)
    );

    return $datetime->format('d.m.Y');
}

/**
 * Formatiert einen gespeicherten SQLite-Zeitwert für die Konsolenausgabe.
 */
function formatDatetime(string $datetime): string
{
    $date = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i:s',
        $datetime,
        new DateTimeZone(INTERVAL_REPORT_TIMEZONE)
    );

    if ($date === false) {
        return $datetime;
    }

    return $date->format('d.m.Y H:i:s');
}
