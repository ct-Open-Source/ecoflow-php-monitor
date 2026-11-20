<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : EnergyIntegrationPolicy
|
| Fachliche Entscheidungslogik für die lesende Energieintegration.
|
| Diese Klasse berechnet keine Energie, schreibt keine Daten und verändert
| weder den Logger noch SQLite. Sie entscheidet ausschließlich, ob ein
| Zeitintervall zwischen zwei vorhandenen Messpunkten sicher genug für eine
| Energieintegration ist.
|
*/

namespace EcoFlow;

use InvalidArgumentException;

class EnergyIntegrationPolicy
{
    /**
     * Freshness-Grenzen entsprechen dem bestehenden StateCache-Modell.
     */
    private const FRESH_POWER_AGE_MAX_SECONDS = 20;

    private const AGING_POWER_AGE_MAX_SECONDS = 60;

    /**
     * Erwartetes und ausschließlich zulässiges Zeitraster.
     *
     * Energie darf nur über exakt benachbarte Minutenintervalle
     * integriert werden.
     */
    private int $expectedIntervalSeconds;

    /**
     * Maximales Alter der direkten PV-Leistungswerte.
     *
     * Der Wert entspricht der getesteten Scheduler-Grenze von 20 Minuten.
     * Ältere Cachewerte werden für die Energieintegration nicht zugelassen.
     */
    private int $maximumPowerAgeSeconds;

    public function __construct(
        int $expectedIntervalSeconds = 60,
        int $maximumIntervalSeconds = 60,
        int $maximumPowerAgeSeconds = 1200
    ) {
        if ($expectedIntervalSeconds <= 0) {
            throw new InvalidArgumentException(
                'Das erwartete Intervall muss größer als null sein.'
            );
        }

        /*
         * Die Energieintegration akzeptiert ausschließlich exakt
         * benachbarte Intervalle. Daher muss die bisherige maximale
         * Intervallgrenze mit dem erwarteten Raster übereinstimmen.
         *
         * Der Parameter bleibt aus Kompatibilitätsgründen erhalten.
         */
        if ($maximumIntervalSeconds !== $expectedIntervalSeconds) {
            throw new InvalidArgumentException(
                'Für die Energieintegration muss das maximale Intervall exakt dem erwarteten Intervall entsprechen.'
            );
        }

        if ($maximumPowerAgeSeconds < 0) {
            throw new InvalidArgumentException(
                'Das maximale Leistungsalter darf nicht negativ sein.'
            );
        }

        $this->expectedIntervalSeconds = $expectedIntervalSeconds;

        $this->maximumPowerAgeSeconds = $maximumPowerAgeSeconds;
    }

