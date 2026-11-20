<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : tests/run-tests.php
|
| Unabhängiger lokaler Test-Runner.
|
| Die Tests verwenden keine SQLite-Datenbank, keine MQTT-Verbindung und
| keinen produktiven Logger. Es werden keine Messwerte geschrieben und
| keine systemd-Dienste verändert.
|
*/

declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/../vendor/autoload.php';

use EcoFlow\AppReferenceValue;
use EcoFlow\EnergyCalculator;
use EcoFlow\EnergyIntegrationPolicy;

$tests = [
    'EnergyIntegrationPolicy: exakt 60 Sekunden mit frischen Werten'
        => 'testFreshIntervalIsIntegratable',
    'EnergyIntegrationPolicy: Alter 21 Sekunden ist aging'
        => 'testAgingIntervalIsIntegratable',
    'EnergyIntegrationPolicy: Alter 61 Sekunden ist Cache'
        => 'testCachedIntervalIsIntegratable',
    'EnergyIntegrationPolicy: Alter 1.200 Sekunden ist zulässig'
        => 'testMaximumPowerAgeIsIntegratable',
    'EnergyIntegrationPolicy: 59 Sekunden werden ausgeschlossen'
        => 'testShortIntervalIsExcluded',
    'EnergyIntegrationPolicy: 61 Sekunden werden ausgeschlossen'
        => 'testLongIntervalIsExcluded',
    'EnergyIntegrationPolicy: ungültige Zeitreihenfolge wird ausgeschlossen'
        => 'testInvalidTimestampOrderIsExcluded',
    'EnergyIntegrationPolicy: vorherige Leistung fehlt'
        => 'testMissingPreviousPowerIsExcluded',
    'EnergyIntegrationPolicy: aktuelle Leistung fehlt'
        => 'testMissingCurrentPowerIsExcluded',
    'EnergyIntegrationPolicy: vorheriges Leistungsalter fehlt'
        => 'testUnknownPreviousPowerAgeIsExcluded',
    'EnergyIntegrationPolicy: aktuelles Leistungsalter fehlt'
        => 'testUnknownCurrentPowerAgeIsExcluded',
    'EnergyIntegrationPolicy: vorherige Leistung ist zu alt'
        => 'testPreviousPowerTooOldIsExcluded',
    'EnergyIntegrationPolicy: aktuelle Leistung ist zu alt'
        => 'testCurrentPowerTooOldIsExcluded',
    'EnergyIntegrationPolicy: abweichende Intervallkonfiguration wird abgelehnt'
        => 'testDifferentMaximumIntervalIsRejected',

    'EnergyCalculator: leere Messreihe liefert Nullauswertung'
        => 'testCalculatorEmptyMeasurementList',
    'EnergyCalculator: einzelner Messpunkt liefert Nullauswertung'
        => 'testCalculatorSingleMeasurement',
    'EnergyCalculator: Trapezregel sowie Fresh, Aging und Cache'
        => 'testCalculatorFreshAgingCacheTrapezoidIntegration',
    'EnergyCalculator: 59-Sekunden-Intervall erzeugt keine Energie'
        => 'testCalculatorShortIntervalIsExcludedWithoutEnergy',
    'EnergyCalculator: Datenlücke erzeugt keine Energie'
        => 'testCalculatorLongGapIsExcludedWithoutEnergy',
    'EnergyCalculator: zu altes Leistungsalter erzeugt keine Energie'
        => 'testCalculatorTooOldPowerIsExcludedWithoutEnergy',
    'EnergyCalculator: ungültige Zeitreihenfolge zählt keine Ausschlusszeit'
        => 'testCalculatorInvalidTimestampOrderHasZeroExcludedSeconds',
    'EnergyCalculator: gerundete Energie wird auf 0,001 Wh ausgegeben'
        => 'testCalculatorRoundsEnergyToThreeDecimalPlaces',
    'EnergyCalculator: nachlaufend fortgeschriebene Werte am Ende erzeugen keine Energie'
        => 'testCalculatorTrailingCarryOverAtEndIsExcluded',
    'EnergyCalculator: später bestätigte Fortschreibung wird integriert'
        => 'testCalculatorConfirmedCarryOverIsIntegrated',
    'EnergyCalculator: nachlaufende Fortschreibung vor einer Lücke wird ausgeschlossen'
        => 'testCalculatorTrailingCarryOverBeforeGapIsExcluded',

    'AppReferenceValue: 3,1 kWh wird exakt verarbeitet'
        => 'testAppReferenceCommaValue',
    'AppReferenceValue: 3,10 kWh wird exakt verarbeitet'
        => 'testAppReferenceTwoDecimalValue',
    'AppReferenceValue: sechs Nachkommastellen werden exakt verarbeitet'
        => 'testAppReferenceSixDecimalPlaces',
    'AppReferenceValue: ungültige App-Werte werden abgelehnt'
        => 'testInvalidAppReferenceValueIsRejected',
    'AppReferenceValue: Wh werden in Milliwattstunden umgerechnet'
        => 'testWhConversion',
    'AppReferenceValue: negative Differenz ohne Toleranz'
        => 'testNegativeDifference',
    'AppReferenceValue: positive Differenz ohne Toleranz'
        => 'testPositiveDifference',
    'AppReferenceValue: exakte Gleichheit ohne Toleranz'
        => 'testExactMatch',
    'AppReferenceValue: kleinste Abweichung ist keine exakte Gleichheit'
        => 'testSmallDifferenceIsNotExactMatch',
];

