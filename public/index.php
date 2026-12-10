<?php
declare(strict_types=1);

/*
 * Öffentliche Terminbuchung: /<slug>  (oder index.php?a=<slug>)
 * Ablauf: [Fragen] → Termin → Ihre Daten → Prüfen → Bestätigung.
 * Der Zustand wird als versteckte Formularfelder weitergegeben (keine Cookies nötig,
 * funktioniert dadurch auch eingebettet in Nextcloud „Externe Seiten“ oder fremde Webseiten).
 */

require __DIR__ . '/../src/bootstrap.php';
sicherheits_header(false);

$slug = trim((string) ($_GET['a'] ?? ''), '/');

if ($slug === '') {
    $liste = einstellung('uebersicht') === '1' ? Db::alle('SELECT * FROM aktionen WHERE aktiv = 1 ORDER BY titel') : [];
    $html = '<h1>Online-Terminbuchung</h1>';
    if ($liste) {
        $html .= '<ul class="aktionsliste">';
        foreach ($liste as $a) {
            $html .= '<li><a href="' . e(aktion_url($a)) . '">' . e($a['titel']) . '</a></li>';
        }
        $html .= '</ul>';
    } else {
        $html .= '<p>Bitte verwenden Sie den Buchungslink, den Sie von uns erhalten haben.</p>';
    }
    seite('Terminbuchung', $html);
    exit;
}

$aktion = Db::eine('SELECT * FROM aktionen WHERE slug = ?', [$slug]);
if ($aktion) {
    Vorlagen::fuerAktion($aktion);
}
if (!$aktion || (int) $aktion['aktiv'] !== 1) {
    http_response_code(404);
    seite('Nicht verfügbar', '<h1>Terminbuchung nicht verfügbar</h1><p>Diese Terminbuchung gibt es nicht oder sie ist derzeit geschlossen.</p>'
        . absatz(einstellung('kontakt_hinweis')));
    exit;
}

// Kalenderdatei zum Herunterladen
if (isset($_GET['ics'])) {
    $b = Db::eine('SELECT * FROM buchungen WHERE token = ? AND aktion_id = ?', [(string) $_GET['ics'], (int) $aktion['id']]);
    if (!$b) {
        http_response_code(404);
        exit('Nicht gefunden');
    }
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="termin.ics"');
    echo Buchung::icsFuerKunde($b, $aktion, $b['status'] !== 'bestaetigt');
    exit;
}

// Bestätigungsseite nach erfolgreicher Buchung
if (isset($_GET['fertig'])) {
    $b = Db::eine('SELECT * FROM buchungen WHERE token = ? AND aktion_id = ?', [(string) $_GET['fertig'], (int) $aktion['id']]);
    if (!$b) {
        weiterleiten(aktion_url($aktion));
    }
    $html = '<div class="erfolg-symbol" aria-hidden="true">✓</div>'
        . '<h1>Ihr Termin ist gebucht</h1>'
        . '<p>Eine Bestätigung mit allen Angaben wurde an <strong>' . e($b['email']) . '</strong> gesendet.</p>'
        . '<dl class="uebersicht"><dt>Termin</dt><dd>' . e(termin_text((int) $b['beginn'], (int) $b['ende'])) . '</dd>'
        . (trim((string) $aktion['ort']) !== '' ? '<dt>Ort</dt><dd>' . nl2br(e($aktion['ort'])) . '</dd>' : '')
        . '<dt>Anliegen</dt><dd>' . e($aktion['titel']) . '</dd></dl>'
        . absatz((string) $aktion['bestaetigung'])
        . '<div class="aktionen links"><a class="knopf" href="' . e(aktion_url($aktion) . '?ics=' . rawurlencode($b['token'])) . '">In meinen Kalender übernehmen</a></div>';
    if (Buchung::stornoMoeglich($b, $aktion)) {
        $html .= '<p class="klein">Falls Sie den Termin nicht wahrnehmen können, können Sie ihn über den Link in der Bestätigungsmail absagen.</p>';
    }
    seite('Termin gebucht', $html);
    exit;
}

$alleFelder = Felder::fuerAktion((int) $aktion['id']);
$fragen = array_values(array_filter($alleFelder, fn ($f) => $f['schritt'] === 'fragen'));
$datenFelder = array_values(array_filter($alleFelder, fn ($f) => $f['schritt'] !== 'fragen'));

