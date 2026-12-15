<?php
/**
 * Point d'entrée commun : autoloader sans Composer et chargement de la configuration.
 *
 * Usage : $config = require __DIR__ . '/../src/bootstrap.php';
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'NutMonitor\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Chemin de la config : variable d'environnement NUT_MONITOR_CONFIG si définie (tests),
// sinon config/config.php.
$configPath = getenv('NUT_MONITOR_CONFIG') ?: dirname(__DIR__) . '/config/config.php';

$config = \NutMonitor\Config::load($configPath);
date_default_timezone_set($config->timezone);

return $config;
