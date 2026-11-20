<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : mqtt.php
|
| Einstiegspunkt des Loggers.
|
*/

date_default_timezone_set('Europe/Berlin');

require __DIR__ . '/vendor/autoload.php';

$config = require __DIR__ . '/config.php';

use EcoFlow\CsvWriter;
use EcoFlow\ExportManager;
use EcoFlow\JsonLinesWriter;
use EcoFlow\JsonWriter;
use EcoFlow\Logger;
use EcoFlow\MinuteExportScheduler;
use EcoFlow\MqttListener;
use EcoFlow\SqliteWriter;
use EcoFlow\StateCache;

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo " EcoFlow PHP Monitor 1.5.4" . PHP_EOL;
echo "==========================================" . PHP_EOL;
echo PHP_EOL;

$exportDirectory = __DIR__ . '/exports';

if (!is_dir($exportDirectory)) {
    mkdir(
        $exportDirectory,
        0777,
        true
    );
}

$logger = new Logger(true);

$csv = new CsvWriter(
    $exportDirectory . '/' . date('Y-m-d') . '.csv'
);

$json = new JsonWriter(
    $exportDirectory . '/latest.json'
);

$jsonl = new JsonLinesWriter(
    $exportDirectory . '/history-' . date('Y-m-d') . '.jsonl'
);

$sqlite = new SqliteWriter(
    __DIR__ . '/database/ecoflow.sqlite'
);

$export = new ExportManager();

$export->addWriter($csv);
$export->addWriter($json);
$export->addWriter($jsonl);
$export->addWriter($sqlite);

$interval = (int) ($config['csvInterval'] ?? 60);

/*
 * Der Scheduler hält einen Cache-Zustand höchstens 20 Minuten lang für
 * reguläre Minutenexporte bereit. Danach bleibt eine echte Datenlücke.
 *
 * Die Grenze ist größer als die beobachteten normalen EcoFlow-Abstände von
 * etwa 15 Minuten, verhindert aber eine künstliche Nachtfortschreibung.
 */
$scheduler = new MinuteExportScheduler(
    $interval,
    20 * 60
);

$listener = new MqttListener(
    $config,
    $logger
);

$logger->info('EcoFlow PHP Monitor gestartet.');

$logger->info(
    sprintf(
        '%d Export-Writer registriert.',
        $export->count()
    )
);

/*
 * Der eigentliche Exportpfad bleibt identisch:
 *
 * StateCache
 * → ExportManager
 * → CSV / JSON / JSONL / SQLite
 *
 * Neu ist nur, dass der Scheduler den Zeitpunkt bestimmt.
 */
$exportMeasurement = function (
    StateCache $cache,
    int $slot
) use (
    $exportDirectory,
    $csv,
    $jsonl,
    $export,
    $logger
): void {
    $row = $cache->getMeasurements();

    /*
     * Der Messzeitpunkt ist immer der Beginn des festen Zeitfensters.
     */
    $row['timestamp'] = $slot;

    $row['datetime'] = date(
        'Y-m-d H:i:s',
        $slot
    );

    /*
     * CSV- und JSONL-Dateien nach dem Messdatum auswählen.
     *
     * Damit wechselt der Logger bei einem Lauf über Mitternacht
     * automatisch zu neuen Tagesdateien.
     */
    $date = date('Y-m-d', $slot);

    $csv->setFilename(
        $exportDirectory . '/' . $date . '.csv'
    );

    $jsonl->setFilename(
        $exportDirectory . '/history-' . $date . '.jsonl'
    );

    /*
     * Alle Writer unabhängig voneinander ausführen.
     *
     * Ein Fehler eines einzelnen Writers darf die übrigen Writer nicht
     * blockieren.
     */
    $results = $export->write($row);

    $successfulCount = $export->successfulCount($results);

    $failures = $export->failures($results);

    /*
     * Zähler gehören zum gerade exportierten Zeitintervall.
     */
    $cache->resetStatistics();

    if ($successfulCount > 0) {
        $logger->info(
            sprintf(
                'Messpunkt %s gespeichert | PV %.1f W | Netz %.1f W | Writer: %d/%d',
                date('d.m.Y H:i:s', $slot),
                $row['pvTotalPower'],
                $row['gridPower'],
                $successfulCount,
                $export->count()
            )
        );
    } else {
        $logger->error(
            sprintf(
                'Messpunkt %s konnte von keinem Writer gespeichert werden.',
                date('d.m.Y H:i:s', $slot)
            )
        );
    }

    foreach ($failures as $writerName => $exception) {
        $logger->warning(
            sprintf(
                'Export fehlgeschlagen: %s | %s: %s',
                $writerName,
                $exception::class,
                $exception->getMessage()
            )
        );
    }
};

$listener->listen(

    /*
     * Echte MQTT-Nachricht:
     *
     * Cache wurde im MqttListener bereits aktualisiert.
     * Danach darf der Scheduler wieder regulär exportieren.
     */
    function (StateCache $cache) use (
        $scheduler,
        $exportMeasurement
    ): void {
        $scheduler->onMqttMessageReceived();

        $scheduler->tick(
            $cache,
            $exportMeasurement
        );
    },

    /*
     * MQTT-Loop-Iteration:
     *
     * Der Scheduler prüft fortlaufend, ob ein neuer Minuten-Slot erreicht
     * wurde. Dafür ist keine neue MQTT-Nachricht erforderlich.
     */
    function (StateCache $cache) use (
        $scheduler,
        $exportMeasurement
    ): void {
        $scheduler->tick(
            $cache,
            $exportMeasurement
        );
    },

    /*
     * Neue MQTT-Verbindung:
     *
     * Der Scheduler wartet erst auf eine neue echte MQTT-Nachricht.
     * Dadurch werden während oder unmittelbar nach einem Reconnect keine
     * alten Cachewerte ausgegeben.
     */
    function () use ($scheduler): void {
        $scheduler->onMqttConnectionEstablished();
    }
);