$passed = 0;
$failed = 0;

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo " EcoFlow PHP Monitor - Lokale Tests" . PHP_EOL;
echo "==========================================" . PHP_EOL;
echo PHP_EOL;

foreach ($tests as $description => $function) {
    try {
        $function();

        echo '[OK]   ' . $description . PHP_EOL;

        $passed++;
    } catch (\Throwable $exception) {
        echo '[FAIL] ' . $description . PHP_EOL;
        echo '       '
            . $exception::class
            . ': '
            . $exception->getMessage()
            . PHP_EOL;

        $failed++;
    }
}

echo PHP_EOL;
echo "Ergebnis" . PHP_EOL;
echo "------------------------------------------" . PHP_EOL;
echo 'Bestanden: ' . $passed . PHP_EOL;
echo 'Fehlgeschlagen: ' . $failed . PHP_EOL;
echo 'Gesamt: ' . count($tests) . PHP_EOL;
echo PHP_EOL;

if ($failed > 0) {
    exit(1);
}

echo 'Alle lokalen Tests wurden erfolgreich bestanden.'
    . PHP_EOL;
echo PHP_EOL;

exit(0);

/**
 * Prüft ein reguläres Fresh-Intervall.
 */
function testFreshIntervalIsIntegratable(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1060, 110.0, 20, 20)
    );

    assertSameValue(true, $result['integratable']);
    assertSameValue('fresh_direct_power', $result['reason']);
    assertSameValue(60, $result['intervalSeconds']);
}

/**
 * Prüft die Aging-Kategorie.
 */
function testAgingIntervalIsIntegratable(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1060, 110.0, 21, 21)
    );

    assertSameValue(true, $result['integratable']);
    assertSameValue('aging_direct_power', $result['reason']);
}

/**
 * Prüft die Cache-Kategorie.
 */
function testCachedIntervalIsIntegratable(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 61, 61),
        createMeasurementRow(1060, 110.0, 120, 120)
    );

    assertSameValue(true, $result['integratable']);
    assertSameValue('cached_direct_power', $result['reason']);
}

/**
 * Prüft die zulässige Altersgrenze von exakt 1.200 Sekunden.
 */
function testMaximumPowerAgeIsIntegratable(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 1200, 1200),
        createMeasurementRow(1060, 110.0, 1200, 1200)
    );

    assertSameValue(true, $result['integratable']);
    assertSameValue('cached_direct_power', $result['reason']);
}

