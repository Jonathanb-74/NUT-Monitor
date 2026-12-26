# NUT Monitor

Supervision et historique d'onduleur(s) en PHP, à partir du serveur NUT
(Network UPS Tools) d'un NAS Synology ou de tout autre serveur `upsd`.

- **Démon de collecte** (`bin/collector.php`) géré par supervisord : il lit les
  variables NUT toutes les 30 s, enregistre les mesures, détecte les coupures
  secteur et les pertes de liaison, puis agrège l'historique toutes les heures.
- **Tableau de bord web** (`public/`) : état en temps réel, graphiques de 1 h à
  1 an, journal des événements avec la durée des coupures, statistiques sur
  30 jours et toutes les variables NUT brutes.
- PHP 8 natif, sans framework ni Composer, base **SQLite**, graphiques **Chart.js**
  (copie locale, aucune dépendance externe).

## Sommaire

1. [Prérequis](#prérequis)
2. [Côté Synology](#côté-synology)
3. [Production avec hostkit](#production-avec-hostkit)
4. [Installation manuelle](#installation)
5. [Droits sur `data/`](#droits-sur-data)
6. [Démon de collecte (supervisor)](#démon-de-collecte-supervisor)
7. [Apache](#apache)
8. [Configuration](#configuration)
9. [Fonctionnement](#fonctionnement)
10. [Dépannage](#dépannage)

## Prérequis

- PHP 8.1 ou plus récent en ligne de commande et pour Apache (mod_php ou PHP-FPM).
- Extensions **`pdo_sqlite`** et **`mbstring`** (obligatoires).
- Extension `pcntl` (CLI) conseillée, pour un arrêt propre du démon. Sans elle,
  le démon fonctionne mais il est tué net à l'arrêt.
- Apache 2.4 et supervisor.

Sur Debian / Ubuntu :

```bash
sudo apt install php-cli php-sqlite3 php-mbstring supervisor
php -m | grep -E 'pdo_sqlite|mbstring|pcntl'    # les trois doivent apparaître
```

## Côté Synology

Dans DSM : **Panneau de configuration → Matériel et alimentation → UPS**.

1. Cocher **Activer la prise en charge UPS** (l'onduleur est branché en USB sur le NAS).
2. Cocher **Activer le serveur réseau UPS**.
3. Cliquer sur **Périphériques Synology autorisés** et ajouter **l'adresse IP du
   serveur web** qui héberge NUT Monitor.
4. Appliquer.

Le NAS accepte alors les connexions NUT sur le **port TCP 3493** depuis cette IP,
avec les valeurs Synology par défaut : onduleur `ups`, utilisateur `monuser`,
mot de passe `secret`.

> Si un pare-feu est actif sur le NAS (Sécurité → Pare-feu), autoriser aussi le
> port 3493 depuis l'IP du serveur web.

## Production avec hostkit

Le fichier `.hostkit` à la racine décrit l'installation à hostkit : le démon de
collecte, la création de `config/config.php` à partir du modèle, la création ou
la mise à jour du schéma SQLite, les éléments à sauvegarder et la page à vérifier
(`/api.php?action=status`). hostkit sert le dossier `public/`.

**Respecter cet ordre :**

1. **Installer le projet avec hostkit.** Il crée `config/config.php` à partir de
   `config/config.example.php` et prépare la base SQLite dans `data/`. Il ne
   démarre pas le démon.
2. **Remplir `config/config.php`** : IP du NAS, utilisateur et mot de passe NUT,
   libellé de chaque onduleur (voir [Configuration](#configuration)). Le projet
   n'utilise pas de `.env` : c'est ce fichier qui fait office de configuration
   de production. Tester ensuite l'accès au NAS :
   `php bin/test-connection.php`.
3. **Lancer le démon** depuis hostkit, seulement une fois la configuration remplie.
   Sinon, il interrogerait l'adresse d'exemple et enregistrerait un faux
   événement « Onduleur injoignable ».

Le démon ne relit pas `config/config.php` à chaud : après une modification,
redémarrez-le.

Côté serveur, il faut les extensions PHP `pdo_sqlite` et `mbstring`, ainsi que
`pcntl` en ligne de commande pour un arrêt propre du démon. Il faut aussi que
le serveur joigne le NAS sur le port TCP 3493 (voir [Côté Synology](#côté-synology)).
Le site ne demande aucune connexion : protégez-le, par exemple derrière une
authentification en amont.

Les fichiers de `deploy/` et les sections suivantes (installation manuelle,
droits, supervisor, Apache) ne servent pas avec hostkit. N'installez surtout pas
le fichier supervisor en plus : deux démons enregistreraient chaque mesure en
double.

## Installation

Installation manuelle, sans hostkit. Les exemples supposent le projet installé
dans `/opt/nut-monitor`. Adapter les chemins sinon, y compris dans les fichiers
de `deploy/`.

```bash
# 1. Récupérer le projet
sudo git clone <url-du-depot> /opt/nut-monitor
cd /opt/nut-monitor

# 2. Créer la configuration
sudo cp config/config.example.php config/config.php
sudo nano config/config.php          # IP du NAS, identifiants, libellé…

# 3. Tester la connexion au NAS
php bin/test-connection.php
```

`bin/test-connection.php` affiche toutes les variables NUT de chaque onduleur
configuré et signale celles qui manquent. Il indique aussi clairement
l'erreur en cas d'échec : accès refusé, onduleur inconnu (avec la liste des noms
disponibles), délai dépassé… Pour ne tester qu'un onduleur :
`php bin/test-connection.php nas`.

Ensuite :

```bash
# 4. Régler les droits (voir section suivante)
# 5. Faire un passage de collecte à la main, sous l'utilisateur du démon
sudo -u www-data php bin/collector.php --once
# 6. Installer le démon (supervisor) puis la configuration Apache
```

## Droits sur `data/`

La base SQLite est dans `data/`, **hors du dossier exposé par Apache**.

En mode WAL, SQLite crée à côté de la base deux fichiers, `-wal` et `-shm`.
**Même un simple lecteur (Apache) a besoin d'écrire dans `-shm` et dans le
dossier.** Donner à Apache un accès en lecture seule ne suffit donc pas : il faut
que le démon et Apache aient tous les deux les droits en écriture sur `data/` et
sur son contenu. Deux façons propres de le faire :

### Option A — même utilisateur (le plus simple)

Le démon tourne sous `www-data`, comme Apache (c'est la valeur par défaut de
`deploy/supervisor/nut-monitor.conf`).

```bash
sudo chown -R www-data:www-data /opt/nut-monitor/data
sudo chmod 750 /opt/nut-monitor/data
```

### Option B — utilisateur dédié et groupe partagé

Le démon tourne sous un utilisateur système `nutmon`, et Apache accède à la
base par le groupe `www-data`.

```bash
sudo useradd --system --no-create-home --shell /usr/sbin/nologin nutmon
sudo chown -R nutmon:www-data /opt/nut-monitor/data
sudo chmod 2770 /opt/nut-monitor/data          # setgid : les nouveaux fichiers héritent du groupe
sudo chmod 660 /opt/nut-monitor/data/* 2>/dev/null || true
```

Dans `deploy/supervisor/nut-monitor.conf`, mettre `user=nutmon`. La ligne
`umask=007`, déjà présente, garantit que les fichiers `-wal` et `-shm` créés par
le démon restent accessibles en écriture au groupe.

### Configuration (dans les deux cas)

`config/config.php` contient le mot de passe NUT : il doit être lisible par le
démon et par Apache, et par personne d'autre.

```bash
sudo chown root:www-data /opt/nut-monitor/config/config.php
sudo chmod 640 /opt/nut-monitor/config/config.php
```

> Option B : `nutmon` doit aussi pouvoir lire `config.php`. Ajoutez-le au
> groupe `www-data` (`sudo usermod -aG www-data nutmon`), ou créez un groupe
> commun aux deux.

## Démon de collecte (supervisor)

```bash
sudo cp deploy/supervisor/nut-monitor.conf /etc/supervisor/conf.d/
sudo supervisorctl reread              # lit les nouvelles configurations
sudo supervisorctl update              # démarre le programme ajouté
sudo supervisorctl status              # doit afficher : nut-monitor  RUNNING
```

Commandes utiles :

| Commande | Effet |
|---|---|
| `sudo supervisorctl status` | État du démon |
| `sudo supervisorctl restart nut-monitor` | Redémarrage (après modification de `config.php`) |
| `sudo supervisorctl stop nut-monitor` | Arrêt propre (SIGTERM) |
| `sudo supervisorctl start nut-monitor` | Démarrage |
| `sudo supervisorctl tail -f nut-monitor` | Suivre les logs en direct |
| `sudo tail -n 50 /var/log/supervisor/nut-monitor.log` | Dernières lignes du log |

Le démon **ne relit pas la configuration à chaud** : redémarrez-le après toute
modification de `config/config.php`.

Exemple de log :

```
2026-12-15 20:24:29 [INFO] Onduleur « Onduleur NAS » (ups@192.168.1.250:3493) : dernier statut OL
2026-12-15 20:24:29 [INFO] Démarrage du démon (PID 5562) : 1 onduleur(s), intervalle 30 s, base /opt/nut-monitor/data/nut-monitor.sqlite
2026-12-15 21:02:11 [WARNING] [nas] Passage sur batterie (OL → OB DISCHRG)
2026-12-15 21:06:41 [INFO] [nas] Retour secteur (OB DISCHRG → OL CHRG)
```

Pour voir chaque mesure, passez `'log_level' => 'debug'` dans `config.php`.

## Apache

`deploy/apache/nut-monitor.conf` sert `public/` sous l'URL `/ups` (Alias). Le
fichier contient aussi, en commentaire, une variante en hôte virtuel dédié,
une restriction par IP et une authentification basique.

```bash
sudo cp deploy/apache/nut-monitor.conf /etc/apache2/conf-available/
sudo a2enconf nut-monitor
sudo apachectl configtest
sudo systemctl reload apache2
```

Tableau de bord : `http://<serveur>/ups/`

Pour protéger l'accès par mot de passe :

```bash
sudo htpasswd -c /etc/apache2/.htpasswd-nut-monitor admin
```

Décommentez ensuite le bloc « authentification basique » dans la configuration
et rechargez Apache.

## Configuration

Toutes les options sont commentées dans `config/config.example.php` :

| Option | Défaut | Rôle |
|---|---|---|
| `ups` | — | Onduleurs : `label`, `host`, `port`, `name`, `user`, `password` |
| `interval` | `30` | Secondes entre deux collectes |
| `nut_timeout` | `5` | Délai maximal d'une connexion ou d'une réponse NUT (s) |
| `log_level` | `info` | `debug`, `info`, `warning` ou `error` |
| `raw_retention_days` | `7` | Au-delà, les mesures brutes sont agrégées par heure |
| `hourly_retention_days` | `365` | Au-delà, les agrégats horaires sont supprimés |
| `events_retention_days` | `0` | Conservation des événements (0 = illimitée) |
| `record_charge_events` | `false` | Enregistrer aussi les événements « En charge » / « En décharge » |
| `database` | `data/nut-monitor.sqlite` | Emplacement de la base (hors DocumentRoot) |
| `timezone` | `Europe/Paris` | Fuseau d'affichage (les dates sont stockées en UTC) |

**La clé de chaque onduleur** (ex. `'nas' => [...]`) l'identifie dans
l'historique. Le libellé, l'IP ou le port peuvent changer sans perte de
données, mais renommer la clé crée un nouvel onduleur.

Plusieurs onduleurs, même sur des NAS différents, s'ajoutent simplement dans
le tableau `ups`.

## Fonctionnement

### Collecte

À chaque passage et pour chaque onduleur, le démon :

- enregistre une mesure : `battery.charge`, `battery.runtime`, `battery.voltage`,
  `input.voltage`, `output.voltage`, `input.frequency`, `ups.load`,
  `ups.realpower`, `ups.power`, `ups.temperature`, `ups.status`. Les variables
  que l'onduleur ne fournit pas sont stockées à NULL ;
- compare `ups.status` au statut précédent et enregistre les événements :
  passage sur batterie, retour secteur, batterie faible, remplacement de la
  batterie conseillé, surcharge, bypass, arrêt forcé… ;
- enregistre « Onduleur injoignable » quand la connexion NUT échoue, puis
  « Onduleur de nouveau joignable » quand elle revient ;
- met à jour le dernier état connu avec toutes les variables brutes, qui
  s'affichent dans l'onglet Détails.

La connexion NUT reste ouverte entre deux passages. Elle est rouverte
automatiquement si le NAS l'a coupée.

Le dernier statut est conservé en base : si le démon redémarre pendant une
coupure, le retour secteur sera quand même détecté et la durée de la coupure
calculée.

### Maintenance (toutes les heures, dans le démon)

- Les mesures brutes de plus de `raw_retention_days` jours sont agrégées en
  moyennes, minimums et maximums horaires (table `measurements_hourly`), puis
  supprimées.
- Les agrégats de plus de `hourly_retention_days` jours sont supprimés.
- Les événements sont purgés seulement si `events_retention_days` > 0.

Avec un onduleur relevé toutes les 30 s, la base reste petite : environ
20 000 mesures brutes et 8 800 agrégats horaires par an.

### Graphiques

L'API choisit elle-même le niveau de détail. Les mesures brutes et les agrégats
horaires sont combinés, puis moyennés par pas de temps :

| Période | Pas |
|---|---|
| 1 h, 3 h | chaque mesure |
| 6 h | 1 min |
| 24 h | 2 min |
| 7 j | 15 min |
| 30 j | 1 h |
| 1 an | 1 jour |

Une interruption de collecte (onduleur injoignable, démon arrêté) apparaît
comme un trou dans la courbe.

### API (lecture seule)

| URL | Contenu |
|---|---|
| `api.php?action=status` | Dernier état de chaque onduleur |
| `api.php?action=series&ups=nas&period=24h` | Courbes (`1h`, `3h`, `6h`, `24h`, `7d`, `30d`, `1y`) |
| `api.php?action=events&page=1[&ups=nas]` | Journal des événements, 25 par page |
| `api.php?action=stats` | Coupures sur 30 jours : nombre, temps sur batterie, plus longue |
| `api.php?action=details&ups=nas` | Toutes les variables NUT du dernier relevé |

### Sauvegarde

La base peut être copiée à chaud, sans arrêter le démon :

```bash
sqlite3 /opt/nut-monitor/data/nut-monitor.sqlite ".backup '/chemin/sauvegarde.sqlite'"
```

(Outil `sqlite3` : `sudo apt install sqlite3`. Un simple `cp` du fichier
`.sqlite` seul n'est pas fiable en mode WAL.)

## Dépannage

### `ERR ACCESS-DENIED` ou « Connexion fermée par le serveur NUT »

L'IP du serveur web n'est pas autorisée sur le NAS. Ajoutez-la dans
**Périphériques Synology autorisés** (voir [Côté Synology](#côté-synology)), puis
relancez `php bin/test-connection.php`. Vérifiez aussi l'utilisateur et le mot de
passe (`monuser` / `secret` sur Synology).

### « Connexion impossible … Connection refused » ou « … timed out »

- **Connection refused** : le serveur réseau UPS n'est pas activé sur le NAS,
  ou le port est incorrect.
- **timed out** : mauvaise IP, ou un pare-feu bloque le port 3493. Test rapide :
  `nc -vz <ip-du-nas> 3493`.

### `ERR UNKNOWN-UPS`

Le nom d'onduleur (`name`) est incorrect. `bin/test-connection.php` affiche alors
les noms connus du serveur. Sur Synology, c'est `ups`.

### `ERR DATA-STALE` ou `ERR DRIVER-NOT-CONNECTED`

Le NAS répond mais ne communique plus avec l'onduleur : câble USB, onduleur
éteint, ou pilote à relancer (désactiver puis réactiver la prise en charge UPS
dans DSM).

### « Base de données absente » sur le tableau de bord

Le démon n'a jamais tourné : c'est lui qui crée la base. Lancez
`sudo supervisorctl status`, puis consultez le log.

### « unable to open database file » ou « attempt to write a readonly database »

Problème de droits sur `data/` : voir [Droits sur `data/`](#droits-sur-data).
N'oubliez pas qu'Apache doit pouvoir **écrire** dans le dossier et dans le fichier
`-shm`, même pour lire. Après correction, vérifiez les propriétaires :

```bash
ls -la /opt/nut-monitor/data/
```

Les trois fichiers (`.sqlite`, `-wal`, `-shm`) doivent appartenir à
l'utilisateur ou au groupe commun.

### « database is locked »

Le démon et Apache patientent jusqu'à 5 s quand la base est occupée. Cette erreur
indique donc presque toujours :

- une base placée sur un **partage réseau** (NFS, SMB) : SQLite en mode WAL exige
  un disque local ;
- un autre programme qui garde la base ouverte en écriture (un outil `sqlite3`
  resté ouvert, par exemple) ;
- deux démons lancés en même temps (vérifier avec `ps aux | grep collector.php`).

### Le tableau de bord affiche « Pas de données récentes »

Aucune collecte depuis plus de 3 intervalles : le démon est arrêté ou bloqué.
Vérifiez `sudo supervisorctl status`, puis
`sudo tail -n 50 /var/log/supervisor/nut-monitor.log`.

### Le démon redémarre en boucle (`FATAL` dans supervisorctl)

L'erreur de démarrage est dans le log : configuration invalide, `data/` non
accessible en écriture, `pdo_sqlite` absent… Lancez-le à la main pour la voir
directement :

```bash
sudo -u www-data php /opt/nut-monitor/bin/collector.php --once
```

### Certaines valeurs affichent « — »

L'onduleur ne fournit pas ces variables. Par exemple, beaucoup d'onduleurs
« line-interactive » en USB, comme l'Eaton 3P, ne remontent pas la tension
d'entrée. `bin/test-connection.php` liste ce qui est disponible. Le graphique des
tensions trace alors uniquement la tension de sortie.

## Arborescence

```
nut-monitor/
├── bin/
│   ├── collector.php          # démon de collecte (supervisord)
│   └── test-connection.php    # test de connexion NUT
├── config/config.example.php  # à copier en config.php
├── data/                      # base SQLite (non exposée)
├── deploy/
│   ├── apache/nut-monitor.conf
│   └── supervisor/nut-monitor.conf
├── public/                    # seul dossier exposé par Apache
│   ├── index.php              # tableau de bord
│   ├── api.php                # API JSON en lecture seule
│   └── assets/                # app.js, style.css, Chart.js
└── src/                       # classes (NutClient, Collector, Repository…)
```
