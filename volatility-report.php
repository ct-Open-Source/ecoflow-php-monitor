<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : volatility-report.php
|
| Rein lesende Volatilitätsanalyse direkter EcoFlow-Leistungswerte.
|
| Das Skript untersucht ausschließlich vorhandene SQLite-Messdaten.
| Es verändert weder Messwerte noch Energieintegration, MQTT, StateCache,
| Scheduler, Exporte, SQLite-Writer oder den systemd-Dienst.
|
| Analysiert werden nur exakt benachbarte 60-Sekunden-Intervalle.
| Größere oder kleinere Abstände werden nicht analysiert und bleiben
| Datenlücken beziehungsweise Zeitrasterabweichungen.
|
| Auffällige Leistungsänderungen werden sowohl je Messgröße als auch
| gruppiert nach eindeutigen Zeitfenstern ausgegeben. Die Volatilität bleibt
| rein diagnostisch und beeinflusst keine Energieintervalle.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

use EcoFlow\SqliteReader;

const VOLATILITY_REPORT_TIMEZONE = 'Europe/Berlin';

const EXPECTED_INTERVAL_SECONDS = 60;

const DEFAULT_MINIMUM_ABSOLUTE_CHANGE_WATTS = 100.0;

const DEFAULT_MINIMUM_RELATIVE_CHANGE_PERCENT = 30.0;

const DEFAULT_MAXIMUM_DETAIL_ROWS = 100;

const POWER_COMPARISON_EPSILON = 0.000001;

const METRICS = [
    'pv1Power' => [
        'label' => 'PV1',
    ],
    'pv2Power' => [
        'label' => 'PV2',
    ],
    'pvTotalPower' => [
        'label' => 'PV gesamt',
    ],
    'gridPower' => [
        'label' => 'Netz',
    ],
];

