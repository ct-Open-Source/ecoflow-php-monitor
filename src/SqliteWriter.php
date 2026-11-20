<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Klasse  : SqliteWriter
|
| Zusätzlicher, unabhängiger Export-Writer für SQLite.
|
| Der Writer verändert weder den MQTT-Pfad noch die vorhandenen
| CSV-, JSON- oder JSONL-Exporte.
|
*/

namespace EcoFlow;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

class SqliteWriter
{
    /**
     * SQLite-Datei.
     */
    private string $filename;

    /**
     * Die Verbindung wird bewusst erst beim ersten write()-Aufruf geöffnet.
     *
     * Dadurch kann ein SQLite-Fehler vom bestehenden ExportManager abgefangen
     * werden, ohne CSV, JSON oder JSONL zu blockieren.
     */
    private ?PDO $database = null;

    /**
     * Vorbereitetes Statement für wiederkehrende Minutenmesspunkte.
     */
    private ?PDOStatement $insertStatement = null;

    /**
     * Spalten des Messdatenbestands.
     *
     * CSV-Betriebswerte und Diagnosewerte werden gemeinsam gespeichert.
     * Die CSV selbst bleibt weiterhin bewusst schlank.
     */
    private const COLUMNS = [

        /*
         * Zeitbasis
         */
        'timestamp' => 'INTEGER',
        'datetime' => 'TEXT',

        /*
         * PV
         */
        'pv1Power' => 'REAL',
        'pv2Power' => 'REAL',
        'pvTotalPower' => 'REAL',

        /*
         * Netz
         */
        'gridPower' => 'REAL',
        'gridVoltage' => 'REAL',
        'gridCurrent' => 'REAL',
        'gridFrequency' => 'REAL',

        /*
         * PV-Eingänge
         */
        'pv1Voltage' => 'REAL',
        'pv1Current' => 'REAL',
        'pv2Voltage' => 'REAL',
        'pv2Current' => 'REAL',

        /*
         * System
         */
        'temperature' => 'REAL',
        'wifiRssi' => 'INTEGER',
        'status' => 'TEXT',

        /*
         * PV1-Diagnostik
         */
        'pv1CalculatedPower' => 'REAL',
        'pv1PowerDifference' => 'REAL',
        'pv1PowerDifferencePercent' => 'REAL',
        'pv1PowerAgeSeconds' => 'INTEGER',
        'pv1VoltageAgeSeconds' => 'INTEGER',
        'pv1CurrentAgeSeconds' => 'INTEGER',
        'pv1MaxAgeSeconds' => 'INTEGER',
        'pv1DataQuality' => 'TEXT',
        'pv1DataFreshness' => 'TEXT',

        /*
         * PV2-Diagnostik
         */
        'pv2CalculatedPower' => 'REAL',
        'pv2PowerDifference' => 'REAL',
        'pv2PowerDifferencePercent' => 'REAL',
        'pv2PowerAgeSeconds' => 'INTEGER',
        'pv2VoltageAgeSeconds' => 'INTEGER',
        'pv2CurrentAgeSeconds' => 'INTEGER',
        'pv2MaxAgeSeconds' => 'INTEGER',
        'pv2DataQuality' => 'TEXT',
        'pv2DataFreshness' => 'TEXT',

        /*
         * Netzdiagnostik
         */
        'gridPowerFactor' => 'REAL',
        'gridCalculatedPower' => 'REAL',
        'gridPowerDifference' => 'REAL',
        'gridPowerDifferencePercent' => 'REAL',
        'gridPowerAgeSeconds' => 'INTEGER',
        'gridVoltageAgeSeconds' => 'INTEGER',
        'gridCurrentAgeSeconds' => 'INTEGER',
        'gridPowerFactorAgeSeconds' => 'INTEGER',
        'gridMaxAgeSeconds' => 'INTEGER',
        'gridDataQuality' => 'TEXT',
        'gridDataFreshness' => 'TEXT',

        /*
         * MQTT-Statistik des gerade exportierten Minutenintervalls
         */
        'snapshotCount' => 'INTEGER',
        'deltaCount' => 'INTEGER',
        'lastSnapshot' => 'INTEGER',
        'lastSnapshotAgeSeconds' => 'INTEGER',
        'snapshotFreshness' => 'TEXT',
    ];

    public function __construct(string $filename)
    {
        $this->filename = $filename;
    }

    /**
     * Speichert einen Messpunkt.
     *
     * Der timestamp ist der regelmäßige Minuten-Slot und zugleich der
     * eindeutige Primärschlüssel. Ein eventuell doppelt exportierter Slot
     * wird aktualisiert; fehlende Zeitpunkte werden nie erzeugt.
     */
    public function write(array $row): void
    {
        try {
            $this->initialize();

            if ($this->insertStatement === null) {
                throw new RuntimeException(
                    'SQLite-Insert-Statement wurde nicht initialisiert.'
                );
            }

            foreach (self::COLUMNS as $column => $type) {
                $value = $row[$column] ?? null;

                $this->insertStatement->bindValue(
                    ':' . $column,
                    $this->normalizeValue($value, $type),
                    $this->getPdoType($value, $type)
                );
            }

            $this->insertStatement->execute();
        } catch (PDOException $exception) {
            throw new RuntimeException(
                sprintf(
                    'SQLite-Messpunkt konnte nicht gespeichert werden: %s',
                    $this->filename
                ),
                0,
                $exception
            );
        }
    }

