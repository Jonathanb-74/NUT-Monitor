<?php

declare(strict_types=1);

namespace NutMonitor;

use PDO;
use Throwable;

/**
 * Maintenance périodique de la base :
 *  - agrégation horaire des mesures brutes de plus de N jours, puis suppression ;
 *  - purge des agrégats de plus de M jours ;
 *  - purge facultative des événements.
 */
final class Maintenance
{
    private const META_LAST_RUN = 'last_maintenance_ts';

    /** Intervalle entre deux maintenances (s). */
    public const INTERVAL = 3600;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Logger $logger,
    ) {
    }

    /** Vrai si la dernière maintenance date de plus d'une heure. */
    public function isDue(int $now): bool
    {
        $last = (int) (Database::getMeta($this->pdo, self::META_LAST_RUN) ?? 0);
        return $now - $last >= self::INTERVAL;
    }

    public function run(int $now): void
    {
        $start = microtime(true);

        $this->pdo->beginTransaction();
        try {
            [$hours, $raw] = $this->aggregate($now);
            $hourlyPurged = $this->purgeHourly($now);
            $eventsPurged = $this->purgeEvents($now);
            Database::setMeta($this->pdo, self::META_LAST_RUN, (string) $now);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        // Met à jour les statistiques de l'optimiseur SQLite (rapide si rien n'a changé).
        $this->pdo->exec('PRAGMA optimize');

        $this->logger->info(sprintf(
            'Maintenance : %d mesure(s) brute(s) agrégée(s) en %d heure(s), %d agrégat(s) et %d événement(s) purgé(s) (%d ms)',
            $raw,
            $hours,
            $hourlyPurged,
            $eventsPurged,
            (int) round((microtime(true) - $start) * 1000),
        ));
    }

    /**
     * Agrège par heure les mesures brutes antérieures à la limite, puis les supprime.
     * La limite est arrondie à l'heure pour ne traiter que des heures complètes.
     *
     * @return array{0: int, 1: int} [heures créées, mesures supprimées]
     */
    private function aggregate(int $now): array
    {
        $cutoff = intdiv($now - $this->config->rawRetentionDays * 86400, 3600) * 3600;

        $columns = ['ups_id', 'hour_ts', 'samples'];
        $selects = ['ups_id', '(ts / 3600) * 3600 AS h', 'COUNT(*)'];
        foreach (Metrics::COLUMNS as $col) {
            array_push($columns, "{$col}_avg", "{$col}_min", "{$col}_max");
            array_push($selects, "AVG($col)", "MIN($col)", "MAX($col)");
        }
        $columns[] = 'last_status';
        // Statut de la dernière mesure de l'heure.
        $selects[] = '(SELECT m2.ups_status FROM measurements m2
                       WHERE m2.ups_id = m.ups_id AND m2.ts >= (m.ts / 3600) * 3600
                         AND m2.ts < (m.ts / 3600) * 3600 + 3600
                       ORDER BY m2.ts DESC LIMIT 1)';

        // INSERT OR IGNORE : une heure déjà agrégée n'est pas écrasée (cas
        // théorique d'une mesure arrivée après coup, par ex. horloge recalée).
        $sql = sprintf(
            'INSERT OR IGNORE INTO measurements_hourly (%s)
             SELECT %s FROM measurements m WHERE ts < :cutoff GROUP BY ups_id, h',
            implode(', ', $columns),
            implode(', ', $selects),
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['cutoff' => $cutoff]);
        $hours = $stmt->rowCount();

        $stmt = $this->pdo->prepare('DELETE FROM measurements WHERE ts < ?');
        $stmt->execute([$cutoff]);

        return [$hours, $stmt->rowCount()];
    }

    private function purgeHourly(int $now): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM measurements_hourly WHERE hour_ts < ?');
        $stmt->execute([$now - $this->config->hourlyRetentionDays * 86400]);
        return $stmt->rowCount();
    }

    private function purgeEvents(int $now): int
    {
        if ($this->config->eventsRetentionDays === 0) {
            return 0;
        }
        // Un épisode encore en cours n'est jamais supprimé.
        $stmt = $this->pdo->prepare(
            'DELETE FROM events WHERE ts < ? AND NOT (type IN (?, ?) AND ended_ts IS NULL)'
        );
        $stmt->execute([
            $now - $this->config->eventsRetentionDays * 86400,
            UpsStatus::EPISODE_ON_BATTERY,
            UpsStatus::EPISODE_UNREACHABLE,
        ]);
        return $stmt->rowCount();
    }
}
