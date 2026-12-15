<?php

declare(strict_types=1);

namespace NutMonitor;

/**
 * Client minimal du protocole réseau NUT (upsd, port TCP 3493).
 *
 * La connexion reste ouverte entre deux appels. Si elle a été coupée
 * (redémarrage du NAS, timeout côté serveur…), elle est rouverte
 * automatiquement et la commande est retentée une fois.
 *
 * Référence du protocole : https://networkupstools.org/docs/developer-guide.chunked/net-protocol.html
 */
final class NutClient
{
    /** Limite de sécurité sur le nombre de lignes d'une liste. */
    private const MAX_LIST_LINES = 5000;

    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly UpsConfig $ups,
        private readonly float $timeout = 5.0,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function isConnected(): bool
    {
        return $this->socket !== null;
    }

    /**
     * Ouvre la connexion et s'authentifie (USERNAME / PASSWORD si configurés).
     * Ne fait rien si la connexion est déjà ouverte.
     *
     * @throws NutException
     */
    public function connect(): void
    {
        if ($this->socket !== null) {
            return;
        }

        $host = str_contains($this->ups->host, ':') ? "[{$this->ups->host}]" : $this->ups->host;
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            "tcp://$host:{$this->ups->port}",
            $errno,
            $errstr,
            $this->timeout,
        );
        if ($socket === false) {
            $reason = $errstr !== '' ? $errstr : "erreur $errno";
            throw NutException::connection(
                "Connexion impossible à {$this->ups->host}:{$this->ups->port} : $reason"
            );
        }

        $seconds = (int) $this->timeout;
        stream_set_timeout($socket, $seconds, (int) (($this->timeout - $seconds) * 1_000_000));
        $this->socket = $socket;

