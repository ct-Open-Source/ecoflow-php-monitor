<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : app-reference-report.php
|
| Rein lesender Vergleich von App-Referenzwerten und SQLite-Tagesenergie.
|
| App-Referenzwerte werden aus config/app-references.php geladen und ohne
| Toleranz, Rundungsbereich oder Korrekturfaktor mit der lokalen
| Energieintegration verglichen.
|
| Dieses Skript verändert keine Messwerte, keine Energieintegration, MQTT,
| StateCache, Scheduler, Exporte, SQLite-Writer oder den systemd-Dienst.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\AppReferenceValue;
use EcoFlow\EnergyCalculator;
use EcoFlow\EnergyIntegrationPolicy;
use EcoFlow\SqliteReader;

const APP_REFERENCE_REPORT_TIMEZONE = 'Europe/Berlin';

try {
    $requestedDate = $argv[1] ?? null;

    if ($requestedDate !== null) {
        validateDate($requestedDate);
    }

    $appReferences = loadAppReferences();

    $referenceDates = getReferenceDates(
        $appReferences,
        $requestedDate
    );

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    $energyCalculator = new EnergyCalculator(
        new EnergyIntegrationPolicy()
    );

    $results = [];

    foreach ($referenceDates as $date) {
        $rows = $reader->getMeasurementsForDay($date);

        $overview = $reader->getDayOverview($date);

        $energy = $energyCalculator->calculate($rows);

        $appReferenceKwh = $appReferences[$date];

        $appReferenceMilliwattHours =
            AppReferenceValue::parseKwhToMilliwattHours(
                $appReferenceKwh
            );

        $sqliteEnergyMilliwattHours =
            AppReferenceValue::convertWhToMilliwattHours(
                (float) $energy['integratableEnergyWh']
            );

        $differenceMilliwattHours =
            AppReferenceValue::calculateDifferenceMilliwattHours(
                $sqliteEnergyMilliwattHours,
                $appReferenceMilliwattHours
            );

        $results[] = [
            'date' => $date,

            'appReferenceKwh' => $appReferenceKwh,

            'appReferenceMilliwattHours' =>
                $appReferenceMilliwattHours,

            'sqliteEnergyMilliwattHours' =>
                $sqliteEnergyMilliwattHours,

            'differenceMilliwattHours' =>
                $differenceMilliwattHours,

            'exactMatch' => AppReferenceValue::isExactMatch(
                $sqliteEnergyMilliwattHours,
                $appReferenceMilliwattHours
            ),

            'measurementCount' => (int) $overview['measurementCount'],

            'integratableIntervalCount' =>
                (int) $energy['integratableIntervalCount'],

            'excludedIntervalCount' =>
                (int) $energy['excludedIntervalCount'],

            'excludedSeconds' =>
                (int) $energy['excludedSeconds'],

            'excludedByReason' => $energy['excludedByReason'],
        ];
    }

    printReport(
        $reader,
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
        'Aufruf: php app-reference-report.php [YYYY-MM-DD]'
        . PHP_EOL
    );

    exit(1);
}

/**
 * Lädt und prüft die nicht vertraulichen App-Referenzwerte.
 */
function loadAppReferences(): array
{
    $filename = __DIR__ . '/config/app-references.php';

    if (!is_file($filename)) {
        throw new RuntimeException(
            sprintf(
                'Die App-Referenzdatei wurde nicht gefunden: %s',
                $filename
            )
        );
    }

    $appReferences = require $filename;

    if (!is_array($appReferences)) {
        throw new RuntimeException(
            'Die App-Referenzdatei muss ein Array zurückgeben.'
        );
    }

    foreach ($appReferences as $date => $value) {
        if (!is_string($date) || !is_string($value)) {
            throw new RuntimeException(
                'Jeder App-Referenzwert muss aus Datum und Dezimalzeichenkette bestehen.'
            );
        }

        validateDate($date);

        /*
         * Prüft zugleich das Zahlenformat und die exakte Umrechenbarkeit.
         */
        AppReferenceValue::parseKwhToMilliwattHours(
            $value
        );
    }

    return $appReferences;
}

/**
 * Liefert entweder alle hinterlegten Referenztage oder genau einen
 * angeforderten Referenztag.
 */
function getReferenceDates(
    array $appReferences,
    ?string $requestedDate
): array {
    $dates = array_keys($appReferences);

    sort($dates);

    if ($requestedDate === null) {
        return $dates;
    }

    if (!isset($appReferences[$requestedDate])) {
        throw new RuntimeException(
            sprintf(
                'Für den %s ist kein App-Referenzwert hinterlegt.',
                formatGermanDate($requestedDate)
            )
        );
    }

    return [
        $requestedDate,
    ];
}

/**
 * Erzeugt die vollständige Konsolenausgabe.
 */
function printReport(
    SqliteReader $reader,
    array $results
): void {
    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow Monitor - App-Referenzvergleich" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;

    echo 'Referenzdatei: config/app-references.php'
        . PHP_EOL;

    echo 'Vergleichsregel: exakt, ohne Toleranz '
        . 'und ohne Korrekturfaktor.'
        . PHP_EOL;

    echo PHP_EOL;

    echo "Tagesvergleich" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    foreach ($results as $result) {
        printDayResult($result);
    }

    printTotalSummary($results);

    echo "Hinweise" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo '- Dieses Skript liest ausschließlich vorhandene '
        . 'SQLite-Messdaten.'
        . PHP_EOL;

    echo '- Die SQLite-Verbindung verwendet PRAGMA query_only = ON.'
        . PHP_EOL;

    echo '- App-Referenzwerte werden aus config/app-references.php '
        . 'geladen.'
        . PHP_EOL;

    echo '- App-Referenzwerte werden exakt und ohne Toleranz verglichen.'
        . PHP_EOL;

    echo '- Direkte EcoFlow-PV-Leistung bleibt die Grundlage der '
        . 'lokalen Energieintegration.'
        . PHP_EOL;

    echo '- Spannung × Strom wird nicht als Ersatzleistung verwendet.'
        . PHP_EOL;

    echo '- Datenlücken werden nicht interpoliert oder aufgefüllt.'
        . PHP_EOL;

    echo '- Der Vergleich verändert keine Energieintegration und keine '
        . 'gespeicherten Messwerte.'
        . PHP_EOL;

    echo PHP_EOL;
}

