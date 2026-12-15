<?php
/**
 * Tableau de bord NUT Monitor. Le contenu est chargé et rafraîchi par
 * assets/app.js à partir de api.php.
 */

declare(strict_types=1);

use NutMonitor\Database;

/** Échappement HTML. */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$error = null;
$upsList = [];
$interval = 30;
$timezone = 'Europe/Paris';

try {
    /** @var \NutMonitor\Config $config */
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
    $interval = $config->interval;
    $timezone = $config->timezone;
    foreach ($config->ups as $ident => $ups) {
        $upsList[] = ['ident' => $ident, 'label' => $ups->label];
    }
    // Vérifie que la base est lisible, pour afficher un message clair sinon.
    Database::connect($config->database)->query('SELECT 1 FROM ups LIMIT 1');
} catch (Throwable $ex) {
    $error = $ex->getMessage();
}

$boot = json_encode(
    ['ups' => $upsList, 'interval' => $interval, 'timezone' => $timezone],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
/** URL d'un fichier de assets/ avec sa date de modification, pour contourner le cache navigateur. */
function asset(string $file): string
{
    return 'assets/' . $file . '?v=' . (string) @filemtime(__DIR__ . '/assets/' . $file);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>NUT Monitor</title>
    <link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
</head>
<body>
<header class="top">
    <h1>NUT Monitor</h1>
    <nav>
        <a href="#tableau-de-bord" data-tab="dashboard">Tableau de bord</a>
        <a href="#evenements" data-tab="events">Événements</a>
        <a href="#details" data-tab="details">Détails</a>
    </nav>
    <span class="refresh-info" id="refresh-info" aria-live="polite"></span>
</header>

<main>
    <?php if ($error !== null): ?>
        <div class="alert"><strong>Problème de configuration ou de base de données :</strong> <?= e($error) ?></div>
    <?php endif; ?>
    <div class="alert" id="api-error" hidden></div>

    <!-- Tableau de bord ------------------------------------------------ -->
    <section class="tab" id="tab-dashboard">
        <div class="cards" id="cards">
            <?php foreach ($upsList as $ups): ?>
                <article class="panel card" data-ups="<?= e($ups['ident']) ?>">
                    <div class="card-head">
                        <div>
                            <h3><?= e($ups['label']) ?></h3>
                            <div class="model" data-field="model">&nbsp;</div>
                        </div>
                        <span class="pill" data-field="status">Chargement…</span>
                    </div>
                    <div class="gauge">
                        <div class="gauge-label">
                            <span>Charge batterie</span>
                            <span data-field="charge-low"></span>
                        </div>
                        <div class="gauge-value" data-field="charge">—</div>
                        <div class="gauge-track" role="presentation">
                            <div class="gauge-fill" data-field="charge-bar" style="width:0"></div>
                            <div class="gauge-low-mark" data-field="charge-low-mark" hidden></div>
                        </div>
                    </div>
                    <dl class="metrics">
                        <div><dt>Autonomie estimée</dt><dd data-field="runtime">—</dd></div>
                        <div><dt>Charge onduleur</dt><dd data-field="load">—</dd></div>
                        <div><dt>Tension d'entrée</dt><dd data-field="input-voltage">—</dd></div>
                        <div><dt>Tension de sortie</dt><dd data-field="output-voltage">—</dd></div>
                    </dl>
                    <div class="card-foot">
                        Dernière mise à jour : <span data-field="updated">—</span>
                        <span class="error" data-field="error" hidden></span>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <h2>Coupures secteur sur 30 jours</h2>
        <div class="stats" id="stats"></div>

        <h2>Historique</h2>
        <div class="toolbar">
            <?php if (count($upsList) > 1): ?>
                <label>Onduleur
                    <select id="chart-ups">
                        <?php foreach ($upsList as $ups): ?>
                            <option value="<?= e($ups['ident']) ?>"><?= e($ups['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <div class="segmented" id="period" role="group" aria-label="Période">
                <button type="button" data-period="1h">1 h</button>
                <button type="button" data-period="3h">3 h</button>
                <button type="button" data-period="6h">6 h</button>
                <button type="button" data-period="24h" class="active">24 h</button>
                <button type="button" data-period="7d">7 j</button>
                <button type="button" data-period="30d">30 j</button>
                <button type="button" data-period="1y">1 an</button>
            </div>
            <span class="muted" id="chart-info"></span>
        </div>
        <div class="charts">
            <div class="panel chart-box">
                <h3>Charge batterie (%)</h3>
                <div class="canvas-wrap"><canvas id="chart-battery"></canvas><div class="empty" hidden>Aucune donnée</div></div>
            </div>
            <div class="panel chart-box">
                <h3>Charge onduleur (%)</h3>
                <div class="canvas-wrap"><canvas id="chart-load"></canvas><div class="empty" hidden>Aucune donnée</div></div>
            </div>
            <div class="panel chart-box">
                <h3>Tensions (V)</h3>
                <div class="canvas-wrap"><canvas id="chart-voltage"></canvas><div class="empty" hidden>Aucune donnée</div></div>
                <p class="chart-note" id="voltage-note" hidden></p>
            </div>
            <div class="panel chart-box">
                <h3>Autonomie estimée (min)</h3>
                <div class="canvas-wrap"><canvas id="chart-runtime"></canvas><div class="empty" hidden>Aucune donnée</div></div>
            </div>
        </div>
    </section>

    <!-- Événements ------------------------------------------------------ -->
    <section class="tab" id="tab-events" hidden>
        <div class="toolbar">
            <?php if (count($upsList) > 1): ?>
                <label>Onduleur
                    <select id="events-ups">
                        <option value="">Tous</option>
                        <?php foreach ($upsList as $ups): ?>
                            <option value="<?= e($ups['ident']) ?>"><?= e($ups['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <span class="muted" id="events-count"></span>
        </div>
        <div class="panel">
            <table>
                <thead>
                <tr>
                    <th>Date</th>
                    <?php if (count($upsList) > 1): ?><th>Onduleur</th><?php endif; ?>
                    <th>Événement</th>
                    <th>Statut</th>
                    <th>Durée</th>
                </tr>
                </thead>
                <tbody id="events-body"></tbody>
            </table>
            <div class="pager">
                <button type="button" id="events-prev">‹ Plus récents</button>
                <span class="muted" id="events-page"></span>
                <button type="button" id="events-next">Plus anciens ›</button>
            </div>
        </div>
    </section>

    <!-- Détails --------------------------------------------------------- -->
    <section class="tab" id="tab-details" hidden>
        <div class="toolbar">
            <?php if (count($upsList) > 1): ?>
                <label>Onduleur
                    <select id="details-ups">
                        <?php foreach ($upsList as $ups): ?>
                            <option value="<?= e($ups['ident']) ?>"><?= e($ups['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <span class="muted" id="details-info"></span>
        </div>
        <div class="panel">
            <table>
                <thead><tr><th>Variable NUT</th><th>Valeur</th></tr></thead>
                <tbody id="details-body"></tbody>
            </table>
        </div>
    </section>
</main>

<script type="application/json" id="boot"><?= $boot ?></script>
<script src="<?= e(asset('chart.umd.min.js')) ?>"></script>
<script src="<?= e(asset('app.js')) ?>"></script>
</body>
</html>
