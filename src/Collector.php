<?php

declare(strict_types=1);

namespace NutMonitor;

use PDO;
use Throwable;

/**
 * Collecte périodique : pour chaque onduleur, lit les variables NUT,
 * enregistre une mesure, détecte les changements de statut et met à jour
 * le snapshot « dernier état ».
 */
final class Collector
{
    /** @var array<string, NutClient> connexions persistantes, par identifiant */
    private array $clients = [];

    /** @var array<string, int> identifiant config => ups.id */
    private array $upsIds = [];

    /**
     * Dernier état connu, relu depuis ups_state au démarrage pour que les
     * changements survenus pendant un redémarrage du démon soient détectés.
     *
     * @var array<string, array{status: ?string, reachable: ?bool}>
     */
    private array $state = [];

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Enregistre les onduleurs de la config en base et recharge leur dernier état.
     */
    public function init(): void
    {
        $upsert = $this->pdo->prepare(
            'INSERT INTO ups (ident, label, created_at) VALUES (?, ?, ?)
             ON CONFLICT(ident) DO UPDATE SET label = excluded.label'
        );
        $select = $this->pdo->prepare(
            'SELECT u.id, s.status, s.reachable
             FROM ups u LEFT JOIN ups_state s ON s.ups_id = u.id
             WHERE u.ident = ?'
        );

        foreach ($this->config->ups as $ident => $ups) {
            $upsert->execute([$ident, $ups->label, time()]);
            $select->execute([$ident]);
            $row = $select->fetch();

            $this->upsIds[$ident] = (int) $row['id'];
            $this->state[$ident] = [
                'status'    => $row['status'],
                'reachable' => $row['reachable'] === null ? null : (bool) $row['reachable'],
            ];
            $this->clients[$ident] = new NutClient($ups, $this->config->nutTimeout);

            $this->logger->info(sprintf(
                'Onduleur « %s » (%s) : %s',
                $ups->label,
                $ups->address(),
                match (true) {
                    $row['reachable'] === 0 || $row['reachable'] === '0' => 'injoignable au dernier passage',
                    $row['status'] === null => 'jamais collecté',
                    default => 'dernier statut ' . $row['status'],
                },
            ));
        }
    }

    /**
     * Un passage de collecte sur tous les onduleurs. Une erreur sur l'un
     * n'empêche pas de traiter les autres.
     */
    public function collectAll(): void
    {
        foreach ($this->config->ups as $ident => $ups) {
            try {
                $this->collect($ups);
            } catch (Throwable $e) {
                $this->logger->error("[$ident] Erreur inattendue : " . $e->getMessage());
            }
        }
    }