    /**
     * Bewertet ein Intervall zwischen zwei vorhandenen Messpunkten.
     *
     * Erwartete Felder:
     *
     * - timestamp
     * - datetime
     * - pvTotalPower
     * - pv1PowerAgeSeconds
     * - pv2PowerAgeSeconds
     *
     * Mögliche Integrationsgründe:
     *
     * - fresh_direct_power
     * - aging_direct_power
     * - cached_direct_power
     *
     * Mögliche Ausschlussgründe:
     *
     * - invalid_timestamp_order
     * - interval_not_exactly_expected
     * - missing_previous_direct_power
     * - missing_current_direct_power
     * - unknown_previous_power_age
     * - unknown_current_power_age
     * - previous_power_too_old
     * - current_power_too_old
     */
    public function evaluate(
        array $previousRow,
        array $currentRow
    ): array {
        $previousTimestamp = $this->getTimestamp(
            $previousRow,
            'vorherigen'
        );

        $currentTimestamp = $this->getTimestamp(
            $currentRow,
            'aktuellen'
        );

        $intervalSeconds = $currentTimestamp - $previousTimestamp;

        $result = [
            'integratable' => false,
            'reason' => 'unknown',
            'intervalSeconds' => $intervalSeconds,
            'expectedIntervalSeconds' => $this->expectedIntervalSeconds,
            'maximumIntervalSeconds' => $this->expectedIntervalSeconds,
            'freshPowerAgeMaxSeconds' =>
                self::FRESH_POWER_AGE_MAX_SECONDS,
            'agingPowerAgeMaxSeconds' =>
                self::AGING_POWER_AGE_MAX_SECONDS,
            'maximumPowerAgeSeconds' => $this->maximumPowerAgeSeconds,
            'previousTimestamp' => $previousTimestamp,
            'previousDatetime' => $previousRow['datetime'] ?? null,
            'currentTimestamp' => $currentTimestamp,
            'currentDatetime' => $currentRow['datetime'] ?? null,
            'previousPower' => $this->getNullableFloat(
                $previousRow,
                'pvTotalPower'
            ),
            'currentPower' => $this->getNullableFloat(
                $currentRow,
                'pvTotalPower'
            ),
            'previousPowerAgeSeconds' => $this->getPowerAge(
                $previousRow
            ),
            'currentPowerAgeSeconds' => $this->getPowerAge(
                $currentRow
            ),
        ];

        if ($intervalSeconds <= 0) {
            $result['reason'] = 'invalid_timestamp_order';

            return $result;
        }

        /*
         * Ausschließlich exakt benachbarte Minutenintervalle integrieren.
         *
         * Kleinere Abstände wären Abweichungen vom festen Minutenraster.
         * Größere Abstände sind echte Datenlücken. Beide Fälle bleiben
         * bewusst unintegriert und werden weder ergänzt noch interpoliert.
         */
        if ($intervalSeconds !== $this->expectedIntervalSeconds) {
            $result['reason'] = 'interval_not_exactly_expected';

            return $result;
        }

        /*
         * Ausschließlich direkte EcoFlow-PV-Gesamtleistung verwenden.
         */
        if ($result['previousPower'] === null) {
            $result['reason'] = 'missing_previous_direct_power';

            return $result;
        }

        if ($result['currentPower'] === null) {
            $result['reason'] = 'missing_current_direct_power';

            return $result;
        }

        if ($result['previousPowerAgeSeconds'] === null) {
            $result['reason'] = 'unknown_previous_power_age';

            return $result;
        }

        if ($result['currentPowerAgeSeconds'] === null) {
            $result['reason'] = 'unknown_current_power_age';

            return $result;
        }

        if (
            $result['previousPowerAgeSeconds']
            > $this->maximumPowerAgeSeconds
        ) {
            $result['reason'] = 'previous_power_too_old';

            return $result;
        }

        if (
            $result['currentPowerAgeSeconds']
            > $this->maximumPowerAgeSeconds
        ) {
            $result['reason'] = 'current_power_too_old';

            return $result;
        }

        $result['integratable'] = true;

        /*
         * Das ältere der beiden Intervall-Enden bestimmt die Kategorie.
         */
        $maximumIntervalPowerAge = max(
            $result['previousPowerAgeSeconds'],
            $result['currentPowerAgeSeconds']
        );

        if (
            $maximumIntervalPowerAge
            <= self::FRESH_POWER_AGE_MAX_SECONDS
        ) {
            $result['reason'] = 'fresh_direct_power';

            return $result;
        }

        if (
            $maximumIntervalPowerAge
            <= self::AGING_POWER_AGE_MAX_SECONDS
        ) {
            $result['reason'] = 'aging_direct_power';

            return $result;
        }

        $result['reason'] = 'cached_direct_power';

        return $result;
    }

    /**
     * Liefert die Policy-Konfiguration für Berichte.
     */
    public function getConfiguration(): array
    {
        return [
            'expectedIntervalSeconds' => $this->expectedIntervalSeconds,
            'maximumIntervalSeconds' => $this->expectedIntervalSeconds,
            'freshPowerAgeMaxSeconds' =>
                self::FRESH_POWER_AGE_MAX_SECONDS,
            'agingPowerAgeMaxSeconds' =>
                self::AGING_POWER_AGE_MAX_SECONDS,
            'maximumPowerAgeSeconds' => $this->maximumPowerAgeSeconds,
        ];
    }

    private function getTimestamp(
        array $row,
        string $description
    ): int {
        $value = $row['timestamp'] ?? null;

        if (!is_numeric($value)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Der Timestamp des %s Messpunkts fehlt oder ist ungültig.',
                    $description
                )
            );
        }

        return (int) $value;
    }

    /**
     * Null bleibt null und wird nicht als 0 W interpretiert.
     */
    private function getNullableFloat(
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
     * pvTotalPower besteht aus PV1 und PV2.
     * Das ältere der beiden direkten Leistungsfelder ist maßgeblich.
     */
    private function getPowerAge(array $row): ?int
    {
        $pv1Age = $row['pv1PowerAgeSeconds'] ?? null;
        $pv2Age = $row['pv2PowerAgeSeconds'] ?? null;

        if (!is_numeric($pv1Age) || !is_numeric($pv2Age)) {
            return null;
        }

        return max(
            (int) $pv1Age,
            (int) $pv2Age
        );
    }
}
