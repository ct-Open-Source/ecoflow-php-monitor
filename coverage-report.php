<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : coverage-report.php
|
| Rein lesender Zeitraumbericht für Messabdeckung und Energieintegration.
|
| Dieses Skript wertet ausschließlich vorhandene SQLite-Messdaten aus.
| Es verändert weder Messwerte noch Energieintegration, MQTT, StateCache,
| Scheduler, Exporte, SQLite-Writer oder den systemd-Dienst.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\EnergyCalculator;
use EcoFlow\EnergyIntegrationPolicy;
use EcoFlow\SqliteReader;

const COVERAGE_REPORT_TIMEZONE = 'Europe/Berlin';

try {
    $fromDate = $argv[1] ?? date('Y-m-d');
    $toDate = $argv[2] ?? $fromDate;

    validateDate($fromDate);
    validateDate($toDate);
    validateDateRange($fromDate, $toDate);

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    $energyCalculator = new EnergyCalculator(
        new EnergyIntegrationPolicy()
    );

    $results = [];

    foreach (getDateRange($fromDate, $toDate) as $date) {
        $overview = $reader->getDayOverview($date);

        $rows = $reader->getMeasurementsForDay($date);

        $energy = $energyCalculator->calculate($rows);

        [$fromTimestamp, $toTimestamp] = getDayTimestampRange(
            $date
        );

        $allGaps = $reader->findGapsIncludingBoundaries(
            $fromTimestamp,
            $toTimestamp
        );

        $internalGaps = array_values(
            array_filter(
                $allGaps,
                static fn (array $gap): bool =>
                    $gap['type'] === 'internal'
            )
        );

        $results[] = [
            'date' => $date,
            'measurementCount' => (int) $overview['measurementCount'],
            'firstDatetime' => $overview['firstDatetime'],
            'lastDatetime' => $overview['lastDatetime'],

            'integratableIntervalCount' =>
                (int) $energy['integratableIntervalCount'],

            'excludedIntervalCount' =>
                (int) $energy['excludedIntervalCount'],

            'excludedSeconds' =>
                (int) $energy['excludedSeconds'],

            'integratableEnergyWh' =>
                (float) $energy['integratableEnergyWh'],

            'cachedEnergyWh' =>
                (float) $energy['cachedEnergyWh'],

            'internalGapCount' => count($internalGaps),
            'internalMissingSlots' => sumMissingSlots(
                $internalGaps
            ),

            'excludedByReason' => $energy['excludedByReason'],
        ];
    }

    printReport(
        $reader,
        $fromDate,
        $toDate,
        $results
    );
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
        'Aufruf: php coverage-report.php YYYY-MM-DD [YYYY-MM-DD]'
        . PHP_EOL
    );

    exit(1);
}

/**
 * Gibt den vollständigen Zeitraumbericht aus.
 */
function printReport(
    SqliteReader $reader,
    string $fromDate,
    string $toDate,
    array $results
): void {
    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow Monitor - Abdeckungsbericht" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;
    echo 'Zeitraum: '
        . formatGermanDate($fromDate)
        . ' bis '
        . formatGermanDate($toDate)
        . PHP_EOL;

    echo 'Tage: ' . count($results) . PHP_EOL;
    echo PHP_EOL;

    echo "Tagesübersicht" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    printTableHeader();

    foreach ($results as $result) {
        printTableRow($result);
    }

    echo PHP_EOL;

    printTotalSummary($results);

    echo "Tage mit internen Lücken oder Ausschlüssen" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    printNotableDays($results);

    echo "Hinweise" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo '- Dieses Skript liest ausschließlich vorhandene '
        . 'SQLite-Messdaten.'
        . PHP_EOL;

    echo '- Die SQLite-Verbindung verwendet PRAGMA query_only = ON.'
        . PHP_EOL;

    echo '- Energie wird nur über exakt benachbarte '
        . '60-Sekunden-Intervalle integriert.'
        . PHP_EOL;

    echo '- Interne Lücken bleiben Datenlücken und werden nicht '
        . 'interpoliert.'
        . PHP_EOL;

    echo '- Der Cache-Anteil ist ausschließlich eine transparente '
        . 'Diagnose der integrierten Energie.'
        . PHP_EOL;

    echo '- Der Bericht verändert keine Messwerte, keine Energieintegration '
        . 'und keine produktiven Komponenten.'
        . PHP_EOL;

    echo PHP_EOL;
}

/**
 * Gibt die Tabellenüberschrift aus.
 */
function printTableHeader(): void
{
    printf(
        "%-12s %7s %7s %7s %10s %7s %8s %11s %8s\n",
        'Datum',
        'Punkte',
        'Int.',
        'Ausschl.',
        'Ausschl.-Zeit',
        'Lücken',
        'Fehl.-Slots',
        'PV-Energie',
        'Cache'
    );

    echo str_repeat('-', 86) . PHP_EOL;
}

/**
 * Gibt eine Tageszeile der Übersichtstabelle aus.
 */