/**
 * Prüft den Ausschluss eines 59-Sekunden-Intervalls.
 */
function testShortIntervalIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1059, 110.0, 20, 20)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue('interval_not_exactly_expected', $result['reason']);
}

/**
 * Prüft den Ausschluss eines 61-Sekunden-Intervalls.
 */
function testLongIntervalIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1061, 110.0, 20, 20)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue('interval_not_exactly_expected', $result['reason']);
}

/**
 * Prüft den Ausschluss eines rückläufigen oder gleichen Timestamps.
 */
function testInvalidTimestampOrderIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1000, 110.0, 20, 20)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue('invalid_timestamp_order', $result['reason']);
}

/**
 * Prüft den Ausschluss bei fehlender vorheriger PV-Gesamtleistung.
 */
function testMissingPreviousPowerIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $previousRow = createMeasurementRow(
        1000,
        100.0,
        20,
        20
    );

    unset($previousRow['pvTotalPower']);

    $result = $policy->evaluate(
        $previousRow,
        createMeasurementRow(1060, 110.0, 20, 20)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue(
        'missing_previous_direct_power',
        $result['reason']
    );
}

/**
 * Prüft den Ausschluss bei fehlender aktueller PV-Gesamtleistung.
 */
function testMissingCurrentPowerIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $currentRow = createMeasurementRow(
        1060,
        110.0,
        20,
        20
    );

    unset($currentRow['pvTotalPower']);

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        $currentRow
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue(
        'missing_current_direct_power',
        $result['reason']
    );
}

/**
 * Prüft den Ausschluss bei unbekanntem vorherigem Leistungsalter.
 */
function testUnknownPreviousPowerAgeIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $previousRow = createMeasurementRow(
        1000,
        100.0,
        20,
        20
    );

    unset($previousRow['pv1PowerAgeSeconds']);

    $result = $policy->evaluate(
        $previousRow,
        createMeasurementRow(1060, 110.0, 20, 20)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue(
        'unknown_previous_power_age',
        $result['reason']
    );
}

/**
 * Prüft den Ausschluss bei unbekanntem aktuellem Leistungsalter.
 */
function testUnknownCurrentPowerAgeIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $currentRow = createMeasurementRow(
        1060,
        110.0,
        20,
        20
    );

    unset($currentRow['pv2PowerAgeSeconds']);

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        $currentRow
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue(
        'unknown_current_power_age',
        $result['reason']
    );
}

/**
 * Prüft den Ausschluss bei einer vorherigen Leistung älter als 1.200 Sekunden.
 */
function testPreviousPowerTooOldIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 1201, 1201),
        createMeasurementRow(1060, 110.0, 20, 20)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue('previous_power_too_old', $result['reason']);
}

/**
 * Prüft den Ausschluss bei einer aktuellen Leistung älter als 1.200 Sekunden.
 */
function testCurrentPowerTooOldIsExcluded(): void
{
    $policy = new EnergyIntegrationPolicy();

    $result = $policy->evaluate(
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1060, 110.0, 1201, 1201)
    );

    assertSameValue(false, $result['integratable']);
    assertSameValue('current_power_too_old', $result['reason']);
}

/**
 * Prüft die Konfigurationssperre gegen ein abweichendes Maximalintervall.
 */
function testDifferentMaximumIntervalIsRejected(): void
{
    assertThrows(
        static function (): void {
            new EnergyIntegrationPolicy(
                60,
                120,
                1200
            );
        },
        \InvalidArgumentException::class
    );
}

/**
 * Prüft die leere Energieauswertung.
 */