/**
 * Gibt das Ergebnis eines einzelnen Referenztags aus.
 */
function printDayResult(array $result): void
{
    echo formatGermanDate($result['date']) . PHP_EOL;

    echo '- App-Referenz: '
        . formatReferenceKwh($result['appReferenceKwh'])
        . PHP_EOL;

    echo '- SQLite integriert: '
        . formatMilliwattHoursAsKwh(
            $result['sqliteEnergyMilliwattHours']
        )
        . PHP_EOL;

    echo '- SQLite minus App: '
        . formatSignedMilliwattHoursAsWh(
            $result['differenceMilliwattHours']
        )
        . PHP_EOL;

    echo '- Exakte Übereinstimmung: '
        . ($result['exactMatch'] ? 'ja' : 'nein')
        . PHP_EOL;

    echo '- Messpunkte: '
        . $result['measurementCount']
        . ' | integrierbare Intervalle: '
        . $result['integratableIntervalCount']
        . ' | ausgeschlossene Intervalle: '
        . $result['excludedIntervalCount']
        . PHP_EOL;

    if ($result['excludedIntervalCount'] > 0) {
        echo '  Ausgeschlossene Zeit: '
            . formatDuration($result['excludedSeconds'])
            . PHP_EOL;

        foreach ($result['excludedByReason'] as $reason => $count) {
            echo '  - '
                . formatEnergyExclusionReason($reason)
                . ': '
                . $count
                . PHP_EOL;
        }
    }

    echo PHP_EOL;
}

/**
 * Gibt die aggregierte Summe aller verglichenen Referenztage aus.
 */
function printTotalSummary(array $results): void
{
    $appReferenceMilliwattHours = 0;
    $sqliteEnergyMilliwattHours = 0;
    $exactMatchCount = 0;

    foreach ($results as $result) {
        $appReferenceMilliwattHours +=
            $result['appReferenceMilliwattHours'];

        $sqliteEnergyMilliwattHours +=
            $result['sqliteEnergyMilliwattHours'];

        if ($result['exactMatch']) {
            $exactMatchCount++;
        }
    }

    $differenceMilliwattHours =
        AppReferenceValue::calculateDifferenceMilliwattHours(
            $sqliteEnergyMilliwattHours,
            $appReferenceMilliwattHours
        );

    echo "Gesamtsumme der verglichenen Tage" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Verglichene Tage: '
        . count($results)
        . PHP_EOL;

    echo 'Exakte Tagesübereinstimmungen: '
        . $exactMatchCount
        . PHP_EOL;

    echo 'App-Referenzen gesamt: '
        . formatMilliwattHoursAsKwh(
            $appReferenceMilliwattHours
        )
        . PHP_EOL;

    echo 'SQLite integriert gesamt: '
        . formatMilliwattHoursAsKwh(
            $sqliteEnergyMilliwattHours
        )
        . PHP_EOL;

    echo 'SQLite minus App gesamt: '
        . formatSignedMilliwattHoursAsWh(
            $differenceMilliwattHours
        )
        . PHP_EOL;

    echo PHP_EOL;
}

/**
 * Prüft ein Datum im Format YYYY-MM-DD.
 */
function validateDate(string $date): void
{
    $timezone = new DateTimeZone(
        APP_REFERENCE_REPORT_TIMEZONE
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
 * Formatiert ein ISO-Datum deutsch.
 */
function formatGermanDate(string $date): string
{
    $datetime = new DateTimeImmutable(
        $date,
        new DateTimeZone(
            APP_REFERENCE_REPORT_TIMEZONE
        )
    );

    return $datetime->format('d.m.Y');
}

/**
 * Formatiert den hinterlegten App-Wert in deutscher Dezimalschreibweise.
 */
function formatReferenceKwh(string $kwh): string
{
    return str_replace(
        '.',
        ',',
        $kwh
    ) . ' kWh';
}

/**
 * Formatiert Milliwattstunden als kWh mit drei Nachkommastellen.
 */
function formatMilliwattHoursAsKwh(
    int $milliwattHours
): string {
    return number_format(
        $milliwattHours
        / AppReferenceValue::MILLIWATT_HOURS_PER_KILOWATT_HOUR,
        3,
        ',',
        '.'
    ) . ' kWh';
}

/**
 * Formatiert eine vorzeichenbehaftete Differenz als Wh.
 */
function formatSignedMilliwattHoursAsWh(
    int $milliwattHours
): string {
    $prefix = $milliwattHours > 0 ? '+' : '';

    return $prefix
        . number_format(
            $milliwattHours
            / AppReferenceValue::MILLIWATT_HOURS_PER_WATT_HOUR,
            3,
            ',',
            '.'
        )
        . ' Wh';
}

/**
 * Formatiert eine Dauer.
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
 * Übersetzt einen Ausschlussgrund der Energieintegration.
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
