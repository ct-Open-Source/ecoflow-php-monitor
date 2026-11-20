<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor - Dashboard
|--------------------------------------------------------------------------
|
| Datei : dashboard/DashboardData.php
|
| Rein lesende Datenaufbereitung für das Web-Dashboard.
|
| - SQLite wird mit PRAGMA query_only = ON geöffnet.
| - Tagesenergie wird mit EnergyCalculator/EnergyIntegrationPolicy
|   berechnet, also nach denselben Regeln wie report.php.
| - Lücken werden nicht interpoliert.
| - Abgeschlossene Tage werden in dashboard/cache/ zwischengespeichert.
|
*/

declare(strict_types=1);

use EcoFlow\EnergyCalculator;
use EcoFlow\EnergyIntegrationPolicy;

final class DashboardData
{
    private const CACHE_VERSION = 4;

    /** Ein Wert gilt als neu gemessen, wenn er jünger als eine Minute ist. */
    private const FRESH_AGE_SECONDS = 60;

    private const AGG_VERSION = 1;

    private const BAND_WIDTH_W = 50;

    private const BANDS = 16; // 0 ... 800 W

    /** Ab dieser Leistung des einen Moduls wird das andere geprüft. */
    private const MODULE_CHECK_MIN_W = 20.0;

    /** Ab dieser Leistung gilt ein Messpunkt als "Erzeugung". */
    private const PRODUCTION_THRESHOLD_W = 5.0;

    private PDO $db;

    private DateTimeZone $tz;

    private EnergyIntegrationPolicy $policy;

    public function __construct(
        private string $projectDir
    ) {
        $this->tz = new DateTimeZone('Europe/Berlin');

        $file = $projectDir . '/database/ecoflow.sqlite';

        if (!is_file($file)) {
            throw new RuntimeException('SQLite-Datenbank nicht gefunden.');
        }

        $this->db = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA query_only = ON');
        $this->db->exec('PRAGMA busy_timeout = 3000');

        $this->policy = new EnergyIntegrationPolicy();
    }

    /* ------------------------------------------------------------------ */
    /* Öffentliche Endpunkte                                              */
    /* ------------------------------------------------------------------ */

    public function live(): array
    {
        $latestFile = $this->projectDir . '/exports/latest.json';
        $latest = null;

        if (is_file($latestFile)) {
            $latest = json_decode(
                (string) file_get_contents($latestFile),
                true
            );
        }

        $today = (new DateTimeImmutable('now', $this->tz))->format('Y-m-d');

        $todayData = $this->day($today);

        return [
            'serverTime' => time(),
            'latest' => $latest,
            'today' => $todayData,
            'alerts' => $this->alerts(),
        ];
    }

    public function day(string $date): array
    {
        $this->assertDate($date);

        $rows = $this->rowsForDay($date);
        $summary = $this->summarize($date, $rows);

        $series = [];
        foreach ($rows as $r) {
            $series[] = [
                (int) $r['timestamp'],
                $this->num($r['pv1Power']),
                $this->num($r['pv2Power']),
                $this->num($r['pvTotalPower']),
                $this->tempOrNull($r['temperature']),
                $r['pv1PowerAgeSeconds'] === null ? null : (int) $r['pv1PowerAgeSeconds'],
                $r['pv2PowerAgeSeconds'] === null ? null : (int) $r['pv2PowerAgeSeconds'],
            ];
        }

        return [
            'date' => $date,
            'summary' => $summary,
            'series' => $series,
        ];
    }

    /**
     * Tageszusammenfassungen aller Tage mit Messwerten.
     */
    public function days(): array
    {
        $today = (new DateTimeImmutable('now', $this->tz))->format('Y-m-d');
        $cache = $this->loadCache();
        $changed = false;

        $result = [];
        foreach ($this->availableDates() as $date) {
            if ($date !== $today && isset($cache[$date])) {
                $result[] = $cache[$date];
                continue;
            }

            $summary = $this->summarize($date, $this->rowsForDay($date));
            $result[] = $summary;

            if ($date !== $today) {
                $cache[$date] = $summary;
                $changed = true;
            }
        }

        if ($changed) {
            $this->saveCache($cache);
        }

        return [
            'days' => $result,
            'appReferences' => count($this->appReferences()),
        ];
    }

