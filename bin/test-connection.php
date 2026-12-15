<?php
/**
 * Test de connexion NUT : affiche les variables de chaque onduleur configuré.
 *
 * Usage :
 *   php bin/test-connection.php           # tous les onduleurs
 *   php bin/test-connection.php nas       # seulement l'onduleur « nas »
 *
 * Code de sortie : 0 si tout est joignable, 1 sinon.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use NutMonitor\NutClient;
use NutMonitor\NutException;
use NutMonitor\UpsConfig;

try {
    /** @var \NutMonitor\Config $config */
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
} catch (Throwable $e) {
    fwrite(STDERR, 'Configuration : ' . $e->getMessage() . "\n");
    exit(1);
}

// Variables enregistrées par le démon : on signale celles qui manquent.
const COLLECTED_VARS = [
    'battery.charge', 'battery.runtime', 'battery.voltage',
    'input.voltage', 'output.voltage', 'input.frequency',
    'ups.load', 'ups.realpower', 'ups.power', 'ups.temperature', 'ups.status',
];

$filter = $argv[1] ?? null;
$targets = $config->ups;
if ($filter !== null) {
    if (!isset($targets[$filter])) {
        fwrite(STDERR, "Onduleur « $filter » absent de la configuration. Disponibles : "
            . implode(', ', array_keys($targets)) . "\n");
        exit(1);
    }
    $targets = [$filter => $targets[$filter]];
}

$failures = 0;
foreach ($targets as $ups) {
    if (!testUps($ups, $config->nutTimeout)) {
        $failures++;
    }
}

echo "\n" . ($failures === 0
    ? 'Tous les onduleurs ont répondu.'
    : "$failures onduleur(s) en erreur.") . "\n";
exit($failures === 0 ? 0 : 1);

function testUps(UpsConfig $ups, float $timeout): bool
{
    echo "\n=== {$ups->label} ({$ups->ident}) — {$ups->address()} ===\n";

    $client = new NutClient($ups, $timeout);
    $start = microtime(true);

    try {
        $client->connect();
        $vars = $client->listVars();
    } catch (NutException $e) {
        echo 'ÉCHEC : ' . $e->getMessage() . "\n";

        // Nom d'onduleur inconnu : on liste ceux que le serveur connaît.
        if ($e->nutCode === 'UNKNOWN-UPS') {
            try {
                $names = $client->listUps();
                echo 'Onduleurs déclarés sur ce serveur : '
                    . ($names === [] ? '(aucun)' : implode(', ', array_keys($names))) . "\n";
            } catch (NutException) {
                // diagnostic facultatif
            }
        }
        $client->close();
        return false;
    }

    $ms = (int) round((microtime(true) - $start) * 1000);
    echo 'Connexion OK en ' . $ms . ' ms — ' . count($vars) . " variables\n\n";

    $width = max(array_map('strlen', array_keys($vars)) ?: [0]);
    foreach ($vars as $name => $value) {
        echo '  ' . str_pad($name, $width) . '  ' . $value . "\n";
    }

    $missing = array_diff(COLLECTED_VARS, array_keys($vars));
    echo "\nVariables collectées présentes : " . (count(COLLECTED_VARS) - count($missing))
        . '/' . count(COLLECTED_VARS) . "\n";
    if ($missing !== []) {
        echo 'Absentes (stockées à NULL) : ' . implode(', ', $missing) . "\n";
    }

    // Vérifie que la connexion persistante est réutilisable.
    try {
        $client->listVars();
        echo "Deuxième lecture sur la même connexion : OK\n";
    } catch (NutException $e) {
        echo 'Deuxième lecture : ÉCHEC — ' . $e->getMessage() . "\n";
        return false;
    } finally {
        $client->close();
    }

    return true;
}
