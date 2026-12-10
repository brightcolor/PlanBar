<?php
declare(strict_types=1);

/*
 * Terminplaner für Mitarbeiter: eigene Aktionen (Zeitfenster, Pflichtfelder, Kalender), Buchungen, Profil.
 * Anmeldung mit dem Mitarbeiterkonto aus der Nutzerverwaltung (/admin/). Jeder sieht nur seine eigenen Aktionen.
 */

const TB_BEREICH = 'planer';
require __DIR__ . '/../../src/bootstrap.php';
sicherheits_header(true);
Auth::sitzung('planer');

$s = (string) ($_GET['s'] ?? 'aktionen');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post) {
    csrf_pruefen();
}

// ---------------------------------------------------------------- Anmeldung
if (!Auth::angemeldet()) {
    $fehler = '';
    if ($post && $s === 'anmelden') {
        $n = Nutzer::nachBenutzername((string) ($_POST['benutzer'] ?? ''));
        $pw = (string) ($_POST['passwort'] ?? '');
        if (($gesperrt = Auth::gesperrt()) !== null) {
            $fehler = $gesperrt;
        } elseif ($n && (int) $n['aktiv'] === 1 && $n['passwort_hash'] !== '' && password_verify($pw, $n['passwort_hash'])) {
            Auth::anmelden(['nutzer_id' => (int) $n['id'], 'anzeigename' => $n['name']]);
            drossel_zuruecksetzen('login');
            $aenderung = ['letzte_anmeldung' => time()];
            if (password_needs_rehash($n['passwort_hash'], PASSWORD_DEFAULT)) {
                $aenderung['passwort_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            }
            Db::aendern('nutzer', (int) $n['id'], $aenderung);
            weiterleiten('./');
        } else {
            $fehler = Auth::fehlversuch();
        }
    }
    admin_seite('Anmelden', Auth::formular('Terminplaner', $fehler, 'Anmeldung für Mitarbeiter mit Ihrer E-Mail-Adresse. Ihre Zugangsdaten erhalten Sie von der Verwaltung.', 'E-Mail-Adresse'));
    exit;
}
if ($s === 'abmelden' && $post) {
    Auth::abmelden();
}

// Konto bei jedem Aufruf prüfen: gesperrte oder gelöschte Konten werden abgemeldet
$ich = Nutzer::finden((int) ($_SESSION['nutzer_id'] ?? 0));
if (!$ich || (int) $ich['aktiv'] !== 1) {
    $_SESSION = [];
    session_destroy();
    weiterleiten('./');
}
$_SESSION['anzeigename'] = $ich['name'];
$_SESSION['passwort_aendern'] = (int) $ich['passwort_aendern'] === 1;
define('ICH', (int) $ich['id']);

/** Aktion nur laden, wenn sie dem angemeldeten Mitarbeiter gehört. */
function eigene_aktion(int $id): ?array
{
    return Db::eine('SELECT * FROM aktionen WHERE id = ? AND nutzer_id = ?', [$id, ICH]);
}

function nicht_gefunden(string $aktiv = 'aktionen'): never
{
    http_response_code(404);
    admin_seite('Nicht gefunden', '<p>Nicht gefunden.</p><p><a href="./">Zur Übersicht</a></p>', $aktiv);
    exit;
}

// ---------------------------------------------------------------- Profil
if ($s === 'profil' && $post) {
    if (isset($_POST['daten'])) {
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            meldung('fehler', 'Bitte einen Namen angeben.');
        } else {
            Db::aendern('nutzer', ICH, ['name' => mb_substr($name, 0, 120)]);
            meldung('ok', 'Persönliche Daten gespeichert.');
        }
    } elseif (isset($_POST['passwort'])) {
        $neu = (string) ($_POST['neu'] ?? '');
        if (!password_verify((string) ($_POST['aktuell'] ?? ''), $ich['passwort_hash'])) {
            meldung('fehler', 'Das aktuelle Passwort ist falsch.');
        } elseif (($f = Nutzer::passwortFehler($neu)) !== null) {
            meldung('fehler', $f);
        } elseif ($neu !== (string) ($_POST['wiederholen'] ?? '')) {
            meldung('fehler', 'Die beiden neuen Passwörter stimmen nicht überein.');
        } elseif (password_verify($neu, $ich['passwort_hash'])) {
            meldung('fehler', 'Bitte ein anderes als das bisherige Passwort wählen.');
        } else {
            Db::aendern('nutzer', ICH, ['passwort_hash' => password_hash($neu, PASSWORD_DEFAULT), 'passwort_aendern' => 0]);
            session_regenerate_id(true);
            meldung('ok', 'Passwort geändert.');
            weiterleiten('./');
        }
    } elseif (isset($_POST['nextcloud']) || isset($_POST['nextcloud_testen'])) {
        $benutzer = trim((string) ($_POST['caldav_benutzer'] ?? ''));
        $passwort = trim((string) ($_POST['caldav_passwort'] ?? ''));
        if (!Nutzer::verschluesselungBereit()) {
            meldung('fehler', 'Der Nextcloud-Zugang kann nicht gespeichert werden: In config.php fehlt der „schluessel“. Bitte an die Verwaltung wenden.');
        } elseif ($benutzer === '') {
            meldung('fehler', 'Bitte den Nextcloud-Benutzernamen angeben.');
        } elseif ($passwort === '' && $ich['caldav_passwort'] === '') {
            meldung('fehler', 'Bitte ein App-Passwort angeben.');
        } else {
            $daten = ['caldav_benutzer' => $benutzer];
            if ($passwort !== '') {
                $daten['caldav_passwort'] = Nutzer::verschluesseln($passwort);
            }
            Db::aendern('nutzer', ICH, $daten);
            meldung('ok', 'Nextcloud-Zugang gespeichert.');
            if (isset($_POST['nextcloud_testen'])) {
                $url = (string) Db::wert("SELECT kalender_url FROM aktionen WHERE nutzer_id = ? AND kalender_url <> '' ORDER BY aktiv DESC, id DESC LIMIT 1", [ICH]);
                if ($url === '') {
                    meldung('warnung', 'Zum Testen fehlt eine Kalender-Adresse. Tragen Sie sie in einer Aktion ein und nutzen Sie dort „Verbindung testen“.');
                } else {
                    try {
                        $name = CalDav::fuerAktion(['nutzer_id' => ICH], $url)->pruefen();
                        meldung('ok', 'Verbindung erfolgreich: Kalender „' . $name . '“ ist erreichbar und beschreibbar.');
                    } catch (Throwable $e) {
                        meldung('fehler', 'Verbindungstest: ' . $e->getMessage());
                    }
                }
            }
        }
    } elseif (isset($_POST['nextcloud_entfernen'])) {
        Db::aendern('nutzer', ICH, ['caldav_benutzer' => '', 'caldav_passwort' => '']);
        meldung('ok', 'Nextcloud-Zugang entfernt.');
    }
    weiterleiten('?s=profil');
}

// Solange ein neues Passwort verlangt wird, nur die Profilseite
if ($_SESSION['passwort_aendern'] && $s !== 'profil') {
    weiterleiten('?s=profil');
}

if ($s === 'profil') {
    $erzwungen = $_SESSION['passwort_aendern'];
    $passwortForm = '<form method="post" action="?s=profil" class="block">' . csrf_feld() . '<h2>Passwort ändern</h2>'
        . '<div class="raster2"><div class="feld"><label for="aktuell">' . ($erzwungen ? 'Vorläufiges Passwort' : 'Aktuelles Passwort') . '</label><input type="password" id="aktuell" name="aktuell" autocomplete="current-password" required></div><div></div>'
        . '<div class="feld"><label for="neu">Neues Passwort</label><input type="password" id="neu" name="neu" autocomplete="new-password" minlength="' . Nutzer::MIN_PASSWORT . '" required><p class="hilfe">Mindestens ' . Nutzer::MIN_PASSWORT . ' Zeichen.</p></div>'
        . '<div class="feld"><label for="wiederholen">Neues Passwort wiederholen</label><input type="password" id="wiederholen" name="wiederholen" autocomplete="new-password" required></div></div>'
        . '<div class="leiste-einfach"><button class="knopf primaer" name="passwort" value="1">Passwort ändern</button></div></form>';
    if ($erzwungen) {
        admin_seite('Neues Passwort', '<div class="meldung warnung">Willkommen, ' . e($ich['name']) . '! Bitte legen Sie vor dem ersten Arbeiten ein eigenes Passwort fest.</div>' . $passwortForm, 'profil');
        exit;
    }

    $zugangGespeichert = $ich['caldav_benutzer'] !== '' && $ich['caldav_passwort'] !== '';
    $global = (string) config()['caldav']['benutzer'] !== '';
    $html = '<h1>Profil</h1>'
        . '<form method="post" action="?s=profil" class="block">' . csrf_feld() . '<h2>Persönliche Daten</h2><div class="raster2">'
        . '<div class="feld"><label for="name">Name</label><input id="name" name="name" value="' . e($ich['name']) . '" required maxlength="120"></div>'
        . '<div class="feld"><span class="label">E-Mail-Adresse</span><p><strong>' . e($ich['email'] !== '' ? $ich['email'] : $ich['benutzername']) . '</strong></p>'
        . '<p class="hilfe">Ihr Anmeldename. An diese Adresse kommt jede Buchung und Absage Ihrer Aktionen. Ändern kann sie die Verwaltung.</p></div>'
        . '</div>'
        . '<div class="leiste-einfach"><button class="knopf primaer" name="daten" value="1">Speichern</button></div></form>';

    $html .= '<form method="post" action="?s=profil" class="block">' . csrf_feld() . '<h2>Nextcloud-Zugang</h2>'
        . '<p class="hilfe">Mit diesem Zugang liest der Terminplaner Ihre belegten Zeiten und trägt gebuchte Termine in Ihren Kalender ein. '
        . 'Legen Sie dafür in Nextcloud unter <em>Persönliche Einstellungen → Sicherheit</em> ein App-Passwort an („Neues App-Passwort erstellen“) und tragen Sie es hier ein. Ihr normales Nextcloud-Passwort wird nicht benötigt.</p>';
    if (!Nutzer::verschluesselungBereit()) {
        $html .= '<div class="meldung warnung">Die Speicherung ist noch nicht eingerichtet (in config.php fehlt der „schluessel“). Bitte wenden Sie sich an die Verwaltung.</div>';
    }
    $html .= '<p>Status: ' . ($zugangGespeichert
            ? '<span class="marke-gruen">hinterlegt</span> für Nextcloud-Benutzer <strong>' . e($ich['caldav_benutzer']) . '</strong>'
            : ($global ? '<span class="marke-grau">nicht hinterlegt</span> – es wird der zentrale Zugang verwendet.' : '<span class="marke-rot">nicht hinterlegt</span> – Termine können nicht in Nextcloud eingetragen werden.')) . '</p>'
        . '<div class="raster2"><div class="feld"><label for="caldav_benutzer">Nextcloud-Benutzername</label><input id="caldav_benutzer" name="caldav_benutzer" value="' . e($ich['caldav_benutzer']) . '" autocomplete="off"></div>'
        . '<div class="feld"><label for="caldav_passwort">App-Passwort</label><input type="password" id="caldav_passwort" name="caldav_passwort" autocomplete="new-password" placeholder="' . ($zugangGespeichert ? '•••••••• (unverändert lassen)' : '') . '"><p class="hilfe">Wird verschlüsselt gespeichert und nie wieder angezeigt.</p></div></div>'
        . '<div class="leiste-einfach"><button class="knopf primaer" name="nextcloud" value="1">Speichern</button>'
        . '<button class="knopf" name="nextcloud_testen" value="1">Speichern und testen</button>'
        . ($zugangGespeichert ? '<button class="knopf gefahr" name="nextcloud_entfernen" value="1" formnovalidate data-bestaetigen="Nextcloud-Zugang wirklich entfernen?">Zugang entfernen</button>' : '')
        . '</div></form>';
    $html .= $passwortForm;
    admin_seite('Profil', $html, 'profil');
    exit;
}

// ---------------------------------------------------------------- Hilfen
function zahl_feld(string $name, string $label, int|string $wert, int $min, int $max, string $einheit = '', string $hilfe = ''): string
{
    $eingabe = '<input type="number" id="' . e($name) . '" name="a[' . e($name) . ']" value="' . e($wert) . '" min="' . $min . '" max="' . $max . '" required>'
        . '<span class="einheit">' . e($einheit) . '</span>';
    return einstell_zeile($name, $label, $eingabe, $hilfe);
}

/** Eine Einstellung pro Zeile: Bezeichnung · Eingabe · Erklärung */
function einstell_zeile(string $id, string $label, string $eingabe, string $hilfe): string
{
    return '<div class="einstellzeile"><label for="' . e($id) . '">' . e($label) . '</label>'
        . '<div class="eingabe">' . $eingabe . '</div>'
        . '<p class="erklaerung">' . e($hilfe) . '</p></div>';
}

function slug_aus(string $titel): string
{
    $s = mb_strtolower($titel);
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return substr(trim($s, '-'), 0, 60);
}

function zeitraum_text(int $aktionId): string
{
    $z = Db::eine('SELECT MIN(datum_von) AS von, MAX(datum_bis) AS bis FROM zeitfenster WHERE aktion_id = ?', [$aktionId]);
    if (!$z || !$z['von']) {
        return '<span class="gedimmt">keine Zeitfenster</span>';
    }
    $text = $z['von'] === $z['bis'] ? datum_de($z['von']) : datum_de($z['von']) . ' – ' . datum_de($z['bis']);
    $vorbei = $z['bis'] < lokal(time())->format('Y-m-d');
    return e($text) . ($vorbei ? ' <span class="marke-grau">vorbei</span>' : '');
}

const AKTION_STANDARD = [
    'id' => 0, 'titel' => '', 'slug' => '', 'einleitung' => '', 'ort' => '', 'dauer' => 30, 'raster' => 30, 'puffer' => 0,
    'vorlauf' => 12, 'plaetze' => 1, 'storno_bis' => 24, 'kalender_url' => '', 'konflikt_urls' => '', 'benachrichtigung' => '',
    'bestaetigung' => '', 'aktiv' => 1, 'vorlage_id' => null,
];

/** Auswahlfeld für das Design der Buchungsseite. */
function vorlage_auswahl(int $gewaehlt): string
{
    $vorlagen = Vorlagen::alle();
    $h = '<div class="feld"><label for="vorlage_id">Design der Buchungsseite</label><select id="vorlage_id" name="a[vorlage_id]">'
        . '<option value="">Standard (Farbe und Logo aus den globalen Einstellungen)</option>';
    $beschreibung = '';
    foreach ($vorlagen as $v) {
        $h .= '<option value="' . $v['id'] . '"' . ($v['id'] === $gewaehlt ? ' selected' : '') . '>' . e($v['name']) . '</option>';
        if ($v['id'] === $gewaehlt) {
            $beschreibung = $v['beschreibung'];
        }
    }
    $h .= '</select><p class="hilfe">' . ($beschreibung !== '' ? e($beschreibung) . ' ' : '')
        . ($vorlagen ? 'Die Vorlagen legt die Verwaltung in der Nutzerverwaltung an. Nach dem Speichern zeigt „Buchungsseite öffnen“ das Ergebnis.' : 'Noch keine Vorlagen angelegt – das macht die Verwaltung in der Nutzerverwaltung.')
        . '</p></div>';
    return $h;
}

/** Kalender prüfen und Ergebnis als Meldungen liefern. */
function kalender_testen(array $aktion): array
{
    $ergebnis = [];
    try {
        [$benutzer, , $herkunft] = Nutzer::caldavZugang(ICH);
        if ($benutzer === '') {
            $ergebnis[] = ['warnung', 'Kein Nextcloud-Zugang hinterlegt. Bitte unter „Profil“ Nextcloud-Benutzer und App-Passwort eintragen.'];
        } elseif ($herkunft === 'config') {
            $ergebnis[] = ['warnung', 'Sie haben keinen eigenen Nextcloud-Zugang hinterlegt, es wird der zentrale Zugang verwendet.'];
        }
    } catch (Throwable $e) {
        $ergebnis[] = ['fehler', $e->getMessage()];
    }
    $urls = Buchung::kalender($aktion);
    if (!$urls) {
        $ergebnis[] = ['warnung', 'Keine Kalender-Adresse eingetragen: Termine werden nur hier gespeichert, nicht in Nextcloud.'];
    }
    foreach ($urls as $i => $url) {
        try {
            $name = CalDav::fuerAktion(['nutzer_id' => ICH], $url)->pruefen();
            $ergebnis[] = ['ok', ($i === 0 ? 'Zielkalender' : 'Konfliktkalender') . ' „' . $name . '“ erreichbar.'];
        } catch (Throwable $e) {
            $ergebnis[] = ['fehler', ($i === 0 ? 'Zielkalender' : 'Konfliktkalender') . ': ' . $e->getMessage()];
        }
    }
    return $ergebnis;
}

// ---------------------------------------------------------------- Aktionen speichern/duplizieren/löschen
if ($s === 'aktion' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0 && !eigene_aktion($id)) {
        nicht_gefunden();
    }
    $ein = (array) ($_POST['a'] ?? []);
    $a = AKTION_STANDARD;
    foreach (['titel', 'slug', 'einleitung', 'ort', 'kalender_url', 'konflikt_urls', 'benachrichtigung', 'bestaetigung'] as $k) {
        $a[$k] = trim(str_replace("\r\n", "\n", (string) ($ein[$k] ?? '')));
    }
    foreach (['dauer', 'raster', 'puffer', 'vorlauf', 'plaetze', 'storno_bis'] as $k) {
        $a[$k] = (int) ($ein[$k] ?? AKTION_STANDARD[$k]);
    }
    $a['aktiv'] = isset($ein['aktiv']) ? 1 : 0;
    // Gelöschte oder unbekannte Vorlage = Standard-Aussehen
    $vorlageId = (int) ($ein['vorlage_id'] ?? 0);
    $a['vorlage_id'] = $vorlageId > 0 && Db::wert('SELECT 1 FROM vorlagen WHERE id = ?', [$vorlageId]) ? $vorlageId : null;
    $a['id'] = $id;
    $a['nutzer_id'] = ICH;

    $zeilen = [];
    foreach ((array) ($_POST['z'] ?? []) as $z) {
        $wt = implode('', array_intersect(['1', '2', '3', '4', '5', '6', '7'], (array) ($z['wt'] ?? [])));
        $zeilen[] = [
            'datum_von' => trim((string) ($z['datum_von'] ?? '')),
            'datum_bis' => trim((string) ($z['datum_bis'] ?? '')),
            'zeit_von' => trim((string) ($z['zeit_von'] ?? '')),
            'zeit_bis' => trim((string) ($z['zeit_bis'] ?? '')),
            'wochentage' => $wt,
            'loeschen' => !empty($z['loeschen']),
        ];
    }
    $felderEin = [];
    foreach ((array) ($_POST['fe'] ?? []) as $f) {
        $felderEin[] = [
            'id' => (int) ($f['id'] ?? 0),
            'bezeichnung' => trim((string) ($f['bezeichnung'] ?? '')),
            'typ' => (string) ($f['typ'] ?? 'text'),
            'schritt' => (string) ($f['schritt'] ?? 'daten'),
            'optionen' => trim(str_replace("\r\n", "\n", (string) ($f['optionen'] ?? ''))),
            'hinweis' => trim(str_replace("\r\n", "\n", (string) ($f['hinweis'] ?? ''))),
            'pflicht' => !empty($f['pflicht']) ? 1 : 0,
            'sortierung' => (int) ($f['sortierung'] ?? 0),
            'loeschen' => !empty($f['loeschen']),
        ];
    }

    // Duplizieren
    if (isset($_POST['duplizieren']) && $id > 0 && ($orig = Buchung::aktion($id))) {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $neu = $orig;
        unset($neu['id']);
        $neu['titel'] .= ' (Kopie)';
        $basis = substr($orig['slug'], 0, 50) . '-kopie';
        $neu['slug'] = $basis;
        for ($i = 2; Db::wert('SELECT 1 FROM aktionen WHERE slug = ?', [$neu['slug']]); $i++) {
            $neu['slug'] = $basis . '-' . $i;
        }
        $neu['aktiv'] = 0;
        $neu['erstellt'] = time();
        $neuId = Db::einfuegen('aktionen', $neu);
        foreach (Buchung::zeitfenster($id) as $z) {
            unset($z['id']);
            $z['aktion_id'] = $neuId;
            Db::einfuegen('zeitfenster', $z);
        }
        foreach (Felder::fuerAktion($id) as $f) {
            unset($f['id']);
            $f['aktion_id'] = $neuId;
            Db::einfuegen('felder', $f);
        }
        $pdo->commit();
        meldung('ok', 'Kopie angelegt (noch nicht aktiv). Bitte Titel, Adresse und Zeitfenster anpassen.');
        weiterleiten('?s=aktion&id=' . $neuId);
    }

    // Löschen
    if (isset($_POST['loeschen']) && $id > 0) {
        $anzahl = (int) Db::wert('SELECT COUNT(*) FROM buchungen WHERE aktion_id = ?', [$id]);
        if ($anzahl > 0) {
            meldung('fehler', "Die Aktion hat $anzahl Buchung(en) und kann nicht gelöscht werden. Setzen Sie sie stattdessen auf inaktiv.");
            weiterleiten('?s=aktion&id=' . $id);
        }
        Db::ausfuehren('DELETE FROM aktionen WHERE id = ?', [$id]);
        meldung('ok', 'Aktion gelöscht.');
        weiterleiten('?s=aktionen');
    }

    // Prüfen
    $fehler = [];
    if ($a['titel'] === '') {
        $fehler[] = 'Bitte einen Titel angeben.';
    }
    if ($a['slug'] === '') {
        $a['slug'] = slug_aus($a['titel']);
    }
    $a['slug'] = strtolower($a['slug']);
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $a['slug']) || in_array($a['slug'], ['admin', 'assets', 'storno'], true)) {
        $fehler[] = 'Die Adresse darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten (z. B. „mietergespraeche-2026“).';
    } elseif (Db::wert('SELECT 1 FROM aktionen WHERE slug = ? AND id <> ?', [$a['slug'], $id])) {
        $fehler[] = 'Die Adresse „' . $a['slug'] . '“ ist bereits vergeben.';
    }
    $grenzen = ['dauer' => [5, 720, 'Termindauer'], 'raster' => [5, 720, 'Taktung'], 'puffer' => [0, 240, 'Pufferzeit'],
        'vorlauf' => [0, 2160, 'Vorlaufzeit'], 'plaetze' => [1, 100, 'Plätze je Termin'], 'storno_bis' => [-1, 720, 'Absagefrist']];
    foreach ($grenzen as $k => [$min, $max, $label]) {
        if ($a[$k] < $min || $a[$k] > $max) {
            $fehler[] = "$label muss zwischen $min und $max liegen.";
        }
    }
    foreach (array_merge([$a['kalender_url']], preg_split('/\R/', $a['konflikt_urls'])) as $u) {
        if (trim($u) !== '' && !preg_match('~^https?://\S+$~i', trim($u))) {
            $fehler[] = 'Ungültige Kalender-Adresse: ' . $u;
        }
    }
    foreach (preg_split('/[\s,;]+/', $a['benachrichtigung'], -1, PREG_SPLIT_NO_EMPTY) as $m) {
        if (!filter_var($m, FILTER_VALIDATE_EMAIL)) {
            $fehler[] = 'Ungültige E-Mail-Adresse für Benachrichtigungen: ' . $m;
        }
    }
    $zeitfenster = [];
    foreach ($zeilen as $nr => $z) {
        if ($z['loeschen'] || ($z['datum_von'] === '' && $z['datum_bis'] === '')) {
            continue;
        }
        $zeile = 'Zeitfenster ' . ($nr + 1) . ': ';
        if ($z['datum_bis'] === '') {
            $z['datum_bis'] = $z['datum_von'];
        }
        $dv = DateTimeImmutable::createFromFormat('!Y-m-d', $z['datum_von']);
        $db = DateTimeImmutable::createFromFormat('!Y-m-d', $z['datum_bis']);
        $tv = Slots::uhrzeit($z['zeit_von']);
        $tb = Slots::uhrzeit($z['zeit_bis']);
        if (!$dv || !$db) {
            $fehler[] = $zeile . 'Bitte gültige Daten angeben.';
        } elseif ($db < $dv) {
            $fehler[] = $zeile . 'Das Enddatum liegt vor dem Startdatum.';
        } elseif ($dv->diff($db)->days > 366) {
            $fehler[] = $zeile . 'Höchstens ein Jahr pro Zeitfenster.';
        }
        if (!$tv || !$tb) {
            $fehler[] = $zeile . 'Bitte gültige Uhrzeiten angeben.';
        } elseif ($tb[0] * 60 + $tb[1] <= $tv[0] * 60 + $tv[1]) {
            $fehler[] = $zeile . 'Die Endzeit muss nach der Startzeit liegen.';
        }
        if ($z['wochentage'] === '') {
            $fehler[] = $zeile . 'Bitte mindestens einen Wochentag wählen.';
        }
        if ($tv && $tb) {
            $z['zeit_von'] = sprintf('%02d:%02d', ...$tv);
            $z['zeit_bis'] = sprintf('%02d:%02d', ...$tb);
        }
        unset($z['loeschen']);
        $zeitfenster[] = $z;
    }
    $felder = [];
    foreach ($felderEin as $nr => $f) {
        if ($f['loeschen'] || ($f['id'] === 0 && $f['bezeichnung'] === '')) {
            continue;
        }
        $zeile = 'Feld ' . ($nr + 1) . ': ';
        if ($f['bezeichnung'] === '') {
            $fehler[] = $zeile . 'Bitte eine Bezeichnung angeben.';
        }
        if (!isset(Felder::TYPEN[$f['typ']])) {
            $f['typ'] = 'text';
        }
        if (!isset(Felder::SCHRITTE[$f['schritt']])) {
            $f['schritt'] = 'daten';
        }
        if (in_array($f['typ'], Felder::MIT_OPTIONEN, true) && !Felder::optionen($f)) {
            $fehler[] = $zeile . '„' . $f['bezeichnung'] . '“ braucht mindestens eine Auswahlmöglichkeit (eine pro Zeile).';
        }
        if ($f['typ'] === 'hinweis') {
            $f['pflicht'] = 0;
        }
        $felder[] = $f;
    }

    if (isset($_POST['kalendertest'])) {
        foreach (kalender_testen($a) as [$typ, $text]) {
            $_SESSION['meldungen'][] = [$typ, $text];
        }
        $GLOBALS['formular'] = [$a, $zeitfenster ?: array_map(fn ($z) => array_diff_key($z, ['loeschen' => 1]), $zeilen), $felder, $fehler];
    } elseif ($fehler) {
        $GLOBALS['formular'] = [$a, $zeitfenster, $felder, $fehler];
    } else {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $daten = array_diff_key($a, ['id' => 1]);
        $daten['nutzer_id'] = ICH;
        if ($id > 0) {
            Db::aendern('aktionen', $id, $daten);
        } else {
            $daten['erstellt'] = time();
            $id = Db::einfuegen('aktionen', $daten);
        }
        Db::ausfuehren('DELETE FROM zeitfenster WHERE aktion_id = ?', [$id]);
        foreach ($zeitfenster as $z) {
            Db::einfuegen('zeitfenster', ['aktion_id' => $id] + $z);
        }
        $behalten = [];
        foreach ($felder as $i => $f) {
            $d = ['aktion_id' => $id, 'sortierung' => $f['sortierung'] ?: ($i + 1) * 10, 'schritt' => $f['schritt'], 'typ' => $f['typ'],
                'bezeichnung' => $f['bezeichnung'], 'optionen' => $f['optionen'], 'pflicht' => $f['pflicht'], 'hinweis' => $f['hinweis']];
            if ($f['id'] > 0 && Db::wert('SELECT 1 FROM felder WHERE id = ? AND aktion_id = ?', [$f['id'], $id])) {
                Db::aendern('felder', $f['id'], $d);
                $behalten[] = $f['id'];
            } else {
                $behalten[] = Db::einfuegen('felder', $d);
            }
        }
        $platzhalter = $behalten ? implode(',', array_map('intval', $behalten)) : '0';
        Db::ausfuehren("DELETE FROM felder WHERE aktion_id = ? AND id NOT IN ($platzhalter)", [$id]);
        $pdo->commit();
        meldung('ok', 'Gespeichert.');
        weiterleiten('?s=aktion&id=' . $id);
    }
}

