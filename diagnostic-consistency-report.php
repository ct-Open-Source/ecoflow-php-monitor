<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : diagnostic-consistency-report.php
|
| Rein lesende Konsistenzanalyse von Datenqualität und Freshness.
|
| Das Skript untersucht vorhandene SQLite-Messdaten. Es verändert keine
| Messwerte, keine Energieintegration und keine produktiven Komponenten.
|
| Die Diagnose trennt Qualität "unknown" bei bekannter Freshness nach
| ihrer Ursache:
|
| - 0-W-Referenzleistung:
|   Eine relative Prozentabweichung ist bei praktisch 0 W nicht sinnvoll
|   definiert. Dieser Fall ist erwartet und kein fehlender MQTT-Wert.
|
| - Fehlende Werte:
|   Direkte Leistung oder mindestens ein Wert der Kontrollrechnung fehlt.
|
| - Sonstiger Grund:
|   Unerwarteter Restfall, der separat sichtbar bleibt.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\SqliteReader;

const DIAGNOSTIC_CONSISTENCY_REPORT_TIMEZONE = 'Europe/Berlin';

const KNOWN_QUALITY_VALUES = [
    'good',
    'limited',
    'poor',
];

const KNOWN_FRESHNESS_VALUES = [
    'fresh',
    'aging',
    'stale',
];

/*
 * Entspricht der produktiven Prüfung in StateCache::getPowerQuality().
 *
 * Eine relative Differenz wird dort bei abs(gemeldete Leistung) < 0.001
 * bewusst nicht berechnet.
 */
const ZERO_POWER_REFERENCE_EPSILON = 0.001;

