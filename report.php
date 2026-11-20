<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : report.php
|
| Lesender Tagesbericht für die SQLite-Messdatenbank.
|
| Diese Datei verändert keine Messwerte und schreibt nichts in SQLite.
| Sie wertet ausschließlich vorhandene Daten aus.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\EnergyCalculator;
use EcoFlow\EnergyIntegrationPolicy;
use EcoFlow\SqliteReader;

const REPORT_TIMEZONE = 'Europe/Berlin';

/*
 * Ab diesem Anteil wird auf einen hohen Anteil Cache-gestützter Energie
 * hingewiesen. Die Energie bleibt weiterhin berechnet und transparent
 * ausgewiesen; es handelt sich nicht um einen Fehlerzustand.
 */
const CACHE_ENERGY_WARNING_PERCENT = 50.0;

try {
    $date = $argv[1] ?? date('Y-m-d');

    validateDate($date);

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    [$fromTimestamp, $toTimestamp] = getDayTimestampRange(
        $date
    );

    $overview = $reader->getDayOverview($date);

    $rows = $reader->getMeasurementsForDay($date);

    $energyPolicy = new EnergyIntegrationPolicy();

    $energyCalculator = new EnergyCalculator(
        $energyPolicy
    );

    $energy = $energyCalculator->calculate($rows);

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

    $boundaryGaps = array_values(
        array_filter(
            $allGaps,
            static fn (array $gap): bool =>
                $gap['type'] === 'leading'
                || $gap['type'] === 'trailing'
                || $gap['type'] === 'no_data'
        )
    );

    $internalMissingSlots = sumMissingSlots(
        $internalGaps
    );

    $boundaryMissingSlots = sumMissingSlots(
        $boundaryGaps
    );

    $cacheEnergyPercent = calculatePercent(
        (float) $energy['cachedEnergyWh'],
        (float) $energy['integratableEnergyWh']
    );

    $pv1Freshness = $reader->getPv1FreshnessSummary(
        $fromTimestamp,
        $toTimestamp
    );

    $pv2Freshness = $reader->getPv2FreshnessSummary(
        $fromTimestamp,
        $toTimestamp
    );

    $gridFreshness = $reader->getGridFreshnessSummary(
        $fromTimestamp,
        $toTimestamp
    );

    $snapshotFreshness = $reader->getSnapshotFreshnessSummary(
        $fromTimestamp,
        $toTimestamp
    );

    $pv1Quality = $reader->getPv1QualitySummary(
        $fromTimestamp,
        $toTimestamp
    );

    $pv2Quality = $reader->getPv2QualitySummary(
        $fromTimestamp,
        $toTimestamp
    );

    $gridQuality = $reader->getGridQualitySummary(
        $fromTimestamp,
        $toTimestamp
    );

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow PHP Monitor - Tagesbericht" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datum: ' . formatGermanDate($date) . PHP_EOL;
    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;
    echo PHP_EOL;

    echo "Messpunkte" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo 'Anzahl: ' . $overview['measurementCount'] . PHP_EOL;

    echo 'Erster Messpunkt: '
        . formatDatetime($overview['firstDatetime'])
        . PHP_EOL;

    echo 'Letzter Messpunkt: '
        . formatDatetime($overview['lastDatetime'])
        . PHP_EOL;

    echo PHP_EOL;

    echo "Tagesabdeckung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Gespeicherte Messpunkte: '
        . $overview['measurementCount']
        . PHP_EOL;

    echo 'Integrierbare Minutenintervalle: '
        . $energy['integratableIntervalCount']
        . PHP_EOL;

    echo 'Ausgeschlossene Intervalle: '
        . $energy['excludedIntervalCount']
        . ' | Zeit: '
        . formatDuration((int) $energy['excludedSeconds'])
        . PHP_EOL;

    echo 'Interne fehlende Minuten-Slots: '
        . $internalMissingSlots
        . PHP_EOL;

    echo 'Randlücken außerhalb gespeicherter Daten: '
        . $boundaryMissingSlots
        . ' Minuten-Slots'
        . PHP_EOL;

    echo PHP_EOL;

    echo "PV-Energieauswertung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Integrierbare Energie gesamt: '
        . formatEnergyWh($energy['integratableEnergyWh'])
        . PHP_EOL;

    echo '  Davon fresh (max. 20 Sekunden): '
        . formatEnergyWh($energy['freshEnergyWh'])
        . ' | Intervalle: '
        . $energy['freshIntervalCount']
        . PHP_EOL;

    echo '  Davon aging (21 bis 60 Sekunden): '
        . formatEnergyWh($energy['agingEnergyWh'])
        . ' | Intervalle: '
        . $energy['agingIntervalCount']
        . PHP_EOL;

    echo '  Davon Cache (61 bis 1.200 Sekunden): '
        . formatEnergyWh($energy['cachedEnergyWh'])
        . ' | Intervalle: '
        . $energy['cachedIntervalCount']
        . ' | Anteil: '
        . formatPercent($cacheEnergyPercent)
        . PHP_EOL;

    echo 'Integrierte Zeit: '
        . formatDuration((int) $energy['integratedSeconds'])
        . ' | Intervalle: '
        . $energy['integratableIntervalCount']
        . PHP_EOL;

    echo 'Ausgeschlossene Intervalle: '
        . $energy['excludedIntervalCount']
        . ' | Zeit: '
        . formatDuration((int) $energy['excludedSeconds'])
        . PHP_EOL;

    if ($energy['excludedByReason'] !== []) {
        echo PHP_EOL;
        echo "Ausschlussgründe Energieintegration" . PHP_EOL;

        foreach ($energy['excludedByReason'] as $reason => $count) {
            echo '- '
                . formatEnergyExclusionReason($reason)
                . ': '
                . $count
                . PHP_EOL;
        }
    }

    if (
        $cacheEnergyPercent !== null
        && $cacheEnergyPercent >= CACHE_ENERGY_WARNING_PERCENT
    ) {
        echo PHP_EOL;
        echo 'Hinweis: '
            . formatPercent($cacheEnergyPercent)
            . ' der integrierbaren Energie basiert auf '
            . 'Cache-gestützten direkten Leistungswerten.'
            . PHP_EOL;

        echo 'Die Energie wird deshalb getrennt nach Fresh, Aging '
            . 'und Cache ausgewiesen.'
            . PHP_EOL;
    }

    echo PHP_EOL;

    echo "Interne Zeitlücken" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    if ($internalGaps === []) {
        echo 'Keine internen Zeitlücken erkannt.' . PHP_EOL;
    } else {
        echo 'Erkannte interne Lücken: '
            . count($internalGaps)
            . PHP_EOL;

        echo PHP_EOL;

        foreach ($internalGaps as $gap) {
            echo '- '
                . formatDatetime($gap['startDatetime'])
                . ' bis '
                . formatDatetime($gap['endDatetime'])
                . PHP_EOL;

            echo '  Abstand: '
                . formatDuration((int) $gap['gapSeconds'])
                . ' | fehlende Minuten-Slots: '
                . $gap['missingSlots']
                . PHP_EOL;
        }
    }

    echo PHP_EOL;

    echo "Randlücken des Tages" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo 'Hinweis: Randlücken sind nicht automatisch Fehler. '
        . 'Insbesondere Nachtzeiten sind erwartete Datenlücken.'
        . PHP_EOL;

    if ($boundaryGaps === []) {
        echo 'Der gewählte Tagesbereich ist vollständig abgedeckt.'
            . PHP_EOL;
    } else {
        echo PHP_EOL;

        foreach ($boundaryGaps as $gap) {
            printBoundaryGap($gap);
        }
    }

    echo PHP_EOL;

    printSummary(
        'PV1 Freshness',
        $pv1Freshness,
        [
            'fresh',
            'aging',
            'stale',
            'unknown',
        ]
    );

    printSummary(
        'PV2 Freshness',
        $pv2Freshness,
        [
            'fresh',
            'aging',
            'stale',
            'unknown',
        ]
    );

    printSummary(
        'Netz Freshness',
        $gridFreshness,
        [
            'fresh',
            'aging',
            'stale',
            'unknown',
        ]
    );

    printSummary(
        'Snapshot Freshness',
        $snapshotFreshness,
        [
            'fresh',
            'aging',
            'stale',
            'unknown',
        ]
    );

    printSummary(
        'PV1 Datenqualität',
        $pv1Quality,
        [
            'good',
            'limited',
            'poor',
            'unknown',
        ]
    );

    printSummary(
        'PV2 Datenqualität',
        $pv2Quality,
        [
            'good',
            'limited',
            'poor',
            'unknown',
        ]
    );

    printSummary(
        'Netz Datenqualität',
        $gridQuality,
        [
            'good',
            'limited',
            'poor',
            'unknown',
        ]
    );

    echo PHP_EOL;
    echo "Hinweise" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;
    echo '- Der Bericht liest ausschließlich vorhandene SQLite-Daten.'
        . PHP_EOL;
    echo '- Direkte EcoFlow-PV-Leistung ist die Grundlage der Berechnung.'
        . PHP_EOL;
    echo '- Spannung × Strom wird nicht als Ersatzleistung verwendet.'
        . PHP_EOL;
    echo '- Es werden keine Messwerte ergänzt oder interpoliert.'
        . PHP_EOL;
    echo '- Energie wird nur über exakt benachbarte '
        . '60-Sekunden-Intervalle integriert.'
        . PHP_EOL;
    echo '- Fresh-, Aging- und Cache-Energie werden getrennt ausgewiesen.'
        . PHP_EOL;
    echo '- Große Nacht- oder Offline-Lücken bleiben echte Datenlücken.'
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
        'Aufruf: php report.php YYYY-MM-DD'
        . PHP_EOL
    );

    exit(1);
}

