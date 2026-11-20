<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : MqttListener
|
| Stable-Core
|
*/

namespace EcoFlow;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;
use RuntimeException;

class MqttListener
{
    private Api $api;

    private array $config;

    private StateCache $cache;

    private ?Logger $logger;

    private ReconnectPolicy $reconnectPolicy;

    public function __construct(
        array $config,
        ?Logger $logger = null
    ) {
        $this->config = $config;

        $this->api = new Api($config);

        $this->cache = new StateCache();

        $this->logger = $logger;

        $this->reconnectPolicy = new ReconnectPolicy();
    }

    /**
     * Startet den MQTT-Empfang dauerhaft.
     *
     * $messageCallback wird nach jeder echten MQTT-Nachricht aufgerufen.
     *
     * $loopCallback wird während jeder MQTT-Loop-Iteration aufgerufen.
     * Damit können zeitgesteuerte Funktionen, etwa ein Minuten-Scheduler,
     * unabhängig von der MQTT-Nachrichtenfrequenz arbeiten.
     *
     * $connectedCallback wird nach erfolgreicher Verbindung und
     * Subscription aufgerufen. Der Scheduler kann dadurch nach einem
     * Reconnect zunächst auf eine neue MQTT-Nachricht warten.
     */
    public function listen(
        callable $messageCallback,
        ?callable $loopCallback = null,
        ?callable $connectedCallback = null
    ): void {
        while (true) {
            $mqtt = null;

            $connected = false;

            try {
                $cert = $this->api->getCertification();

                if (!isset($cert['data'])) {
                    throw new RuntimeException(
                        'Keine MQTT-Zugangsdaten erhalten.'
                    );
                }

                $host = $cert['data']['url'];

                $port = (int) $cert['data']['port'];

                $username = $cert['data']['certificateAccount'];

                $password = $cert['data']['certificatePassword'];

                $clientId = 'php-' . bin2hex(
                    random_bytes(4)
                );

                $this->report(
                    'Verbinde mit MQTT...'
                );

                $this->report(
                    "Host : {$host}"
                );

                $this->report(
                    "Port : {$port}"
                );

                $mqtt = new MqttClient(
                    $host,
                    $port,
                    $clientId
                );

                $settings = (new ConnectionSettings())
                    ->setUsername($username)
                    ->setPassword($password)
                    ->setUseTls(true);

                /*
                 * Eine neue Verbindung verwendet bewusst eine Clean Session.
                 * Das Topic wird nach jeder Wiederverbindung explizit erneut
                 * abonniert.
                 */
                $mqtt->connect($settings, true);

                $connected = true;

                /*
                 * Eine funktionierende Verbindung beendet eine mögliche
                 * Backoff-Folge aus vorherigen Fehlern.
                 */
                $this->reconnectPolicy->reset();

                $topic = sprintf(
                    '/open/%s/%s/quota',
                    $username,
                    $this->config['serial']
                );

                $this->report(
                    "Topic : {$topic}"
                );

                $this->report(
                    'Warte auf Daten...' . PHP_EOL
                );

                $mqtt->subscribe(
                    $topic,

                    function (
                        string $topic,
                        string $message
                    ) use ($messageCallback) {
                        $json = json_decode(
                            $message,
                            true
                        );

                        if (!is_array($json)) {
                            return;
                        }

                        $this->cache->update($json);

                        /*
                         * Analyseausgaben nur im Debugmodus.
                         */
                        if (!empty($this->config['debug'])) {
                            $snapshot =
                                isset($json['gridCodeSelection'])
                                || isset($json['dayResidentLoadList'])
                                || isset($json['gridCurtailmentSignal']);

                            printf(
                                "[%s] %s (%d Felder)\n",
                                date('H:i:s'),
                                $snapshot
                                    ? 'SNAPSHOT'
                                    : 'DELTA',
                                count($json)
                            );
                        }

                        $messageCallback($this->cache);
                    },

                    0
                );

                /*
                 * Nach Connect und Subscription kann ein Scheduler seinen
                 * Export zunächst sperren, bis wieder eine echte MQTT-
                 * Nachricht eingetroffen ist.
                 */
                if ($connectedCallback !== null) {
                    $connectedCallback();
                }

                /*
                 * Der Loop-Event-Handler wird bei jeder Iteration der
                 * bestehenden MQTT-Loop aufgerufen. Er ermöglicht einen
                 * zeitgesteuerten Minutenexport, ohne MQTT-Empfang oder
                 * Reconnect-Logik umzubauen.
                 */
                if ($loopCallback !== null) {
                    $mqtt->registerLoopEventHandler(
                        function (
                            MqttClient $client,
                            float $elapsedTime
                        ) use ($loopCallback): void {
                            $loopCallback($this->cache);
                        }
                    );
                }

                /*
                 * Normalerweise läuft diese Schleife dauerhaft.
                 *
                 * Schließt der Broker den Socket, kann die Bibliothek eine
                 * MqttClientException werfen. Diese wird außerhalb der
                 * Schleife abgefangen und führt zur Wiederverbindung.
                 */
                $mqtt->loop(true);

                /*
                 * Falls die Schleife unerwartet ohne Exception endet, wird
                 * ebenfalls eine Wiederverbindung ausgeführt.
                 */
                $this->reportWarning(
                    'MQTT-Empfangsschleife wurde beendet. '
                    . 'Wiederverbindung wird vorbereitet.'
                );
            } catch (MqttClientException | RuntimeException $exception) {
                $this->reportWarning(
                    sprintf(
                        'MQTT-Verbindung unterbrochen: %s: %s',
                        $exception::class,
                        $exception->getMessage()
                    )
                );
            } finally {
                /*
                 * Bei einem bereits geschlossenen Broker-Socket kann auch
                 * disconnect() scheitern. Das darf den Wiederverbindungs-
                 * zyklus nicht verhindern.
                 */
                if ($mqtt !== null && $connected) {
                    try {
                        $mqtt->disconnect();
                    } catch (\Throwable) {
                        /*
                         * Der Socket ist möglicherweise bereits durch den
                         * Broker geschlossen worden. Die nächste Iteration
                         * erzeugt ohnehin einen neuen Client und Socket.
                         */
                    }
                }
            }

            $delay = $this->reconnectPolicy->nextDelaySeconds();

            $this->reportWarning(
                sprintf(
                    'Neuer MQTT-Verbindungsversuch in %d Sekunden '
                    . '(Fehlversuch %d).',
                    $delay,
                    $this->reconnectPolicy->failedAttempts()
                )
            );

            sleep($delay);
        }
    }

    /**
     * Meldet reguläre Listener-Informationen an Konsole und, falls
     * vorhanden, an die Tageslogdatei.
     */
    private function report(string $message): void
    {
        echo $message . PHP_EOL;

        if ($this->logger !== null) {
            $this->logger->info($message);
        }
    }

    /**
     * Meldet Warnungen an Konsole und, falls vorhanden, an die Tageslogdatei.
     */
    private function reportWarning(string $message): void
    {
        echo 'WARN ' . $message . PHP_EOL;

        if ($this->logger !== null) {
            $this->logger->warning($message);
        }
    }
}