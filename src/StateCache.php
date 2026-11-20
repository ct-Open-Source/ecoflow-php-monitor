<?php

namespace EcoFlow;

class StateCache
{
    /**
     * Maximale relative Abweichung zwischen gemeldeter und berechneter
     * Leistung für die Konsistenzbewertung.
     */
    private const POWER_QUALITY_GOOD_MAX_PERCENT = 5.0;

    private const POWER_QUALITY_LIMITED_MAX_PERCENT = 15.0;

    /**
     * Grenzen für die zeitliche Aktualität.
     */
    private const FRESHNESS_FRESH_MAX_SECONDS = 20;

    private const FRESHNESS_AGING_MAX_SECONDS = 60;

    /**
     * Letzter bekannter MQTT-Zustand des Wechselrichters.
     */
    private array $state = [];

    /**
     * Empfangszeitpunkt jedes MQTT-Feldes.
     */
    private array $fieldUpdatedAt = [];

    /**
     * Zentrale Felddefinitionen.
     */
    private FieldDefinition $fields;

    /**
     * MQTT-Statistik seit dem letzten Export.
     */
    private int $deltaCount = 0;

    private int $snapshotCount = 0;

    /**
     * Empfangszeit des letzten vollständigen Snapshots.
     */
    private ?int $lastSnapshot = null;

    /**
     * Kennzeichnet die zuletzt empfangene MQTT-Nachricht.
     */
    private bool $lastMessageWasSnapshot = false;

    public function __construct()
    {
        $this->fields = new FieldDefinition();
    }

    /**
     * Übernimmt eine MQTT-Nachricht in den aktuellen Gerätezustand.
     */
    public function update(array $values): void
    {
        $receivedAt = time();

        $snapshot =
            isset($values['gridCodeSelection']) ||
            isset($values['dayResidentLoadList']) ||
            isset($values['gridCurtailmentSignal']);

        $this->lastMessageWasSnapshot = $snapshot;

        if ($snapshot) {
            $this->snapshotCount++;
            $this->lastSnapshot = $receivedAt;
        } else {
            $this->deltaCount++;
        }

        foreach ($values as $key => $value) {
            $this->fieldUpdatedAt[$key] = $receivedAt;
        }

        $this->merge($this->state, $values);
    }

    /**
     * Führt neue MQTT-Daten rekursiv mit dem bisherigen Zustand zusammen.
     */
    private function merge(array &$target, array $source): void
    {
        foreach ($source as $key => $value) {
            if (is_array($value)) {
                if (!isset($target[$key]) || !is_array($target[$key])) {
                    $target[$key] = [];
                }

                $this->merge($target[$key], $value);

                continue;
            }

            $target[$key] = $value;
        }
    }

    /**
     * Liefert den vollständigen rekonstruierten Zustand.
     */
    public function getState(): array
    {
        return $this->state;
    }

    /**
     * Liefert einen einzelnen MQTT-Rohwert.
     */
    public function getRaw(string $mqttName): mixed
    {
        return $this->state[$mqttName] ?? null;
    }

    /**
     * Liefert den Empfangszeitpunkt eines MQTT-Feldes.
     */
    public function getRawUpdatedAt(string $mqttName): ?int
    {
        return $this->fieldUpdatedAt[$mqttName] ?? null;
    }

    /**
     * Liefert das Alter eines MQTT-Feldes in Sekunden.
     */
    public function getRawAge(string $mqttName): ?int
    {
        $updatedAt = $this->getRawUpdatedAt($mqttName);

        if ($updatedAt === null) {
            return null;
        }

        return max(0, time() - $updatedAt);
    }

    /**
     * War die letzte MQTT-Nachricht ein vollständiger Snapshot?
     */
    public function lastMessageWasSnapshot(): bool
    {
        return $this->lastMessageWasSnapshot;
    }

    /**
     * Zeitpunkt des letzten vollständigen Snapshots.
     */
    public function getLastSnapshot(): ?int
    {
        return $this->lastSnapshot;
    }

    /**
     * Alter des letzten vollständigen Snapshots.
     */
    public function getLastSnapshotAge(): ?int
    {
        if ($this->lastSnapshot === null) {
            return null;
        }

        return max(0, time() - $this->lastSnapshot);
    }