function testCalculatorEmptyMeasurementList(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([]);

    assertSameValue(0, $result['measurementCount']);
    assertSameValue(0, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(0, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(0, $result['integratedSeconds']);
    assertSameValue([], $result['excludedByReason']);
}

/**
 * Prüft die Energieauswertung mit nur einem Messpunkt.
 */
function testCalculatorSingleMeasurement(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 20, 20),
    ]);

    assertSameValue(1, $result['measurementCount']);
    assertSameValue(0, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(0, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(0, $result['integratedSeconds']);
    assertSameValue([], $result['excludedByReason']);
}

/**
 * Prüft Trapezregel, Energieklassen, Summen und integrierte Zeit.
 *
 * Intervall 1:
 * 60 W -> 60 W, Fresh, Energie: 1,000 Wh.
 *
 * Intervall 2:
 * 60 W -> 120 W, Aging, Energie: 1,500 Wh.
 *
 * Intervall 3:
 * 120 W -> 180 W, Cache, Energie: 2,500 Wh.
 *
 * Gesamte Energie: 5,000 Wh.
 */
function testCalculatorFreshAgingCacheTrapezoidIntegration(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 60.0, 20, 20),
        createMeasurementRow(1060, 60.0, 20, 20),
        createMeasurementRow(1120, 120.0, 21, 21),
        // Modul 1 ist 61 s alt (Cache-Kategorie), Modul 2 meldet neu:
        // Der Wechselrichter sendet also noch, der Wert ist bestätigt.
        createMeasurementRow(1180, 180.0, 61, 10),
    ]);

    assertSameValue(4, $result['measurementCount']);
    assertSameValue(3, $result['intervalCount']);
    assertSameValue(3, $result['integratableIntervalCount']);
    assertSameValue(0, $result['excludedIntervalCount']);

    assertSameValue(1, $result['freshIntervalCount']);
    assertSameValue(1, $result['agingIntervalCount']);
    assertSameValue(1, $result['cachedIntervalCount']);

    assertSameValue(1.0, $result['freshEnergyWh']);
    assertSameValue(1.5, $result['agingEnergyWh']);
    assertSameValue(2.5, $result['cachedEnergyWh']);
    assertSameValue(5.0, $result['integratableEnergyWh']);

    assertSameValue(180, $result['integratedSeconds']);
    assertSameValue(0, $result['excludedSeconds']);
    assertSameValue([], $result['excludedByReason']);
}

/**
 * Prüft, dass ein 59-Sekunden-Intervall keine Energie erzeugt.
 */
function testCalculatorShortIntervalIsExcludedWithoutEnergy(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1059, 200.0, 20, 20),
    ]);

    assertSameValue(1, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(1, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(0, $result['integratedSeconds']);
    assertSameValue(59, $result['excludedSeconds']);

    assertSameValue(
        1,
        $result['excludedByReason']['interval_not_exactly_expected']
            ?? null
    );
}

/**
 * Prüft, dass eine Datenlücke nicht integriert wird.
 */
function testCalculatorLongGapIsExcludedWithoutEnergy(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1180, 200.0, 20, 20),
    ]);

    assertSameValue(1, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(1, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(0, $result['integratedSeconds']);
    assertSameValue(180, $result['excludedSeconds']);

    assertSameValue(
        1,
        $result['excludedByReason']['interval_not_exactly_expected']
            ?? null
    );
}

/**
 * Prüft, dass ein zu altes Leistungsalter keine Energie erzeugt.
 */
function testCalculatorTooOldPowerIsExcludedWithoutEnergy(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 1201, 1201),
        createMeasurementRow(1060, 200.0, 20, 20),
    ]);

    assertSameValue(1, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(1, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(0, $result['integratedSeconds']);
    assertSameValue(60, $result['excludedSeconds']);

    assertSameValue(
        1,
        $result['excludedByReason']['previous_power_too_old']
            ?? null
    );
}

/**
 * Prüft, dass eine ungültige Zeitreihenfolge keine negative Ausschlusszeit
 * erzeugt.
 */
function testCalculatorInvalidTimestampOrderHasZeroExcludedSeconds(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(940, 200.0, 20, 20),
    ]);

    assertSameValue(1, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(1, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(0, $result['integratedSeconds']);
    assertSameValue(0, $result['excludedSeconds']);

    assertSameValue(
        1,
        $result['excludedByReason']['invalid_timestamp_order']
            ?? null
    );
}

/**
 * Prüft die Rundung der Energieauswertung auf 0,001 Wh.
 *
 * 100 W -> 101 W für 60 Sekunden:
 *
 * (100 + 101) / 2 × 1/60 h = 1,675 Wh.
 */
function testCalculatorRoundsEnergyToThreeDecimalPlaces(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 20, 20),
        createMeasurementRow(1060, 101.0, 20, 20),
    ]);

    assertSameValue(1.675, $result['freshEnergyWh']);
    assertSameValue(1.675, $result['integratableEnergyWh']);
}

