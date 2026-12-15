<?php

declare(strict_types=1);

namespace NutMonitor;

use PDO;

/**
 * Requêtes en lecture seule pour le tableau de bord et l'API.
 * Seuls les onduleurs présents dans la configuration sont exposés.
 */
final class Repository
{
    /** Périodes des graphiques : durée (s) et pas de regroupement (s). */
    public const PERIODS = [
        '1h'  => ['duration' => 3600,        'step' => 0],     // 0 = intervalle de collecte
        '3h'  => ['duration' => 3 * 3600,    'step' => 0],
        '6h'  => ['duration' => 6 * 3600,    'step' => 60],
        '24h' => ['duration' => 86400,       'step' => 120],
        '7d'  => ['duration' => 7 * 86400,   'step' => 900],
        '30d' => ['duration' => 30 * 86400,  'step' => 3600],
        '1y'  => ['duration' => 365 * 86400, 'step' => 86400],
    ];

    /** Séries renvoyées pour les graphiques. */
    private const SERIES = ['battery_charge', 'ups_load', 'input_voltage', 'output_voltage', 'battery_runtime'];

    /** @var array<string, int>|null identifiant => ups.id */
    private ?array $ids = null;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
    ) {
    }

    /** Vrai si l'identifiant correspond à un onduleur configuré. */
    public function has(string $ident): bool
    {
        return isset($this->config->ups[$ident]);
    }

    /**
     * Dernier état de chaque onduleur configuré.
     *
     * @return list<array<string, mixed>>
     */
    public function states(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.* FROM ups_state s JOIN ups u ON u.id = s.ups_id WHERE u.ident = ?'
        );

        $now = time();
        $result = [];
        foreach ($this->config->ups as $ident => $ups) {
            $stmt->execute([$ident]);
            $row = $stmt->fetch() ?: null;
            $vars = $row !== null && $row['vars_json'] !== null
                ? (json_decode((string) $row['vars_json'], true) ?: [])
                : [];

            $reachable = $row === null ? null : (bool) $row['reachable'];
            $status = $row['status'] ?? null;
            $lastSuccess = isset($row['last_success_ts']) ? (int) $row['last_success_ts'] : null;
            $lastAttempt = isset($row['ts']) ? (int) $row['ts'] : null;

            // Plus aucune tentative depuis 3 intervalles : le démon est probablement arrêté.
            $stale = $lastAttempt === null || $now - $lastAttempt > 3 * $this->config->interval;

            $level = match (true) {
                $row === null, $stale => 'unknown',
                default               => UpsStatus::level($status, (bool) $reachable),
            };

            $load = self::num($vars['ups.load'] ?? null);
            $nominal = self::num($vars['ups.power.nominal'] ?? null);

            $result[] = [
                'ident'              => $ident,
                'label'              => $ups->label,
                'reachable'          => $reachable,
                'stale'              => $stale,
                'level'              => $level,
                'status'             => $status,
                'status_label'       => $reachable === false ? 'Injoignable' : UpsStatus::describe($status),
                'last_attempt_ts'    => $lastAttempt,
                'last_success_ts'    => $lastSuccess,
                'last_error'         => $row['last_error'] ?? null,
                'battery_charge'     => self::num($vars['battery.charge'] ?? null),
                'battery_charge_low' => self::num($vars['battery.charge.low'] ?? null),
                'battery_runtime'    => self::num($vars['battery.runtime'] ?? null),
                'ups_load'           => $load,
                // Puissance apparente estimée quand l'onduleur ne fournit pas ups.power.
                'power_va'           => self::num($vars['ups.power'] ?? null)
                    ?? ($load !== null && $nominal !== null ? round($load * $nominal / 100) : null),
                'power_nominal'      => $nominal,
                'input_voltage'      => self::num($vars['input.voltage'] ?? null),
                'output_voltage'     => self::num($vars['output.voltage'] ?? null),
                'model'              => self::model($vars),
            ];
        }

        return $result;
    }

    /**
     * Série temporelle pour les graphiques. Combine agrégats horaires et
     * mesures brutes, regroupés par pas de temps (moyenne pondérée).
     * Un trou (onduleur injoignable, démon arrêté) est matérialisé par un point vide.
     *
     * @return array{period: string, step: int, from: int, to: int, points: list<array<string, int|float|null>>}
     */
    public function series(string $ident, string $period): array
    {
        $def = self::PERIODS[$period];
        // Jamais plus fin que l'intervalle de collecte (sinon chaque point serait vu comme un trou).
        $step = max($def['step'], $this->config->interval);
        $now = time();
        $from = $now - $def['duration'];
        $upsId = $this->upsId($ident);

        $hourlyCols = $rawCols = $outCols = [];
        foreach (self::SERIES as $col) {
            $hourlyCols[] = "{$col}_avg AS $col";
            $rawCols[] = $col;
            // Moyenne pondérée par le nombre d'échantillons, en ignorant les NULL.
            $outCols[] = "SUM(n * $col) / NULLIF(SUM(CASE WHEN $col IS NULL THEN 0 ELSE n END), 0) AS $col";
        }

        $sql = sprintf(
            'SELECT (t / :step) * :step AS t, %s FROM (
                SELECT hour_ts AS t, samples AS n, %s FROM measurements_hourly
                WHERE ups_id = :ups AND hour_ts >= :from
                UNION ALL
                SELECT ts AS t, 1 AS n, %s FROM measurements
                WHERE ups_id = :ups AND ts >= :from
             ) GROUP BY 1 ORDER BY 1',
            implode(', ', $outCols),
            implode(', ', $hourlyCols),
            implode(', ', $rawCols),
        );

        $points = [];
        if ($upsId !== null) {
            $stmt = $this->pdo->prepare($sql);
            self::bind($stmt, ['step' => $step, 'ups' => $upsId, 'from' => $from]);
            $stmt->execute();

            $previous = null;
            foreach ($stmt as $row) {
                $t = (int) $row['t'];
                // Coupure dans les données : point vide pour que la courbe s'interrompe.
                if ($previous !== null && $t - $previous > 2.5 * $step) {
                    $points[] = ['t' => $previous + $step] + array_fill_keys(self::SERIES, null);
                }
                $point = ['t' => $t];
                foreach (self::SERIES as $col) {
                    $point[$col] = $row[$col] === null ? null : round((float) $row[$col], 2);
                }
                $points[] = $point;
                $previous = $t;
            }
        }

        return ['period' => $period, 'step' => $step, 'from' => $from, 'to' => $now, 'points' => $points];
    }

    /**
     * Journal des événements, du plus récent au plus ancien.
     *
     * @return array{page: int, pages: int, total: int, items: list<array<string, mixed>>}
     */
    public function events(?string $ident, int $page, int $perPage): array
    {
        [$where, $params] = $this->upsFilter($ident);

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM events e JOIN ups u ON u.id = e.ups_id WHERE $where");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);

        $stmt = $this->pdo->prepare(
            "SELECT u.ident, e.ts, e.ended_ts, e.type, e.severity, e.old_status, e.new_status, e.message
             FROM events e JOIN ups u ON u.id = e.ups_id
             WHERE $where
             ORDER BY e.ts DESC, e.id DESC
             LIMIT $perPage OFFSET " . (($page - 1) * $perPage)
        );
        $stmt->execute($params);

        $now = time();
        $items = [];
        foreach ($stmt as $row) {
            $isEpisode = in_array($row['type'], [UpsStatus::EPISODE_ON_BATTERY, UpsStatus::EPISODE_UNREACHABLE], true);
            $ended = $row['ended_ts'] === null ? null : (int) $row['ended_ts'];
            $items[] = [
                'ups'        => $row['ident'],
                'ups_label'  => $this->config->ups[$row['ident']]->label,
                'ts'         => (int) $row['ts'],
                'type'       => $row['type'],
                'severity'   => $row['severity'],
                'message'    => $row['message'],
                'old_status' => $row['old_status'],
                'new_status' => $row['new_status'],
                // Durée des épisodes (coupure secteur, perte de liaison) ; « en cours » si non terminé.
                'duration'   => $isEpisode ? ($ended ?? $now) - (int) $row['ts'] : null,
                'ongoing'    => $isEpisode && $ended === null,
            ];
        }

        return ['page' => $page, 'pages' => $pages, 'total' => $total, 'items' => $items];
    }

    /**
     * Statistiques des coupures secteur sur les N derniers jours, par onduleur.
     *
     * @return list<array<string, mixed>>
     */
    public function stats(int $days = 30): array
    {
        $now = time();
        $from = $now - $days * 86400;

        // Temps sur batterie compté uniquement à l'intérieur de la fenêtre.
        $stmt = $this->pdo->prepare(
            'SELECT
                SUM(CASE WHEN e.ts >= :from THEN 1 ELSE 0 END) AS outages,
                SUM(MIN(COALESCE(e.ended_ts, :now), :now) - MAX(e.ts, :from)) AS total,
                MAX(COALESCE(e.ended_ts, :now) - e.ts) AS longest
             FROM events e JOIN ups u ON u.id = e.ups_id
             WHERE u.ident = :ident AND e.type = :type AND COALESCE(e.ended_ts, :now) > :from'
        );

        $result = [];
        foreach ($this->config->ups as $ident => $ups) {
            self::bind($stmt, [
                'from'  => $from,
                'now'   => $now,
                'ident' => $ident,
                'type'  => UpsStatus::EPISODE_ON_BATTERY,
            ]);
            $stmt->execute();
            $row = $stmt->fetch() ?: [];
            $result[] = [
                'ident'          => $ident,
                'label'          => $ups->label,
                'days'           => $days,
                'outages'        => (int) ($row['outages'] ?? 0),
                'battery_time'   => (int) ($row['total'] ?? 0),
                'longest_outage' => isset($row['longest']) ? (int) $row['longest'] : null,
            ];
        }

        return $result;
    }

    /**
     * Toutes les variables NUT du dernier relevé réussi.
     *
     * @return array{ident: string, label: string, ts: ?int, vars: array<string, string>}
     */
    public function details(string $ident): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.last_success_ts, s.vars_json FROM ups_state s JOIN ups u ON u.id = s.ups_id WHERE u.ident = ?'
        );
        $stmt->execute([$ident]);
        $row = $stmt->fetch() ?: null;

        $vars = $row !== null && $row['vars_json'] !== null
            ? (json_decode((string) $row['vars_json'], true) ?: [])
            : [];
        ksort($vars);

        return [
            'ident' => $ident,
            'label' => $this->config->ups[$ident]->label,
            'ts'    => isset($row['last_success_ts']) ? (int) $row['last_success_ts'] : null,
            'vars'  => $vars,
        ];
    }

    // ------------------------------------------------------------------

    private function upsId(string $ident): ?int
    {
        if ($this->ids === null) {
            $this->ids = [];
            foreach ($this->pdo->query('SELECT id, ident FROM ups') as $row) {
                $this->ids[(string) $row['ident']] = (int) $row['id'];
            }
        }
        return $this->ids[$ident] ?? null;
    }

    /**
     * Filtre SQL sur un onduleur précis ou sur tous les onduleurs configurés.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function upsFilter(?string $ident): array
    {
        $idents = $ident !== null ? [$ident] : array_keys($this->config->ups);
        $placeholders = implode(', ', array_fill(0, count($idents), '?'));
        return ["u.ident IN ($placeholders)", array_map('strval', $idents)];
    }

    /**
     * Lie les paramètres avec leur vrai type. Indispensable avec SQLite : un
     * entier passé en texte (comportement par défaut de execute([...])) fausse
     * les comparaisons dans les expressions sans colonne, ex. COALESCE(x, :now) > :from.
     *
     * @param array<string, int|string> $params
     */
    private static function bind(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }

    /**
     * Fabricant + modèle, sans doublon (« EATON » + « Eaton 3P 1700 » → « Eaton 3P 1700 »).
     *
     * @param array<string, string> $vars
     */
    private static function model(array $vars): ?string
    {
        $mfr = trim($vars['device.mfr'] ?? $vars['ups.mfr'] ?? '');
        $model = trim($vars['device.model'] ?? $vars['ups.model'] ?? '');
        if ($mfr !== '' && stripos($model, $mfr) === 0) {
            $mfr = '';
        }
        return trim("$mfr $model") ?: null;
    }

    private static function num(mixed $value): int|float|null
    {
        if ($value === null || !is_numeric($value)) {
            return null;
        }
        $f = (float) $value;
        return $f == (int) $f ? (int) $f : $f;
    }
}