// ---------------------------------------------------------------- Buchungen: Aktionen
if ($s === 'buchungen' && $post) {
    $b = Db::eine('SELECT * FROM buchungen WHERE id = ?', [(int) ($_POST['buchung'] ?? 0)]);
    $akt = $b ? eigene_aktion((int) $b['aktion_id']) : null;
    if ($b && $akt && isset($_POST['stornieren']) && $b['status'] === 'bestaetigt') {
        Buchung::stornieren($b, $akt, true, !empty($_POST['informieren']));
        meldung('ok', 'Termin von ' . $b['name'] . ' abgesagt' . (!empty($_POST['informieren']) ? ', Kunde wurde per E-Mail informiert.' : '.'));
    } elseif ($b && $akt && isset($_POST['uebertragen']) && $b['status'] === 'bestaetigt') {
        $ok = Buchung::insKalender($b, $akt);
        meldung($ok ? 'ok' : 'fehler', $ok ? 'Termin wurde in den Kalender eingetragen.' : 'Kalender-Eintrag fehlgeschlagen, Details in der Spalte „Kalender“.');
    }
    weiterleiten('?' . http_build_query(['s' => 'buchungen', 'aktion' => $_POST['zurueck_aktion'] ?? '', 'filter' => $_POST['zurueck_filter'] ?? '']));
}


