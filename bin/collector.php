<?php
/**
 * Démon de collecte NUT Monitor, prévu pour tourner sous supervisord.
 *
 *   php bin/collector.php          # boucle infinie
 *   php bin/collector.php --once   # un seul passage (test / diagnostic)
 *
 * Arrêt propre sur SIGTERM / SIGINT (supervisorctl stop, Ctrl+C).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use NutMonitor\Collector;
use NutMonitor\Database;
use NutMonitor\Logger;
use NutMonitor\Maintenance;

try {
    /** @var \NutMonitor\Config $config */
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' [ERROR] Configuration : ' . $e->getMessage() . "\n");
    exit(1);
}

$logger = new Logger($config->logLevel);
$once = in_array('--once', $argv, true);

// --- Signaux -----------------------------------------------------------------
$running = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $stop = static function (int $signal) use (&$running, $logger): void {
        $logger->info('Signal ' . ($signal === SIGTERM ? 'SIGTERM' : 'SIGINT') . ' reçu, arrêt en cours…');
        $running = false;
    };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGINT, $stop);
} else {
    $logger->warning("Extension pcntl absente : l'arrêt ne sera pas propre (mais sans risque pour la base).");
}

// --- Initialisation ------------------------------------------------------------
try {
    $pdo = Database::connect($config->database, migrate: true);
    $collector = new Collector($config, $pdo, $logger);
    $maintenance = new Maintenance($config, $pdo, $logger);
    $collector->init();
} catch (Throwable $e) {
    $logger->error('Démarrage impossible : ' . $e->getMessage());
    exit(1);
}

$logger->info(sprintf(
    'Démarrage du démon (PID %d) : %d onduleur(s), intervalle %d s, base %s',
    getmypid(),
    count($config->ups),
    $config->interval,
    $config->database,
));

// --- Boucle principale -------------------------------------------------------------
while ($running) {
    $cycleStart = microtime(true);

    $collector->collectAll();

    if ($running && $maintenance->isDue(time())) {
        try {
            $maintenance->run(time());
        } catch (Throwable $e) {
            $logger->error('Maintenance : ' . $e->getMessage());
        }
    }

    if ($once) {
        break;
    }

    // Attente jusqu'au prochain passage, par tranches courtes pour réagir vite à un signal.
    $next = $cycleStart + $config->interval;
    while ($running && ($remaining = $next - microtime(true)) > 0) {
        usleep((int) (min($remaining, 0.5) * 1_000_000));
    }
}

$collector->close();
$logger->info('Démon arrêté.');
exit(0);
