<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor - Dashboard-API (nur lesend)
|--------------------------------------------------------------------------
|
| api.php?action=live
| api.php?action=day&date=YYYY-MM-DD
| api.php?action=days
| api.php?action=profile
| api.php?action=distribution
|
*/

declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');

$projectDir = dirname(__DIR__, 2);

require $projectDir . '/vendor/autoload.php';
require dirname(__DIR__) . '/DashboardData.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $data = new DashboardData($projectDir);

    $action = (string) ($_GET['action'] ?? 'live');

    $result = match ($action) {
        'live' => $data->live(),
        'day' => $data->day((string) ($_GET['date'] ?? '')),
        'days' => $data->days(),
        'profile' => $data->profile(),
        'distribution' => $data->distribution(),
        default => throw new InvalidArgumentException('Unbekannte Aktion.'),
    };

    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    error_log('[dashboard] ' . $e->getMessage());
    echo json_encode(['error' => 'Interner Fehler, siehe Journal.'], JSON_UNESCAPED_UNICODE);
}
