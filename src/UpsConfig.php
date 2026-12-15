<?php

declare(strict_types=1);

namespace NutMonitor;

use RuntimeException;

/**
 * Paramètres de connexion d'un onduleur.
 */
final class UpsConfig
{
    public function __construct(
        public readonly string $ident,
        public readonly string $label,
        public readonly string $host,
        public readonly int $port,
        public readonly string $name,
        public readonly ?string $user,
        public readonly ?string $password,
    ) {
    }

    /**
     * @param array<string, mixed> $def
     */
    public static function fromArray(string $ident, array $def): self
    {
        $host = trim((string) ($def['host'] ?? ''));
        if ($host === '') {
            throw new RuntimeException("Onduleur « $ident » : 'host' est obligatoire.");
        }

        $port = (int) ($def['port'] ?? 3493);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException("Onduleur « $ident » : port invalide ($port).");
        }

        $name = trim((string) ($def['name'] ?? 'ups'));
        if ($name === '' || preg_match('/\s/', $name)) {
            throw new RuntimeException("Onduleur « $ident » : nom NUT invalide.");
        }

        $user = isset($def['user']) && $def['user'] !== '' ? (string) $def['user'] : null;
        $password = isset($def['password']) && $def['password'] !== '' ? (string) $def['password'] : null;

        return new self(
            ident: $ident,
            label: (string) ($def['label'] ?? $ident),
            host: $host,
            port: $port,
            name: $name,
            user: $user,
            password: $password,
        );
    }

    /** Adresse lisible pour les logs, ex. « ups@192.168.1.10:3493 ». */
    public function address(): string
    {
        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;
        return "{$this->name}@{$host}:{$this->port}";
    }
}
