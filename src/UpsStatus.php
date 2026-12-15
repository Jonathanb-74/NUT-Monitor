<?php

declare(strict_types=1);

namespace NutMonitor;

/**
 * Interprétation de la variable ups.status (drapeaux séparés par des espaces,
 * ex. « OL CHRG », « OB DISCHRG LB ») : libellés FR et événements de changement.
 */
final class UpsStatus
{
    // Types d'événements « épisode » : ils restent ouverts jusqu'à leur fin (ended_ts).
    public const EPISODE_ON_BATTERY = 'ONBATT';
    public const EPISODE_UNREACHABLE = 'COMMLOST';

    /** Libellé FR de chaque drapeau NUT. */
    private const FLAG_LABELS = [
        'OL'      => 'Sur secteur',
        'OB'      => 'Sur batterie',
        'LB'      => 'Batterie faible',
        'HB'      => 'Batterie haute',
        'RB'      => 'Batterie à remplacer',
        'CHRG'    => 'En charge',
        'DISCHRG' => 'En décharge',
        'BYPASS'  => 'Bypass',
        'CAL'     => 'Calibration',
        'OFF'     => 'Sortie coupée',
        'OVER'    => 'Surcharge',
        'TRIM'    => 'Abaissement de tension',
        'BOOST'   => 'Rehaussement de tension',
        'FSD'     => 'Arrêt forcé',
        'ALARM'   => 'Alarme',
        'ECO'     => 'Mode éco',
    ];

    /**
     * Événements déclenchés par l'apparition (« on ») ou la disparition (« off »)
     * d'un drapeau : [type, gravité, message].
     */
    private const TRANSITIONS = [
        'OB' => [
            'on'  => [self::EPISODE_ON_BATTERY, 'warning', 'Passage sur batterie'],
            'off' => ['ONLINE', 'info', 'Retour secteur'],
        ],
        'LB' => [
            'on'  => ['LOWBATT', 'critical', 'Batterie faible'],
            'off' => ['LOWBATT_END', 'info', 'Fin de l\'alerte batterie faible'],
        ],
        'RB' => [
            'on'  => ['REPLBATT', 'warning', 'Remplacement batterie conseillé'],
            'off' => ['REPLBATT_END', 'info', 'Fin de l\'alerte remplacement batterie'],
        ],
        'OVER' => [
            'on'  => ['OVERLOAD', 'critical', 'Surcharge de l\'onduleur'],
            'off' => ['OVERLOAD_END', 'info', 'Fin de surcharge'],
        ],
        'FSD' => [
            'on'  => ['FSD', 'critical', 'Arrêt forcé (FSD) demandé'],
        ],
        'OFF' => [
            'on'  => ['OFF', 'critical', 'Sortie de l\'onduleur coupée'],
            'off' => ['OFF_END', 'info', 'Sortie de l\'onduleur rétablie'],
        ],
        'BYPASS' => [
            'on'  => ['BYPASS', 'warning', 'Passage en bypass'],
            'off' => ['BYPASS_END', 'info', 'Fin du bypass'],
        ],
        'ALARM' => [
            'on'  => ['ALARM', 'warning', 'Alarme onduleur'],
            'off' => ['ALARM_END', 'info', 'Fin de l\'alarme onduleur'],
        ],
        'CAL' => [
            'on'  => ['CAL', 'info', 'Calibration de la batterie en cours'],
            'off' => ['CAL_END', 'info', 'Calibration de la batterie terminée'],
        ],
        'TRIM' => [
            'on'  => ['TRIM', 'info', 'Tension secteur haute : abaissement (TRIM)'],
        ],
        'BOOST' => [
            'on'  => ['BOOST', 'info', 'Tension secteur basse : rehaussement (BOOST)'],
        ],
    ];

    /** Transitions bavardes, enregistrées seulement si record_charge_events = true. */
    private const CHARGE_TRANSITIONS = [
        'CHRG'    => ['on' => ['CHRG', 'info', 'Batterie en charge']],
        'DISCHRG' => ['on' => ['DISCHRG', 'info', 'Batterie en décharge']],
    ];

    /**
     * Normalise une valeur de ups.status (espaces superflus, majuscules).
     */
    public static function normalize(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }
        $flags = self::flags($status);
        return $flags === [] ? null : implode(' ', $flags);
    }

    /**
     * @return list<string>
     */
    public static function flags(?string $status): array
    {
        if ($status === null) {
            return [];
        }
        $parts = preg_split('/\s+/', strtoupper(trim($status)), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique($parts ?: []));
    }

    /**
     * Libellé FR d'un statut, ex. « Sur secteur, en charge ».
     */
    public static function describe(?string $status): string
    {
        $labels = [];
        foreach (self::flags($status) as $flag) {
            $labels[] = self::FLAG_LABELS[$flag] ?? $flag;
        }
        if ($labels === []) {
            return 'Inconnu';
        }
        $text = implode(', ', array_map('mb_strtolower', $labels));
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /**
     * Niveau d'affichage : ok (vert), warning (orange), critical (rouge), unknown.
     */
    public static function level(?string $status, bool $reachable): string
    {
        if (!$reachable) {
            return 'critical';
        }
        $flags = self::flags($status);
        if ($flags === []) {
            return 'unknown';
        }
        if (array_intersect($flags, ['LB', 'OVER', 'FSD', 'OFF']) !== []) {
            return 'critical';
        }
        if (array_intersect($flags, ['OB', 'RB', 'BYPASS', 'ALARM']) !== []) {
            return 'warning';
        }
        return 'ok';
    }

    /**
     * Événements à enregistrer entre deux statuts successifs.
     *
     * $old = null : premier statut connu de cet onduleur. On ne signale alors
     * que les situations anormales déjà en cours (sur batterie, batterie faible…).
     *
     * @return list<array{type: string, severity: string, message: string}>
     */
    public static function diff(?string $old, string $new, bool $recordChargeEvents = false): array
    {
        $rules = self::TRANSITIONS + ($recordChargeEvents ? self::CHARGE_TRANSITIONS : []);
        $newFlags = self::flags($new);
        $events = [];

        if ($old === null) {
            foreach ($newFlags as $flag) {
                $rule = $rules[$flag]['on'] ?? null;
                if ($rule !== null && $rule[1] !== 'info') {
                    $events[] = ['type' => $rule[0], 'severity' => $rule[1], 'message' => $rule[2]];
                }
            }
            return $events;
        }

        $oldFlags = self::flags($old);

        // Disparitions de drapeaux d'abord, puis apparitions.
        foreach (array_diff($oldFlags, $newFlags) as $flag) {
            if (isset($rules[$flag]['off'])) {
                [$type, $severity, $message] = $rules[$flag]['off'];
                $events[] = compact('type', 'severity', 'message');
            }
        }
        foreach (array_diff($newFlags, $oldFlags) as $flag) {
            if (isset($rules[$flag]['on'])) {
                [$type, $severity, $message] = $rules[$flag]['on'];
                $events[] = compact('type', 'severity', 'message');
            }
        }

        return $events;
    }
}
