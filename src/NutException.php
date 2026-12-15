<?php

declare(strict_types=1);

namespace NutMonitor;

use RuntimeException;
use Throwable;

/**
 * Erreur lors d'un échange avec un serveur NUT.
 *
 * - Erreur de connexion (réseau, timeout, connexion fermée) : $nutCode est null.
 * - Erreur protocole (« ERR <CODE> ») : $nutCode contient le code NUT.
 */
final class NutException extends RuntimeException
{
    /** Traduction des codes d'erreur NUT les plus courants. */
    private const MESSAGES = [
        'ACCESS-DENIED'          => "accès refusé (IP non autorisée sur le NAS ou identifiants incorrects)",
        'UNKNOWN-UPS'            => "onduleur inconnu sur ce serveur NUT (vérifiez le nom, « ups » sur Synology)",
        'VAR-NOT-SUPPORTED'      => "variable non prise en charge par cet onduleur",
        'CMD-NOT-SUPPORTED'      => "commande non prise en charge",
        'INVALID-ARGUMENT'       => "argument invalide",
        'INVALID-USERNAME'       => "nom d'utilisateur invalide",
        'INVALID-PASSWORD'       => "mot de passe invalide",
        'USERNAME-REQUIRED'      => "nom d'utilisateur requis",
        'PASSWORD-REQUIRED'      => "mot de passe requis",
        'ALREADY-SET-USERNAME'   => "nom d'utilisateur déjà envoyé",
        'ALREADY-SET-PASSWORD'   => "mot de passe déjà envoyé",
        'UNKNOWN-COMMAND'        => "commande inconnue du serveur",
        'DATA-STALE'             => "données périmées : le pilote ne reçoit plus d'information de l'onduleur",
        'DRIVER-NOT-CONNECTED'   => "le pilote NUT n'est pas connecté à l'onduleur",
        'FEATURE-NOT-SUPPORTED'  => "fonction non prise en charge par le serveur",
        'FEATURE-NOT-CONFIGURED' => "fonction non configurée sur le serveur",
    ];

    public function __construct(
        string $message,
        public readonly ?string $nutCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** Erreur réseau : la connexion est inutilisable et doit être rouverte. */
    public static function connection(string $message): self
    {
        return new self($message);
    }

    /** Erreur renvoyée par le serveur (ligne « ERR CODE [détail] »). */
    public static function fromErrLine(string $line, string $context): self
    {
        $parts = explode(' ', trim($line), 3);
        $code = $parts[1] ?? 'UNKNOWN';
        $detail = self::MESSAGES[$code] ?? 'erreur inconnue';

        return new self("$context : $detail [ERR $code]", $code);
    }

    public function isConnectionError(): bool
    {
        return $this->nutCode === null;
    }
}
