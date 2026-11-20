<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : AppReferenceValue
|
| Exakte Verarbeitung von App-Referenzwerten für rein lesende
| Energievergleiche.
|
*/

namespace EcoFlow;

use InvalidArgumentException;

class AppReferenceValue
{
    /**
     * Eine Einheit entspricht 0,001 Wh.
     */
    public const MILLIWATT_HOURS_PER_WATT_HOUR = 1000;

    public const MILLIWATT_HOURS_PER_KILOWATT_HOUR = 1000000;

    /**
     * Wandelt eine kWh-Dezimalzeichenkette exakt in Milliwattstunden um.
     *
     * Beispiele:
     *
     * "1.12" -> 1.120.000 mWh
     * "3.10" -> 3.100.000 mWh
     * "3,1"  -> 3.100.000 mWh
     */
    public static function parseKwhToMilliwattHours(
        string $value
    ): int {
        $normalized = str_replace(
            ',',
            '.',
            trim($value)
        );

        if (
            !preg_match(
                '/^(0|[1-9][0-9]*)(?:\.([0-9]{1,6}))?$/',
                $normalized,
                $matches
            )
        ) {
            throw new InvalidArgumentException(
                sprintf(
                    'Ungültiger App-Referenzwert "%s".',
                    $value
                )
            );
        }

        $wholeKwh = (int) $matches[1];

        $fraction = $matches[2] ?? '';

        $fractionMilliwattHours = (int) str_pad(
            $fraction,
            6,
            '0'
        );

        return (
            $wholeKwh
            * self::MILLIWATT_HOURS_PER_KILOWATT_HOUR
        ) + $fractionMilliwattHours;
    }

    /**
     * Wandelt eine auf 0,001 Wh gerundete Energie in Milliwattstunden um.
     */
    public static function convertWhToMilliwattHours(
        float $energyWh
    ): int {
        return (int) round(
            $energyWh * self::MILLIWATT_HOURS_PER_WATT_HOUR
        );
    }

    /**
     * Berechnet die Differenz SQLite minus App in Milliwattstunden.
     *
     * Das Ergebnis wird ohne Toleranz verwendet.
     */
    public static function calculateDifferenceMilliwattHours(
        int $sqliteEnergyMilliwattHours,
        int $appReferenceMilliwattHours
    ): int {
        return $sqliteEnergyMilliwattHours
            - $appReferenceMilliwattHours;
    }

    /**
     * Prüft die exakte Gleichheit ohne Toleranz.
     */
    public static function isExactMatch(
        int $sqliteEnergyMilliwattHours,
        int $appReferenceMilliwattHours
    ): bool {
        return $sqliteEnergyMilliwattHours
            === $appReferenceMilliwattHours;
    }
}