try {
    $date = $argv[1] ?? date('Y-m-d');

    validateDate($date);

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    $rows = $reader->getMeasurementsForDay($date);

    $result = analyzeDiagnosticConsistency($rows);

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow Monitor - Diagnose-Konsistenz" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datum: ' . formatGermanDate($date) . PHP_EOL;
    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;
    echo 'Geprüfte Messpunkte: '
        . $result['measurementCount']
        . PHP_EOL;
    echo PHP_EOL;

    echo "Zusammenfassung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    printChannelSummary(
        'PV1',
        $result['pv1']
    );

    printChannelSummary(
        'PV2',
        $result['pv2']
    );

    printChannelSummary(
        'Netz',
        $result['grid']
    );

    echo "Fachliche Einordnung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo '- Bei einer direkten Leistung von praktisch 0 W bleibt die '
        . 'Datenqualität bewusst unknown.'
        . PHP_EOL;
    echo '  Eine relative Prozentabweichung bezogen auf 0 W ist '
        . 'nicht sinnvoll definiert.'
        . PHP_EOL;
    echo '- Dieser 0-W-Sonderfall ist kein Hinweis auf fehlende '
        . 'MQTT-Werte oder einen Nullwert-Cast.'
        . PHP_EOL;
    echo '- Fehlende Werte werden getrennt ausgewiesen.'
        . PHP_EOL;
    echo '- Bekannte Qualität bei Freshness unknown wäre unerwartet '
        . 'und wird gesondert ausgewiesen.'
        . PHP_EOL;
    echo PHP_EOL;

    printChannelDetails(
        'PV1: Qualität unknown wegen 0-W-Referenzleistung',
        $result['pv1']['zeroPowerReferenceRows'],
        'pv1'
    );

    printChannelDetails(
        'PV1: Qualität unknown wegen fehlender Werte',
        $result['pv1']['missingRequiredValueRows'],
        'pv1'
    );

    printChannelDetails(
        'PV1: Qualität unknown aus sonstigem Grund',
        $result['pv1']['otherUnknownQualityRows'],
        'pv1'
    );

    printChannelDetails(
        'PV1: bekannte Qualität bei Freshness unknown',
        $result['pv1']['knownQualityWithUnknownFreshnessRows'],
        'pv1'
    );

    printChannelDetails(
        'PV2: Qualität unknown wegen 0-W-Referenzleistung',
        $result['pv2']['zeroPowerReferenceRows'],
        'pv2'
    );

    printChannelDetails(
        'PV2: Qualität unknown wegen fehlender Werte',
        $result['pv2']['missingRequiredValueRows'],
        'pv2'
    );

    printChannelDetails(
        'PV2: Qualität unknown aus sonstigem Grund',
        $result['pv2']['otherUnknownQualityRows'],
        'pv2'
    );

    printChannelDetails(
        'PV2: bekannte Qualität bei Freshness unknown',
        $result['pv2']['knownQualityWithUnknownFreshnessRows'],
        'pv2'
    );

    printChannelDetails(
        'Netz: Qualität unknown wegen 0-W-Referenzleistung',
        $result['grid']['zeroPowerReferenceRows'],
        'grid'
    );

    printChannelDetails(
        'Netz: Qualität unknown wegen fehlender Werte',
        $result['grid']['missingRequiredValueRows'],
        'grid'
    );

    printChannelDetails(
        'Netz: Qualität unknown aus sonstigem Grund',
        $result['grid']['otherUnknownQualityRows'],
        'grid'
    );

    printChannelDetails(
        'Netz: bekannte Qualität bei Freshness unknown',
        $result['grid']['knownQualityWithUnknownFreshnessRows'],
        'grid'
    );

    echo "Bewertung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    $missingRequiredValueCount =
        $result['pv1']['missingRequiredValueCount']
        + $result['pv2']['missingRequiredValueCount']
        + $result['grid']['missingRequiredValueCount'];

    $otherUnknownQualityCount =
        $result['pv1']['otherUnknownQualityCount']
        + $result['pv2']['otherUnknownQualityCount']
        + $result['grid']['otherUnknownQualityCount'];

    $unexpectedFreshnessCount =
        $result['pv1']['knownQualityWithUnknownFreshnessCount']
        + $result['pv2']['knownQualityWithUnknownFreshnessCount']
        + $result['grid']['knownQualityWithUnknownFreshnessCount'];

    if ($missingRequiredValueCount === 0) {
        echo 'Keine Qualität-unknown-Fälle wegen fehlender Werte '
            . 'bei bekannter Freshness erkannt.'
            . PHP_EOL;
    } else {
        echo 'Qualität unknown wegen fehlender Werte bei bekannter '
            . 'Freshness: '
            . $missingRequiredValueCount
            . PHP_EOL;
    }

    if ($otherUnknownQualityCount === 0) {
        echo 'Keine sonstigen Qualität-unknown-Fälle bei bekannter '
            . 'Freshness erkannt.'
            . PHP_EOL;
    } else {
        echo 'Sonstige Qualität-unknown-Fälle bei bekannter Freshness: '
            . $otherUnknownQualityCount
            . PHP_EOL;
    }

    if ($unexpectedFreshnessCount === 0) {
        echo 'Keine bekannten Qualitätsbewertungen bei unbekannter '
            . 'Freshness erkannt.'
            . PHP_EOL;
    } else {
        echo 'Bekannte Qualitätsbewertungen bei unbekannter Freshness: '
            . $unexpectedFreshnessCount
            . PHP_EOL;
    }

    echo PHP_EOL;

    echo "Hinweise" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo '- Dieses Skript liest ausschließlich vorhandene '
        . 'SQLite-Messdaten.'
        . PHP_EOL;
    echo '- Die SQLite-Verbindung verwendet PRAGMA query_only = ON.'
        . PHP_EOL;
    echo '- Datenqualität und Freshness bleiben getrennte Diagnosen.'
        . PHP_EOL;
    echo '- Direkte EcoFlow-Leistungswerte bleiben Primärwerte.'
        . PHP_EOL;
    echo '- Spannung × Strom dient ausschließlich der '
        . 'Plausibilitätsdiagnostik.'
        . PHP_EOL;
    echo '- Energieintegration und gespeicherte Messwerte werden '
        . 'nicht verändert.'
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
        'Aufruf: php diagnostic-consistency-report.php YYYY-MM-DD'
        . PHP_EOL
    );

    exit(1);
}

/**
 * Analysiert Qualität und Freshness für PV1, PV2 und Netz.
 */
function analyzeDiagnosticConsistency(array $rows): array
{
    $result = [
        'measurementCount' => count($rows),
        'pv1' => createChannelResult(),
        'pv2' => createChannelResult(),
        'grid' => createChannelResult(),
    ];

    foreach ($rows as $row) {
        if (!is_array($row)) {
            throw new RuntimeException(
                'Die Messpunktliste enthält einen ungültigen Eintrag.'
            );
        }

        analyzeChannel(
            $result['pv1'],
            normalizePv1Row($row)
        );

        analyzeChannel(
            $result['pv2'],
            normalizePv2Row($row)
        );

        analyzeChannel(
            $result['grid'],
            normalizeGridRow($row)
        );
    }

    return $result;
}