/**
 * Prüft die exakte Verarbeitung einer deutschen Dezimalschreibweise.
 */
function testAppReferenceCommaValue(): void
{
    $result = AppReferenceValue::parseKwhToMilliwattHours(
        '3,1'
    );

    assertSameValue(3100000, $result);
}

/**
 * Prüft die exakte Verarbeitung einer Dezimalschreibweise mit Null.
 */
function testAppReferenceTwoDecimalValue(): void
{
    $result = AppReferenceValue::parseKwhToMilliwattHours(
        '3.10'
    );

    assertSameValue(3100000, $result);
}

/**
 * Prüft die maximale erlaubte Genauigkeit von sechs Nachkommastellen.
 */
function testAppReferenceSixDecimalPlaces(): void
{
    $result = AppReferenceValue::parseKwhToMilliwattHours(
        '1.234567'
    );

    assertSameValue(1234567, $result);
}

/**
 * Prüft die Ablehnung ungültiger Referenzwerte.
 */
function testInvalidAppReferenceValueIsRejected(): void
{
    assertThrows(
        static function (): void {
            AppReferenceValue::parseKwhToMilliwattHours(
                '1.2345678'
            );
        },
        \InvalidArgumentException::class
    );
}

/**
 * Prüft die Umrechnung einer lokalen Energie in Milliwattstunden.
 */
function testWhConversion(): void
{
    $result = AppReferenceValue::convertWhToMilliwattHours(
        1108.329
    );

    assertSameValue(1108329, $result);
}

/**
 * Prüft eine negative Differenz SQLite minus App.
 */
function testNegativeDifference(): void
{
    $result =
        AppReferenceValue::calculateDifferenceMilliwattHours(
            1108329,
            1120000
        );

    assertSameValue(-11671, $result);
}

/**
 * Prüft eine positive Differenz SQLite minus App.
 */
function testPositiveDifference(): void
{
    $result =
        AppReferenceValue::calculateDifferenceMilliwattHours(
            2027466,
            2020000
        );

    assertSameValue(7466, $result);
}

/**
 * Prüft die exakte Gleichheit ohne Toleranz.
 */
function testExactMatch(): void
{
    $result = AppReferenceValue::isExactMatch(
        3100000,
        3100000
    );

    assertSameValue(true, $result);
}

/**
 * Prüft, dass selbst 0,001 Wh Differenz keine exakte Gleichheit ist.
 */
function testSmallDifferenceIsNotExactMatch(): void
{
    $result = AppReferenceValue::isExactMatch(
        3100001,
        3100000
    );

    assertSameValue(false, $result);
}

/**
 * Erzeugt einen EnergyCalculator mit der produktiven Standard-Policy.
 */
function createEnergyCalculator(): EnergyCalculator
{
    return new EnergyCalculator(
        new EnergyIntegrationPolicy()
    );
}

/**
 * Erzeugt einen vollständigen künstlichen Messpunkt für Policy- und
 * EnergyCalculator-Tests.
 */
function createMeasurementRow(
    int $timestamp,
    float $pvTotalPower,
    int $pv1PowerAgeSeconds,
    int $pv2PowerAgeSeconds
): array {
    return [
        'timestamp' => $timestamp,
        'datetime' => date(
            'Y-m-d H:i:s',
            $timestamp
        ),
        'pvTotalPower' => $pvTotalPower,
        'pv1PowerAgeSeconds' => $pv1PowerAgeSeconds,
        'pv2PowerAgeSeconds' => $pv2PowerAgeSeconds,
    ];
}