    /**
     * Durchschnittliche Leistung je Viertelstunde, getrennt nach Monat.
     * Gemittelt wird nur über vorhandene Messpunkte.
     */
    public function profile(): array
    {
        $sum = [];
        $cnt = [];
        $days = [];

        foreach ($this->aggregates() as $date => $a) {
            $month = substr($date, 0, 7);
            $days[$month] = ($days[$month] ?? 0) + 1;
            for ($k = 0; $k < 96; $k++) {
                $sum[$month][$k] = ($sum[$month][$k] ?? 0) + $a['s'][$k];
                $cnt[$month][$k] = ($cnt[$month][$k] ?? 0) + $a['c'][$k];
            }
        }

        $months = [];
        foreach ($sum as $month => $slots) {
            $values = [];
            for ($k = 0; $k < 96; $k++) {
                $values[] = $cnt[$month][$k] > 0
                    ? round($slots[$k] / $cnt[$month][$k], 1)
                    : null;
            }
            $months[] = ['month' => $month, 'days' => $days[$month], 'values' => $values];
        }

        return ['slotMinutes' => 15, 'months' => $months];
    }

    /**
     * Wie viele Stunden der Wechselrichter in welchem Leistungsband lief.
     * Jeder Messpunkt steht für eine Minute.
     */
    public function distribution(): array
    {
        $perMonth = [];
        $max = ['power' => 0.0, 'timestamp' => null];

        foreach ($this->aggregates() as $date => $a) {
            $month = substr($date, 0, 7);
            $perMonth[$month] ??= array_fill(0, self::BANDS, 0);
            foreach ($a['b'] as $k => $minutes) {
                $perMonth[$month][$k] += $minutes;
            }
            if ($a['mx'] > $max['power']) {
                $max = ['power' => $a['mx'], 'timestamp' => $a['mt']];
            }
        }

        $months = [];
        foreach ($perMonth as $month => $minutes) {
            $months[] = [
                'month' => $month,
                'hours' => array_map(fn ($m) => round($m / 60, 2), $minutes),
            ];
        }

        return [
            'bandWidth' => self::BAND_WIDTH_W,
            'limitW' => 800,
            'thresholdW' => self::PRODUCTION_THRESHOLD_W,
            'max' => $max,
            'months' => $months,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Warnungen                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Prüft auf Zustände, die sonst unbemerkt bleiben:
     * - keine neuen Messwerte, obwohl tagsüber welche kommen müssten
     * - ein Modul liefert keinen Strom, während das andere erzeugt
     * - Sicherung fehlt, ist fehlgeschlagen oder zu alt
     */
    public function alerts(): array
    {
        $alerts = [];
        $now = time();

        /* --- Datenfluss --------------------------------------------- */
        $lastRow = $this->db->query(
            'SELECT "timestamp", "pv1PowerAgeSeconds", "pv2PowerAgeSeconds"
             FROM "measurements" ORDER BY "timestamp" DESC LIMIT 1'
        )->fetch();
        $last = $lastRow ? $this->lastReportTime($lastRow) : null;
        if ($last !== null) {
            $age = $now - (int) $last;
            $window = $this->typicalDataWindow();
            $tod = $this->secondsSinceMidnight($now);

            if ($age > 86400) {
                $alerts[] = [
                    'level' => 'critical',
                    'title' => 'Keine Messwerte seit ' . $this->formatDuration($age),
                    'text' => 'Letzter Messpunkt am ' . $this->fmt((int) $last, 'd.m.Y \u\m H:i') . ' Uhr. Logger-Dienst, WLAN und Wechselrichter prüfen.',
                ];
            } elseif ($window !== null && $age > 1800
                && $tod >= $window[0] + 2700 && $tod <= $window[1] - 2700) {
                $alerts[] = [
                    'level' => 'warning',
                    'title' => 'Seit ' . $this->fmt((int) $last, 'H:i') . ' Uhr keine neuen Messwerte',
                    'text' => 'Normalerweise kommen um diese Uhrzeit Daten. Logger-Dienst, WLAN und Wechselrichter prüfen.',
                ];
            }

            /* --- Module --------------------------------------------- */
            $lastDate = $this->fmt((int) $lastRow['timestamp'], 'Y-m-d');
            $rows = $this->rowsForDay($lastDate);
            $alerts = array_merge($alerts, $this->moduleAlerts($lastDate, $rows));
        }

        /* --- Sicherung ---------------------------------------------- */
        $alerts = array_merge($alerts, $this->backupAlerts($now));

        return $alerts;
    }

    /**
     * Zeitpunkt der letzten echten Meldung: Zeitstempel des Messpunkts
     * minus Alter des jüngeren Leistungswerts. Der Logger schreibt den
     * letzten Wert nach einem Abbruch noch bis zu 20 Minuten fort.
     */
    private function lastReportTime(array $row): int
    {
        $ages = array_filter(
            [$row['pv1PowerAgeSeconds'] ?? null, $row['pv2PowerAgeSeconds'] ?? null],
            fn ($v) => $v !== null && is_numeric($v)
        );

        return (int) $row['timestamp'] - ($ages ? (int) min($ages) : 0);
    }

    private function moduleAlerts(string $date, array $rows): array
    {
        $alerts = [];
        $names = [1 => 'Modul 1', 2 => 'Modul 2'];

        foreach ([1 => 2, 2 => 1] as $dead => $alive) {
            $n = 0;
            $zero = 0;
            $aliveMax = 0.0;
            $voltSum = 0.0;
            $voltN = 0;

            foreach ($rows as $r) {
                $pa = (float) ($r['pv' . $alive . 'Power'] ?? 0);
                if ($pa < self::MODULE_CHECK_MIN_W) {
                    continue;
                }
                $n++;
                $aliveMax = max($aliveMax, $pa);
                if ((float) ($r['pv' . $dead . 'Power'] ?? 0) < 1.0) {
                    $zero++;
                }
                if ($r['pv' . $dead . 'Voltage'] !== null) {
                    $voltSum += (float) $r['pv' . $dead . 'Voltage'];
                    $voltN++;
                }
            }

            if ($n >= 10 && $zero / $n >= 0.9) {
                $volt = $voltN ? $voltSum / $voltN : null;
                $hint = ($volt !== null && $volt < 5)
                    ? sprintf(' Am Eingang liegen nur %s V an – vermutlich ist das Modul nicht angeschlossen oder das Kabel unterbrochen.', number_format($volt, 1, ',', '.'))
                    : ' Verschattung, Stecker und Kabel prüfen.';
                $alerts[] = [
                    'level' => 'critical',
                    'title' => $names[$dead] . ' liefert keinen Strom',
                    'text' => sprintf(
                        'Am %s erzeugte %s bis zu %d W, %s dagegen nichts.%s',
                        $this->fmtDate($date),
                        $names[$alive],
                        (int) round($aliveMax),
                        $names[$dead],
                        $hint
                    ),
                ];
            }
        }

        return $alerts;
    }

    private function backupAlerts(int $now): array
    {
        $file = __DIR__ . '/cache/backup-status.json';
        if (!is_file($file)) {
            return [[
                'level' => 'warning',
                'title' => 'Noch keine Datensicherung',
                'text' => 'Die nächtliche Sicherung ist noch nicht gelaufen (systemd/ecoflow-backup.timer).',
            ]];
        }

        $st = json_decode((string) file_get_contents($file), true);
        if (!is_array($st)) {
            return [];
        }

        if (empty($st['ok'])) {
            return [[
                'level' => 'critical',
                'title' => 'Datensicherung fehlgeschlagen',
                'text' => ($st['message'] ?? 'Unbekannter Fehler') . ' (' . $this->fmt((int) ($st['time'] ?? 0), 'd.m.Y H:i') . ' Uhr)',
            ]];
        }

        $age = $now - (int) ($st['time'] ?? 0);
        if ($age > 36 * 3600) {
            return [[
                'level' => 'warning',
                'title' => 'Letzte Datensicherung vor ' . $this->formatDuration($age),
                'text' => 'Die Sicherung läuft normalerweise jede Nacht. Ist die Sicherungs-SSD eingebunden?',
            ]];
        }

        return [];
    }

    /**
     * Typisches Zeitfenster (Sekunden seit Mitternacht), in dem Messwerte
     * kommen: Median von erstem und letztem Messpunkt der letzten 7 Tage.
     */
    private function typicalDataWindow(): ?array
    {
        $today = (new DateTimeImmutable('now', $this->tz))->format('Y-m-d');
        $stmt = $this->db->query(
            'SELECT substr("datetime", 1, 10) AS d, MIN("timestamp") AS f, MAX("timestamp") AS l
             FROM "measurements" GROUP BY d ORDER BY d DESC LIMIT 8'
        );

        $first = [];
        $lastT = [];
        foreach ($stmt as $r) {
            if ($r['d'] === $today) {
                continue;
            }
            $first[] = $this->secondsSinceMidnight((int) $r['f']);
            $lastT[] = $this->secondsSinceMidnight((int) $r['l']);
        }

        if (count($first) < 3) {
            return null;
        }

        sort($first);
        sort($lastT);

        return [$first[intdiv(count($first), 2)], $lastT[intdiv(count($lastT), 2)]];
    }

    /* ------------------------------------------------------------------ */
    /* Tagesaggregate (Zwischenspeicher)                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Je Tag: Leistungssumme und Anzahl je Viertelstunde, Minuten je
     * Leistungsband und Tagesmaximum. Abgeschlossene Tage werden
     * zwischengespeichert, nur der heutige Tag wird jedes Mal gelesen.
     */
    private function aggregates(): array
    {
        static $result = null;
        if ($result !== null) {
            return $result;
        }

        $today = (new DateTimeImmutable('now', $this->tz))->format('Y-m-d');
        $file = __DIR__ . '/cache/aggregates.json';
        $cache = [];

        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && ($data['version'] ?? null) === self::AGG_VERSION) {
                $cache = $data['days'] ?? [];
            }
        }

        $changed = false;
        $result = [];

        foreach ($this->availableDates() as $date) {
            if ($date !== $today && isset($cache[$date])) {
                $result[$date] = $cache[$date];
                continue;
            }

            $agg = $this->aggregateDay($this->rowsForDay($date));
            $result[$date] = $agg;

            if ($date !== $today) {
                $cache[$date] = $agg;
                $changed = true;
            }
        }

        if ($changed) {
            ksort($cache);
            $this->writeJson($file, ['version' => self::AGG_VERSION, 'days' => $cache]);
        }

        return $result;
    }