try {
    $date = $argv[1] ?? date('Y-m-d');

    $minimumAbsoluteChangeWatts = getPositiveFloatArgument(
        $argv,
        2,
        DEFAULT_MINIMUM_ABSOLUTE_CHANGE_WATTS,
        'Mindeständerung in Watt'
    );

    $minimumRelativeChangePercent = getPositiveFloatArgument(
        $argv,
        3,
        DEFAULT_MINIMUM_RELATIVE_CHANGE_PERCENT,
        'Mindeständerung in Prozent'
    );

    $maximumDetailRows = getPositiveIntArgument(
        $argv,
        4,
        DEFAULT_MAXIMUM_DETAIL_ROWS,
        'maximale Anzahl Detailzeilen'
    );

    validateDate($date);

    $reader = new SqliteReader(
        __DIR__ . '/database/ecoflow.sqlite'
    );

    $rows = $reader->getMeasurementsForDay($date);

    $result = analyzeVolatility(
        $rows,
        $minimumAbsoluteChangeWatts,
        $minimumRelativeChangePercent,
        $maximumDetailRows
    );

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo " EcoFlow Monitor - Volatilitätsanalyse" . PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo PHP_EOL;

    echo 'Datum: ' . formatGermanDate($date) . PHP_EOL;
    echo 'Datenbank: ' . $reader->getFilename() . PHP_EOL;
    echo PHP_EOL;

    echo "Diagnosegrenzen" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Analysiertes Zeitraster: exakt '
        . EXPECTED_INTERVAL_SECONDS
        . ' Sekunden'
        . PHP_EOL;

    echo 'Mindeständerung absolut: '
        . formatPower($minimumAbsoluteChangeWatts)
        . PHP_EOL;

    echo 'Mindeständerung relativ: '
        . formatPercent($minimumRelativeChangePercent)
        . PHP_EOL;

    echo 'Maximale Detailzeilen je Zeitfenster: '
        . $maximumDetailRows
        . PHP_EOL;

    echo PHP_EOL;

    echo "Intervalle" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Messpunkte: '
        . $result['measurementCount']
        . PHP_EOL;

    echo 'Mögliche Nachbarintervalle: '
        . $result['intervalCount']
        . PHP_EOL;

    echo 'Analysierte exakte 60-Sekunden-Intervalle: '
        . $result['eligibleIntervalCount']
        . PHP_EOL;

    echo 'Nicht analysierte Abstände ungleich 60 Sekunden: '
        . $result['nonExactIntervalCount']
        . PHP_EOL;

    echo PHP_EOL;

    echo "Zusammenfassung je Leistungswert" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    foreach (METRICS as $metric => $definition) {
        printMetricSummary(
            $definition['label'],
            $result['metrics'][$metric]
        );
    }

    echo "Zusammenfassung auffälliger Zeitfenster" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    echo 'Metrik-Ereignisse gesamt: '
        . $result['totalMetricEventCount']
        . PHP_EOL;

    echo 'Eindeutige auffällige Zeitfenster: '
        . $result['uniqueEventWindowCount']
        . PHP_EOL;

    echo 'Davon synchron PV1 und PV2: '
        . $result['synchronousPv1Pv2WindowCount']
        . PHP_EOL;

    echo 'Davon gleichzeitig PV gesamt und Netz: '
        . $result['synchronousPvTotalGridWindowCount']
        . PHP_EOL;

    echo PHP_EOL;

    echo "Auffällige Zeitfenster" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    printGroupedEventWindows(
        $result['eventWindows'],
        $result['suppressedEventWindowCount']
    );

    echo "Bewertung" . PHP_EOL;
    echo "------------------------------------------" . PHP_EOL;

    if ($result['uniqueEventWindowCount'] === 0) {
        echo 'Bei den gewählten Diagnosegrenzen wurden keine '
            . 'auffälligen Zeitfenster erkannt.'
            . PHP_EOL;
    } else {
        echo 'Eindeutige auffällige Zeitfenster: '
            . $result['uniqueEventWindowCount']
            . PHP_EOL;

        echo 'Metrik-Ereignisse gesamt: '
            . $result['totalMetricEventCount']
            . PHP_EOL;

        echo 'Ein einzelnes Zeitfenster kann mehrere Metrik-Ereignisse '
            . 'enthalten, etwa gleichzeitig PV gesamt und Netz.'
            . PHP_EOL;

        echo 'Die Ausgabe ist rein diagnostisch. Sie verändert keine '
            . 'Energieintervalle und schließt keine Energie aus.'
            . PHP_EOL;
    }

    if ($result['nonExactIntervalCount'] > 0) {
        echo 'Nicht exakt 60 Sekunden lange Abstände wurden nicht '
            . 'für die Volatilitätsanalyse verwendet.'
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

    echo '- Direkte EcoFlow-Leistungswerte bleiben Primärwerte.'
        . PHP_EOL;

    echo '- Spannung × Strom wird nicht als Ersatzleistung verwendet.'
        . PHP_EOL;

    echo '- Volatilität ist ausschließlich diagnostisch.'
        . PHP_EOL;

    echo '- Volatilität verändert weder Energieintegration noch '
        . 'Energieintervalle.'
        . PHP_EOL;

    echo '- Datenlücken werden nicht interpoliert oder aufgefüllt.'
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
        'Aufruf: php volatility-report.php YYYY-MM-DD '
        . '[Mindeständerung-W] [Mindeständerung-%] [Max-Detailzeilen]'
        . PHP_EOL
    );

    exit(1);
}

/**
 * Analysiert direkte Leistungsänderungen zwischen exakt benachbarten
 * 60-Sekunden-Messpunkten.
 */