/**
 * Erzeugt die Ergebnisstruktur eines Diagnosekanals.
 */
function createChannelResult(): array
{
    return [
        'unknownQualityWithKnownFreshnessCount' => 0,
        'zeroPowerReferenceCount' => 0,
        'missingRequiredValueCount' => 0,
        'otherUnknownQualityCount' => 0,
        'knownQualityWithUnknownFreshnessCount' => 0,

        'zeroPowerReferenceRows' => [],
        'missingRequiredValueRows' => [],
        'otherUnknownQualityRows' => [],
        'knownQualityWithUnknownFreshnessRows' => [],
    ];
}

/**
 * Ordnet einen Messpunkt für einen Diagnosekanal ein.
 */
function analyzeChannel(
    array &$result,
    array $row
): void {
    $quality = $row['quality'];
    $freshness = $row['freshness'];

    $unknownQualityWithKnownFreshness =
        $quality === 'unknown'
        && isKnownFreshness($freshness);

    $knownQualityWithUnknownFreshness =
        isKnownQuality($quality)
        && $freshness === 'unknown';

    if ($unknownQualityWithKnownFreshness) {
        $result['unknownQualityWithKnownFreshnessCount']++;

        $reason = getUnknownQualityReason($row);

        if ($reason === 'zero_power_reference') {
            $result['zeroPowerReferenceCount']++;
            $result['zeroPowerReferenceRows'][] = $row;
        } elseif ($reason === 'missing_required_value') {
            $result['missingRequiredValueCount']++;
            $result['missingRequiredValueRows'][] = $row;
        } else {
            $result['otherUnknownQualityCount']++;
            $result['otherUnknownQualityRows'][] = $row;
        }
    }

    if ($knownQualityWithUnknownFreshness) {
        $result['knownQualityWithUnknownFreshnessCount']++;

        $result['knownQualityWithUnknownFreshnessRows'][] = $row;
    }
}

/**
 * Ermittelt den fachlichen Grund für Qualität "unknown".
 *
 * Die Reihenfolge entspricht der produktiven StateCache-Logik:
 *
 * 1. Gemeldete Leistung fehlt.
 * 2. Gemeldete Leistung ist praktisch 0 W.
 * 3. Für die Kontrollrechnung fehlt mindestens ein benötigter Wert.
 * 4. Unerwarteter Restfall.
 */
function getUnknownQualityReason(array $row): string
{
    if ($row['power'] === null) {
        return 'missing_required_value';
    }

    if (abs($row['power']) < ZERO_POWER_REFERENCE_EPSILON) {
        return 'zero_power_reference';
    }

    if ($row['voltage'] === null || $row['current'] === null) {
        return 'missing_required_value';
    }

    if (
        $row['channel'] === 'grid'
        && $row['powerFactor'] === null
    ) {
        return 'missing_required_value';
    }

    return 'other';
}

/**
 * Normalisiert die für PV1 relevanten Diagnosefelder.
 */
function normalizePv1Row(array $row): array
{
    $timestamp = getTimestamp($row);

    return [
        'channel' => 'pv1',
        'timestamp' => $timestamp,
        'datetime' => getDatetime($row, $timestamp),

        'quality' => getNullableString(
            $row,
            'pv1DataQuality'
        ),

        'freshness' => getNullableString(
            $row,
            'pv1DataFreshness'
        ),

        'power' => getNullableFloat(
            $row,
            'pv1Power'
        ),

        'voltage' => getNullableFloat(
            $row,
            'pv1Voltage'
        ),

        'current' => getNullableFloat(
            $row,
            'pv1Current'
        ),

        'powerFactor' => null,

        'powerAgeSeconds' => getNullableInt(
            $row,
            'pv1PowerAgeSeconds'
        ),

        'voltageAgeSeconds' => getNullableInt(
            $row,
            'pv1VoltageAgeSeconds'
        ),

        'currentAgeSeconds' => getNullableInt(
            $row,
            'pv1CurrentAgeSeconds'
        ),

        'powerFactorAgeSeconds' => null,

        'maxAgeSeconds' => getNullableInt(
            $row,
            'pv1MaxAgeSeconds'
        ),
    ];
}

