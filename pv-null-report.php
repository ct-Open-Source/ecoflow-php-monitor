<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : pv-null-report.php
|
| Rein lesende Diagnose möglicher PV-Nullwert-Casts.
|
| Prüft vorhandene SQLite-Messdaten auf Hinweise, dass ein unbekannter
| direkter PV-Rohwert im StateCache als 0 W exportiert worden sein könnte.
|
| Die Diagnose verändert keine Messdaten, keine Energieintegration und
| keine produktiven Komponenten.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\SqliteReader;

const PV_NULL_REPORT_TIMEZONE = 'Europe/Berlin';

/*
 * Float-Vergleiche erfolgen mit einer kleinen technischen Toleranz.
 *
 * Diese Grenze dient nur dazu, gespeicherte technische Nullwerte sicher zu
 * erkennen. Sie erzeugt keine Energie-Rundung und verändert keine Daten.
 */
const ZERO_POWER_EPSILON = 0.000001;

try {
    $date = $argv[1] ?? date('Y-m-d');

    validateDate($date);

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    $rows = $reader->getMeasurementsForDay($date);

    $result = analyzePvNullCandidates($rows);

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow PHP Monitor - PV-Nullwert-Diagnose" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datum: ' . formatGermanDate($date) . PHP_EOL;
    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;
    echo PHP_EOL;

    echo "Grundlage der Diagnose" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo 'Geprüfte Messpunkte: '
        . $result['measurementCount']
        . PHP_EOL;

    echo 'Hinweisverdächtig ist ein PV-Kanal nur dann, wenn '
        . 'seine gespeicherte Leistung 0 W beträgt und sein '
        . 'Leistungsalter NULL ist.'
        . PHP_EOL;

    echo PHP_EOL;

    echo "Zusammenfassung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'PV1: 0 W mit unbekanntem Leistungsalter: '
        . $result['pv1UnknownAsZeroCount']
        . PHP_EOL;

    echo 'PV2: 0 W mit unbekanntem Leistungsalter: '
        . $result['pv2UnknownAsZeroCount']
        . PHP_EOL;

    echo 'PV gesamt: 0 W bei mindestens einem unbekannten '
        . 'PV-Kanal: '
        . $result['totalZeroWithUnknownChannelCount']
        . PHP_EOL;

    echo 'PV gesamt: ungleich PV1 + PV2: '
        . $result['totalMismatchCount']
        . PHP_EOL;

    echo PHP_EOL;

    printCandidates(
        'PV1: 0 W mit unbekanntem Leistungsalter',
        $result['pv1UnknownAsZeroRows']
    );

    printCandidates(
        'PV2: 0 W mit unbekanntem Leistungsalter',
        $result['pv2UnknownAsZeroRows']
    );

    printCandidates(
        'PV gesamt: 0 W bei mindestens einem unbekannten PV-Kanal',
        $result['totalZeroWithUnknownChannelRows']
    );

    printCandidates(
        'PV gesamt: ungleich PV1 + PV2',
        $result['totalMismatchRows']
    );

    echo "Bewertung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    if (
        $result['pv1UnknownAsZeroCount'] === 0
        && $result['pv2UnknownAsZeroCount'] === 0
        && $result['totalZeroWithUnknownChannelCount'] === 0
        && $result['totalMismatchCount'] === 0
    ) {
        echo 'In den geprüften Messpunkten gibt es keinen Hinweis auf '
            . 'einen als 0 W gespeicherten unbekannten PV-Rohwert.'
            . PHP_EOL;
    } else {
        echo 'Es gibt auffällige Messpunkte. Die Diagnose ist ein Hinweis, '
            . 'kein rückwirkender Beweis für einen fehlenden MQTT-Rohwert.'
            . PHP_EOL;

        echo 'Vor einer Änderung am produktiven StateCache sollten die '
            . 'Zeitpunkte, Feldalter und gegebenenfalls Logs separat '
            . 'bewertet werden.'
            . PHP_EOL;
    }

    echo PHP_EOL;

    echo "Hinweise" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo '- Dieses Skript liest ausschließlich vorhandene SQLite-Daten.'
        . PHP_EOL;
    echo '- Die SQLite-Verbindung verwendet PRAGMA query_only = ON.'
        . PHP_EOL;
    echo '- Es werden keine Messwerte ergänzt, korrigiert oder gelöscht.'
        . PHP_EOL;
    echo '- Direkte EcoFlow-Leistungswerte bleiben Primärwerte.'
        . PHP_EOL;
    echo '- Spannung × Strom wird nicht als Ersatzleistung verwendet.'
        . PHP_EOL;
    echo '- Das Skript verändert weder Energieintegration noch '
        . 'Energieintervalle.'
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
        'Aufruf: php pv-null-report.php YYYY-MM-DD'
        . PHP_EOL
    );

    exit(1);
}