        try {
            if ($this->ups->user !== null) {
                $this->expectOk('USERNAME ' . self::quote($this->ups->user), 'Authentification (utilisateur)');
            }
            if ($this->ups->password !== null) {
                $this->expectOk('PASSWORD ' . self::quote($this->ups->password), 'Authentification (mot de passe)');
            }
        } catch (NutException $e) {
            $this->disconnect();
            throw $e;
        }
    }

    /**
     * Toutes les variables de l'onduleur (LIST VAR), triées par nom.
     *
     * @return array<string, string> nom => valeur, ex. ['battery.charge' => '100']
     * @throws NutException
     */
    public function listVars(): array
    {
        return $this->withReconnect(function (): array {
            $name = $this->ups->name;
            $vars = [];
            foreach ($this->listCommand("VAR $name", 'Lecture des variables') as $args) {
                // VAR <ups> <nom> <valeur>
                if (count($args) === 4 && $args[0] === 'VAR' && $args[1] === $name) {
                    $vars[$args[2]] = $args[3];
                }
            }
            ksort($vars);
            return $vars;
        });
    }

    /**
     * Onduleurs déclarés sur le serveur (LIST UPS). Pratique pour le diagnostic
     * quand le nom configuré est inconnu.
     *
     * @return array<string, string> nom => description
     * @throws NutException
     */
    public function listUps(): array
    {
        return $this->withReconnect(function (): array {
            $list = [];
            foreach ($this->listCommand('UPS', 'Liste des onduleurs') as $args) {
                // UPS <nom> <description>
                if (count($args) >= 2 && $args[0] === 'UPS') {
                    $list[$args[1]] = $args[2] ?? '';
                }
            }
            return $list;
        });
    }

    /**
     * Ferme proprement la connexion (LOGOUT), sans lever d'erreur.
     */
    public function close(): void
    {
        if ($this->socket === null) {
            return;
        }
        // On n'attend pas longtemps la réponse « OK Goodbye ».
        @stream_set_timeout($this->socket, 1);
        @fwrite($this->socket, "LOGOUT\n");
        @fgets($this->socket, 1024);
        $this->disconnect();
    }

    // ------------------------------------------------------------------
    // Mécanique interne
    // ------------------------------------------------------------------

    /**
     * Exécute $fn sur une connexion ouverte. Si une connexion existante
     * s'avère coupée, on se reconnecte et on retente une seule fois.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws NutException
     */
    private function withReconnect(callable $fn): mixed
    {
        $reused = $this->socket !== null;
        $this->connect();

        try {
            return $fn();
        } catch (NutException $e) {
            if (!$e->isConnectionError() || !$reused) {
                throw $e;
            }
            // Connexion morte depuis le dernier appel : nouvelle tentative.
            $this->disconnect();
            $this->connect();
            return $fn();
        }
    }

    /**
     * Envoie « LIST <quoi> » et renvoie les lignes de la liste, découpées en arguments.
     *
     * @return list<list<string>>
     * @throws NutException
     */
    private function listCommand(string $what, string $context): array
    {
        $this->send("LIST $what");

        $first = $this->readLine();
        if (str_starts_with($first, 'ERR')) {
            throw NutException::fromErrLine($first, $context);
        }
        if ($first !== "BEGIN LIST $what") {
            $this->disconnect();
            throw NutException::connection("$context : réponse inattendue du serveur « $first »");
        }

        $lines = [];
        while (true) {
            $line = $this->readLine();
            if ($line === "END LIST $what") {
                return $lines;
            }
            if (count($lines) >= self::MAX_LIST_LINES) {
                $this->disconnect();
                throw NutException::connection("$context : liste anormalement longue, abandon");
            }
            $lines[] = self::tokenize($line);
        }
    }

    /**
     * Envoie une commande qui doit répondre « OK ».
     *
     * @throws NutException
     */
    private function expectOk(string $command, string $context): void
    {
        $this->send($command);
        $line = $this->readLine();
        if (str_starts_with($line, 'ERR')) {
            throw NutException::fromErrLine($line, $context);
        }
        if (!str_starts_with($line, 'OK')) {
            $this->disconnect();
            throw NutException::connection("$context : réponse inattendue du serveur « $line »");
        }
    }

    /** @throws NutException */
    private function send(string $command): void
    {
        if ($this->socket === null) {
            throw NutException::connection('Connexion NUT fermée');
        }

        $data = $command . "\n";
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $n = @fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                $this->disconnect();
                throw NutException::connection('Écriture impossible : connexion NUT interrompue');
            }
            $written += $n;
        }
    }

    /** @throws NutException */
    private function readLine(): string
    {
        if ($this->socket === null) {
            throw NutException::connection('Connexion NUT fermée');
        }

        $line = @fgets($this->socket, 65536);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            $this->disconnect();
            throw NutException::connection(
                ($meta['timed_out'] ?? false)
                    ? "Pas de réponse du serveur NUT en {$this->timeout} s"
                    : 'Connexion fermée par le serveur NUT'
            );
        }

        return rtrim($line, "\r\n");
    }

    private function disconnect(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    /**
     * Découpe une ligne du protocole en arguments : séparés par des espaces,
     * les valeurs entre guillemets peuvent contenir des espaces et des
     * échappements \" et \\.
     *
     * @return list<string>
     */
    public static function tokenize(string $line): array
    {
        $args = [];
        $len = strlen($line);
        $i = 0;

        while ($i < $len) {
            if ($line[$i] === ' ') {
                $i++;
                continue;
            }

            $arg = '';
            if ($line[$i] === '"') {
                $i++;
                while ($i < $len && $line[$i] !== '"') {
                    if ($line[$i] === '\\' && $i + 1 < $len) {
                        $i++;
                    }
                    $arg .= $line[$i];
                    $i++;
                }
                $i++; // guillemet fermant
            } else {
                while ($i < $len && $line[$i] !== ' ') {
                    $arg .= $line[$i];
                    $i++;
                }
            }
            $args[] = $arg;
        }

        return $args;
    }

    /** Met un argument entre guillemets si nécessaire (espaces, guillemets…). */
    private static function quote(string $value): string
    {
        if ($value !== '' && preg_match('/^[^\s"\\\\]+$/', $value)) {
            return $value;
        }
        return '"' . addcslashes($value, '"\\') . '"';
    }
}
