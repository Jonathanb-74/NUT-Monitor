<?php

declare(strict_types=1);

namespace NutMonitor;

/**
 * Variables NUT numériques enregistrées à chaque mesure, et leur colonne SQLite.
 * Partagé par le démon (écriture), la maintenance (agrégats) et l'API (lecture).
 */
final class Metrics
{
    /** Variable NUT => colonne de la table measurements. */
    public const COLUMNS = [
        'battery.charge'  => 'battery_charge',
        'battery.runtime' => 'battery_runtime',
        'battery.voltage' => 'battery_voltage',
        'input.voltage'   => 'input_voltage',
        'output.voltage'  => 'output_voltage',
        'input.frequency' => 'input_frequency',
        'ups.load'        => 'ups_load',
        'ups.realpower'   => 'ups_realpower',
        'ups.power'       => 'ups_power',
        'ups.temperature' => 'ups_temperature',
    ];

    /** Colonnes stockées en entier. */
    private const INTEGER_COLUMNS = ['battery_runtime'];

    /**
     * Extrait les valeurs numériques des variables NUT brutes.
     * Une variable absente ou non numérique donne NULL.
     *
     * @param array<string, string> $vars
     * @return array<string, int|float|null> colonne => valeur
     */
    public static function fromVars(array $vars): array
    {
        $values = [];
        foreach (self::COLUMNS as $var => $column) {
            $raw = isset($vars[$var]) ? trim($vars[$var]) : '';
            if ($raw === '' || !is_numeric($raw)) {
                $values[$column] = null;
            } elseif (in_array($column, self::INTEGER_COLUMNS, true)) {
                $values[$column] = (int) round((float) $raw);
            } else {
                $values[$column] = (float) $raw;
            }
        }
        return $values;
    }
}
