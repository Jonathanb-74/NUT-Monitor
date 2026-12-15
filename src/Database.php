<?php

declare(strict_types=1);

namespace NutMonitor;

use PDO;
use RuntimeException;

/**
 * Connexion SQLite et migrations du schéma.
 *
 * La version du schéma est suivie par PRAGMA user_version : chaque entrée
 * de MIGRATIONS fait passer la base à la version suivante. Ne jamais
 * modifier une migration existante, toujours en ajouter une nouvelle.
 */
final class Database
{
    /** Délai d'attente si la base est verrouillée par l'autre processus (ms). */
    private const BUSY_TIMEOUT_MS = 5000;

    /**
     * Ouvre la base.
     *
     * @param bool $migrate true pour le démon : crée la base si besoin, active WAL
     *                      et applique les migrations. false pour le site web :
     *                      la base doit déjà exister.
     */
    public static function connect(string $path, bool $migrate = false): PDO
    {
        if (!$migrate && !is_file($path)) {
            throw new RuntimeException(
                "Base de données absente ($path). Le démon de collecte a-t-il été démarré ?"
            );
        }
        if ($migrate) {
            $dir = dirname($path);
            if (!is_dir($dir) || !is_writable($dir)) {
                throw new RuntimeException(
                    "Le dossier $dir doit exister et être accessible en écriture "
                    . '(SQLite y crée aussi les fichiers -wal et -shm).'
                );
            }
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => (int) ceil(self::BUSY_TIMEOUT_MS / 1000),
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
        $pdo->exec('PRAGMA foreign_keys = ON');

        if ($migrate) {
            // Le mode WAL est mémorisé dans le fichier : lecteurs (Apache) et
            // écrivain (démon) ne se bloquent plus mutuellement.
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            self::migrate($pdo);
        }

        return $pdo;
    }

    /**
     * Applique les migrations manquantes.
     *
     * @return int nombre de migrations appliquées
     */
    public static function migrate(PDO $pdo): int
    {
        $current = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        $migrations = self::migrations();
        $applied = 0;

        foreach ($migrations as $version => $statements) {
            if ($version <= $current) {
                continue;
            }
            $pdo->beginTransaction();
            try {
                foreach ($statements as $sql) {
                    $pdo->exec($sql);
                }
                $pdo->exec('PRAGMA user_version = ' . $version);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw new RuntimeException("Échec de la migration $version : " . $e->getMessage(), 0, $e);
            }
            $applied++;
        }

        return $applied;
    }

    /**
     * @return array<int, list<string>> version => requêtes
     */
    private static function migrations(): array
    {
        return [
            1 => [
                'CREATE TABLE ups (
                    id          INTEGER PRIMARY KEY,
                    ident       TEXT NOT NULL UNIQUE,
                    label       TEXT NOT NULL,
                    created_at  INTEGER NOT NULL
                )',
                'CREATE TABLE measurements (
                    id               INTEGER PRIMARY KEY,
                    ups_id           INTEGER NOT NULL REFERENCES ups(id),
                    ts               INTEGER NOT NULL,
                    battery_charge   REAL,
                    battery_runtime  INTEGER,
                    battery_voltage  REAL,
                    input_voltage    REAL,
                    output_voltage   REAL,
                    input_frequency  REAL,
                    ups_load         REAL,
                    ups_realpower    REAL,
                    ups_power        REAL,
                    ups_temperature  REAL,
                    ups_status       TEXT
                )',
                'CREATE INDEX idx_measurements_ups_ts ON measurements(ups_id, ts)',
                // Liste figée ici : la migration 1 ne doit pas changer si Metrics évolue.
                'CREATE TABLE measurements_hourly (
                    ups_id       INTEGER NOT NULL REFERENCES ups(id),
                    hour_ts      INTEGER NOT NULL,
                    samples      INTEGER NOT NULL,
                    battery_charge_avg REAL,  battery_charge_min REAL,  battery_charge_max REAL,
                    battery_runtime_avg REAL, battery_runtime_min REAL, battery_runtime_max REAL,
                    battery_voltage_avg REAL, battery_voltage_min REAL, battery_voltage_max REAL,
                    input_voltage_avg REAL,   input_voltage_min REAL,   input_voltage_max REAL,
                    output_voltage_avg REAL,  output_voltage_min REAL,  output_voltage_max REAL,
                    input_frequency_avg REAL, input_frequency_min REAL, input_frequency_max REAL,
                    ups_load_avg REAL,        ups_load_min REAL,        ups_load_max REAL,
                    ups_realpower_avg REAL,   ups_realpower_min REAL,   ups_realpower_max REAL,
                    ups_power_avg REAL,       ups_power_min REAL,       ups_power_max REAL,
                    ups_temperature_avg REAL, ups_temperature_min REAL, ups_temperature_max REAL,
                    last_status  TEXT,
                    PRIMARY KEY (ups_id, hour_ts)
                ) WITHOUT ROWID',
                'CREATE TABLE events (
                    id          INTEGER PRIMARY KEY,
                    ups_id      INTEGER NOT NULL REFERENCES ups(id),
                    ts          INTEGER NOT NULL,
                    type        TEXT NOT NULL,
                    severity    TEXT NOT NULL,
                    old_status  TEXT,
                    new_status  TEXT,
                    message     TEXT NOT NULL,
                    ended_ts    INTEGER
                )',
                'CREATE INDEX idx_events_ups_ts ON events(ups_id, ts)',
                'CREATE INDEX idx_events_type_ts ON events(type, ts)',
                'CREATE TABLE ups_state (
                    ups_id           INTEGER PRIMARY KEY REFERENCES ups(id),
                    ts               INTEGER NOT NULL,
                    last_success_ts  INTEGER,
                    reachable        INTEGER NOT NULL,
                    status           TEXT,
                    last_error       TEXT,
                    vars_json        TEXT
                )',
                'CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT) WITHOUT ROWID',
            ],
        ];
    }

    public static function getMeta(PDO $pdo, string $key): ?string
    {
        $stmt = $pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    public static function setMeta(PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?)
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute([$key, $value]);
    }
}
