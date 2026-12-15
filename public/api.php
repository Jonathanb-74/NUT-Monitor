<?php
/**
 * API JSON en lecture seule.
 *
 *   api.php?action=status
 *   api.php?action=series&ups=nas&period=24h      (1h, 3h, 6h, 24h, 7d, 30d, 1y)
 *   api.php?action=events&page=1[&ups=nas]
 *   api.php?action=stats
 *   api.php?action=details&ups=nas
 */

declare(strict_types=1);

use NutMonitor\Database;
use NutMonitor\Repository;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Envoie la réponse JSON et termine. */
function respond(mixed $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $code): never
{
    respond(['error' => $message], $code);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    fail('Méthode non autorisée', 405);
}

try {
    /** @var \NutMonitor\Config $config */
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
    $repo = new Repository($config, Database::connect($config->database));
} catch (Throwable $e) {
    error_log('nut-monitor : ' . $e->getMessage());
    fail('Service indisponible : ' . $e->getMessage(), 503);
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';

/** Paramètre « ups » validé contre la configuration. */
$upsParam = static function (bool $required) use ($repo): ?string {
    $ups = $_GET['ups'] ?? null;
    if ($ups === null || $ups === '') {
        if ($required) {
            fail("Paramètre 'ups' manquant", 400);
        }
        return null;
    }
    if (!is_string($ups) || !$repo->has($ups)) {
        fail('Onduleur inconnu', 404);
    }
    return $ups;
};

try {
    switch ($action) {
        case 'status':
            respond([
                'now'      => time(),
                'interval' => $config->interval,
                'ups'      => $repo->states(),
            ]);

        case 'series':
            $ups = $upsParam(true);
            $period = $_GET['period'] ?? '24h';
            if (!is_string($period) || !isset(Repository::PERIODS[$period])) {
                fail('Période invalide', 400);
            }
            respond($repo->series($ups, $period));

        case 'events':
            $ups = $upsParam(false);
            $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            respond($repo->events($ups, $page === false ? 1 : $page, 25));

        case 'stats':
            respond(['days' => 30, 'ups' => $repo->stats(30)]);

        case 'details':
            respond($repo->details($upsParam(true)));

        default:
            fail('Action inconnue', 400);
    }
} catch (Throwable $e) {
    error_log('nut-monitor : ' . $e->getMessage());
    fail('Erreur interne', 500);
}
