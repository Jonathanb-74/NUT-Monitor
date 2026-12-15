<?php

declare(strict_types=1);

namespace NutMonitor;

use RuntimeException;

/**
 * Configuration validée de l'application (lecture de config/config.php).
 */
final class Config
{
    private const LOG_LEVELS = ['debug', 'info', 'warning', 'error'];

    /**
     * @param array<string, UpsConfig> $ups onduleurs indexés par identifiant
     */
    private function __construct(
        public readonly string $timezone,
        public readonly string $database,
        public readonly int $interval,
        public readonly float $nutTimeout,
        public readonly string $logLevel,
        public readonly int $rawRetentionDays,
        public readonly int $hourlyRetentionDays,
        public readonly int $eventsRetentionDays,
        public readonly bool $recordChargeEvents,
        public readonly array $ups,
    ) {
    }

    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException(
                "Fichier de configuration introuvable : $path\n"
                . 'Copiez config/config.example.php en config/config.php et adaptez-le.'
            );
        }

        $data = require $path;
        if (!is_array($data)) {
            throw new RuntimeException("Le fichier $path doit retourner un tableau.");
        }

        return self::fromArray($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $timezone = (string) ($data['timezone'] ?? 'Europe/Paris');
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new RuntimeException("Fuseau horaire inconnu : $timezone");
        }

        $logLevel = strtolower((string) ($data['log_level'] ?? 'info'));
        if (!in_array($logLevel, self::LOG_LEVELS, true)) {
            throw new RuntimeException(
                "log_level invalide : $logLevel (attendu : " . implode(', ', self::LOG_LEVELS) . ')'
            );
        }

        $database = (string) ($data['database'] ?? dirname(__DIR__) . '/data/nut-monitor.sqlite');
        // Chemin lisible dans les logs (« config/../data » → « data »), si le dossier existe.
        $dir = realpath(dirname($database));
        if ($dir !== false) {
            $database = $dir . '/' . basename($database);
        }

        $upsList = $data['ups'] ?? [];
        if (!is_array($upsList) || $upsList === []) {
            throw new RuntimeException("Aucun onduleur configuré (clé 'ups').");
        }

        $ups = [];
        foreach ($upsList as $ident => $def) {
            if (!is_string($ident) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $ident)) {
                throw new RuntimeException(
                    "Identifiant d'onduleur invalide : « $ident » (lettres, chiffres, - et _ uniquement)."
                );
            }
            if (!is_array($def)) {
                throw new RuntimeException("La configuration de l'onduleur « $ident » doit être un tableau.");
            }
            $ups[$ident] = UpsConfig::fromArray($ident, $def);
        }

        return new self(
            timezone: $timezone,
            database: $database,
            interval: max(5, (int) ($data['interval'] ?? 30)),
            nutTimeout: max(1.0, (float) ($data['nut_timeout'] ?? 5)),
            logLevel: $logLevel,
            rawRetentionDays: max(1, (int) ($data['raw_retention_days'] ?? 7)),
            hourlyRetentionDays: max(1, (int) ($data['hourly_retention_days'] ?? 365)),
            eventsRetentionDays: max(0, (int) ($data['events_retention_days'] ?? 0)),
            recordChargeEvents: (bool) ($data['record_charge_events'] ?? false),
            ups: $ups,
        );
    }
}