$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$werte = Felder::werte($alleFelder, $post ? (array) ($_POST['f'] ?? []) : []);
$slot = $post ? (int) ($_POST['slot'] ?? 0) : 0;
$name = $post ? (string) Felder::wert(['typ' => 'text'], $_POST['name'] ?? '') : '';
$email = $post ? mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 200) : '';
$datenschutz = $post && ($_POST['datenschutz'] ?? '') === 'ja';
$start = $post ? (int) ($_POST['t'] ?? 0) : time();
$datenschutzUrl = einstellung('datenschutz_url');

$schritte = [];
if ($fragen) {
    $schritte['fragen'] = 'Fragen';
}
$schritte += ['termin' => 'Termin', 'daten' => 'Ihre Daten', 'pruefen' => 'Prüfen'];

$ziel = $post ? (string) ($_POST['ziel'] ?? '') : '';
if (!isset($schritte[$ziel]) && $ziel !== 'buchen') {
    $ziel = array_key_first($schritte);
}
// Tag oder Monat im Kalender gewählt (ohne JavaScript): Terminschritt erneut anzeigen
if ($post && isset($schritte['termin']) && !isset($_POST['slot']) && (isset($_POST['tag']) || isset($_POST['monat']))) {
    $ziel = 'termin';
}

$pruefe = function (string $schritt) use ($fragen, $datenFelder, $werte, $slot, $name, $email, $datenschutz, $datenschutzUrl): array {
    switch ($schritt) {
        case 'fragen':
            return Felder::fehler($fragen, $werte);
        case 'termin':
            return $slot > time() ? [] : ['slot' => 'Bitte wählen Sie einen Termin.'];
        case 'daten':
            $f = Felder::fehler($datenFelder, $werte);
            if ($name === '') {
                $f['name'] = 'Bitte geben Sie Ihren Namen an.';
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $f['email'] = 'Bitte geben Sie eine gültige E-Mail-Adresse an.';
            }
            if ($datenschutzUrl !== '' && !$datenschutz) {
                $f['datenschutz'] = 'Bitte stimmen Sie der Datenverarbeitung zu.';
            }
            return $f;
        default:
            return [];
    }
};

// Alle Schritte vor dem Ziel müssen gültig sein, sonst dorthin zurück
$fehler = [];
$hinweis = '';
foreach ([...array_keys($schritte), 'buchen'] as $st) {
    if ($st === $ziel) {
        break;
    }
    $f = $pruefe($st);
    if ($f) {
        $ziel = $st;
        $fehler = $f;
        if ($st === 'termin' && $slot === 0 && isset($_POST['slot'])) {
            $hinweis = 'Der gewählte Termin liegt in der Vergangenheit.';
        }
        break;
    }
}

if ($ziel === 'buchen') {
    if (trim((string) ($_POST['website'] ?? '')) !== '' || time() - $start < 3) {
        $ziel = 'pruefen';
        $fehler['allgemein'] = 'Die Buchung konnte nicht abgeschlossen werden. Bitte versuchen Sie es noch einmal.';
    } elseif (!drossel('buchung', 10, 3600)) {
        $ziel = 'pruefen';
        $fehler['allgemein'] = 'Zu viele Buchungen von Ihrem Anschluss. Bitte versuchen Sie es später noch einmal.';
    } else {
        try {
            $buchung = Buchung::buchen($aktion, $slot, $name, $email, [
                ...Felder::angaben($fragen, $werte),
                ...Felder::angaben($datenFelder, $werte),
            ]);
            weiterleiten(aktion_url($aktion) . '?fertig=' . rawurlencode($buchung['token']));
        } catch (TerminVergeben $e) {
            $ziel = 'termin';
            $hinweis = 'Der gewählte Termin wurde gerade vergeben. Bitte wählen Sie einen anderen.';
            $slot = 0;
        } catch (Throwable $e) {
            protokoll('Buchung fehlgeschlagen: ' . $e->getMessage());
            $ziel = 'pruefen';
            $fehler['allgemein'] = 'Die Buchung ist im Moment leider nicht möglich (Terminkalender nicht erreichbar). Bitte versuchen Sie es später noch einmal.';
        }
    }
}