function printTableRow(array $result): void
{
    printf(
        "%-12s %7d %7d %7d %10s %7d %8d %11s %8s\n",
        formatGermanDateShort($result['date']),
        $result['measurementCount'],
        $result['integratableIntervalCount'],
        $result['excludedIntervalCount'],
        formatDurationShort($result['excludedSeconds']),
        $result['internalGapCount'],
        $result['internalMissingSlots'],
        formatEnergyShort($result['integratableEnergyWh']),
        formatPercentShort(
            calculatePercent(
                $result['cachedEnergyWh'],
                $result['integratableEnergyWh']
            )
        )
    );
}

/**
 * Gibt die Gesamtsumme über alle ausgewerteten Tage aus.
 */
function printTotalSummary(array $results): void
{
    $measurementCount = 0;
    $integratableIntervalCount = 0;
    $excludedIntervalCount = 0;
    $excludedSeconds = 0;
    $integratableEnergyWh = 0.0;
    $cachedEnergyWh = 0.0;
    $internalGapCount = 0;
    $internalMissingSlots = 0;
    $daysWithoutMeasurements = 0;

    foreach ($results as $result) {
        $measurementCount += $result['measurementCount'];

        $integratableIntervalCount +=
            $result['integratableIntervalCount'];

        $excludedIntervalCount +=
            $result['excludedIntervalCount'];

        $excludedSeconds += $result['excludedSeconds'];

        $integratableEnergyWh +=
            $result['integratableEnergyWh'];

        $cachedEnergyWh += $result['cachedEnergyWh'];

        $internalGapCount += $result['internalGapCount'];

        $internalMissingSlots +=
            $result['internalMissingSlots'];

        if ($result['measurementCount'] === 0) {
            $daysWithoutMeasurements++;
        }
    }

    echo "Gesamtsumme" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Messpunkte: ' . $measurementCount . PHP_EOL;

    echo 'Integrierbare Intervalle: '
        . $integratableIntervalCount
        . PHP_EOL;

    echo 'Ausgeschlossene Intervalle: '
        . $excludedIntervalCount
        . ' | Zeit: '
        . formatDuration($excludedSeconds)
        . PHP_EOL;

    echo 'Interne Lücken: '
        . $internalGapCount
        . ' | fehlende Minuten-Slots: '
        . $internalMissingSlots
        . PHP_EOL;

    echo 'Integrierbare PV-Energie: '
        . formatEnergyWh($integratableEnergyWh)
        . PHP_EOL;

    echo 'Davon Cache-Energie: '
        . formatEnergyWh($cachedEnergyWh)
        . ' | Anteil: '
        . formatPercent(
            calculatePercent(
                $cachedEnergyWh,
                $integratableEnergyWh
            )
        )
        . PHP_EOL;

    echo 'Tage ohne Messpunkte: '
        . $daysWithoutMeasurements
        . PHP_EOL;

    echo PHP_EOL;
}

/**
 * Gibt nur Tage aus, an denen interne Lücken oder Energieausschlüsse
 * vorhanden sind.
 */
function printNotableDays(array $results): void
{
    $found = false;

    foreach ($results as $result) {
        if (
            $result['internalGapCount'] === 0
            && $result['excludedIntervalCount'] === 0
        ) {
            continue;
        }

        $found = true;

        echo formatGermanDate($result['date']) . PHP_EOL;

        echo '- Interne Lücken: '
            . $result['internalGapCount']
            . ' | fehlende Minuten-Slots: '
            . $result['internalMissingSlots']
            . PHP_EOL;

        echo '- Ausgeschlossene Energieintervalle: '
            . $result['excludedIntervalCount']
            . ' | Zeit: '
            . formatDuration($result['excludedSeconds'])
            . PHP_EOL;

        foreach ($result['excludedByReason'] as $reason => $count) {
            echo '  - '
                . formatEnergyExclusionReason($reason)
                . ': '
                . $count
                . PHP_EOL;
        }

        echo PHP_EOL;
    }

    if (!$found) {
        echo 'Keine internen Lücken und keine '
            . 'Energieausschlüsse im gewählten Zeitraum.'
            . PHP_EOL;
        echo PHP_EOL;
    }
}

/**
 * Liefert alle lokalen Kalendertage eines Zeitraums einschließlich
 * Start- und Enddatum.
 */
function getDateRange(
    string $fromDate,
    string $toDate
): array {
    $timezone = new DateTimeZone(
        COVERAGE_REPORT_TIMEZONE
    );

    $current = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $fromDate,
        $timezone
    );

    $end = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $toDate,
        $timezone
    );

    if ($current === false || $end === false) {
        throw new RuntimeException(
            'Der Datumsbereich konnte nicht berechnet werden.'
        );
    }

    $dates = [];

    while ($current <= $end) {
        $dates[] = $current->format('Y-m-d');

        $current = $current->modify('+1 day');
    }

    return $dates;
}

/**
 * Liefert den inklusiven Timestamp-Bereich eines lokalen Kalendertags.
 */
function getDayTimestampRange(string $date): array
{
    $timezone = new DateTimeZone(
        COVERAGE_REPORT_TIMEZONE
    );

    $start = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $date,
        $timezone
    );

    if ($start === false) {
        throw new RuntimeException(
            'Der Tagesbereich konnte nicht berechnet werden.'
        );
    }

    $nextDay = $start->modify('+1 day');

    return [
        $start->getTimestamp(),
        $nextDay->getTimestamp() - 1,
    ];
}