/**
 * Untersucht Messpunkte auf mögliche unbekannte PV-Werte, die als 0 W
 * gespeichert worden sein könnten.
 */
function analyzePvNullCandidates(array $rows): array
{
    $result = [
        'measurementCount' => count($rows),

        'pv1UnknownAsZeroCount' => 0,
        'pv2UnknownAsZeroCount' => 0,
        'totalZeroWithUnknownChannelCount' => 0,
        'totalMismatchCount' => 0,

        'pv1UnknownAsZeroRows' => [],
        'pv2UnknownAsZeroRows' => [],
        'totalZeroWithUnknownChannelRows' => [],
        'totalMismatchRows' => [],
    ];

    foreach ($rows as $row) {
        if (!is_array($row)) {
            throw new RuntimeException(
                'Die Messpunktliste enthält einen ungültigen Eintrag.'
            );
        }

        $normalizedRow = normalizeRow($row);

        $pv1UnknownAsZero = isZeroPower(
            $normalizedRow['pv1Power']
        ) && $normalizedRow['pv1PowerAgeSeconds'] === null;

        $pv2UnknownAsZero = isZeroPower(
            $normalizedRow['pv2Power']
        ) && $normalizedRow['pv2PowerAgeSeconds'] === null;

        $totalZeroWithUnknownChannel = isZeroPower(
            $normalizedRow['pvTotalPower']
        ) && (
            $normalizedRow['pv1PowerAgeSeconds'] === null
            || $normalizedRow['pv2PowerAgeSeconds'] === null
        );

        $totalMismatch = !powerValuesMatch(
            $normalizedRow['pvTotalPower'],
            $normalizedRow['pv1Power'],
            $normalizedRow['pv2Power']
        );

        if ($pv1UnknownAsZero) {
            $result['pv1UnknownAsZeroCount']++;
            $result['pv1UnknownAsZeroRows'][] = $normalizedRow;
        }

        if ($pv2UnknownAsZero) {
            $result['pv2UnknownAsZeroCount']++;
            $result['pv2UnknownAsZeroRows'][] = $normalizedRow;
        }

        if ($totalZeroWithUnknownChannel) {
            $result['totalZeroWithUnknownChannelCount']++;
            $result['totalZeroWithUnknownChannelRows'][] = $normalizedRow;
        }

        if ($totalMismatch) {
            $result['totalMismatchCount']++;
            $result['totalMismatchRows'][] = $normalizedRow;
        }
    }

    return $result;
}

/**
 * Übernimmt nur die für diese Diagnose relevanten Messwerte.
 */