/** Versteckte Felder für alle Schritte außer dem angezeigten. */
$zustand = function (string $angezeigt) use ($fragen, $datenFelder, $werte, $slot, $name, $email, $datenschutz, $start): string {
    $h = '<input type="hidden" name="t" value="' . $start . '">';
    if ($angezeigt !== 'fragen') {
        $h .= Felder::versteckt($fragen, $werte);
    }
    if ($angezeigt !== 'termin' && $slot > 0) {
        $h .= '<input type="hidden" name="slot" value="' . $slot . '">';
    }
    if ($angezeigt !== 'daten') {
        $h .= Felder::versteckt($datenFelder, $werte);
        foreach (['name' => $name, 'email' => $email] as $k => $v) {
            if ($v !== '') {
                $h .= '<input type="hidden" name="' . $k . '" value="' . e($v) . '">';
            }
        }
        if ($datenschutz) {
            $h .= '<input type="hidden" name="datenschutz" value="ja">';
        }
    }
    return $h;
};

$erster = array_key_first($schritte) === $ziel;
$kopf = $erster
    ? '<h1>' . e($aktion['titel']) . '</h1><div class="einleitung">' . absatz((string) $aktion['einleitung']) . '</div>'
    : '<p class="ueberzeile">' . e($aktion['titel']) . '</p>';
$fehlerBox = '';
if ($fehler) {
    $fehlerBox = '<div class="meldung fehler" role="alert">'
        . e($fehler['allgemein'] ?? 'Bitte prüfen Sie die markierten Angaben.') . '</div>';
}
if ($hinweis !== '') {
    $fehlerBox .= '<div class="meldung warnung" role="alert">' . e($hinweis) . '</div>';
}
$formAnfang = '<form method="post" action="' . e(aktion_url($aktion)) . '" class="buchung">';
$zurueck = function (string $nach): string {
    return '<button type="submit" name="ziel" value="' . e($nach) . '" class="knopf" formnovalidate>Zurück</button>';
};

$html = $kopf . $fehlerBox;