    /**
     * Liefert den Datenbank-Dateinamen.
     */
    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * Initialisiert Datenbank, Schema und vorbereitetes Insert-Statement.
     */
    private function initialize(): void
    {
        if ($this->database !== null) {
            return;
        }

        $directory = dirname($this->filename);

        if (!is_dir($directory)) {
            $created = mkdir(
                $directory,
                0777,
                true
            );

            if (!$created && !is_dir($directory)) {
                throw new RuntimeException(
                    sprintf(
                        'Datenbank-Verzeichnis konnte nicht erstellt werden: %s',
                        $directory
                    )
                );
            }
        }

        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException(
                'PDO-SQLite ist in dieser PHP-Installation nicht verfügbar.'
            );
        }

        $this->database = new PDO(
            'sqlite:' . $this->filename,
            null,
            null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        /*
         * WAL ist für künftige parallele Lesezugriffe vorbereitet, etwa
         * durch ein Dashboard oder ein separates Auswertungsskript.
         */
        $this->database->exec(
            'PRAGMA journal_mode = WAL'
        );

        /*
         * Bei kurzzeitiger Datenbanksperre maximal fünf Sekunden warten,
         * statt den Writer sofort scheitern zu lassen.
         */
        $this->database->exec(
            'PRAGMA busy_timeout = 5000'
        );

        $this->createSchema();

        $this->ensureColumns();

        $this->insertStatement = $this->database->prepare(
            $this->buildInsertSql()
        );
    }

    /**
     * Erzeugt die Messwerttabelle beim ersten Start.
     */
    private function createSchema(): void
    {
        if ($this->database === null) {
            throw new RuntimeException(
                'SQLite-Verbindung ist nicht verfügbar.'
            );
        }

        $definitions = [];

        foreach (self::COLUMNS as $column => $type) {
            if ($column === 'timestamp') {
                $definitions[] =
                    '"' . $column . '" INTEGER PRIMARY KEY';

                continue;
            }

            $definitions[] =
                '"' . $column . '" ' . $type;
        }

        $this->database->exec(
            sprintf(
                'CREATE TABLE IF NOT EXISTS "measurements" (%s)',
                implode(', ', $definitions)
            )
        );

        $this->database->exec(
            'CREATE INDEX IF NOT EXISTS '
            . '"idx_measurements_datetime" '
            . 'ON "measurements" ("datetime")'
        );
    }

    /**
     * Ergänzt künftig neu hinzukommende Spalten automatisch.
     *
     * Damit bleibt die Datenbank bei einer späteren Erweiterung des
     * Datenmodells verwendbar, ohne eine bestehende Historie zu löschen.
     */
    private function ensureColumns(): void
    {
        if ($this->database === null) {
            throw new RuntimeException(
                'SQLite-Verbindung ist nicht verfügbar.'
            );
        }

        $existingColumns = [];

        $statement = $this->database->query(
            'PRAGMA table_info("measurements")'
        );

        foreach ($statement as $column) {
            $existingColumns[$column['name']] = true;
        }

        foreach (self::COLUMNS as $column => $type) {
            if (isset($existingColumns[$column])) {
                continue;
            }

            /*
             * timestamp muss bei einer neuen Datenbank bereits als
             * Primärschlüssel angelegt worden sein.
             */
            if ($column === 'timestamp') {
                throw new RuntimeException(
                    'Bestehende SQLite-Tabelle enthält keinen timestamp-Primärschlüssel.'
                );
            }

            $this->database->exec(
                sprintf(
                    'ALTER TABLE "measurements" ADD COLUMN "%s" %s',
                    $column,
                    $type
                )
            );
        }
    }

    /**
     * Baut ein UPDATE-fähiges Insert-Statement.
     *
     * Der Fall eines doppelten Slots ist selten, aber möglich, etwa nach
     * einem manuellen Neustart innerhalb derselben Minute. In diesem Fall
     * wird genau derselbe Datensatz aktualisiert statt eine zweite Zeile
     * anzulegen.
     */
    private function buildInsertSql(): string
    {
        $columns = array_keys(self::COLUMNS);

        $quotedColumns = array_map(
            static fn (string $column): string =>
                '"' . $column . '"',
            $columns
        );

        $placeholders = array_map(
            static fn (string $column): string =>
                ':' . $column,
            $columns
        );

        $updateColumns = [];

        foreach ($columns as $column) {
            if ($column === 'timestamp') {
                continue;
            }

            $updateColumns[] = sprintf(
                '"%s" = excluded."%s"',
                $column,
                $column
            );
        }

        return sprintf(
            'INSERT INTO "measurements" (%s) VALUES (%s) '
            . 'ON CONFLICT("timestamp") DO UPDATE SET %s',
            implode(', ', $quotedColumns),
            implode(', ', $placeholders),
            implode(', ', $updateColumns)
        );
    }

    /**
     * Wandelt Werte für SQLite in passende PHP-Werte um.
     *
     * Null bleibt bewusst Null. So bleibt in SQLite erkennbar, ob ein
     * Diagnosewert unbekannt war, statt ihn mit einem echten Nullwert
     * gleichzusetzen.
     */
    private function normalizeValue(
        mixed $value,
        string $type
    ): mixed {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'INTEGER' => (int) $value,
            'REAL' => (float) $value,
            default => (string) $value,
        };
    }

    /**
     * Liefert den passenden PDO-Bindungstyp.
     */
    private function getPdoType(
        mixed $value,
        string $type
    ): int {
        if ($value === null) {
            return PDO::PARAM_NULL;
        }

        if ($type === 'INTEGER') {
            return PDO::PARAM_INT;
        }

        return PDO::PARAM_STR;
    }
}