/**
 * Prüft eine strikte Wertgleichheit.
 */
function assertSameValue(
    mixed $expected,
    mixed $actual
): void {
    if ($expected === $actual) {
        return;
    }

    throw new \RuntimeException(
        sprintf(
            'Erwartet: %s | Erhalten: %s',
            formatTestValue($expected),
            formatTestValue($actual)
        )
    );
}

/**
 * Prüft, ob ein Callback eine erwartete Exception-Klasse auslöst.
 */
function assertThrows(
    callable $callback,
    string $expectedExceptionClass
): void {
    try {
        $callback();
    } catch (\Throwable $exception) {
        if ($exception instanceof $expectedExceptionClass) {
            return;
        }

        throw new \RuntimeException(
            sprintf(
                'Erwartete Exception: %s | Erhalten: %s',
                $expectedExceptionClass,
                $exception::class
            )
        );
    }

    throw new \RuntimeException(
        sprintf(
            'Erwartete Exception wurde nicht ausgelöst: %s',
            $expectedExceptionClass
        )
    );
}

/**
 * Formatiert Werte für verständliche Testfehlermeldungen.
 */
function formatTestValue(mixed $value): string
{
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    if ($value === null) {
        return 'null';
    }

    if (is_string($value)) {
        return '"' . $value . '"';
    }

    if (is_scalar($value)) {
        return (string) $value;
    }

    return var_export(
        $value,
        true
    );
}

/**
 * Nach der letzten Meldung bleibt der Wert stehen (Wechselrichter
 * abgeschaltet). Beide Intervalle danach sind nicht bestätigt.
 */
function testCalculatorTrailingCarryOverAtEndIsExcluded(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 5, 5),
        createMeasurementRow(1060, 100.0, 65, 65),
        createMeasurementRow(1120, 100.0, 125, 125),
    ]);

    assertSameValue(2, $result['intervalCount']);
    assertSameValue(0, $result['integratableIntervalCount']);
    assertSameValue(2, $result['excludedIntervalCount']);
    assertSameValue(0.0, $result['integratableEnergyWh']);
    assertSameValue(120, $result['excludedSeconds']);

    assertSameValue(
        2,
        $result['excludedByReason']['trailing_carry_over'] ?? null
    );
}

/**
 * Eine Fortschreibung zwischen zwei echten Meldungen bleibt zulässig.
 *
 * 100 W -> 100 W -> 100 W über 2 Minuten: 3,333 Wh.
 */
function testCalculatorConfirmedCarryOverIsIntegrated(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 5, 5),
        createMeasurementRow(1060, 100.0, 65, 65),
        createMeasurementRow(1120, 100.0, 5, 5),
    ]);

    assertSameValue(2, $result['integratableIntervalCount']);
    assertSameValue(0, $result['excludedIntervalCount']);
    assertSameValue(3.333, $result['integratableEnergyWh']);
}

/**
 * Bricht die Messreihe nach einer Fortschreibung ab, gilt der
 * fortgeschriebene Abschnitt vor der Lücke als nicht bestätigt, auch wenn
 * nach der Lücke wieder Meldungen kommen.
 */
function testCalculatorTrailingCarryOverBeforeGapIsExcluded(): void
{
    $calculator = createEnergyCalculator();

    $result = $calculator->calculate([
        createMeasurementRow(1000, 100.0, 5, 5),
        createMeasurementRow(1060, 100.0, 65, 65),
        createMeasurementRow(1300, 100.0, 5, 5),
        createMeasurementRow(1360, 100.0, 5, 5),
    ]);

    assertSameValue(3, $result['intervalCount']);
    assertSameValue(1, $result['integratableIntervalCount']);
    assertSameValue(1.667, $result['integratableEnergyWh']);
    assertSameValue(
        1,
        $result['excludedByReason']['trailing_carry_over'] ?? null
    );
    assertSameValue(
        1,
        $result['excludedByReason']['interval_not_exactly_expected'] ?? null
    );
}
