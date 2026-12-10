<?php
declare(strict_types=1);

/* Absage eines Termins über den Link aus der Bestätigungsmail: storno.php?t=<token> */

require __DIR__ . '/../src/bootstrap.php';
sicherheits_header(false);

$token = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$buchung = $token !== '' ? Db::eine('SELECT * FROM buchungen WHERE token = ?', [$token]) : null;
$aktion = $buchung ? Buchung::aktion((int) $buchung['aktion_id']) : null;
if ($aktion) {
    Vorlagen::fuerAktion($aktion);
}

if (!$buchung || !$aktion) {
    http_response_code(404);
    seite('Termin nicht gefunden', '<h1>Termin nicht gefunden</h1><p>Der Link ist ungültig. Bitte prüfen Sie, ob Sie ihn vollständig aus der E-Mail übernommen haben.</p>');
    exit;
}

$details = '<dl class="uebersicht"><dt>Anliegen</dt><dd>' . e($aktion['titel']) . '</dd>'
    . '<dt>Termin</dt><dd>' . e(termin_text((int) $buchung['beginn'], (int) $buchung['ende'])) . '</dd>'
    . '<dt>Name</dt><dd>' . e($buchung['name']) . '</dd></dl>';
$neu = (int) $aktion['aktiv'] === 1 ? '<div class="aktionen links"><a class="knopf" href="' . e(aktion_url($aktion)) . '">Neuen Termin buchen</a></div>' : '';

if ($buchung['status'] !== 'bestaetigt') {
    seite('Termin abgesagt', '<h1>Dieser Termin ist bereits abgesagt</h1>' . $details . $neu);
    exit;
}

if (!Buchung::stornoMoeglich($buchung, $aktion)) {
    seite('Absage nicht möglich', '<h1>Online-Absage nicht mehr möglich</h1>' . $details
        . '<p>Bitte melden Sie sich direkt bei uns, falls Sie den Termin nicht wahrnehmen können.</p>' . absatz(einstellung('kontakt_hinweis')));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['bestaetigen'] ?? '') === '1') {
    Buchung::stornieren($buchung, $aktion, false);
    seite('Termin abgesagt', '<div class="erfolg-symbol" aria-hidden="true">✓</div><h1>Ihr Termin wurde abgesagt</h1>' . $details
        . '<p>Sie erhalten eine Bestätigung per E-Mail.</p>' . $neu);
    exit;
}

seite('Termin absagen', '<h1>Termin absagen</h1>' . $details
    . '<form method="post" action="storno.php"><input type="hidden" name="t" value="' . e($token) . '">'
    . '<input type="hidden" name="bestaetigen" value="1">'
    . '<div class="aktionen links"><button type="submit" class="knopf gefahr">Termin verbindlich absagen</button></div></form>');