    /**
     * Liefert einen MQTT-Wert als Float oder null.
     */
    private function getNullableFloat(string $mqttName): ?float
    {
        $value = $this->getRaw($mqttName);

        if ($value === null) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Berechnet eine Gleichstromleistung aus Spannung und Strom.
     */
    private function calculateDcPower(
        ?float $voltage,
        ?float $current
    ): ?float {
        if ($voltage === null || $current === null) {
            return null;
        }

        return $voltage * $current;
    }

    /**
     * Berechnet eine AC-Wirkleistung:
     *
     * Spannung × Strom × Leistungsfaktor.
     */
    private function calculateAcPower(
        ?float $voltage,
        ?float $current,
        ?float $powerFactor
    ): ?float {
        if (
            $voltage === null ||
            $current === null ||
            $powerFactor === null
        ) {
            return null;
        }

        return $voltage * $current * $powerFactor;
    }

    /**
     * Gemeldete Leistung minus berechnete Kontrollleistung.
     */
    private function calculateDifference(
        ?float $reportedPower,
        ?float $calculatedPower
    ): ?float {
        if ($reportedPower === null || $calculatedPower === null) {
            return null;
        }

        return $reportedPower - $calculatedPower;
    }

    /**
     * Relative Differenz in Prozent, bezogen auf die gemeldete Leistung.
     */
    private function calculateDifferencePercent(
        ?float $reportedPower,
        ?float $calculatedPower
    ): ?float {
        if (
            $reportedPower === null ||
            $calculatedPower === null ||
            abs($reportedPower) < 0.001
        ) {
            return null;
        }

        return (
            ($reportedPower - $calculatedPower)
            / $reportedPower
        ) * 100;
    }

    /**
     * Liefert das höchste Alter einer Gruppe von MQTT-Feldern.
     */
    private function getMaximumAge(array $mqttNames): ?int
    {
        $ages = [];

        foreach ($mqttNames as $mqttName) {
            $age = $this->getRawAge($mqttName);

            if ($age !== null) {
                $ages[] = $age;
            }
        }

        if ($ages === []) {
            return null;
        }

        return max($ages);
    }

    /**
     * Bewertet die physikalische Konsistenz.
     */
    private function getPowerQuality(
        ?float $reportedPower,
        ?float $differencePercent
    ): string {
        if (
            $reportedPower === null ||
            $differencePercent === null ||
            abs($reportedPower) < 0.001
        ) {
            return 'unknown';
        }

        $difference = abs($differencePercent);

        if ($difference <= self::POWER_QUALITY_GOOD_MAX_PERCENT) {
            return 'good';
        }

        if ($difference <= self::POWER_QUALITY_LIMITED_MAX_PERCENT) {
            return 'limited';
        }

        return 'poor';
    }

    /**
     * Bewertet die zeitliche Aktualität.
     */
    private function getFreshness(?int $ageSeconds): string
    {
        if ($ageSeconds === null) {
            return 'unknown';
        }

        if ($ageSeconds <= self::FRESHNESS_FRESH_MAX_SECONDS) {
            return 'fresh';
        }

        if ($ageSeconds <= self::FRESHNESS_AGING_MAX_SECONDS) {
            return 'aging';
        }

        return 'stale';
    }

    /**
     * Erzeugt einen neutralen Messdatensatz mit numerischen Rohwerten.
     */
    public function getMeasurements(): array
    {
        $result = [];

        $result['timestamp'] = time();

        /*
         * Alle normalen Exportwerte aus fields.php übernehmen.
         */
        foreach ($this->fields->exportFields() as $name => $definition) {
            if ($name === 'pvTotalPower') {
                $pv1 = (float) ($this->getRaw('powGetPv') ?? 0);
                $pv2 = (float) ($this->getRaw('powGetPv2') ?? 0);

                $result[$name] = $pv1 + $pv2;

                continue;
            }

            $mqtt = $definition['mqtt'];

            if ($mqtt === null) {
                continue;
            }

            $value = $this->getRaw($mqtt);

            switch ($definition['type']) {
                case 'float':
                    $result[$name] = (float) $value;
                    break;

                case 'int':
                    $result[$name] = (int) $value;
                    break;

                default:
                    $result[$name] = $value;
                    break;
            }
        }

        /*
         * PV1-Rohwerte und Kontrollleistung.
         */
        $pv1Power = $this->getNullableFloat('powGetPv');
        $pv1Voltage = $this->getNullableFloat('plugInInfoPvVol');
        $pv1Current = $this->getNullableFloat('plugInInfoPvAmp');

        $pv1CalculatedPower = $this->calculateDcPower(
            $pv1Voltage,
            $pv1Current
        );

        $pv1DifferencePercent = $this->calculateDifferencePercent(
            $pv1Power,
            $pv1CalculatedPower
        );

        $result['pv1CalculatedPower'] = $pv1CalculatedPower;
        $result['pv1PowerDifference'] = $this->calculateDifference(
            $pv1Power,
            $pv1CalculatedPower
        );
        $result['pv1PowerDifferencePercent'] = $pv1DifferencePercent;

        $result['pv1PowerAgeSeconds'] = $this->getRawAge('powGetPv');
        $result['pv1VoltageAgeSeconds'] = $this->getRawAge(
            'plugInInfoPvVol'
        );
        $result['pv1CurrentAgeSeconds'] = $this->getRawAge(
            'plugInInfoPvAmp'
        );

        $result['pv1MaxAgeSeconds'] = $this->getMaximumAge([
            'powGetPv',
            'plugInInfoPvVol',
            'plugInInfoPvAmp',
        ]);

        $result['pv1DataQuality'] = $this->getPowerQuality(
            $pv1Power,
            $pv1DifferencePercent
        );

        $result['pv1DataFreshness'] = $this->getFreshness(
            $result['pv1MaxAgeSeconds']
        );

        /*
         * PV2-Rohwerte und Kontrollleistung.
         */
        $pv2Power = $this->getNullableFloat('powGetPv2');
        $pv2Voltage = $this->getNullableFloat('plugInInfoPv2Vol');
        $pv2Current = $this->getNullableFloat('plugInInfoPv2Amp');

        $pv2CalculatedPower = $this->calculateDcPower(
            $pv2Voltage,
            $pv2Current
        );

        $pv2DifferencePercent = $this->calculateDifferencePercent(
            $pv2Power,
            $pv2CalculatedPower
        );

        $result['pv2CalculatedPower'] = $pv2CalculatedPower;
        $result['pv2PowerDifference'] = $this->calculateDifference(
            $pv2Power,
            $pv2CalculatedPower
        );
        $result['pv2PowerDifferencePercent'] = $pv2DifferencePercent;

        $result['pv2PowerAgeSeconds'] = $this->getRawAge('powGetPv2');
        $result['pv2VoltageAgeSeconds'] = $this->getRawAge(
            'plugInInfoPv2Vol'
        );
        $result['pv2CurrentAgeSeconds'] = $this->getRawAge(
            'plugInInfoPv2Amp'
        );

        $result['pv2MaxAgeSeconds'] = $this->getMaximumAge([
            'powGetPv2',
            'plugInInfoPv2Vol',
            'plugInInfoPv2Amp',
        ]);

        $result['pv2DataQuality'] = $this->getPowerQuality(
            $pv2Power,
            $pv2DifferencePercent
        );

        $result['pv2DataFreshness'] = $this->getFreshness(
            $result['pv2MaxAgeSeconds']
        );

        /*
         * Netzwerte.
         *
         * gridConnectionPowerFactor wurde in vollständigen EcoFlow-
         * Snapshots beobachtet. Fehlt er, bleibt die Kontrollrechnung
         * bewusst null und die Netzqualität unknown.
         */
        $gridPower = $this->getNullableFloat('gridConnectionPower');
        $gridVoltage = $this->getNullableFloat('gridConnectionVol');
        $gridCurrent = $this->getNullableFloat('gridConnectionAmp');
        $gridPowerFactor = $this->getNullableFloat(
            'gridConnectionPowerFactor'
        );

        $gridCalculatedPower = $this->calculateAcPower(
            $gridVoltage,
            $gridCurrent,
            $gridPowerFactor
        );

        $gridDifferencePercent = $this->calculateDifferencePercent(
            $gridPower,
            $gridCalculatedPower
        );

        $result['gridPowerFactor'] = $gridPowerFactor;
        $result['gridCalculatedPower'] = $gridCalculatedPower;
        $result['gridPowerDifference'] = $this->calculateDifference(
            $gridPower,
            $gridCalculatedPower
        );
        $result['gridPowerDifferencePercent'] = $gridDifferencePercent;

        $result['gridPowerAgeSeconds'] = $this->getRawAge(
            'gridConnectionPower'
        );
        $result['gridVoltageAgeSeconds'] = $this->getRawAge(
            'gridConnectionVol'
        );
        $result['gridCurrentAgeSeconds'] = $this->getRawAge(
            'gridConnectionAmp'
        );
        $result['gridPowerFactorAgeSeconds'] = $this->getRawAge(
            'gridConnectionPowerFactor'
        );

        $result['gridMaxAgeSeconds'] = $this->getMaximumAge([
            'gridConnectionPower',
            'gridConnectionVol',
            'gridConnectionAmp',
            'gridConnectionPowerFactor',
        ]);

        $result['gridDataQuality'] = $this->getPowerQuality(
            $gridPower,
            $gridDifferencePercent
        );

        $result['gridDataFreshness'] = $this->getFreshness(
            $result['gridMaxAgeSeconds']
        );

        /*
         * Allgemeine MQTT-Qualitätsinformationen.
         */
        $result['snapshotCount'] = $this->snapshotCount;
        $result['deltaCount'] = $this->deltaCount;
        $result['lastSnapshot'] = $this->lastSnapshot;
        $result['lastSnapshotAgeSeconds'] = $this->getLastSnapshotAge();

        $result['snapshotFreshness'] = $this->getFreshness(
            $result['lastSnapshotAgeSeconds']
        );

        return $result;
    }

    /**
     * Setzt nur die Statistik für das nächste Exportintervall zurück.
     */
    public function resetStatistics(): void
    {
        $this->deltaCount = 0;
        $this->snapshotCount = 0;
    }

    /**
     * Löscht den vollständigen Cache.
     */
    public function clear(): void
    {
        $this->state = [];
        $this->fieldUpdatedAt = [];

        $this->deltaCount = 0;
        $this->snapshotCount = 0;
        $this->lastSnapshot = null;
        $this->lastMessageWasSnapshot = false;
    }
}