/**
 * Normalisiert die für PV2 relevanten Diagnosefelder.
 */
function normalizePv2Row(array $row): array
{
    $timestamp = getTimestamp($row);

    return [
        'channel' => 'pv2',
        'timestamp' => $timestamp,
        'datetime' => getDatetime($row, $timestamp),

        'quality' => getNullableString(
            $row,
            'pv2DataQuality'
        ),

        'freshness' => getNullableString(
            $row,
            'pv2DataFreshness'
        ),

        'power' => getNullableFloat(
            $row,
            'pv2Power'
        ),

        'voltage' => getNullableFloat(
            $row,
            'pv2Voltage'
        ),

        'current' => getNullableFloat(
            $row,
            'pv2Current'
        ),

        'powerFactor' => null,

        'powerAgeSeconds' => getNullableInt(
            $row,
            'pv2PowerAgeSeconds'
        ),

        'voltageAgeSeconds' => getNullableInt(
            $row,
            'pv2VoltageAgeSeconds'
        ),

        'currentAgeSeconds' => getNullableInt(
            $row,
            'pv2CurrentAgeSeconds'
        ),

        'powerFactorAgeSeconds' => null,

        'maxAgeSeconds' => getNullableInt(
            $row,
            'pv2MaxAgeSeconds'
        ),
    ];
}

/**
 * Normalisiert die für das Netz relevanten Diagnosefelder.
 */
function normalizeGridRow(array $row): array
{
    $timestamp = getTimestamp($row);

    return [
        'channel' => 'grid',
        'timestamp' => $timestamp,
        'datetime' => getDatetime($row, $timestamp),

        'quality' => getNullableString(
            $row,
            'gridDataQuality'
        ),

        'freshness' => getNullableString(
            $row,
            'gridDataFreshness'
        ),

        'power' => getNullableFloat(
            $row,
            'gridPower'
        ),

        'voltage' => getNullableFloat(
            $row,
            'gridVoltage'
        ),

        'current' => getNullableFloat(
            $row,
            'gridCurrent'
        ),

        'powerFactor' => getNullableFloat(
            $row,
            'gridPowerFactor'
        ),

        'powerAgeSeconds' => getNullableInt(
            $row,
            'gridPowerAgeSeconds'
        ),

        'voltageAgeSeconds' => getNullableInt(
            $row,
            'gridVoltageAgeSeconds'
        ),

        'currentAgeSeconds' => getNullableInt(
            $row,
            'gridCurrentAgeSeconds'
        ),

        'powerFactorAgeSeconds' => getNullableInt(
            $row,
            'gridPowerFactorAgeSeconds'
        ),

        'maxAgeSeconds' => getNullableInt(
            $row,
            'gridMaxAgeSeconds'
        ),
    ];
}

/**
 * Gibt die Zusammenfassung eines Kanals aus.
 */
function printChannelSummary(
    string $title,
    array $result
): void {
    echo $title . PHP_EOL;

    echo '- Qualität unknown bei bekannter Freshness: '
        . $result['unknownQualityWithKnownFreshnessCount']
        . PHP_EOL;

    echo '  Davon 0-W-Referenzleistung: '
        . $result['zeroPowerReferenceCount']
        . PHP_EOL;

    echo '  Davon fehlende Werte: '
        . $result['missingRequiredValueCount']
        . PHP_EOL;

    echo '  Davon sonstiger Grund: '
        . $result['otherUnknownQualityCount']
        . PHP_EOL;

    echo '- Bekannte Qualität bei Freshness unknown: '
        . $result['knownQualityWithUnknownFreshnessCount']
        . PHP_EOL;

    echo PHP_EOL;
}

/**
 * Gibt Messpunkte einer Auffälligkeitsklasse aus.
 */