function analyzeVolatility(
    array $rows,
    float $minimumAbsoluteChangeWatts,
    float $minimumRelativeChangePercent,
    int $maximumDetailRows
): array {
    $result = [
        'measurementCount' => count($rows),
        'intervalCount' => 0,
        'eligibleIntervalCount' => 0,
        'nonExactIntervalCount' => 0,
        'metrics' => createMetricResults(),

        'totalMetricEventCount' => 0,
        'uniqueEventWindowCount' => 0,
        'synchronousPv1Pv2WindowCount' => 0,
        'synchronousPvTotalGridWindowCount' => 0,

        'eventWindows' => [],
        'suppressedEventWindowCount' => 0,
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

        $result['intervalCount']++;

        if ($intervalSeconds !== EXPECTED_INTERVAL_SECONDS) {
            $result['nonExactIntervalCount']++;

            $previousRow = $currentRow;

            continue;
        }

        $result['eligibleIntervalCount']++;

        $windowEvents = [];

        foreach (METRICS as $metric => $definition) {
            $event = analyzeMetricInterval(
                $result['metrics'][$metric],
                $metric,
                $definition['label'],
                $previousRow,
                $currentRow,
                $previousTimestamp,
                $currentTimestamp,
                $minimumAbsoluteChangeWatts,
                $minimumRelativeChangePercent
            );

            if ($event !== null) {
                $windowEvents[$metric] = $event;

                $result['totalMetricEventCount']++;
            }
        }

        if ($windowEvents !== []) {
            registerEventWindow(
                $result,
                $previousRow,
                $currentRow,
                $previousTimestamp,
                $currentTimestamp,
                $windowEvents,
                $maximumDetailRows
            );
        }

        $previousRow = $currentRow;
    }

    return $result;
}

/**
 * Erzeugt die Ergebnisstruktur für alle analysierten Leistungswerte.
 */
function createMetricResults(): array
{
    $metrics = [];

    foreach (METRICS as $metric => $definition) {
        $metrics[$metric] = [
            'label' => $definition['label'],
            'analyzedIntervalCount' => 0,
            'missingPowerIntervalCount' => 0,
            'eventCount' => 0,
            'maximumAbsoluteChangeWatts' => 0.0,
            'maximumRelativeChangePercent' => null,
        ];
    }

    return $metrics;
}

/**
 * Prüft einen direkten Leistungswert innerhalb eines zulässigen
 * 60-Sekunden-Intervalls.
 *
 * Gibt bei einer Grenzüberschreitung ein Ereignis zurück, sonst null.
 */
function analyzeMetricInterval(
    array &$metricResult,
    string $metric,
    string $label,
    array $previousRow,
    array $currentRow,
    int $previousTimestamp,
    int $currentTimestamp,
    float $minimumAbsoluteChangeWatts,
    float $minimumRelativeChangePercent
): ?array {
    $previousPower = getNullableFloat(
        $previousRow,
        $metric
    );

    $currentPower = getNullableFloat(
        $currentRow,
        $metric
    );

    if ($previousPower === null || $currentPower === null) {
        $metricResult['missingPowerIntervalCount']++;

        return null;
    }

    $metricResult['analyzedIntervalCount']++;

    $signedChangeWatts = $currentPower - $previousPower;

    $absoluteChangeWatts = abs($signedChangeWatts);

    $relativeChangePercent = calculateRelativeChangePercent(
        $previousPower,
        $currentPower,
        $absoluteChangeWatts
    );

    if (
        $absoluteChangeWatts
        > $metricResult['maximumAbsoluteChangeWatts']
    ) {
        $metricResult['maximumAbsoluteChangeWatts'] =
            $absoluteChangeWatts;
    }

    if (
        $relativeChangePercent !== null
        && (
            $metricResult['maximumRelativeChangePercent'] === null
            || $relativeChangePercent
                > $metricResult['maximumRelativeChangePercent']
        )
    ) {
        $metricResult['maximumRelativeChangePercent'] =
            $relativeChangePercent;
    }

    if (
        !isVolatilityEvent(
            $absoluteChangeWatts,
            $relativeChangePercent,
            $minimumAbsoluteChangeWatts,
            $minimumRelativeChangePercent
        )
    ) {
        return null;
    }

    $metricResult['eventCount']++;

    return [
        'metric' => $metric,
        'label' => $label,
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
        'previousPower' => $previousPower,
        'currentPower' => $currentPower,
        'signedChangeWatts' => $signedChangeWatts,
        'absoluteChangeWatts' => $absoluteChangeWatts,
        'relativeChangePercent' => $relativeChangePercent,
    ];
}