function normalizeRow(array $row): array
{
    $timestamp = $row['timestamp'] ?? null;

    if (!is_numeric($timestamp)) {
        throw new RuntimeException(
            'Ein Messpunkt enthält keinen gültigen Timestamp.'
        );
    }

    $timestamp = (int) $timestamp;

    return [
        'timestamp' => $timestamp,
        'datetime' => getDatetime($row, $timestamp),

        'pv1Power' => getNullableFloat($row, 'pv1Power'),
        'pv2Power' => getNullableFloat($row, 'pv2Power'),
        'pvTotalPower' => getNullableFloat($row, 'pvTotalPower'),

        'pv1PowerAgeSeconds' => getNullableInt(
            $row,
            'pv1PowerAgeSeconds'
        ),

        'pv2PowerAgeSeconds' => getNullableInt(
            $row,
            'pv2PowerAgeSeconds'
        ),
    ];
}

/**
 * Prüft, ob ein Wert ein technischer Nullwert ist.
 */
function isZeroPower(?float $value): bool
{
    return $value !== null
        && abs($value) < ZERO_POWER_EPSILON;
}

/**
 * Prüft, ob pvTotalPower mit pv1Power + pv2Power übereinstimmt.
 *
 * Ein Vergleich ist nur möglich, wenn alle drei Werte vorhanden sind.
 */
function powerValuesMatch(
    ?float $pvTotalPower,
    ?float $pv1Power,
    ?float $pv2Power
): bool {
    if (
        $pvTotalPower === null
        || $pv1Power === null
        || $pv2Power === null
    ) {
        return true;
    }

    $expectedTotal = $pv1Power + $pv2Power;

    return abs($pvTotalPower - $expectedTotal)
        < ZERO_POWER_EPSILON;
}

/**
 * Gibt auffällige Messpunkte aus.
 */
function printCandidates(
    string $title,
    array $rows
): void {
    echo $title . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    if ($rows === []) {
        echo 'Keine.' . PHP_EOL;
        echo PHP_EOL;

        return;
    }

    echo 'Anzahl: ' . count($rows) . PHP_EOL;
    echo PHP_EOL;

    foreach ($rows as $row) {
        echo '- '
            . formatDatetime($row['datetime'])
            . ' | PV1: '
            . formatPower($row['pv1Power'])
            . ' | Alter PV1: '
            . formatAge($row['pv1PowerAgeSeconds'])
            . ' | PV2: '
            . formatPower($row['pv2Power'])
            . ' | Alter PV2: '
            . formatAge($row['pv2PowerAgeSeconds'])
            . ' | PV gesamt: '
            . formatPower($row['pvTotalPower'])
            . PHP_EOL;
    }

    echo PHP_EOL;
}

/**
 * Liefert einen Float oder null.
 */
function getNullableFloat(
    array $row,
    string $field
): ?float {
    $value = $row[$field] ?? null;

    if ($value === null || !is_numeric($value)) {
        return null;
    }

    return (float) $value;
}

/**
 * Liefert einen Integer oder null.
 */
function getNullableInt(
    array $row,
    string $field
): ?int {
    $value = $row[$field] ?? null;

    if ($value === null || !is_numeric($value)) {
        return null;
    }

    return (int) $value;
}

/**
 * Verwendet bevorzugt das gespeicherte datetime-Feld.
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
        PV_NULL_REPORT_TIMEZONE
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
        new DateTimeZone(PV_NULL_REPORT_TIMEZONE)
    );

    return $datetime->format('d.m.Y');
}

/**
 * Formatiert einen gespeicherten SQLite-Zeitwert.
 */
function formatDatetime(string $datetime): string
{
    $date = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i:s',
        $datetime,
        new DateTimeZone(PV_NULL_REPORT_TIMEZONE)
    );

    if ($date === false) {
        return $datetime;
    }

    return $date->format('d.m.Y H:i:s');
}

/**
 * Formatiert eine PV-Leistung für die Diagnose.
 */
function formatPower(?float $power): string
{
    if ($power === null) {
        return 'NULL';
    }

    return number_format(
        $power,
        1,
        ',',
        '.'
    ) . ' W';
}

/**
 * Formatiert ein Leistungsalter für die Diagnose.
 */
function formatAge(?int $seconds): string
{
    if ($seconds === null) {
        return 'NULL';
    }

    return $seconds . ' Sekunden';
}