function printChannelDetails(
    string $title,
    array $rows,
    string $channel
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
            . ' | Qualität: '
            . formatValue($row['quality'])
            . ' | Freshness: '
            . formatValue($row['freshness'])
            . ' | Leistung: '
            . formatPower($row['power'])
            . ' | Leistungsalter: '
            . formatAge($row['powerAgeSeconds'])
            . ' | Maximalalter: '
            . formatAge($row['maxAgeSeconds'])
            . PHP_EOL;

        if ($channel === 'pv1' || $channel === 'pv2') {
            echo '  Spannung: '
                . formatVoltage($row['voltage'])
                . ' | Spannungsalter: '
                . formatAge($row['voltageAgeSeconds'])
                . ' | Strom: '
                . formatCurrent($row['current'])
                . ' | Stromalter: '
                . formatAge($row['currentAgeSeconds'])
                . PHP_EOL;

            continue;
        }

        echo '  Spannung: '
            . formatVoltage($row['voltage'])
            . ' | Spannungsalter: '
            . formatAge($row['voltageAgeSeconds'])
            . ' | Strom: '
            . formatCurrent($row['current'])
            . ' | Stromalter: '
            . formatAge($row['currentAgeSeconds'])
            . PHP_EOL;

        echo '  Leistungsfaktor: '
            . formatPowerFactor($row['powerFactor'])
            . ' | Alter Leistungsfaktor: '
            . formatAge($row['powerFactorAgeSeconds'])
            . PHP_EOL;
    }

    echo PHP_EOL;
}

/**
 * Prüft einen gültigen Messzeitpunkt.
 */
function getTimestamp(array $row): int
{
    $timestamp = $row['timestamp'] ?? null;

    if (!is_numeric($timestamp)) {
        throw new RuntimeException(
            'Ein Messpunkt enthält keinen gültigen Timestamp.'
        );
    }

    return (int) $timestamp;
}

/**
 * Verwendet bevorzugt den gespeicherten Datumswert.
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
 * Liefert einen String oder null.
 */
function getNullableString(
    array $row,
    string $field
): ?string {
    $value = $row[$field] ?? null;

    if (!is_string($value) || $value === '') {
        return null;
    }

    return $value;
}

/**
 * Prüft bekannte Qualitätsklassen.
 */
function isKnownQuality(?string $quality): bool
{
    return in_array(
        $quality,
        KNOWN_QUALITY_VALUES,
        true
    );
}

/**
 * Prüft bekannte Freshness-Klassen.
 */
function isKnownFreshness(?string $freshness): bool
{
    return in_array(
        $freshness,
        KNOWN_FRESHNESS_VALUES,
        true
    );
}

/**
 * Prüft ein Datum im Format YYYY-MM-DD.
 */
function validateDate(string $date): void
{
    $timezone = new DateTimeZone(
        DIAGNOSTIC_CONSISTENCY_REPORT_TIMEZONE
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
 * Formatiert ein ISO-Datum.
 */
function formatGermanDate(string $date): string
{
    $datetime = new DateTimeImmutable(
        $date,
        new DateTimeZone(
            DIAGNOSTIC_CONSISTENCY_REPORT_TIMEZONE
        )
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
        new DateTimeZone(
            DIAGNOSTIC_CONSISTENCY_REPORT_TIMEZONE
        )
    );

    if ($date === false) {
        return $datetime;
    }

    return $date->format('d.m.Y H:i:s');
}

/**
 * Formatiert einen optionalen Textwert.
 */
function formatValue(?string $value): string
{
    return $value ?? 'NULL';
}

/**
 * Formatiert eine Leistung.
 */
function formatPower(?float $value): string
{
    if ($value === null) {
        return 'NULL';
    }

    return number_format(
        $value,
        1,
        ',',
        '.'
    ) . ' W';
}

/**
 * Formatiert eine Spannung.
 */
function formatVoltage(?float $value): string
{
    if ($value === null) {
        return 'NULL';
    }

    return number_format(
        $value,
        2,
        ',',
        '.'
    ) . ' V';
}

/**
 * Formatiert einen Strom.
 */
function formatCurrent(?float $value): string
{
    if ($value === null) {
        return 'NULL';
    }

    return number_format(
        $value,
        2,
        ',',
        '.'
    ) . ' A';
}

/**
 * Formatiert einen Leistungsfaktor.
 */
function formatPowerFactor(?float $value): string
{
    if ($value === null) {
        return 'NULL';
    }

    return number_format(
        $value,
        3,
        ',',
        '.'
    );
}

/**
 * Formatiert ein Feldalter.
 */
function formatAge(?int $seconds): string
{
    if ($seconds === null) {
        return 'NULL';
    }

    return $seconds . ' Sekunden';
}