/**
 * Registriert ein eindeutiges auffälliges Zeitfenster.
 */
function registerEventWindow(
    array &$result,
    array $previousRow,
    array $currentRow,
    int $previousTimestamp,
    int $currentTimestamp,
    array $windowEvents,
    int $maximumDetailRows
): void {
    $result['uniqueEventWindowCount']++;

    $hasPv1Event = isset($windowEvents['pv1Power']);
    $hasPv2Event = isset($windowEvents['pv2Power']);

    $hasPvTotalEvent = isset($windowEvents['pvTotalPower']);
    $hasGridEvent = isset($windowEvents['gridPower']);

    if ($hasPv1Event && $hasPv2Event) {
        $result['synchronousPv1Pv2WindowCount']++;
    }

    if ($hasPvTotalEvent && $hasGridEvent) {
        $result['synchronousPvTotalGridWindowCount']++;
    }

    if (count($result['eventWindows']) >= $maximumDetailRows) {
        $result['suppressedEventWindowCount']++;

        return;
    }

    $result['eventWindows'][] = [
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
        'events' => $windowEvents,
    ];
}

/**
 * Prüft, ob eine Leistungsänderung beide Diagnosegrenzen erreicht.
 *
 * Die absolute und die relative Grenze müssen beide erfüllt sein.
 * Dadurch führen kleine Änderungen bei sehr niedriger Leistung nicht
 * allein wegen eines hohen Prozentwertes zu einer Auffälligkeit.
 */
function isVolatilityEvent(
    float $absoluteChangeWatts,
    ?float $relativeChangePercent,
    float $minimumAbsoluteChangeWatts,
    float $minimumRelativeChangePercent
): bool {
    if ($absoluteChangeWatts < $minimumAbsoluteChangeWatts) {
        return false;
    }

    if ($relativeChangePercent === null) {
        return false;
    }

    return $relativeChangePercent
        >= $minimumRelativeChangePercent;
}

/**
 * Berechnet die relative Leistungsänderung bezogen auf den größeren Betrag
 * der beiden direkten Leistungswerte.
 *
 * Bei 0 W zu 0 W ist kein relativer Vergleich definiert. Die absolute
 * Änderung beträgt in diesem Fall ebenfalls 0 W und kann kein Ereignis
 * auslösen.
 */
function calculateRelativeChangePercent(
    float $previousPower,
    float $currentPower,
    float $absoluteChangeWatts
): ?float {
    $referencePower = max(
        abs($previousPower),
        abs($currentPower)
    );

    if ($referencePower < POWER_COMPARISON_EPSILON) {
        return null;
    }

    return ($absoluteChangeWatts / $referencePower) * 100;
}

/**
 * Gibt die Kurzstatistik eines Leistungswerts aus.
 */
function printMetricSummary(
    string $title,
    array $result
): void {
    echo $title . PHP_EOL;

    echo '- Analysierte Intervalle: '
        . $result['analyzedIntervalCount']
        . PHP_EOL;

    echo '- Nicht analysiert wegen fehlender Leistung: '
        . $result['missingPowerIntervalCount']
        . PHP_EOL;

    echo '- Auffällige Metrik-Ereignisse: '
        . $result['eventCount']
        . PHP_EOL;

    echo '- Größte absolute Änderung: '
        . formatPower($result['maximumAbsoluteChangeWatts'])
        . PHP_EOL;

    echo '- Größte relative Änderung: '
        . formatNullablePercent(
            $result['maximumRelativeChangePercent']
        )
        . PHP_EOL;

    echo PHP_EOL;
}

/**
 * Gibt gruppierte auffällige Zeitfenster aus.
 */