switch ($ziel) {
    case 'fragen':
        $html .= $formAnfang . $zustand('fragen');
        foreach ($fragen as $f) {
            $html .= Felder::html($f, $werte[(int) $f['id']] ?? '', $fehler[(int) $f['id']] ?? null);
        }
        $html .= '<div class="aktionen"><button type="submit" name="ziel" value="termin" class="knopf primaer">Weiter</button></div></form>';
        break;

    case 'termin':
        if (!$erster) {
            $html .= '<h1>Termin wählen</h1>';
        }
        $infos = ['Dauer: ' . (int) $aktion['dauer'] . ' Minuten'];
        if (trim((string) $aktion['ort']) !== '') {
            $infos[] = 'Ort: ' . e($aktion['ort']);
        }
        $html .= '<p class="info">' . implode(' · ', $infos) . '</p>';
        try {
            $frei = Buchung::freieTermine($aktion);
            $kalenderFehler = false;
        } catch (Throwable $e) {
            protokoll('Freie Termine ' . $aktion['slug'] . ': ' . $e->getMessage());
            $frei = [];
            $kalenderFehler = true;
        }
        $html .= $formAnfang . $zustand('termin') . '<input type="hidden" name="ziel" value="daten">';
        if ($kalenderFehler) {
            $html .= '<div class="meldung fehler">Die freien Termine können im Moment nicht geladen werden. Bitte versuchen Sie es in einigen Minuten noch einmal.</div>'
                . absatz(einstellung('kontakt_hinweis'));
        } elseif (!$frei) {
            $html .= '<div class="meldung">Zurzeit sind keine Termine frei.</div>' . absatz(einstellung('kontakt_hinweis'));
        } else {
            $html .= terminwahl_html($frei, $slot, (string) ($_POST['tag'] ?? ''), (string) ($_POST['monat'] ?? ''), (int) $aktion['plaetze'] > 1);
        }
        if ($fragen) {
            $html .= '<div class="aktionen">' . $zurueck('fragen') . '</div>';
        }
        $html .= '</form>';
        break;

    case 'daten':
        $html .= '<h1>Ihre Daten</h1>' . $formAnfang . $zustand('daten')
            // Enter-Taste soll „Weiter“ auslösen (erster Submit-Knopf im Formular)
            . '<button type="submit" name="ziel" value="pruefen" class="standard-knopf" tabindex="-1" aria-hidden="true">Weiter</button>'
            . '<p class="gewaehlt">Ihr Termin: <strong>' . e(termin_text($slot, $slot + (int) $aktion['dauer'] * 60)) . '</strong>'
            . ' <button type="submit" name="ziel" value="termin" class="link" formnovalidate>ändern</button></p>';
        $html .= Felder::html(['id' => 0, 'name' => 'name', 'typ' => 'text', 'bezeichnung' => 'Vor- und Nachname', 'pflicht' => 1, 'hinweis' => '', 'optionen' => '', 'autocomplete' => 'name'], $name, $fehler['name'] ?? null);
        $html .= Felder::html(['id' => 0, 'name' => 'email', 'typ' => 'email', 'bezeichnung' => 'E-Mail-Adresse', 'pflicht' => 1, 'hinweis' => 'An diese Adresse senden wir die Terminbestätigung.', 'optionen' => ''], $email, $fehler['email'] ?? null);
        foreach ($datenFelder as $f) {
            $html .= Felder::html($f, $werte[(int) $f['id']] ?? '', $fehler[(int) $f['id']] ?? null);
        }
        // Spam-Falle: für Menschen unsichtbar
        $html .= '<div class="hp" aria-hidden="true"><label>Webseite <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
        if ($datenschutzUrl !== '') {
            $html .= '<div class="feld' . (isset($fehler['datenschutz']) ? ' hat-fehler' : '') . '"><label class="wahl-option einzel"><input type="checkbox" name="datenschutz" value="ja" required'
                . ($datenschutz ? ' checked' : '') . '> <span>Ich habe die <a href="' . e($datenschutzUrl) . '" target="_blank" rel="noopener">Datenschutzhinweise</a> gelesen und bin mit der Verarbeitung meiner Angaben zur Terminvereinbarung einverstanden. <span class="pflicht">*</span></span></label>'
                . (isset($fehler['datenschutz']) ? '<p class="feld-fehler">' . e($fehler['datenschutz']) . '</p>' : '') . '</div>';
        }
        $html .= '<p class="klein"><span class="pflicht">*</span> Pflichtangabe</p>'
            . '<div class="aktionen">' . $zurueck('termin') . '<button type="submit" name="ziel" value="pruefen" class="knopf primaer">Weiter</button></div></form>';
        break;

    case 'pruefen':
        $aendern = fn (string $nach) => ' <button type="submit" name="ziel" value="' . $nach . '" class="link" formnovalidate>ändern</button>';
        $html .= '<h1>Bitte prüfen Sie Ihre Angaben</h1>' . $formAnfang . $zustand('pruefen')
            . '<dl class="uebersicht">'
            . '<dt>Termin' . $aendern('termin') . '</dt><dd>' . e(termin_text($slot, $slot + (int) $aktion['dauer'] * 60)) . '</dd>';
        if (trim((string) $aktion['ort']) !== '') {
            $html .= '<dt>Ort</dt><dd>' . nl2br(e($aktion['ort'])) . '</dd>';
        }
        if ($fragen) {
            foreach (Felder::angaben($fragen, $werte) as $i => [$bez, $wert]) {
                $html .= '<dt>' . e($bez) . ($i === 0 ? $aendern('fragen') : '') . '</dt><dd>' . nl2br(e($wert !== '' ? $wert : '–')) . '</dd>';
            }
        }
        $html .= '<dt>Name' . $aendern('daten') . '</dt><dd>' . e($name) . '</dd><dt>E-Mail</dt><dd>' . e($email) . '</dd>';
        foreach (Felder::angaben($datenFelder, $werte) as [$bez, $wert]) {
            $html .= '<dt>' . e($bez) . '</dt><dd>' . nl2br(e($wert !== '' ? $wert : '–')) . '</dd>';
        }
        $html .= '</dl><div class="aktionen">' . $zurueck('daten')
            . '<button type="submit" name="ziel" value="buchen" class="knopf primaer">Termin verbindlich buchen</button></div></form>';
        break;
}

seite($aktion['titel'], $html, ['schritte' => [...$schritte, 'fertig' => 'Bestätigung'], 'aktiv' => $ziel, 'skript' => $ziel === 'termin' ? 'buchung.js' : '']);