/**
 * Prüft ein Datum im Format YYYY-MM-DD.
 */
function validateDate(string $date): void
{
    $timezone = new DateTimeZone(
        COVERAGE_REPORT_TIMEZONE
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
 * Prüft die zeitliche Reihenfolge des angeforderten Bereichs.
 */
function validateDateRange(
    string $fromDate,
    string $toDate
): void {
    if ($fromDate > $toDate) {
        throw new RuntimeException(
            'Das Startdatum darf nicht nach dem Enddatum liegen.'
        );
    }
}

/**
 * Addiert die fehlenden Minuten-Slots mehrerer Lücken.
 */
function sumMissingSlots(array $gaps): int
{
    $total = 0;

    foreach ($gaps as $gap) {
        $total += (int) ($gap['missingSlots'] ?? 0);
    }

    return $total;
}

/**
 * Berechnet einen Prozentwert oder null bei einer Null-Gesamtsumme.
 */
function calculatePercent(
    float $part,
    float $total
): ?float {
    if (abs($total) < 0.000001) {
        return null;
    }

    return ($part / $total) * 100;
}

/**
 * Formatiert ein Datum für Fließtext.
 */
function formatGermanDate(string $date): string
{
    $datetime = new DateTimeImmutable(
        $date,
        new DateTimeZone(COVERAGE_REPORT_TIMEZONE)
    );

    return $datetime->format('d.m.Y');
}

/**
 * Formatiert ein Datum für die Übersichtstabelle.
 */
function formatGermanDateShort(string $date): string
{
    return formatGermanDate($date);
}

/**
 * Formatiert Energie als Wh oder kWh.
 */
function formatEnergyWh(float $energyWh): string
{
    if (abs($energyWh) >= 1000) {
        return number_format(
            $energyWh / 1000,
            3,
            ',',
            '.'
        ) . ' kWh';
    }

    return number_format(
        $energyWh,
        3,
        ',',
        '.'
    ) . ' Wh';
}

/**
 * Formatiert Energie kompakt für eine feste Tabellenbreite.
 */
function formatEnergyShort(float $energyWh): string
{
    if (abs($energyWh) >= 1000) {
        return number_format(
            $energyWh / 1000,
            3,
            ',',
            '.'
        ) . ' kWh';
    }

    return number_format(
        $energyWh,
        1,
        ',',
        '.'
    ) . ' Wh';
}

/**
 * Formatiert einen optionalen Prozentwert.
 */
function formatPercent(?float $percent): string
{
    if ($percent === null) {
        return '-';
    }

    return number_format(
        $percent,
        1,
        ',',
        '.'
    ) . ' %';
}

/**
 * Formatiert einen Prozentwert kompakt für die Übersichtstabelle.
 */
function formatPercentShort(?float $percent): string
{
    if ($percent === null) {
        return '-';
    }

    return number_format(
        $percent,
        1,
        ',',
        '.'
    ) . ' %';
}

/**
 * Formatiert eine Dauer für Fließtext.
 */
function formatDuration(int $seconds): string
{
    if ($seconds < 60) {
        return $seconds . ' Sekunden';
    }

    $minutes = intdiv($seconds, 60);

    if ($minutes < 60) {
        return $minutes . ' Minuten';
    }

    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;

    if ($remainingMinutes === 0) {
        return $hours . ' Stunden';
    }

    return $hours
        . ' Stunden '
        . $remainingMinutes
        . ' Minuten';
}

/**
 * Formatiert eine Dauer kompakt für die Übersichtstabelle.
 */
function formatDurationShort(int $seconds): string
{
    if ($seconds === 0) {
        return '0 s';
    }

    if ($seconds < 60) {
        return $seconds . ' s';
    }

    $minutes = intdiv($seconds, 60);

    if ($minutes < 60) {
        return $minutes . ' min';
    }

    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;

    if ($remainingMinutes === 0) {
        return $hours . ' h';
    }

    return $hours . ' h ' . $remainingMinutes . ' m';
}

/**
 * Übersetzt Ausschlussgründe der Energieintegration.
 */
function formatEnergyExclusionReason(string $reason): string
{
    return match ($reason) {
        'interval_not_exactly_expected' =>
            'Zeitintervall ist nicht exakt eine Minute',
        'invalid_timestamp_order' =>
            'ungültige zeitliche Reihenfolge',
        'missing_previous_direct_power' =>
            'vorherige direkte PV-Leistung fehlt',
        'missing_current_direct_power' =>
            'aktuelle direkte PV-Leistung fehlt',
        'unknown_previous_power_age' =>
            'Alter der vorherigen PV-Leistung unbekannt',
        'unknown_current_power_age' =>
            'Alter der aktuellen PV-Leistung unbekannt',
        'previous_power_too_old' =>
            'vorherige PV-Leistung zu alt',
        'current_power_too_old' =>
            'aktuelle PV-Leistung zu alt',
        default => $reason,
    };
}
