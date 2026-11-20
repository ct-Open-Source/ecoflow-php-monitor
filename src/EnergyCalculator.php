<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : EnergyCalculator
|
| Rein lesende Energieauswertung auf Basis vorhandener Messpunkte.
|
*/

namespace EcoFlow;

use InvalidArgumentException;

class EnergyCalculator
{
    private EnergyIntegrationPolicy $policy;

    public function __construct(EnergyIntegrationPolicy $policy)
    {
        $this->policy = $policy;
    }

    /**
     * Berechnet eine transparent aufgeteilte PV-Energieauswertung.
     *
     * Es werden ausschließlich durch die Policy zugelassene Intervalle
     * integriert. Lücken werden nicht ergänzt oder interpoliert.
     */
    public function calculate(array $rows): array
    {
        $result = $this->createEmptyResult(
            count($rows)
        );

        if (count($rows) < 2) {
            return $result;
        }

        $previousRow = null;

        foreach ($rows as $currentRow) {
            if (!is_array($currentRow)) {
                throw new InvalidArgumentException(
                    'Die Messpunktliste enthält einen ungültigen Eintrag.'
                );
            }

            if ($previousRow === null) {
                $previousRow = $currentRow;

                continue;
            }

            $result['intervalCount']++;

            $evaluation = $this->policy->evaluate(
                $previousRow,
                $currentRow
            );

            if (!$evaluation['integratable']) {
                $this->registerExcludedInterval(
                    $result,
                    $evaluation
                );

                $previousRow = $currentRow;

                continue;
            }

            $energyWh = $this->calculateIntervalEnergyWh(
                (float) $evaluation['previousPower'],
                (float) $evaluation['currentPower'],
                (int) $evaluation['intervalSeconds']
            );

            $result['integratableIntervalCount']++;

            $result['integratedSeconds'] +=
                (int) $evaluation['intervalSeconds'];

            $result['integratableEnergyWh'] += $energyWh;

            $this->registerIntegratedInterval(
                $result,
                $evaluation['reason'],
                $energyWh
            );

            $previousRow = $currentRow;
        }

        return $this->roundResult($result);
    }

    public function getPolicyConfiguration(): array
    {
        return $this->policy->getConfiguration();
    }

    private function registerExcludedInterval(
        array &$result,
        array $evaluation
    ): void {
        $result['excludedIntervalCount']++;

        $result['excludedSeconds'] += max(
            0,
            (int) $evaluation['intervalSeconds']
        );

        $reason = $evaluation['reason'];

        if (!isset($result['excludedByReason'][$reason])) {
            $result['excludedByReason'][$reason] = 0;
        }

        $result['excludedByReason'][$reason]++;
    }

    private function registerIntegratedInterval(
        array &$result,
        string $reason,
        float $energyWh
    ): void {
        if ($reason === 'fresh_direct_power') {
            $result['freshIntervalCount']++;
            $result['freshEnergyWh'] += $energyWh;

            return;
        }

        if ($reason === 'aging_direct_power') {
            $result['agingIntervalCount']++;
            $result['agingEnergyWh'] += $energyWh;

            return;
        }

        /*
         * cached_direct_power sowie mögliche künftige zulässige
         * Cache-Kategorien.
         */
        $result['cachedIntervalCount']++;
        $result['cachedEnergyWh'] += $energyWh;
    }

    /**
     * Trapezregel:
     *
     * (Leistung vorher + Leistung aktuell) / 2 × Zeit in Stunden
     */
    private function calculateIntervalEnergyWh(
        float $previousPower,
        float $currentPower,
        int $intervalSeconds
    ): float {
        if ($intervalSeconds <= 0) {
            throw new InvalidArgumentException(
                'Ein Energieintervall muss länger als null Sekunden sein.'
            );
        }

        $averagePower = (
            $previousPower + $currentPower
        ) / 2;

        return $averagePower
            * ($intervalSeconds / 3600);
    }

    private function createEmptyResult(
        int $measurementCount
    ): array {
        return [
            'measurementCount' => $measurementCount,
            'intervalCount' => 0,
            'integratableIntervalCount' => 0,
            'excludedIntervalCount' => 0,

            'freshIntervalCount' => 0,
            'agingIntervalCount' => 0,
            'cachedIntervalCount' => 0,

            'freshEnergyWh' => 0.0,
            'agingEnergyWh' => 0.0,
            'cachedEnergyWh' => 0.0,
            'integratableEnergyWh' => 0.0,

            'integratedSeconds' => 0,
            'excludedSeconds' => 0,

            'excludedByReason' => [],
        ];
    }

    private function roundResult(array $result): array
    {
        $result['freshEnergyWh'] = round(
            $result['freshEnergyWh'],
            3
        );

        $result['agingEnergyWh'] = round(
            $result['agingEnergyWh'],
            3
        );

        $result['cachedEnergyWh'] = round(
            $result['cachedEnergyWh'],
            3
        );

        $result['integratableEnergyWh'] = round(
            $result['integratableEnergyWh'],
            3
        );

        return $result;
    }
}