    /** Ferme proprement les connexions NUT (arrêt du démon). */
    public function close(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }
    }

    private function collect(UpsConfig $ups): void
    {
        $ident = $ups->ident;
        $now = time();

        try {
            $vars = $this->clients[$ident]->listVars();
        } catch (NutException $e) {
            $this->recordFailure($ups, $now, $e->getMessage());
            return;
        }

        $status = UpsStatus::normalize($vars['ups.status'] ?? null);
        $values = Metrics::fromVars($vars);
        $upsId = $this->upsIds[$ident];
        $previous = $this->state[$ident];

        $this->pdo->beginTransaction();
        try {
            // Mesure
            $columns = array_keys($values);
            $sql = sprintf(
                'INSERT INTO measurements (ups_id, ts, %s, ups_status) VALUES (?, ?, %s, ?)',
                implode(', ', $columns),
                implode(', ', array_fill(0, count($columns), '?')),
            );
            $this->pdo->prepare($sql)->execute([$upsId, $now, ...array_values($values), $status]);

            // Retour de l'onduleur après une période injoignable
            if ($previous['reachable'] === false) {
                $this->addEvent($upsId, $now, 'COMMOK', 'info', 'Onduleur de nouveau joignable', null, $status);
                $this->closeEpisode($upsId, UpsStatus::EPISODE_UNREACHABLE, $now);
                $this->logger->info("[$ident] Onduleur de nouveau joignable");
            }

            // Changements de statut
            if ($status !== null && $status !== $previous['status']) {
                foreach (UpsStatus::diff($previous['status'], $status, $this->config->recordChargeEvents) as $event) {
                    $this->addEvent(
                        $upsId,
                        $now,
                        $event['type'],
                        $event['severity'],
                        $event['message'],
                        $previous['status'],
                        $status,
                    );
                    if ($event['type'] === 'ONLINE') {
                        $this->closeEpisode($upsId, UpsStatus::EPISODE_ON_BATTERY, $now);
                    }
                    $this->logEvent($ident, $event['severity'], $event['message'], $previous['status'], $status);
                }
            }

            // Snapshot
            $this->pdo->prepare(
                'INSERT INTO ups_state (ups_id, ts, last_success_ts, reachable, status, last_error, vars_json)
                 VALUES (?, ?, ?, 1, ?, NULL, ?)
                 ON CONFLICT(ups_id) DO UPDATE SET
                    ts = excluded.ts, last_success_ts = excluded.last_success_ts, reachable = 1,
                    status = excluded.status, last_error = NULL, vars_json = excluded.vars_json'
            )->execute([
                $upsId,
                $now,
                $now,
                $status,
                json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        // L'état en mémoire n'est mis à jour qu'une fois la transaction validée.
        $this->state[$ident] = [
            'status'    => $status ?? $previous['status'],
            'reachable' => true,
        ];

        $this->logger->debug(sprintf(
            '[%s] %s — batterie %s %%, autonomie %s s, charge %s %%',
            $ident,
            $status ?? '?',
            $values['battery_charge'] ?? '?',
            $values['battery_runtime'] ?? '?',
            $values['ups_load'] ?? '?',
        ));
    }

    /**
     * L'onduleur n'a pas pu être lu (réseau, accès refusé, pilote déconnecté…).
     * Le dernier statut et les dernières variables sont conservés dans le snapshot.
     */
    private function recordFailure(UpsConfig $ups, int $now, string $error): void
    {
        $ident = $ups->ident;
        $upsId = $this->upsIds[$ident];
        $wasReachable = $this->state[$ident]['reachable'] !== false;

        $this->pdo->beginTransaction();
        try {
            if ($wasReachable) {
                $this->addEvent(
                    $upsId,
                    $now,
                    UpsStatus::EPISODE_UNREACHABLE,
                    'critical',
                    'Onduleur injoignable : ' . $error,
                    $this->state[$ident]['status'],
                    null,
                );
            }

            $this->pdo->prepare(
                'INSERT INTO ups_state (ups_id, ts, last_success_ts, reachable, status, last_error, vars_json)
                 VALUES (?, ?, NULL, 0, NULL, ?, NULL)
                 ON CONFLICT(ups_id) DO UPDATE SET ts = excluded.ts, reachable = 0, last_error = excluded.last_error'
            )->execute([$upsId, $now, $error]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->state[$ident]['reachable'] = false;

        // On ne répète pas l'avertissement à chaque passage.
        if ($wasReachable) {
            $this->logger->warning("[$ident] Onduleur injoignable : $error");
        } else {
            $this->logger->debug("[$ident] Toujours injoignable : $error");
        }
    }

    private function addEvent(
        int $upsId,
        int $ts,
        string $type,
        string $severity,
        string $message,
        ?string $oldStatus,
        ?string $newStatus,
    ): void {
        $this->pdo->prepare(
            'INSERT INTO events (ups_id, ts, type, severity, old_status, new_status, message)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$upsId, $ts, $type, $severity, $oldStatus, $newStatus, $message]);
    }

    /** Renseigne la fin des épisodes encore ouverts (sur batterie, injoignable). */
    private function closeEpisode(int $upsId, string $type, int $ts): void
    {
        $this->pdo->prepare(
            'UPDATE events SET ended_ts = ? WHERE ups_id = ? AND type = ? AND ended_ts IS NULL'
        )->execute([$ts, $upsId, $type]);
    }

    private function logEvent(string $ident, string $severity, string $message, ?string $old, string $new): void
    {
        $text = sprintf('[%s] %s (%s → %s)', $ident, $message, $old ?? '—', $new);
        match ($severity) {
            'critical' => $this->logger->error($text),
            'warning'  => $this->logger->warning($text),
            default    => $this->logger->info($text),
        };
    }
}
