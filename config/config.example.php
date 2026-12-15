<?php
/**
 * Configuration de NUT Monitor.
 *
 * Copier ce fichier en config/config.php puis l'adapter :
 *   cp config/config.example.php config/config.php
 *
 * config.php contient des mots de passe : il ne doit pas être versionné
 * et ne doit être lisible que par le démon et Apache (voir README).
 */

declare(strict_types=1);

return [
    // Fuseau horaire utilisé pour l'affichage (les dates sont stockées en UTC).
    'timezone' => 'Europe/Paris',

    // Base SQLite : HORS du DocumentRoot. Le dossier doit être accessible en
    // écriture par l'utilisateur du démon (SQLite y crée aussi les fichiers -wal et -shm).
    'database' => __DIR__ . '/../data/nut-monitor.sqlite',

    // Intervalle entre deux collectes, en secondes.
    'interval' => 30,

    // Délai maximal pour une connexion ou une réponse NUT, en secondes.
    'nut_timeout' => 5,

    // Niveau de log du démon : debug, info, warning, error.
    'log_level' => 'info',

    // Les mesures brutes plus anciennes sont agrégées par heure (moyenne, min, max).
    'raw_retention_days' => 7,

    // Les agrégats horaires plus anciens sont supprimés.
    'hourly_retention_days' => 365,

    // Durée de conservation des événements, en jours (0 = illimitée).
    'events_retention_days' => 0,

    // Enregistrer aussi les événements « En charge » / « En décharge » (CHRG, DISCHRG).
    // Désactivé par défaut car ces drapeaux changent souvent.
    'record_charge_events' => false,

    // Onduleurs à superviser. La clé (ici « nas ») identifie l'onduleur dans
    // l'historique : ne pas la changer une fois la collecte lancée.
    'ups' => [
        'nas' => [
            'label'    => 'Onduleur NAS',
            'host'     => '192.168.1.10', // IP du NAS Synology
            'port'     => 3493,
            'name'     => 'ups',          // nom de l'onduleur côté NUT (« ups » sur Synology)
            'user'     => 'monuser',
            'password' => 'secret',
        ],
        // 'bureau' => [
        //     'label'    => 'Onduleur bureau',
        //     'host'     => '192.168.1.20',
        //     'port'     => 3493,
        //     'name'     => 'ups',
        //     'user'     => 'monuser',
        //     'password' => 'secret',
        // ],
    ],
];