function printGroupedEventWindows(
    array $eventWindows,
    int $suppressedEventWindowCount
): void {
    if ($eventWindows === []) {
        echo 'Keine auffälligen Zeitfenster bei den gewählten Grenzen.'
            . PHP_EOL;
        echo PHP_EOL;

        return;
    }

    echo 'Ausgegebene Zeitfenster: '
        . count($eventWindows)
        . PHP_EOL;
    echo PHP_EOL;

    foreach ($eventWindows as $window) {
        echo '- '
            . formatDatetime($window['previousDatetime'])
            . ' bis '
            . formatDatetime($window['currentDatetime'])
            . PHP_EOL;

        foreach (METRICS as $metric => $definition) {
            if (!isset($window['events'][$metric])) {
                continue;
            }

            $event = $window['events'][$metric];

            echo '  '
                . $event['label']
                . ': '
                . formatPower($event['previousPower'])
                . ' -> '
                . formatPower($event['currentPower'])
                . ' | Änderung: '
                . formatSignedPower($event['signedChangeWatts'])
                . ' | absolut: '
                . formatPower($event['absoluteChangeWatts'])
                . ' | relativ: '
                . formatNullablePercent(
                    $event['relativeChangePercent']
                )
                . PHP_EOL;
        }
    }

    if ($suppressedEventWindowCount > 0) {
        echo PHP_EOL;

        echo 'Weitere nicht ausgegebene auffällige Zeitfenster: '
            . $suppressedEventWindowCount
            . PHP_EOL;
    }

    echo PHP_EOL;
}

/**
 * Liefert einen validen Timestamp.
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
 * Liest einen positiven Float-Parameter oder verwendet den Standardwert.
 */
function getPositiveFloatArgument(
    array $arguments,
    int $index,
    float $default,
    string $label
): float {
    if (!isset($arguments[$index])) {
        return $default;
    }

    $value = $arguments[$index];

    if (!is_numeric($value) || (float) $value <= 0) {
        throw new RuntimeException(
            sprintf(
                '%s muss größer als null sein.',
                $label
            )
        );
    }

    return (float) $value;
}

/**
 * Liest einen positiven Integer-Parameter oder verwendet den Standardwert.
 */
function getPositiveIntArgument(
    array $arguments,
    int $index,
    int $default,
    string $label
): int {
    if (!isset($arguments[$index])) {
        return $default;
    }

    $value = $arguments[$index];

    if (
        !is_numeric($value)
        || (int) $value <= 0
        || (string) (int) $value !== (string) $value
    ) {
        throw new RuntimeException(
            sprintf(
                '%s muss eine positive ganze Zahl sein.',
                $label
            )
        );
    }

    return (int) $value;
}

/**
 * Prüft ein Datum im Format YYYY-MM-DD.
 */
function validateDate(string $date): void
{
    $timezone = new DateTimeZone(
        VOLATILITY_REPORT_TIMEZONE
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
        new DateTimeZone(VOLATILITY_REPORT_TIMEZONE)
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
        new DateTimeZone(VOLATILITY_REPORT_TIMEZONE)
    );

    if ($date === false) {
        return $datetime;
    }

    return $date->format('d.m.Y H:i:s');
}

/**
 * Formatiert eine Leistung.
 */
function formatPower(float $power): string
{
    return number_format(
        $power,
        1,
        ',',
        '.'
    ) . ' W';
}

/**
 * Formatiert eine vorzeichenbehaftete Leistungsänderung.
 */
function formatSignedPower(float $power): string
{
    $prefix = $power > 0 ? '+' : '';

    return $prefix . formatPower($power);
}

/**
 * Formatiert einen Prozentwert.
 */
function formatPercent(float $percent): string
{
    return number_format(
        $percent,
        1,
        ',',
        '.'
    ) . ' %';
}

/**
 * Formatiert einen optionalen Prozentwert.
 */
function formatNullablePercent(?float $percent): string
{
    if ($percent === null) {
        return '-';
    }

    return formatPercent($percent);
}
