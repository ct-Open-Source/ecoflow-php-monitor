<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : MinuteExportScheduler
|
| Zeitgesteuerter Export auf Basis des StateCache.
|
| Der Scheduler erzeugt Messpunkte in einem festen Raster, ohne den
| MQTT-Empfang oder die bestehenden Writer zu verändern.
|
*/

namespace EcoFlow;

use InvalidArgumentException;

class MinuteExportScheduler
{
    /**
     * Exportintervall in Sekunden.
     */
    private int $intervalSeconds;

    /**
     * Maximale Zeit seit der letzten echten MQTT-Nachricht.
     *
     * Solange diese Grenze nicht überschritten ist, darf der bekannte
     * Cache-Zustand im festen Minutenraster exportiert werden.
     *
     * Nach Überschreitung entstehen bewusst keine künstlichen Zeilen.
     */
    private int $maxMqttSilenceSeconds;

    /**
     * Zeitpunkt der letzten tatsächlich empfangenen MQTT-Nachricht.
     */
    private ?int $lastMqttMessageAt = null;

    /**
     * Zuletzt exportierter Zeit-Slot.
     */
    private ?int $lastExportSlot = null;

    /**
     * Nach einer neuen MQTT-Verbindung wird erst wieder exportiert,
     * nachdem mindestens eine echte MQTT-Nachricht eingetroffen ist.
     */
    private bool $waitingForMqttMessage = true;

    public function __construct(
        int $intervalSeconds,
        int $maxMqttSilenceSeconds
    ) {
        if ($intervalSeconds <= 0) {
            throw new InvalidArgumentException(
                'Das Exportintervall muss größer als null sein.'
            );
        }

        if ($maxMqttSilenceSeconds < $intervalSeconds) {
            throw new InvalidArgumentException(
                'Die maximale MQTT-Stille muss mindestens einem Exportintervall entsprechen.'
            );
        }

        $this->intervalSeconds = $intervalSeconds;

        $this->maxMqttSilenceSeconds = $maxMqttSilenceSeconds;
    }

    /**
     * Meldet eine neu aufgebaute MQTT-Verbindung.
     *
     * Der bisherige Cache bleibt erhalten, wird aber bewusst nicht direkt
     * exportiert. Erst eine neue echte MQTT-Nachricht bestätigt, dass nach
     * dem Reconnect wieder aktuelle Telemetrie verfügbar ist.
     */
    public function onMqttConnectionEstablished(): void
    {
        $this->waitingForMqttMessage = true;

        $this->lastMqttMessageAt = null;
    }

    /**
     * Meldet den Empfang einer echten MQTT-Nachricht.
     */
    public function onMqttMessageReceived(): void
    {
        $this->lastMqttMessageAt = time();

        $this->waitingForMqttMessage = false;
    }

    /**
     * Prüft, ob für den aktuellen Zeit-Slot ein Messpunkt fällig ist.
     *
     * Der übergebene Export-Callback erhält:
     *
     *     function (StateCache $cache, int $slot): void
     *
     * Es werden keine zurückliegenden Slots nachträglich erzeugt. Bei
     * längeren Pausen bleiben daher echte Datenlücken bestehen.
     */
    public function tick(
        StateCache $cache,
        callable $exportCallback
    ): void {
        if ($this->waitingForMqttMessage) {
            return;
        }

        if ($this->lastMqttMessageAt === null) {
            return;
        }

        $now = time();

        /*
         * Nach einer längeren MQTT-Stille wird absichtlich nicht weiter mit
         * dem alten Cache exportiert. Dies verhindert insbesondere falsche
         * Nachtwerte und lange künstliche Energieverläufe.
         */
        if (
            $now - $this->lastMqttMessageAt
            > $this->maxMqttSilenceSeconds
        ) {
            return;
        }

        $slot = intdiv(
            $now,
            $this->intervalSeconds
        ) * $this->intervalSeconds;

        /*
         * Jeder Zeit-Slot darf höchstens einmal exportiert werden.
         */
        if ($slot === $this->lastExportSlot) {
            return;
        }

        $exportCallback(
            $cache,
            $slot
        );

        $this->lastExportSlot = $slot;
    }

    /**
     * Liefert den Zeitpunkt der letzten MQTT-Nachricht.
     *
     * Vorgesehen für spätere Diagnose- oder Dashboard-Funktionen.
     */
    public function getLastMqttMessageAt(): ?int
    {
        return $this->lastMqttMessageAt;
    }

    /**
     * Liefert das Alter der letzten MQTT-Nachricht in Sekunden.
     */
    public function getLastMqttMessageAgeSeconds(): ?int
    {
        if ($this->lastMqttMessageAt === null) {
            return null;
        }

        return max(
            0,
            time() - $this->lastMqttMessageAt
        );
    }

    /**
     * Prüft, ob aktuell auf die erste MQTT-Nachricht nach einem Connect
     * oder Reconnect gewartet wird.
     */
    public function isWaitingForMqttMessage(): bool
    {
        return $this->waitingForMqttMessage;
    }
}