function validateDate(string $date): void
{
    $timezone = new DateTimeZone(
        REPORT_TIMEZONE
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

function getDayTimestampRange(string $date): array
{
    $timezone = new DateTimeZone(
        REPORT_TIMEZONE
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

    $nextDay = $start->modify(
        '+1 day'
    );

    return [
        $start->getTimestamp(),
        $nextDay->getTimestamp() - 1,
    ];
}

function formatGermanDate(string $date): string
{
    $datetime = new DateTimeImmutable(
        $date,
        new DateTimeZone(REPORT_TIMEZONE)
    );

    return $datetime->format('d.m.Y');
}

function formatDatetime(?string $datetime): string
{
    if ($datetime === null) {
        return '-';
    }

    $date = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i:s',
        $datetime,
        new DateTimeZone(REPORT_TIMEZONE)
    );

    if ($date === false) {
        return $datetime;
    }

    return $date->format('d.m.Y H:i:s');
}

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

function calculatePercent(
    float $part,
    float $total
): ?float {
    if (abs($total) < 0.000001) {
        return null;
    }

    return ($part / $total) * 100;
}

function sumMissingSlots(array $gaps): int
{
    $total = 0;

    foreach ($gaps as $gap) {
        $total += (int) ($gap['missingSlots'] ?? 0);
    }

    return $total;
}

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

function printBoundaryGap(array $gap): void
{
    if ($gap['type'] === 'leading') {
        echo '- Tagesbeginn bis erster Messpunkt: '
            . formatDatetime($gap['startDatetime'])
            . ' bis '
            . formatDatetime($gap['endDatetime'])
            . PHP_EOL;
    } elseif ($gap['type'] === 'trailing') {
        echo '- Letzter Messpunkt bis Tagesende: '
            . formatDatetime($gap['startDatetime'])
            . ' bis '
            . formatDatetime($gap['endDatetime'])
            . PHP_EOL;
    } else {
        echo '- Keine Messpunkte im gesamten Tagesbereich: '
            . formatDatetime($gap['startDatetime'])
            . ' bis '
            . formatDatetime($gap['endDatetime'])
            . PHP_EOL;
    }

    echo '  Fehlende Minuten-Slots: '
        . $gap['missingSlots']
        . PHP_EOL;
}

function printSummary(
    string $title,
    array $summary,
    array $preferredOrder
): void {
    echo $title . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    $printedKeys = [];

    foreach ($preferredOrder as $key) {
        $count = $summary[$key] ?? 0;

        echo '- ' . $key . ': ' . $count . PHP_EOL;

        $printedKeys[$key] = true;
    }

    foreach ($summary as $key => $count) {
        if (isset($printedKeys[$key])) {
            continue;
        }

        echo '- ' . $key . ': ' . $count . PHP_EOL;
    }

    echo PHP_EOL;
}