// ---------------------------------------------------------------- CSV-Export
if ($s === 'export') {
    $aktionId = (int) ($_GET['aktion'] ?? 0);
    $zeilen = Db::alle('SELECT b.*, a.titel FROM buchungen b JOIN aktionen a ON a.id = b.aktion_id
        WHERE a.nutzer_id = ?' . ($aktionId ? ' AND b.aktion_id = ' . $aktionId : '') . ' ORDER BY b.beginn', [ICH]);
    $spalten = [];
    foreach ($zeilen as $z) {
        foreach (Buchung::angaben($z) as [$bez]) {
            $spalten[$bez] = true;
        }
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="buchungen-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Aktion', 'Datum', 'Beginn', 'Ende', 'Name', 'E-Mail', ...array_keys($spalten), 'Status', 'Kalender', 'Gebucht am'], ';', '"', '');
    foreach ($zeilen as $z) {
        $angaben = [];
        foreach (Buchung::angaben($z) as [$bez, $wert]) {
            $angaben[$bez] = $wert;
        }
        $zelle = fn ($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : $v; // keine Formeln in Excel
        fputcsv($out, array_map($zelle, [
            $z['titel'], lokal((int) $z['beginn'])->format('d.m.Y'), uhrzeit((int) $z['beginn']), uhrzeit((int) $z['ende']), $z['name'], $z['email'],
            ...array_map(fn ($k) => $angaben[$k] ?? '', array_keys($spalten)),
            $z['status'], Buchung::kalenderStatusText($z['kalender_status']), date('d.m.Y H:i', (int) $z['erstellt']),
        ]), ';', '"', '');
    }
    exit;
}

// ================================================================ Seiten

if ($s === 'aktion') {
    $id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
    if (isset($GLOBALS['formular'])) {
        [$a, $zeitfenster, $felder, $fehler] = $GLOBALS['formular'];
    } else {
        $a = $id ? eigene_aktion($id) : AKTION_STANDARD;
        if (!$a) {
            http_response_code(404);
            admin_seite('Nicht gefunden', '<p>Aktion nicht gefunden.</p>', 'aktionen');
            exit;
        }
        $zeitfenster = $id ? Buchung::zeitfenster($id) : [];
        $felder = $id ? Felder::fuerAktion($id) : [
            ['id' => 0, 'bezeichnung' => 'Telefonnummer', 'typ' => 'tel', 'schritt' => 'daten', 'optionen' => '', 'hinweis' => 'Für Rückfragen zum Termin.', 'pflicht' => 1, 'sortierung' => 10],
        ];
        $fehler = [];
    }

    $zeitfensterZeile = function (string $i, array $z): string {
        $wt = (string) ($z['wochentage'] ?? '12345');
        $html = '<tr class="zeile"><td><input type="date" name="z[' . $i . '][datum_von]" value="' . e($z['datum_von'] ?? '') . '" aria-label="Datum von"></td>'
            . '<td><input type="date" name="z[' . $i . '][datum_bis]" value="' . e($z['datum_bis'] ?? '') . '" aria-label="Datum bis"></td>'
            . '<td><input type="time" name="z[' . $i . '][zeit_von]" value="' . e($z['zeit_von'] ?? '08:00') . '" aria-label="Uhrzeit von" step="300"></td>'
            . '<td><input type="time" name="z[' . $i . '][zeit_bis]" value="' . e($z['zeit_bis'] ?? '17:00') . '" aria-label="Uhrzeit bis" step="300"></td><td class="wochentage">';
        foreach (TB_WOCHENTAGE_KURZ as $n => $kurz) {
            $html .= '<label><input type="checkbox" name="z[' . $i . '][wt][]" value="' . $n . '"' . (str_contains($wt, (string) $n) ? ' checked' : '') . '><span>' . $kurz . '</span></label>';
        }
        return $html . '</td><td><label class="entfernen" title="Zeile entfernen"><input type="checkbox" name="z[' . $i . '][loeschen]" value="1"> <span>entfernen</span></label></td></tr>';
    };

    $feldKarte = function (string $i, array $f): string {
        $typen = '';
        foreach (Felder::TYPEN as $k => $l) {
            $typen .= '<option value="' . $k . '"' . ($k === ($f['typ'] ?? 'text') ? ' selected' : '') . '>' . e($l) . '</option>';
        }
        $schritte = '';
        foreach (Felder::SCHRITTE as $k => $l) {
            $schritte .= '<option value="' . $k . '"' . ($k === ($f['schritt'] ?? 'daten') ? ' selected' : '') . '>' . e($l) . '</option>';
        }
        $mitOptionen = in_array($f['typ'] ?? 'text', Felder::MIT_OPTIONEN, true);
        return '<div class="feldkarte" data-feld>'
            . '<input type="hidden" name="fe[' . $i . '][id]" value="' . (int) ($f['id'] ?? 0) . '">'
            . '<div class="raster4">'
            . '<div class="feld breit2"><label>Bezeichnung / Frage</label><input name="fe[' . $i . '][bezeichnung]" value="' . e($f['bezeichnung'] ?? '') . '" placeholder="z. B. Wohnungsnummer"></div>'
            . '<div class="feld"><label>Typ</label><select name="fe[' . $i . '][typ]" data-typ>' . $typen . '</select></div>'
            . '<div class="feld"><label>Abfrage</label><select name="fe[' . $i . '][schritt]">' . $schritte . '</select></div>'
            . '</div>'
            . '<div class="feld" data-optionen' . ($mitOptionen ? '' : ' hidden') . '><label>Auswahlmöglichkeiten (eine pro Zeile)</label><textarea name="fe[' . $i . '][optionen]" rows="3">' . e($f['optionen'] ?? '') . '</textarea></div>'
            . '<div class="feld"><label>Hinweis unter der Frage (optional)</label><input name="fe[' . $i . '][hinweis]" value="' . e($f['hinweis'] ?? '') . '"></div>'
            . '<div class="feldkarte-fuss">'
            . '<label class="schalter"><input type="checkbox" name="fe[' . $i . '][pflicht]" value="1"' . (!empty($f['pflicht']) ? ' checked' : '') . '> Pflichtfeld</label>'
            . '<label class="sortierung">Reihenfolge <input type="number" name="fe[' . $i . '][sortierung]" value="' . (int) ($f['sortierung'] ?? 0) . '" min="0" max="9999"></label>'
            . '<label class="entfernen"><input type="checkbox" name="fe[' . $i . '][loeschen]" value="1"> entfernen</label>'
            . '</div></div>';
    };

    $titel = $id ? 'Aktion bearbeiten' : 'Neue Aktion';
    $html = '<p><a href="?s=aktionen">← Alle Aktionen</a></p><div class="titelzeile"><h1>' . e($titel) . '</h1>';
    if ($id) {
        $html .= '<div class="knopfgruppe"><a class="knopf" href="' . e(aktion_url($a)) . '" target="_blank" rel="noopener">Buchungsseite öffnen ↗</a>'
            . '<a class="knopf" href="?s=buchungen&amp;aktion=' . $id . '">Buchungen</a></div>';
    }
    $html .= '</div>';
    if ($fehler) {
        $html .= '<div class="meldung fehler" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $fehler)) . '</ul></div>';
    }

    $html .= '<form method="post" action="?s=aktion" class="aktionsformular" id="aktionsformular">' . csrf_feld()
        . '<input type="hidden" name="id" value="' . (int) $id . '">'
        // Standard-Knopf für die Enter-Taste
        . '<button type="submit" name="speichern" value="1" class="standard-knopf" tabindex="-1" aria-hidden="true">Speichern</button>';

    // Grunddaten
    $html .= '<section class="block"><h2>Grunddaten</h2><div class="raster2">'
        . '<div class="feld"><label for="titel">Titel</label><input id="titel" name="a[titel]" value="' . e($a['titel']) . '" required maxlength="200" placeholder="z. B. Mietergespräche Rodauer Weg 29"></div>'
        . '<div class="feld"><label for="slug">Adresse der Buchungsseite</label><div class="mit-praefix"><span>' . e(basis_url()) . '/</span><input id="slug" name="a[slug]" value="' . e($a['slug']) . '" pattern="[a-z0-9][a-z0-9\-]*" maxlength="80" placeholder="wird aus dem Titel erzeugt"></div></div>'
        . '</div>'
        . '<div class="feld"><label for="einleitung">Einleitungstext</label><textarea id="einleitung" name="a[einleitung]" rows="5">' . e($a['einleitung']) . '</textarea><p class="hilfe">Erscheint oben auf der Buchungsseite. Leerzeile = neuer Absatz, **fett**, Links werden automatisch erkannt.</p></div>'
        . '<div class="raster2"><div class="feld"><label for="ort">Ort</label><input id="ort" name="a[ort]" value="' . e($a['ort']) . '" placeholder="z. B. In Ihrer Wohnung, Rodauer Weg 29, 93138 Lappersdorf"></div>'
        . '<div class="feld"><span class="label">Status</span><label class="schalter"><input type="checkbox" name="a[aktiv]" value="1"' . ((int) $a['aktiv'] ? ' checked' : '') . '> Buchungsseite ist aktiv</label></div></div>'
        . vorlage_auswahl((int) ($a['vorlage_id'] ?? 0))
        . '</section>';

    // Zeitfenster
    $html .= '<section class="block"><h2>Buchbare Zeitfenster</h2>'
        . '<p class="hilfe">Termine werden nur innerhalb dieser Zeiträume angeboten, z. B. 17.01.–19.01., jeweils 08:00–17:00 Uhr. Für eine Mittagspause zwei Zeilen anlegen (08:00–12:00 und 13:00–17:00).</p>'
        . '<div class="tabelle-scroll"><table class="zeitfenster"><thead><tr><th>Datum von</th><th>Datum bis</th><th>Uhrzeit von</th><th>Uhrzeit bis</th><th>Wochentage</th><th></th></tr></thead><tbody data-zeilen="zeitfenster">';
    $i = 0;
    foreach ($zeitfenster as $z) {
        $html .= $zeitfensterZeile((string) $i++, $z);
    }
    $html .= $zeitfensterZeile((string) $i++, ['wochentage' => '12345']);
    $html .= '</tbody></table></div>'
        . '<template id="vorlage-zeitfenster">' . $zeitfensterZeile('__I__', ['wochentage' => '12345']) . '</template>'
        . '<button type="button" class="knopf klein" data-hinzufuegen="zeitfenster">+ Zeitfenster</button>'
        . '<div class="einstellungen-liste">'
        . zahl_feld('dauer', 'Termindauer', $a['dauer'], 5, 720, 'Min.', 'Länge eines Termins.')
        . zahl_feld('raster', 'Taktung', $a['raster'], 5, 720, 'Min.', 'Abstand der Startzeiten, z. B. alle 30 Min. Meist gleich der Termindauer.')
        . zahl_feld('puffer', 'Puffer zwischen Terminen', $a['puffer'], 0, 240, 'Min.', 'Freie Zeit vor und nach anderen Terminen, z. B. für den Weg zur nächsten Wohnung.')
        . zahl_feld('vorlauf', 'Mindestvorlauf', $a['vorlauf'], 0, 2160, 'Std.', 'Wie kurzfristig gebucht werden darf. 12 = frühestens 12 Stunden im Voraus.')
        . zahl_feld('plaetze', 'Plätze je Termin', $a['plaetze'], 1, 100, '', '1 = Einzeltermin. Bei mehr Plätzen können mehrere Personen denselben Termin buchen.');
    $stornoSelect = '<select id="storno_bis" name="a[storno_bis]">';
    $stornoOptionen = [-1 => 'nicht möglich', 0 => 'bis Terminbeginn', 2 => 'bis 2 Std. vorher', 12 => 'bis 12 Std. vorher', 24 => 'bis 24 Std. vorher', 48 => 'bis 48 Std. vorher', 72 => 'bis 3 Tage vorher', 168 => 'bis 1 Woche vorher'];
    if (!isset($stornoOptionen[(int) $a['storno_bis']])) {
        $stornoOptionen[(int) $a['storno_bis']] = 'bis ' . (int) $a['storno_bis'] . ' Std. vorher';
    }
    foreach ($stornoOptionen as $k => $l) {
        $stornoSelect .= '<option value="' . $k . '"' . ((int) $a['storno_bis'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    $stornoSelect .= '</select>';
    $html .= einstell_zeile('storno_bis', 'Online-Absage', $stornoSelect, 'Bis wann Kunden über den Link in der Bestätigungsmail selbst absagen können.')
        . '</div></section>';

    // Felder
    $html .= '<section class="block"><h2>Abgefragte Angaben</h2>'
        . '<p class="hilfe">Name und E-Mail-Adresse werden immer abgefragt. Hier legen Sie weitere Felder an. Felder „Vor der Terminauswahl“ erscheinen auf einer eigenen Fragen-Seite vor dem Kalender (z. B. Art des Termins).</p>'
        . '<div data-zeilen="felder">';
    $i = 0;
    foreach ($felder as $f) {
        $html .= $feldKarte((string) $i++, $f);
    }
    $html .= '</div><template id="vorlage-felder">' . $feldKarte('__I__', ['pflicht' => 1, 'schritt' => 'daten']) . '</template>'
        . '<button type="button" class="knopf klein" data-hinzufuegen="felder">+ Feld hinzufügen</button>'
        . '<noscript>' . $feldKarte((string) $i, ['pflicht' => 1]) . '</noscript></section>';

    // Kalender & Benachrichtigung
    $html .= '<section class="block"><h2>Nextcloud-Kalender</h2>'
        . '<div class="feld"><label for="kalender_url">CalDAV-Adresse des Zielkalenders</label><input id="kalender_url" name="a[kalender_url]" value="' . e($a['kalender_url']) . '" placeholder="https://cloud.example.de/remote.php/dav/calendars/benutzer/termine/">'
        . '<p class="hilfe">Gebuchte Termine werden hier eingetragen; vorhandene Einträge in diesem Kalender blockieren die Zeit. Ohne Adresse werden Termine nur in dieser Anwendung gespeichert.</p></div>'
        . '<div class="feld"><label for="konflikt_urls">Weitere Kalender, die belegte Zeiten liefern (optional, eine Adresse pro Zeile)</label><textarea id="konflikt_urls" name="a[konflikt_urls]" rows="2">' . e($a['konflikt_urls']) . '</textarea></div>'
        . '<p class="hilfe">' . ($ich['caldav_benutzer'] !== '' ? 'Verbindung über Ihren Nextcloud-Benutzer <strong>' . e($ich['caldav_benutzer']) . '</strong>' : 'Noch kein eigener Nextcloud-Zugang hinterlegt') . ' (<a href="?s=profil">Profil</a>).</p>'
        . '<button type="submit" name="kalendertest" value="1" class="knopf klein" formnovalidate>Verbindung testen</button>'
        . '</section>';

    $html .= '<section class="block"><h2>Bestätigung & Benachrichtigung</h2>'
        . '<div class="feld"><label for="bestaetigung">Zusatztext für Bestätigungsseite und -mail (optional)</label><textarea id="bestaetigung" name="a[bestaetigung]" rows="3" placeholder="z. B. Bitte halten Sie Ihren Mietvertrag bereit.">' . e($a['bestaetigung']) . '</textarea></div>'
        . '<div class="feld"><label for="benachrichtigung">Weitere Empfänger für Buchungen und Absagen (optional, E-Mail, mehrere mit Komma)</label><input id="benachrichtigung" name="a[benachrichtigung]" value="' . e($a['benachrichtigung']) . '">'
        . '<p class="hilfe">Sie selbst erhalten jede Buchung und Absage ohnehin an Ihre E-Mail-Adresse <strong>' . e($ich['email'] !== '' ? $ich['email'] : '(noch keine hinterlegt)') . '</strong>. Hier tragen Sie zusätzliche Empfänger ein, z. B. ein Sekretariat.</p></div>'
        . '</section>';

    $html .= '<div class="leiste"><button type="submit" name="speichern" value="1" class="knopf primaer">Speichern</button>';
    if ($id) {
        $html .= '<button type="submit" name="duplizieren" value="1" class="knopf" formnovalidate>Duplizieren</button>'
            . '<button type="submit" name="loeschen" value="1" class="knopf gefahr" formnovalidate data-bestaetigen="Aktion wirklich löschen?">Löschen</button>';
    }
    $html .= '</div></form>';

    // Vorschau
    if ($id && !$fehler && !isset($GLOBALS['formular'])) {
        $html .= '<section class="block vorschau"><h2>Vorschau freie Termine</h2>';
        try {
            $frei = Buchung::freieTermine($a);
            if (!$frei) {
                $html .= '<p>Aktuell sind keine Termine frei (Zeitfenster vorbei, ausgebucht oder Kalender belegt).</p>';
            } else {
                $tage = [];
                foreach ($frei as $sl) {
                    $tage[lokal($sl['beginn'])->format('Y-m-d')][] = $sl;
                }
                $html .= '<p>' . count($frei) . ' freie Termine an ' . count($tage) . ' Tag(en):</p><ul class="tagesliste">';
                foreach ($tage as $liste) {
                    $html .= '<li><strong>' . e(datum_kurz($liste[0]['beginn'])) . '</strong> ' . count($liste) . ' frei · '
                        . e(uhrzeit($liste[0]['beginn'])) . '–' . e(uhrzeit(end($liste)['beginn'])) . ' Uhr</li>';
                }
                $html .= '</ul>';
            }
        } catch (Throwable $e) {
            $html .= '<div class="meldung fehler">Kalender nicht erreichbar: ' . e($e->getMessage()) . '</div>';
        }
        $html .= '</section>';
    }
    admin_seite($titel, $html, 'aktionen');
    exit;
}

if ($s === 'buchungen') {
    $aktionId = (int) ($_GET['aktion'] ?? 0);
    $filter = (string) ($_GET['filter'] ?? 'kommend');
    $aktionen = Db::alle('SELECT id, titel FROM aktionen WHERE nutzer_id = ? ORDER BY erstellt DESC, id DESC', [ICH]);
    $bed = ['a.nutzer_id = ?'];
    $p = [ICH];
    if ($aktionId) {
        $bed[] = 'b.aktion_id = ?';
        $p[] = $aktionId;
    }
    $jetzt = time();
    $sortierung = 'b.beginn ASC';
    switch ($filter) {
        case 'vergangen':
            $bed[] = "b.status = 'bestaetigt' AND b.ende <= ?";
            $p[] = $jetzt;
            $sortierung = 'b.beginn DESC';
            break;
        case 'storniert':
            $bed[] = "b.status = 'storniert'";
            $sortierung = 'b.storniert DESC';
            break;
        case 'alle':
            break;
        default:
            $filter = 'kommend';
            $bed[] = "b.status = 'bestaetigt' AND b.ende > ?";
            $p[] = $jetzt;
    }
    $sql = 'SELECT b.*, a.titel, a.slug, a.storno_bis FROM buchungen b JOIN aktionen a ON a.id = b.aktion_id'
        . ($bed ? ' WHERE ' . implode(' AND ', $bed) : '') . " ORDER BY $sortierung LIMIT 1000";
    $liste = Db::alle($sql, $p);

    $html = '<div class="titelzeile"><h1>Buchungen</h1><a class="knopf" href="?s=export&amp;aktion=' . $aktionId . '">CSV-Export</a></div>'
        . '<form method="get" class="filter"><input type="hidden" name="s" value="buchungen">'
        . '<select name="aktion" aria-label="Aktion"><option value="0">Alle Aktionen</option>';
    foreach ($aktionen as $ak) {
        $html .= '<option value="' . $ak['id'] . '"' . ($ak['id'] == $aktionId ? ' selected' : '') . '>' . e($ak['titel']) . '</option>';
    }
    $html .= '</select><select name="filter" aria-label="Zeitraum">';
    foreach (['kommend' => 'Kommende', 'vergangen' => 'Vergangene', 'storniert' => 'Abgesagte', 'alle' => 'Alle'] as $k => $l) {
        $html .= '<option value="' . $k . '"' . ($k === $filter ? ' selected' : '') . '>' . $l . '</option>';
    }
    $html .= '</select><button class="knopf klein" type="submit">Anzeigen</button></form>';

    if (!$liste) {
        $html .= '<p class="leer">Keine Buchungen gefunden.</p>';
    } else {
        $html .= '<p class="gedimmt">' . count($liste) . ' Buchung(en)</p><div class="tabelle-scroll"><table class="liste buchungen"><thead><tr>'
            . '<th>Termin</th><th>Name / Angaben</th>' . ($aktionId ? '' : '<th>Aktion</th>') . '<th>Kalender</th><th></th></tr></thead><tbody>';
        $letzterTag = '';
        foreach ($liste as $b) {
            $tag = datum_lang((int) $b['beginn']);
            if ($tag !== $letzterTag && $filter !== 'storniert') {
                $html .= '<tr class="tagzeile"><th colspan="' . ($aktionId ? 4 : 5) . '">' . e($tag) . '</th></tr>';
                $letzterTag = $tag;
            }
            $ks = (string) $b['kalender_status'];
            $ksKlasse = $ks === 'ok' ? 'marke-gruen' : (str_starts_with($ks, 'fehler') ? 'marke-rot' : 'marke-grau');
            $angaben = '';
            foreach (Buchung::angaben($b) as [$bez, $wert]) {
                $angaben .= '<dt>' . e($bez) . '</dt><dd>' . nl2br(e($wert !== '' ? $wert : '–')) . '</dd>';
            }
            $html .= '<tr' . ($b['status'] !== 'bestaetigt' ? ' class="storniert"' : '') . '>'
                . '<td class="zeit">' . ($filter === 'storniert' ? e(datum_kurz((int) $b['beginn'])) . '<br>' : '') . e(uhrzeit((int) $b['beginn'])) . '–' . e(uhrzeit((int) $b['ende']))
                . ($b['status'] !== 'bestaetigt' ? '<br><span class="marke-rot">abgesagt</span>' : '') . '</td>'
                . '<td><details><summary><strong>' . e($b['name']) . '</strong> · <a href="mailto:' . e($b['email']) . '">' . e($b['email']) . '</a></summary>'
                . '<dl class="angaben">' . $angaben . '<dt>Gebucht am</dt><dd>' . date('d.m.Y H:i', (int) $b['erstellt']) . '</dd>'
                . ($b['storniert'] ? '<dt>Abgesagt am</dt><dd>' . date('d.m.Y H:i', (int) $b['storniert']) . '</dd>' : '') . '</dl></details></td>'
                . ($aktionId ? '' : '<td>' . e($b['titel']) . '</td>')
                . '<td><span class="' . $ksKlasse . '" title="' . e($ks) . '">' . e(Buchung::kalenderStatusText($ks)) . '</span></td><td class="aktionen-zelle">';
            if ($b['status'] === 'bestaetigt') {
                $zurueck = '<input type="hidden" name="zurueck_aktion" value="' . $aktionId . '"><input type="hidden" name="zurueck_filter" value="' . e($filter) . '">';
                if (str_starts_with($ks, 'fehler') || $ks === '') {
                    $html .= '<form method="post" action="?s=buchungen">' . csrf_feld() . $zurueck . '<input type="hidden" name="buchung" value="' . $b['id'] . '">'
                        . '<button class="knopf klein" name="uebertragen" value="1">Erneut eintragen</button></form>';
                }
                if ((int) $b['ende'] > $jetzt) {
                    $html .= '<details class="absage"><summary class="knopf klein">Absagen</summary><form method="post" action="?s=buchungen">' . csrf_feld() . $zurueck
                        . '<input type="hidden" name="buchung" value="' . $b['id'] . '">'
                        . '<label><input type="checkbox" name="informieren" value="1" checked> Kunde per E-Mail informieren</label>'
                        . '<button class="knopf klein gefahr" name="stornieren" value="1">Termin absagen</button></form></details>';
                }
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    admin_seite('Buchungen', $html, 'buchungen');
    exit;
}

// Standard: Aktionsübersicht
$aktionen = Db::alle('SELECT a.*,
        (SELECT COUNT(*) FROM buchungen b WHERE b.aktion_id = a.id AND b.status = \'bestaetigt\' AND b.ende > ?) AS kommend,
        (SELECT COUNT(*) FROM buchungen b WHERE b.aktion_id = a.id AND b.status = \'bestaetigt\') AS gesamt
    FROM aktionen a WHERE a.nutzer_id = ? ORDER BY a.aktiv DESC, a.erstellt DESC, a.id DESC', [time(), ICH]);
$html = '<div class="titelzeile"><h1>Aktionen</h1><a class="knopf primaer" href="?s=aktion">+ Neue Aktion</a></div>';
if (!$aktionen) {
    $html .= '<div class="leer-block"><p>Noch keine Aktion angelegt.</p><p>Eine Aktion ist eine Buchungsseite mit eigenem Link, z. B. „Mietergespräche Rodauer Weg 29, 17.–19. Januar“.</p>'
        . '<a class="knopf primaer" href="?s=aktion">Erste Aktion anlegen</a></div>';
} else {
    $html .= '<div class="tabelle-scroll"><table class="liste"><thead><tr><th>Aktion</th><th>Zeitraum</th><th>Buchungen</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($aktionen as $a) {
        $html .= '<tr><td><a href="?s=aktion&amp;id=' . $a['id'] . '"><strong>' . e($a['titel']) . '</strong></a><br>'
            . '<a class="link-klein" href="' . e(aktion_url($a)) . '" target="_blank" rel="noopener">' . e(aktion_url($a)) . '</a></td>'
            . '<td>' . zeitraum_text((int) $a['id']) . '</td>'
            . '<td><a href="?s=buchungen&amp;aktion=' . $a['id'] . '">' . (int) $a['kommend'] . ' kommend</a><br><span class="gedimmt">' . (int) $a['gesamt'] . ' insgesamt</span></td>'
            . '<td>' . ((int) $a['aktiv'] ? '<span class="marke-gruen">aktiv</span>' : '<span class="marke-grau">inaktiv</span>') . '</td>'
            . '<td class="aktionen-zelle"><a class="knopf klein" href="?s=aktion&amp;id=' . $a['id'] . '">Bearbeiten</a></td></tr>';
    }
    $html .= '</tbody></table></div>';
}
admin_seite('Aktionen', $html, 'aktionen');