    private function aggregateDay(array $rows): array
    {
        $s = array_fill(0, 96, 0.0);
        $c = array_fill(0, 96, 0);
        $b = array_fill(0, self::BANDS, 0);
        $mx = 0.0;
        $mt = null;

        foreach ($rows as $r) {
            if ($r['pvTotalPower'] === null) {
                continue;
            }
            $p = (float) $r['pvTotalPower'];
            $ts = (int) $r['timestamp'];
            $k = intdiv($this->secondsSinceMidnight($ts), 900);

            $s[$k] += $p;
            $c[$k]++;

            if ($p >= self::PRODUCTION_THRESHOLD_W) {
                $b[min(self::BANDS - 1, (int) floor($p / self::BAND_WIDTH_W))]++;
            }
            if ($p > $mx) {
                $mx = $p;
                $mt = $ts;
            }
        }

        return [
            's' => array_map(fn ($v) => round($v, 1), $s),
            'c' => $c,
            'b' => $b,
            'mx' => round($mx, 1),
            'mt' => $mt,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Tageszusammenfassung                                               */
    /* ------------------------------------------------------------------ */

    private function summarize(string $date, array $rows): array
    {
        $calculator = new EnergyCalculator($this->policy);
        $energy = $calculator->calculate($rows);

        // Aufteilung auf die Module: dieselben zugelassenen Intervalle
        // (einschließlich Ausschluss nachlaufender Fortschreibungen),
        // Trapezregel auf PV1 bzw. PV2.
        $rows = array_values($rows);
        $trailing = $calculator->trailingCarryOverFlags($rows);
        $pv1Wh = 0.0;
        $pv2Wh = 0.0;
        $prev = null;
        foreach ($rows as $idx => $row) {
            if ($prev !== null) {
                $eval = $this->policy->evaluate($prev, $row);
                if ($eval['integratable'] && !$trailing[$idx]) {
                    $h = $eval['intervalSeconds'] / 3600;
                    $pv1Wh += ((float) $prev['pv1Power'] + (float) $row['pv1Power']) / 2 * $h;
                    $pv2Wh += ((float) $prev['pv2Power'] + (float) $row['pv2Power']) / 2 * $h;
                }
            }
            $prev = $row;
        }

        $max = null;
        $maxPv1 = null;
        $maxPv2 = null;
        $first = null;
        $last = null;
        $tempMax = null;
        $productionRows = 0;
        $freshRows = 0;

        foreach ($rows as $row) {
            $p = $this->num($row['pvTotalPower']);
            if ($p !== null && ($max === null || $p > $max['power'])) {
                $max = ['power' => $p, 'timestamp' => (int) $row['timestamp']];
            }
            $p1 = $this->num($row['pv1Power']);
            if ($p1 !== null && ($maxPv1 === null || $p1 > $maxPv1)) {
                $maxPv1 = $p1;
            }
            $p2 = $this->num($row['pv2Power']);
            if ($p2 !== null && ($maxPv2 === null || $p2 > $maxPv2)) {
                $maxPv2 = $p2;
            }
            if ($p !== null && $p >= self::PRODUCTION_THRESHOLD_W) {
                $first ??= (int) $row['timestamp'];
                $last = (int) $row['timestamp'];
                $productionRows++;
                $age = min(
                    $row['pv1PowerAgeSeconds'] ?? PHP_INT_MAX,
                    $row['pv2PowerAgeSeconds'] ?? PHP_INT_MAX
                );
                if ($age < self::FRESH_AGE_SECONDS) {
                    $freshRows++;
                }
            }
            $t = $this->tempOrNull($row['temperature']);
            if ($t !== null && ($tempMax === null || $t > $tempMax)) {
                $tempMax = $t;
            }
        }

        $refs = $this->appReferences();
        $appKwh = isset($refs[$date]) ? (float) $refs[$date] : null;
        $kwh = $energy['integratableEnergyWh'] / 1000;

        $span = ($first !== null && $last !== null) ? ($last - $first) / 60 + 1 : 0;

        return [
            'date' => $date,
            'points' => count($rows),
            'energyKwh' => round($kwh, 4),
            'pv1Kwh' => round($pv1Wh / 1000, 4),
            'pv2Kwh' => round($pv2Wh / 1000, 4),
            'freshShare' => $energy['integratableEnergyWh'] > 0
                ? round($energy['freshEnergyWh'] / $energy['integratableEnergyWh'], 3)
                : null,
            'excludedIntervals' => $energy['excludedIntervalCount'],
            'integratedIntervals' => $energy['integratableIntervalCount'],
            'maxPower' => $max ? round($max['power'], 1) : null,
            'maxTime' => $max ? $max['timestamp'] : null,
            'maxPv1' => $maxPv1 !== null ? round($maxPv1, 1) : null,
            'maxPv2' => $maxPv2 !== null ? round($maxPv2, 1) : null,
            'firstProduction' => $first,
            'lastProduction' => $last,
            // Anteil der Minuten zwischen erster und letzter Erzeugung,
            // für die ein Messpunkt existiert.
            'coverage' => $span > 0
                ? round(min(1, $this->countBetween($rows, $first, $last) / $span), 3)
                : null,
            'tempMax' => $tempMax,
            // Anteil der Erzeugungsminuten mit neu gemeldetem Leistungswert
            'freshMinutesShare' => $productionRows > 0
                ? round($freshRows / $productionRows, 3)
                : null,
            'appKwh' => $appKwh,
            'appDiffPercent' => ($appKwh !== null && $appKwh > 0)
                ? round(($kwh - $appKwh) / $appKwh * 100, 2)
                : null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Hilfsfunktionen                                                    */
    /* ------------------------------------------------------------------ */

    private function rowsForDay(string $date): array
    {
        $from = new DateTimeImmutable($date . ' 00:00:00', $this->tz);
        $to = $from->modify('+1 day');

        $stmt = $this->db->prepare(
            'SELECT "timestamp", "datetime", "pv1Power", "pv2Power",
                    "pvTotalPower", "pv1PowerAgeSeconds", "pv2PowerAgeSeconds",
                    "pv1Voltage", "pv2Voltage", "temperature"
             FROM "measurements"
             WHERE "timestamp" >= :f AND "timestamp" < :t
             ORDER BY "timestamp"'
        );
        $stmt->execute([':f' => $from->getTimestamp(), ':t' => $to->getTimestamp()]);

        return $stmt->fetchAll();
    }

    private function availableDates(): array
    {
        $row = $this->db->query(
            'SELECT MIN("timestamp") AS f, MAX("timestamp") AS l FROM "measurements"'
        )->fetch();

        if (!$row || $row['f'] === null) {
            return [];
        }

        // Nur Tage, an denen es tatsächlich Messpunkte gibt.
        $stmt = $this->db->query('SELECT DISTINCT substr("datetime", 1, 10) AS d FROM "measurements" ORDER BY d');

        return array_column($stmt->fetchAll(), 'd');
    }

    private function countBetween(array $rows, int $from, int $to): int
    {
        $n = 0;
        foreach ($rows as $r) {
            $ts = (int) $r['timestamp'];
            if ($ts >= $from && $ts <= $to) {
                $n++;
            }
        }
        return $n;
    }

    private function appReferences(): array
    {
        static $refs = null;

        if ($refs === null) {
            $file = $this->projectDir . '/config/app-references.php';
            $refs = is_file($file) ? (array) require $file : [];
        }

        return $refs;
    }

    private function num(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }

    /** Die Temperatur 0 tritt nur bei fehlendem Wert auf (nachts). */
    private function tempOrNull(mixed $v): ?float
    {
        return ($v === null || (float) $v == 0.0) ? null : (float) $v;
    }

    private function assertDate(string $date): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || DateTimeImmutable::createFromFormat('!Y-m-d', $date) === false) {
            throw new InvalidArgumentException('Ungültiges Datum.');
        }
    }

    private function cacheFile(): string
    {
        return __DIR__ . '/cache/days.json';
    }

    private function loadCache(): array
    {
        $file = $this->cacheFile();
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (!is_array($data) || ($data['version'] ?? null) !== self::CACHE_VERSION
            || ($data['refsHash'] ?? null) !== $this->refsHash()) {
            return [];
        }

        return $data['days'] ?? [];
    }

    private function saveCache(array $days): void
    {
        ksort($days);
        $this->writeJson($this->cacheFile(), [
            'version' => self::CACHE_VERSION,
            'refsHash' => $this->refsHash(),
            'days' => $days,
        ]);
    }

    private function writeJson(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return;
        }

        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($data)) !== false) {
            @rename($tmp, $file);
        }
    }

    private function secondsSinceMidnight(int $ts): int
    {
        $dt = (new DateTimeImmutable('@' . $ts))->setTimezone($this->tz);

        return (int) $dt->format('G') * 3600 + (int) $dt->format('i') * 60 + (int) $dt->format('s');
    }

    private function fmt(int $ts, string $format): string
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone($this->tz)->format($format);
    }

    private function fmtDate(string $date): string
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->tz)->format('d.m.Y');
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 7200) {
            return intdiv($seconds, 60) . ' Minuten';
        }
        if ($seconds < 2 * 86400) {
            return intdiv($seconds, 3600) . ' Stunden';
        }

        return intdiv($seconds, 86400) . ' Tagen';
    }

    /** Ändern sich die App-Referenzwerte, wird der Cache neu aufgebaut. */
    private function refsHash(): string
    {
        return md5(json_encode($this->appReferences()));
    }
}
