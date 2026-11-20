<?php

namespace EcoFlow;

class ReconnectPolicy
{
    /**
     * Wartezeiten nach aufeinanderfolgenden Verbindungsfehlern.
     *
     * Nach einem erfolgreichen MQTT-Verbindungsaufbau wird die Folge
     * zurückgesetzt. Ein späterer Verbindungsabbruch beginnt daher wieder
     * mit einer kurzen Wartezeit von fünf Sekunden.
     */
    private const DELAYS_SECONDS = [
        5,
        10,
        20,
        30,
        60,
    ];

    /**
     * Anzahl aufeinanderfolgender Verbindungsfehler.
     */
    private int $failedAttempts = 0;

    /**
     * Liefert die Wartezeit bis zum nächsten Verbindungsversuch und erhöht
     * anschließend den Fehlerzähler.
     */
    public function nextDelaySeconds(): int
    {
        $index = min(
            $this->failedAttempts,
            count(self::DELAYS_SECONDS) - 1
        );

        $delay = self::DELAYS_SECONDS[$index];

        $this->failedAttempts++;

        return $delay;
    }

    /**
     * Liefert die Anzahl der bisher aufeinanderfolgenden Fehler.
     */
    public function failedAttempts(): int
    {
        return $this->failedAttempts;
    }

    /**
     * Setzt den Fehlerzähler nach einer erfolgreichen Verbindung zurück.
     */
    public function reset(): void
    {
        $this->failedAttempts = 0;
    }
}