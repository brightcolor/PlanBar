<?php
declare(strict_types=1);

/*
 * Nutzerverwaltung: Mitarbeiterkonten, Design-Vorlagen der Buchungsseiten und globale Einstellungen (Firmenname, Logo, Texte, Mailversand).
 * Keine Terminplaner-Funktionen – die liegen unter /planer/.
 * Anmeldung mit Benutzer/Passwort-Hash aus config.php → admin.
 */

const TB_BEREICH = 'admin';
require __DIR__ . '/../../src/bootstrap.php';
sicherheits_header(true);
Auth::sitzung('admin');

$s = (string) ($_GET['s'] ?? 'nutzer');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post) {
    csrf_pruefen();
}

// ---------------------------------------------------------------- Anmeldung
if (!Auth::angemeldet()) {
    $cfg = config()['admin'];
    if ((string) $cfg['passwort_hash'] === '') {
        admin_seite('Einrichtung', '<div class="schmal"><h1>Noch kein Admin-Passwort</h1>'
            . '<p>In der Datei <code>config.php</code> ist noch kein Passwort hinterlegt. Einen Hash erzeugen Sie mit</p>'
            . '<pre>php bin/admin-hash.php</pre><p>und tragen ihn unter <code>admin → passwort_hash</code> ein.</p></div>');
        exit;
    }
    $fehler = '';
    if ($post && $s === 'anmelden') {
        if (($gesperrt = Auth::gesperrt()) !== null) {
            $fehler = $gesperrt;
        } elseif (hash_equals((string) $cfg['benutzer'], (string) ($_POST['benutzer'] ?? ''))
            && password_verify((string) ($_POST['passwort'] ?? ''), (string) $cfg['passwort_hash'])) {
            Auth::anmelden(['anzeigename' => 'Administrator']);
            drossel_zuruecksetzen('login');
            weiterleiten('./');
        } else {
            $fehler = Auth::fehlversuch();
        }
    }
    admin_seite('Anmelden', Auth::formular('Nutzerverwaltung', $fehler));
    exit;
}
if ($s === 'abmelden' && $post) {
    Auth::abmelden();
}

function planer_url(): string
{
    return basis_url() . '/planer/';
}

// ---------------------------------------------------------------- Mitarbeiter: speichern, Passwort, löschen
if ($s === 'nutzer' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    $n = $id ? Nutzer::finden($id) : null;
    if ($id && !$n) {
        meldung('fehler', 'Mitarbeiter nicht gefunden.');
        weiterleiten('?s=nutzer');
    }

    // Aktionen ohne Mitarbeiter zuordnen
    if (isset($_POST['zuordnen'])) {
        $ziel = Nutzer::finden((int) ($_POST['ziel'] ?? 0));
        if ($ziel) {
            $anzahl = Db::ausfuehren('UPDATE aktionen SET nutzer_id = ? WHERE nutzer_id IS NULL OR nutzer_id NOT IN (SELECT id FROM nutzer)', [(int) $ziel['id']]);
            meldung('ok', "$anzahl Aktion(en) an {$ziel['name']} übertragen.");
        }
        weiterleiten('?s=nutzer');
    }

    if ($n && isset($_POST['passwort_zuruecksetzen'])) {
        $pw = Nutzer::zufallsPasswort();
        Db::aendern('nutzer', $id, ['passwort_hash' => password_hash($pw, PASSWORD_DEFAULT), 'passwort_aendern' => 1]);
        $_SESSION['neues_passwort'] = [$n['benutzername'], $pw];
        weiterleiten('?s=nutzer&id=' . $id);
    }

    if ($n && isset($_POST['nextcloud_entfernen'])) {
        Db::aendern('nutzer', $id, ['caldav_benutzer' => '', 'caldav_passwort' => '']);
        meldung('ok', 'Nextcloud-Zugang von ' . $n['name'] . ' entfernt.');
        weiterleiten('?s=nutzer&id=' . $id);
    }

    if ($n && isset($_POST['loeschen'])) {
        $anzahl = (int) Db::wert('SELECT COUNT(*) FROM aktionen WHERE nutzer_id = ?', [$id]);
        $ziel = Nutzer::finden((int) ($_POST['uebertragen_an'] ?? 0));
        if ($anzahl > 0 && (!$ziel || (int) $ziel['id'] === $id)) {
            meldung('fehler', "{$n['name']} hat $anzahl Aktion(en). Bitte wählen Sie, wer sie übernimmt.");
            weiterleiten('?s=nutzer&id=' . $id);
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        if ($anzahl > 0) {
            Db::ausfuehren('UPDATE aktionen SET nutzer_id = ? WHERE nutzer_id = ?', [(int) $ziel['id'], $id]);
        }
        Db::ausfuehren('DELETE FROM nutzer WHERE id = ?', [$id]);
        $pdo->commit();
        meldung('ok', 'Mitarbeiter ' . $n['name'] . ' gelöscht' . ($anzahl > 0 ? ", $anzahl Aktion(en) an {$ziel['name']} übertragen." : '.'));
        weiterleiten('?s=nutzer');
    }

    // Speichern (neu oder bearbeiten)
    // Anmeldename ist die E-Mail-Adresse (Spalte benutzername, klein geschrieben)
    $email = Nutzer::anmeldename((string) ($_POST['email'] ?? ''));
    $eingabe = [
        'benutzername' => $email,
        'name' => trim((string) ($_POST['name'] ?? '')),
        'email' => $email,
        // Neue Konten sind aktiv; die Checkbox „Konto aktiv“ gibt es nur beim Bearbeiten
        'aktiv' => !$n || !empty($_POST['aktiv']) ? 1 : 0,
    ];
    $pw = (string) ($_POST['passwort'] ?? '');
    $fehler = [];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 200) {
        $fehler[] = 'Bitte eine gültige E-Mail-Adresse angeben. Sie ist zugleich der Anmeldename.';
    } elseif (Db::wert('SELECT 1 FROM nutzer WHERE benutzername = ? AND id <> ?', [$email, $id])) {
        $fehler[] = 'Die E-Mail-Adresse „' . $email . '“ gehört bereits zu einem anderen Mitarbeiter.';
    }
    if ($eingabe['name'] === '') {
        $fehler[] = 'Bitte einen Namen angeben.';
    }
    if (!$n && $pw !== '' && ($f = Nutzer::passwortFehler($pw)) !== null) {
        $fehler[] = $f;
    }
    if ($fehler) {
        $GLOBALS['formular'] = [$eingabe + ['id' => $id], $fehler];
    } else {
        if ($n) {
            Db::aendern('nutzer', $id, $eingabe);
            meldung('ok', 'Gespeichert.');
        } else {
            $erzeugt = $pw === '';
            $pw = $erzeugt ? Nutzer::zufallsPasswort() : $pw;
            $id = Db::einfuegen('nutzer', $eingabe + [
                'passwort_hash' => password_hash($pw, PASSWORD_DEFAULT),
                'passwort_aendern' => 1,
                'erstellt' => time(),
            ]);
            $_SESSION['neues_passwort'] = [$eingabe['benutzername'], $erzeugt ? $pw : null];
        }
        weiterleiten('?s=nutzer&id=' . $id);
    }
}

// ---------------------------------------------------------------- Vorlagen (Design der Buchungsseiten)
if ($s === 'vorlage' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0 && !Vorlagen::finden($id)) {
        weiterleiten('?s=vorlagen');
    }
    if (isset($_POST['loeschen']) && $id > 0) {
        $n = Db::ausfuehren('UPDATE aktionen SET vorlage_id = NULL WHERE vorlage_id = ?', [$id]);
        Db::ausfuehren('DELETE FROM vorlagen WHERE id = ?', [$id]);
        meldung('ok', 'Vorlage gelöscht.' . ($n ? " $n Aktion(en) nutzen jetzt wieder das Standard-Aussehen." : ''));
        weiterleiten('?s=vorlagen');
    }
    if (isset($_POST['duplizieren']) && $id > 0) {
        $v = Vorlagen::finden($id);
        $v['name'] = mb_substr($v['name'] . ' (Kopie)', 0, 80);
        $neu = Db::einfuegen('vorlagen', Vorlagen::zuZeile($v) + ['erstellt' => time()]);
        meldung('ok', 'Vorlage kopiert.');
        weiterleiten('?s=vorlage&id=' . $neu);
    }
    [$v, $fehler] = Vorlagen::normalisieren((array) ($_POST['v'] ?? []));
    if ($fehler) {
        $GLOBALS['vorlage_formular'] = [$v, $fehler];
        $_GET['id'] = (string) $id;
        $s = 'vorlage';
    } else {
        if ($id > 0) {
            Db::aendern('vorlagen', $id, Vorlagen::zuZeile($v));
        } else {
            $id = Db::einfuegen('vorlagen', Vorlagen::zuZeile($v) + ['erstellt' => time()]);
        }
        meldung('ok', 'Vorlage gespeichert.');
        weiterleiten(isset($_POST['vorschau']) ? '?s=vorschau&id=' . $id : '?s=vorlage&id=' . $id);
    }
}

if ($s === 'vorschau') {
    $v = Vorlagen::finden((int) ($_GET['id'] ?? 0));
    if (!$v) {
        weiterleiten('?s=vorlagen');
    }
    // Beispieltermine an den nächsten Werktagen, jeweils vormittags und nachmittags
    $frei = [];
    for ($tag = strtotime('tomorrow'), $n = 0; $n < 6; $tag += 86400) {
        if ((int) lokal($tag)->format('N') >= 6) {
            continue;
        }
        foreach ([9 * 60, 9 * 60 + 45, 10 * 60 + 30, 14 * 60, 14 * 60 + 45, 16 * 60] as $min) {
            $frei[] = ['beginn' => lokal($tag)->setTime(0, 0)->getTimestamp() + $min * 60, 'frei' => 1];
        }
        $n++;
    }
    $inhalt = '<h1>Beratungsgespräch vereinbaren</h1>'
        . '<div class="einleitung"><p>So sieht eine Buchungsseite mit dieser Vorlage aus. Wählen Sie einen passenden Termin – die Bestätigung kommt per E-Mail.</p></div>'
        . '<p class="info">Dauer: 45 Minuten · Ort: Musterstraße 1, 80331 München</p>'
        . terminwahl_html($frei, $frei[1]['beginn'])
        . '<div class="feld" style="margin-top:1.5rem"><label for="vn">Vor- und Nachname <span class="pflicht">*</span></label><input id="vn" value="Erika Mustermann"></div>'
        . '<div class="meldung ok">Beispiel für eine Erfolgsmeldung.</div>'
        . '<div class="aktionen"><button type="button" class="knopf">Zurück</button><button type="button" class="knopf primaer">Weiter</button></div>';
    $banner = '<div style="background:#1d2430;color:#fff;font:14px/1.4 system-ui,sans-serif;padding:8px 16px;text-align:center">'
        . 'Vorschau der Vorlage <strong>' . e($v['name']) . '</strong> · <a style="color:#fff" href="?s=vorlage&amp;id=' . $v['id'] . '">zurück zur Bearbeitung</a></div>';
    seite('Vorschau: ' . $v['name'], $inhalt, [
        'vorlage' => $v,
        'vorspann' => $banner,
        'schritte' => ['termin' => 'Termin', 'daten' => 'Ihre Daten', 'pruefen' => 'Prüfen', 'fertig' => 'Bestätigung'],
        'aktiv' => 'termin',
        'skript' => 'buchung.js',
    ]);
    exit;
}

if ($s === 'vorlage') {
    $id = (int) ($_GET['id'] ?? 0);
    [$v, $fehler] = $GLOBALS['vorlage_formular'] ?? [null, []];
    if (!$v) {
        $v = $id ? Vorlagen::finden($id) : Vorlagen::STANDARD;
        if (!$v) {
            weiterleiten('?s=vorlagen');
        }
    }
    $titel = $id ? 'Vorlage bearbeiten' : 'Neue Vorlage';
    $html = '<p><a href="?s=vorlagen">← Alle Vorlagen</a></p><div class="titelzeile"><h1>' . e($titel) . '</h1>'
        . ($id ? '<a class="knopf" href="?s=vorschau&amp;id=' . $id . '" target="_blank" rel="noopener">Vorschau öffnen ↗</a>' : '') . '</div>';
    if ($fehler) {
        $html .= '<div class="meldung fehler" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $fehler)) . '</ul></div>';
    }
    $farbe = fn (string $k, string $label, string $hilfe) => '<div class="feld"><label for="v-' . $k . '">' . e($label) . '</label>'
        . '<input type="color" id="v-' . $k . '" name="v[' . $k . ']" value="' . e($v[$k]) . '">'
        . ($hilfe !== '' ? '<p class="hilfe">' . e($hilfe) . '</p>' : '') . '</div>';
    $auswahl = function (string $k, string $label, array $optionen) use ($v) {
        $h = '<div class="feld"><label for="v-' . $k . '">' . e($label) . '</label><select id="v-' . $k . '" name="v[' . $k . ']">';
        foreach ($optionen as $wert => $text) {
            $h .= '<option value="' . e((string) $wert) . '"' . ((string) $v[$k] === (string) $wert ? ' selected' : '') . '>' . e($text) . '</option>';
        }
        return $h . '</select></div>';
    };

    $html .= '<form method="post" action="?s=vorlage" class="block">' . csrf_feld() . '<input type="hidden" name="id" value="' . $id . '">'
        . '<h2>Allgemein</h2><div class="raster2">'
        . '<div class="feld"><label for="v-name">Name</label><input id="v-name" name="v[name]" value="' . e($v['name']) . '" required maxlength="80" placeholder="z. B. Hausfarben Firma Muster"><p class="hilfe">So erscheint die Vorlage in der Auswahl im Terminplaner.</p></div>'
        . '<div class="feld"><label for="v-beschreibung">Kurzbeschreibung (optional)</label><input id="v-beschreibung" name="v[beschreibung]" value="' . e($v['beschreibung']) . '" maxlength="300"><p class="hilfe">Hinweis für die Mitarbeiter, wofür die Vorlage gedacht ist.</p></div>'
        . '<div class="feld"><label for="v-firma">Name im Kopf (optional)</label><input id="v-firma" name="v[firma]" value="' . e($v['firma']) . '" maxlength="120"><p class="hilfe">Leer = Firmenname aus den Einstellungen.</p></div>'
        . '<div class="feld"><label for="v-logo_url">Logo-Adresse (optional)</label><input type="url" id="v-logo_url" name="v[logo_url]" value="' . e($v['logo_url']) . '" placeholder="https://…/logo.png"><p class="hilfe">Leer = Logo aus den Einstellungen.</p></div>'
        . '</div><h2>Farben</h2><div class="raster3">';
    foreach (Vorlagen::FARBEN as $k => [$label, $hilfe]) {
        $html .= $farbe($k, $label, $hilfe);
    }
    $html .= '</div><h2>Kopfbereich</h2><div class="raster3">'
        . $auswahl('kopf_stil', 'Stil', Vorlagen::KOPF_STILE)
        . $farbe('kopf_grund', 'Balkenfarbe', 'Nur beim farbigen Balken.')
        . $farbe('kopf_text', 'Schriftfarbe im Balken', 'Für den Firmennamen, falls kein Logo gesetzt ist.')
        . '</div><h2>Schrift und Formen</h2><div class="raster3">'
        . $auswahl('schrift', 'Schrift', array_map(fn ($s) => $s[0], Vorlagen::SCHRIFTEN))
        . '<div class="feld"><label for="v-radius">Eckenrundung</label><input type="number" id="v-radius" name="v[radius]" value="' . (int) $v['radius'] . '" min="0" max="24"><p class="hilfe">0 = eckig, 24 = sehr rund (Pixel).</p></div>'
        . '<div class="feld"><span class="label">Details</span>'
        . '<label class="schalter"><input type="checkbox" name="v[knopf_versal]" value="1"' . ($v['knopf_versal'] ? ' checked' : '') . '> Knöpfe in Großbuchstaben</label>'
        . '<label class="schalter"><input type="checkbox" name="v[zierleiste]" value="1"' . ($v['zierleiste'] ? ' checked' : '') . '> Zierleiste unter der Überschrift (Haupt- und Zweitfarbe)</label></div>'
        . '</div>'
        . '<details class="feld"' . ($v['css'] !== '' ? ' open' : '') . '><summary>Eigenes CSS (für Fortgeschrittene)</summary>'
        . '<textarea name="v[css]" rows="5" spellcheck="false" aria-label="Eigenes CSS" style="font-family:ui-monospace,monospace;font-size:.85rem">' . e($v['css']) . '</textarea>'
        . '<p class="hilfe">Wird nach allen anderen Regeln eingefügt, z. B. <code>.karte{box-shadow:none}</code>.</p></details>'
        . '<div class="leiste"><button class="knopf primaer" type="submit" name="speichern" value="1">Speichern</button>'
        . '<button class="knopf" type="submit" name="vorschau" value="1">Speichern und Vorschau</button>';
    if ($id) {
        $html .= '<button class="knopf" type="submit" name="duplizieren" value="1" formnovalidate>Duplizieren</button>';
    }
    $html .= '</div></form>';

    if ($id) {
        $nutzer = Db::alle('SELECT a.titel, a.slug, n.name FROM aktionen a LEFT JOIN nutzer n ON n.id = a.nutzer_id WHERE a.vorlage_id = ? ORDER BY a.titel', [$id]);
        $html .= '<section class="block"><h2>Verwendet von</h2>';
        if ($nutzer) {
            $html .= '<ul class="aktionen-kurz">';
            foreach ($nutzer as $a) {
                $html .= '<li><strong>' . e($a['titel']) . '</strong>' . ($a['name'] ? ' · ' . e($a['name']) : '') . ' · <a href="' . e(aktion_url($a)) . '" target="_blank" rel="noopener">Buchungsseite</a></li>';
            }
            $html .= '</ul>';
        } else {
            $html .= '<p class="gedimmt">Noch keine Aktion nutzt diese Vorlage. Mitarbeiter wählen sie im Terminplaner unter „Design der Buchungsseite“.</p>';
        }
        $html .= '</section><form method="post" action="?s=vorlage" class="block gefahrzone">' . csrf_feld() . '<input type="hidden" name="id" value="' . $id . '">'
            . '<h2>Vorlage löschen</h2><p>Aktionen mit dieser Vorlage erhalten wieder das Standard-Aussehen.</p>'
            . '<button class="knopf gefahr" name="loeschen" value="1" data-bestaetigen="Vorlage „' . e($v['name']) . '“ wirklich löschen?">Vorlage löschen</button></form>';
    }
    admin_seite($titel, $html, 'vorlagen');
    exit;
}

if ($s === 'vorlagen') {
    $vorlagen = Vorlagen::alle();
    $verwendung = Vorlagen::verwendung();
    $html = '<div class="titelzeile"><h1>Vorlagen</h1><a class="knopf primaer" href="?s=vorlage">+ Neue Vorlage</a></div>'
        . '<p class="hilfe">Vorlagen bestimmen das Aussehen der Buchungsseiten: Farben, Schrift, Kopfbereich und Logo. Mitarbeiter wählen im Terminplaner je Aktion eine Vorlage. Aktionen ohne Vorlage nutzen Farbe und Logo aus den <a href="?s=einstellungen">Einstellungen</a>.</p>';
    if (!$vorlagen) {
        $html .= '<div class="leer-block"><p>Noch keine Vorlagen angelegt.</p><a class="knopf primaer" href="?s=vorlage">Erste Vorlage anlegen</a></div>';
    } else {
        $html .= '<div class="vorlagen-liste">';
        foreach ($vorlagen as $v) {
            $n = $verwendung[$v['id']] ?? 0;
            $html .= '<article class="vorlage-karte">'
                . '<div class="vorlage-muster" aria-hidden="true" style="background:' . e($v['grund']) . '">'
                . '<span style="background:' . e($v['kopf_stil'] === 'balken' ? $v['kopf_grund'] : $v['grund']) . '"></span>'
                . '<i style="background:' . e($v['akzent']) . '"></i><i style="background:' . e($v['akzent2']) . '"></i><i style="background:' . e($v['ueberschrift']) . '"></i></div>'
                . '<div class="vorlage-text"><h2><a href="?s=vorlage&amp;id=' . $v['id'] . '">' . e($v['name']) . '</a></h2>'
                . ($v['beschreibung'] !== '' ? '<p class="gedimmt">' . e($v['beschreibung']) . '</p>' : '')
                . '<p class="hilfe">' . ($n ? $n . ' Aktion(en)' : 'noch nicht verwendet') . '</p>'
                . '<div class="knopfgruppe"><a class="knopf klein" href="?s=vorlage&amp;id=' . $v['id'] . '">Bearbeiten</a>'
                . '<a class="knopf klein" href="?s=vorschau&amp;id=' . $v['id'] . '" target="_blank" rel="noopener">Vorschau ↗</a></div></div></article>';
        }
        $html .= '</div>';
    }
    admin_seite('Vorlagen', $html, 'vorlagen');
    exit;
}

// ---------------------------------------------------------------- Einstellungen speichern
const EINSTELLUNGEN = [
    'firma' => ['Firmenname', 'Erscheint im Kopf der Buchungsseite und als Absendername der E-Mails.'],
    'logo_url' => ['Logo-Adresse (optional)', 'Vollständige https-Adresse eines Logos. Ersetzt den Firmennamen im Kopf.'],
    'farbe' => ['Akzentfarbe', 'Farbe für Knöpfe und Hervorhebungen.'],
    'kontakt_hinweis' => ['Kontakthinweis', 'z. B. „Telefonische Terminvereinbarung: 0171 … (Mo–Do 9–17 Uhr)“. Steht in E-Mails und erscheint, wenn keine Termine frei sind.'],
    'fusszeile' => ['Fußzeile', 'Freitext unter jeder Buchungsseite.'],
    'impressum_url' => ['Impressum-Adresse', ''],
    'datenschutz_url' => ['Datenschutz-Adresse', 'Wenn gesetzt, muss vor der Buchung den Datenschutzhinweisen zugestimmt werden.'],
];

if ($s === 'einstellungen' && $post) {
    if (isset($_POST['testmail'])) {
        $an = trim((string) ($_POST['testmail_an'] ?? ''));
        try {
            Mailer::senden($an, 'Testmail von PlanBar', "Diese Testmail wurde aus der Nutzerverwaltung von PlanBar versendet.\n\n" . date('d.m.Y H:i:s'));
            meldung('ok', !empty(config()['mail']['testmodus']) ? 'Testmodus: Mail wurde nur im Mail-Protokoll abgelegt.' : "Testmail an $an versendet.");
        } catch (Throwable $e) {
            meldung('fehler', 'Versand fehlgeschlagen: ' . $e->getMessage());
        }
    } else {
        $ein = (array) ($_POST['e'] ?? []);
        foreach (array_keys(EINSTELLUNGEN) as $k) {
            $wert = trim(str_replace("\r\n", "\n", (string) ($ein[$k] ?? '')));
            if (in_array($k, ['logo_url', 'impressum_url', 'datenschutz_url'], true) && $wert !== '' && !preg_match('~^https?://\S+$~', $wert)) {
                meldung('fehler', EINSTELLUNGEN[$k][0] . ': bitte eine vollständige Adresse mit https:// angeben.');
                continue;
            }
            if ($k === 'farbe' && !preg_match('/^#[0-9a-fA-F]{6}$/', $wert)) {
                $wert = '#1f6f8b';
            }
            einstellung_setzen($k, $wert);
        }
        einstellung_setzen('uebersicht', !empty($ein['uebersicht']) ? '1' : '0');
        [$einbetten, $ungueltig] = einbetten_pruefen((string) ($ein['einbetten_erlaubt'] ?? ''));
        if ($ungueltig) {
            meldung('fehler', 'Einbetten erlaubt für: nicht übernommen: ' . implode(', ', $ungueltig) . ' – erwartet wird eine Adresse wie https://cloud.example.de');
        }
        einstellung_setzen('einbetten_erlaubt', implode("\n", $einbetten));
        meldung('ok', 'Einstellungen gespeichert.');
    }
    weiterleiten('?s=einstellungen');
}

// ---------------------------------------------------------------- Mail-Protokoll anzeigen
if ($s === 'mail') {
    $datei = basename((string) ($_GET['datei'] ?? ''));
    $pfad = config()['daten_dir'] . '/mails/' . $datei;
    if (!preg_match('/^[\w-]+\.eml$/', $datei) || !is_file($pfad)) {
        http_response_code(404);
        admin_seite('Nicht gefunden', '<p>Mail nicht gefunden.</p>', 'einstellungen');
        exit;
    }
    $roh = (string) file_get_contents($pfad);
    [$kopf, $rumpf] = array_pad(explode("\r\n\r\n", $roh, 2), 2, '');
    // Textteil lesbar machen
    $text = $rumpf;
    if (preg_match('/Content-Transfer-Encoding: quoted-printable\r\n\r\n(.*?)(?:\r\n--tb-|$)/s', $roh, $m)) {
        $text = quoted_printable_decode($m[1]);
    }
    $kopfzeilen = iconv_mime_decode_headers($kopf, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    $kopfText = $kopfzeilen
        ? implode("\n", array_map(fn ($k, $v) => "$k: " . (is_array($v) ? implode(', ', $v) : $v), array_keys($kopfzeilen), $kopfzeilen))
        : $kopf;
    $anhang = preg_match('/filename="([^"]+)"/', $rumpf, $an) ? '<p class="gedimmt">Anhang: ' . e($an[1]) . '</p>' : '';
    admin_seite('Mail', '<p><a href="?s=einstellungen#mails">← Zurück</a></p><h1>Mail aus dem Testmodus</h1>'
        . '<pre class="mail-kopf">' . e($kopfText) . '</pre><pre class="mail-text">' . e($text) . '</pre>' . $anhang, 'einstellungen');
    exit;
}
// ================================================================ Seiten

if ($s === 'nutzer' && (isset($_GET['id']) || isset($GLOBALS['formular']) || isset($_GET['neu']))) {
    if (isset($GLOBALS['formular'])) {
        [$n, $fehler] = $GLOBALS['formular'];
    } else {
        $id = (int) ($_GET['id'] ?? 0);
        $n = $id ? Nutzer::finden($id) : ['id' => 0, 'benutzername' => '', 'name' => '', 'email' => '', 'aktiv' => 1];
        if (!$n) {
            http_response_code(404);
            admin_seite('Nicht gefunden', '<p>Mitarbeiter nicht gefunden.</p>', 'nutzer');
            exit;
        }
        $fehler = [];
    }
    $id = (int) $n['id'];
    $titel = $id ? $n['name'] : 'Neuer Mitarbeiter';
    $html = '<p><a href="?s=nutzer">← Alle Mitarbeiter</a></p><h1>' . e($titel) . '</h1>';

    if (!empty($_SESSION['neues_passwort'])) {
        [$bn, $pw] = $_SESSION['neues_passwort'];
        unset($_SESSION['neues_passwort']);
        $html .= '<div class="meldung ok zugangsdaten"><strong>Zugangsdaten zum Weitergeben</strong>'
            . '<dl><dt>Adresse</dt><dd>' . e(planer_url()) . '</dd><dt>Anmeldename (E-Mail)</dt><dd><code>' . e($bn) . '</code></dd>'
            . '<dt>Vorläufiges Passwort</dt><dd>' . ($pw !== null ? '<code>' . e($pw) . '</code>' : '(wie eingegeben)') . '</dd></dl>'
            . '<p class="hilfe">Das Passwort wird nur jetzt angezeigt. Beim ersten Anmelden muss der Mitarbeiter ein eigenes Passwort festlegen.</p></div>';
    }
    if ($fehler) {
        $html .= '<div class="meldung fehler" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $fehler)) . '</ul></div>';
    }

    $html .= '<form method="post" action="?s=nutzer" class="block">' . csrf_feld() . '<input type="hidden" name="id" value="' . $id . '">'
        . '<h2>Konto</h2><div class="raster2">'
        . '<div class="feld"><label for="name">Name</label><input id="name" name="name" value="' . e($n['name']) . '" required maxlength="120" placeholder="z. B. Anna Berger"></div>'
        . '<div class="feld"><label for="email">E-Mail-Adresse</label><input type="email" id="email" name="email" value="' . e($n['email']) . '" required maxlength="200" placeholder="z. B. anna.berger@example.de" autocomplete="off">'
        . '<p class="hilfe">Damit meldet sich der Mitarbeiter im Terminplaner an. Wird außerdem als Empfänger für Buchungsbenachrichtigungen vorgeschlagen.</p>'
        . ($id && $n['email'] === '' ? '<p class="hilfe"><strong>Noch keine E-Mail-Adresse:</strong> Anmeldung bisher mit „' . e($n['benutzername']) . '“. Nach dem Speichern gilt die E-Mail-Adresse.</p>' : '')
        . '</div>';
    if (!$id) {
        $html .= '<div class="feld"><label for="passwort">Vorläufiges Passwort</label><input type="text" id="passwort" name="passwort" autocomplete="off" minlength="' . Nutzer::MIN_PASSWORT . '" placeholder="leer lassen = automatisch erzeugen"><p class="hilfe">Muss beim ersten Anmelden geändert werden.</p></div>';
    } else {
        $html .= '<div class="feld"><span class="label">Status</span><label class="schalter"><input type="checkbox" name="aktiv" value="1"' . ((int) $n['aktiv'] ? ' checked' : '') . '> Konto aktiv</label>'
            . '<p class="hilfe">Gesperrte Mitarbeiter können sich nicht anmelden. Ihre Buchungsseiten bleiben erreichbar, solange die Aktionen aktiv sind.</p></div>';
    }
    $html .= '</div>' . (!$id ? '<input type="hidden" name="aktiv" value="1">' : '')
        . '<div class="leiste-einfach"><button class="knopf primaer" type="submit" name="speichern" value="1">' . ($id ? 'Speichern' : 'Mitarbeiter anlegen') . '</button></div></form>';

    if ($id) {
        $voll = Nutzer::finden($id);
        $aktionen = Db::alle('SELECT a.id, a.titel, a.slug, a.aktiv,
                (SELECT COUNT(*) FROM buchungen b WHERE b.aktion_id = a.id AND b.status = \'bestaetigt\' AND b.ende > ?) AS kommend
            FROM aktionen a WHERE a.nutzer_id = ? ORDER BY a.aktiv DESC, a.id DESC', [time(), $id]);

        $html .= '<section class="block"><h2>Anmeldung</h2>'
            . '<table class="liste status"><tbody>'
            . '<tr><th>Letzte Anmeldung</th><td>' . ($voll['letzte_anmeldung'] ? date('d.m.Y H:i', (int) $voll['letzte_anmeldung']) : 'noch nie') . '</td></tr>'
            . '<tr><th>Passwort</th><td>' . ((int) $voll['passwort_aendern'] ? '<span class="marke-grau">vorläufig – Wechsel ausstehend</span>' : '<span class="marke-gruen">selbst gewählt</span>') . '</td></tr>'
            . '<tr><th>Nextcloud-Zugang</th><td>' . ($voll['caldav_benutzer'] !== '' ? '<span class="marke-gruen">hinterlegt</span> für <strong>' . e($voll['caldav_benutzer']) . '</strong>' : '<span class="marke-grau">nicht hinterlegt</span>') . '</td></tr>'
            . '</tbody></table>'
            . '<form method="post" action="?s=nutzer" class="leiste-einfach">' . csrf_feld() . '<input type="hidden" name="id" value="' . $id . '">'
            . '<button class="knopf" name="passwort_zuruecksetzen" value="1" data-bestaetigen="Neues vorläufiges Passwort für ' . e($voll['name']) . ' erzeugen? Das bisherige Passwort gilt dann nicht mehr.">Passwort zurücksetzen</button>'
            . ($voll['caldav_benutzer'] !== '' ? '<button class="knopf" name="nextcloud_entfernen" value="1" data-bestaetigen="Nextcloud-Zugang entfernen? Termine dieses Mitarbeiters können dann nicht mehr in Nextcloud eingetragen werden.">Nextcloud-Zugang entfernen</button>' : '')
            . '</form></section>';

        $html .= '<section class="block"><h2>Aktionen dieses Mitarbeiters</h2>';
        if (!$aktionen) {
            $html .= '<p class="gedimmt">Noch keine Aktionen angelegt.</p>';
        } else {
            $html .= '<ul class="aktionen-kurz">';
            foreach ($aktionen as $a) {
                $html .= '<li><strong>' . e($a['titel']) . '</strong> ' . ((int) $a['aktiv'] ? '<span class="marke-gruen">aktiv</span>' : '<span class="marke-grau">inaktiv</span>')
                    . ' · ' . (int) $a['kommend'] . ' kommende Buchung(en) · <a href="' . e(aktion_url($a)) . '" target="_blank" rel="noopener">Buchungsseite</a></li>';
            }
            $html .= '</ul><p class="hilfe">Die Aktionen selbst bearbeitet der Mitarbeiter im Terminplaner.</p>';
        }
        $html .= '</section>';

        $andere = Db::alle('SELECT id, name, benutzername, email FROM nutzer WHERE id <> ? ORDER BY name', [$id]);
        $html .= '<form method="post" action="?s=nutzer" class="block gefahrzone">' . csrf_feld() . '<input type="hidden" name="id" value="' . $id . '"><h2>Mitarbeiter löschen</h2>';
        if ($aktionen) {
            if (!$andere) {
                $html .= '<p>Der Mitarbeiter hat ' . count($aktionen) . ' Aktion(en). Legen Sie zuerst einen weiteren Mitarbeiter an, der sie übernimmt, oder sperren Sie das Konto stattdessen.</p></form>';
            } else {
                $html .= '<p>Die ' . count($aktionen) . ' Aktion(en) samt Buchungen gehen an:</p><div class="feld"><select name="uebertragen_an" required aria-label="Aktionen übertragen an"><option value="">Bitte wählen …</option>';
                foreach ($andere as $o) {
                    $html .= '<option value="' . $o['id'] . '">' . e($o['name'] . ' (' . ($o['email'] !== '' ? $o['email'] : $o['benutzername']) . ')') . '</option>';
                }
                $html .= '</select><p class="hilfe">Neue Kalendereinträge laufen dann über den Nextcloud-Zugang des neuen Mitarbeiters. Die Kalender-Adressen der Aktionen ggf. anpassen.</p></div>';
            }
        } else {
            $html .= '<p>Der Mitarbeiter hat keine Aktionen.</p>';
        }
        if (!$aktionen || $andere) {
            $html .= '<button class="knopf gefahr" name="loeschen" value="1" data-bestaetigen="' . e($voll['name']) . ' wirklich löschen?">Mitarbeiter löschen</button></form>';
        }
    }
    admin_seite($titel, $html, 'nutzer');
    exit;
}

if ($s === 'einstellungen') {
    $html = '<h1>Einstellungen</h1><form method="post" action="?s=einstellungen" class="block">' . csrf_feld() . '<h2>Darstellung & Texte</h2>';
    foreach (EINSTELLUNGEN as $k => [$label, $hilfe]) {
        $wert = einstellung($k);
        $html .= '<div class="feld"><label for="e-' . $k . '">' . e($label) . '</label>';
        if (in_array($k, ['kontakt_hinweis', 'fusszeile'], true)) {
            $html .= '<textarea id="e-' . $k . '" name="e[' . $k . ']" rows="3">' . e($wert) . '</textarea>';
        } elseif ($k === 'farbe') {
            $html .= '<input type="color" id="e-' . $k . '" name="e[' . $k . ']" value="' . e(akzentfarbe()) . '">';
        } else {
            $html .= '<input type="' . (str_ends_with($k, '_url') ? 'url' : 'text') . '" id="e-' . $k . '" name="e[' . $k . ']" value="' . e($wert) . '">';
        }
        $html .= ($hilfe !== '' ? '<p class="hilfe">' . e($hilfe) . '</p>' : '') . '</div>';
    }
    $html .= '<div class="feld"><label class="schalter"><input type="checkbox" name="e[uebersicht]" value="1"' . (einstellung('uebersicht') === '1' ? ' checked' : '') . '> '
        . 'Startseite listet alle aktiven Aktionen auf</label><p class="hilfe">Sonst ist jede Aktion nur über ihren eigenen Link erreichbar.</p></div>';

    $ausConfig = einbetten_pruefen((array) config()['einbetten_erlaubt'])[0];
    $html .= '<h2>Einbettung</h2><div class="feld"><label for="e-einbetten_erlaubt">Einbetten erlaubt für</label>'
        . '<textarea id="e-einbetten_erlaubt" name="e[einbetten_erlaubt]" rows="3" placeholder="https://cloud.example.de">' . e(einstellung('einbetten_erlaubt')) . '</textarea>'
        . '<p class="hilfe">Adressen, unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen, z. B. die Nextcloud für die App „Externe Seiten“. '
        . 'Eine Adresse pro Zeile; es zählt nur der Teil bis zum ersten / nach dem Host, <code>https://*.example.de</code> erlaubt alle Subdomains. '
        . 'Leer = nur unter der eigenen Adresse. Die Buchungsseiten dürfen immer überall eingebettet werden.'
        . ($ausConfig ? ' Zusätzlich aus der Konfiguration: ' . e(implode(', ', $ausConfig)) . '.' : '') . '</p></div>'
        . '<div class="leiste"><button class="knopf primaer" type="submit">Speichern</button></div></form>';

    // Systemstatus
    $cfg = config();
    $status = [
        ['PHP-Version', PHP_VERSION, version_compare(PHP_VERSION, '8.1', '>=')],
        ['Datenverzeichnis beschreibbar', $cfg['daten_dir'], is_writable($cfg['daten_dir'])],
        ['config.php vorhanden', is_file(TB_WURZEL . '/config.php') ? 'ja' : 'nein (Standardwerte)', is_file(TB_WURZEL . '/config.php')],
        ['Schlüssel für Nextcloud-App-Passwörter', Nutzer::verschluesselungBereit() ? 'hinterlegt' : 'fehlt (config.php → schluessel)', Nutzer::verschluesselungBereit()],
        ['Zentraler Nextcloud-Zugang (Ersatz, optional)', (string) $cfg['caldav']['benutzer'] !== '' ? $cfg['caldav']['benutzer'] : 'keiner – jeder Mitarbeiter nutzt seinen eigenen', true],
        ['Mailversand', !empty($cfg['mail']['testmodus']) ? 'Testmodus (Mails nur im Protokoll)' : ((string) $cfg['mail']['smtp_host'] !== '' ? 'SMTP ' . $cfg['mail']['smtp_host'] : 'PHP mail()'), empty($cfg['mail']['testmodus'])],
        ['Absender', $cfg['mail']['absender'], filter_var($cfg['mail']['absender'], FILTER_VALIDATE_EMAIL) !== false],
        ['Einbettung Terminplaner und Admin erlaubt für', einbetten_erlaubt() ? implode(', ', einbetten_erlaubt()) : 'nur gleiche Adresse', (bool) einbetten_erlaubt()],
    ];
    $html .= '<section class="block"><h2>System</h2><p class="hilfe">Diese Werte stehen in <code>config.php</code> bzw. in den Umgebungsvariablen und werden dort geändert (die Einbettung auch oben).</p><table class="liste status"><tbody>';
    foreach ($status as [$l, $w, $ok]) {
        $html .= '<tr><th>' . e($l) . '</th><td><span class="' . ($ok ? 'marke-gruen' : 'marke-grau') . '">' . ($ok ? '✓' : '!') . '</span> ' . e($w) . '</td></tr>';
    }
    $html .= '</tbody></table>'
        . '<form method="post" action="?s=einstellungen" class="inline">' . csrf_feld()
        . '<label for="testmail_an">Testmail senden an</label> <input type="email" id="testmail_an" name="testmail_an" required> '
        . '<button class="knopf klein" name="testmail" value="1">Senden</button></form></section>';

    $mails = glob($cfg['daten_dir'] . '/mails/*.eml') ?: [];
    if ($mails) {
        rsort($mails);
        $html .= '<section class="block" id="mails"><h2>Mail-Protokoll (Testmodus)</h2><ul class="mailliste">';
        foreach (array_slice($mails, 0, 30) as $m) {
            $kopf = (string) file_get_contents($m, false, null, 0, 2000);
            preg_match('/^Subject: (.*)$/m', $kopf, $su);
            preg_match('/^To: (.*)$/m', $kopf, $to);
            $html .= '<li><a href="?s=mail&amp;datei=' . e(basename($m)) . '">' . e(iconv_mime_decode(trim($su[1] ?? '(ohne Betreff)'), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8')) . '</a>'
                . ' <span class="gedimmt">an ' . e(trim($to[1] ?? '')) . ' · ' . date('d.m. H:i', (int) filemtime($m)) . '</span></li>';
        }
        $html .= '</ul></section>';
    }
    admin_seite('Einstellungen', $html, 'einstellungen');
    exit;
}


// Standard: Mitarbeiterliste
$liste = Db::alle('SELECT n.*,
        (SELECT COUNT(*) FROM aktionen a WHERE a.nutzer_id = n.id) AS aktionen,
        (SELECT COUNT(*) FROM aktionen a WHERE a.nutzer_id = n.id AND a.aktiv = 1) AS aktionen_aktiv,
        (SELECT COUNT(*) FROM buchungen b JOIN aktionen a ON a.id = b.aktion_id WHERE a.nutzer_id = n.id AND b.status = \'bestaetigt\' AND b.ende > ?) AS kommend
    FROM nutzer n ORDER BY n.aktiv DESC, n.name', [time()]);
$verwaist = (int) Db::wert('SELECT COUNT(*) FROM aktionen WHERE nutzer_id IS NULL OR nutzer_id NOT IN (SELECT id FROM nutzer)');

$html = '<div class="titelzeile"><h1>Mitarbeiter</h1><a class="knopf primaer" href="?s=nutzer&amp;neu=1">+ Neuer Mitarbeiter</a></div>'
    . '<p class="hilfe">Mitarbeiter melden sich im Terminplaner an: <a href="' . e(planer_url()) . '" target="_blank" rel="noopener">' . e(planer_url()) . '</a>. Jeder sieht dort nur seine eigenen Aktionen und Buchungen.</p>';
if (!Nutzer::verschluesselungBereit()) {
    $html .= '<div class="meldung warnung">In config.php fehlt der „schluessel“. Ohne ihn können Mitarbeiter keinen eigenen Nextcloud-Zugang speichern. Erzeugen mit <code>php -r \'echo base64_encode(random_bytes(32)), PHP_EOL;\'</code></div>';
}
if ($verwaist > 0) {
    $html .= '<form method="post" action="?s=nutzer" class="meldung warnung zuordnen">' . csrf_feld()
        . '<span>' . $verwaist . ' Aktion(en) sind keinem Mitarbeiter zugeordnet und tauchen in keinem Terminplaner auf.</span>';
    if ($liste) {
        $html .= '<select name="ziel" required aria-label="Mitarbeiter"><option value="">Mitarbeiter wählen …</option>';
        foreach ($liste as $n) {
            $html .= '<option value="' . $n['id'] . '">' . e($n['name']) . '</option>';
        }
        $html .= '</select><button class="knopf klein" name="zuordnen" value="1">Zuordnen</button>';
    } else {
        $html .= ' <span>Legen Sie zuerst einen Mitarbeiter an.</span>';
    }
    $html .= '</form>';
}
if (!$liste) {
    $html .= '<div class="leer-block"><p>Noch keine Mitarbeiter angelegt.</p><a class="knopf primaer" href="?s=nutzer&amp;neu=1">Ersten Mitarbeiter anlegen</a></div>';
} else {
    $html .= '<div class="tabelle-scroll"><table class="liste"><thead><tr><th>Mitarbeiter</th><th>Status</th><th>Nextcloud</th><th>Aktionen</th><th>Kommende Buchungen</th><th>Letzte Anmeldung</th><th></th></tr></thead><tbody>';
    foreach ($liste as $n) {
        $status = !(int) $n['aktiv'] ? '<span class="marke-rot">gesperrt</span>'
            : ((int) $n['passwort_aendern'] ? '<span class="marke-grau">noch nicht angemeldet</span>' : '<span class="marke-gruen">aktiv</span>');
        $html .= '<tr><td><a href="?s=nutzer&amp;id=' . $n['id'] . '"><strong>' . e($n['name']) . '</strong></a><br><span class="gedimmt">' . ($n['email'] !== '' ? e($n['email']) : 'keine E-Mail-Adresse · Anmeldung mit „' . e($n['benutzername']) . '“') . '</span></td>'
            . '<td>' . $status . '</td>'
            . '<td>' . ($n['caldav_benutzer'] !== '' ? '<span class="marke-gruen">✓</span>' : '<span class="marke-grau">–</span>') . '</td>'
            . '<td>' . (int) $n['aktionen_aktiv'] . ' aktiv<br><span class="gedimmt">' . (int) $n['aktionen'] . ' insgesamt</span></td>'
            . '<td>' . (int) $n['kommend'] . '</td>'
            . '<td>' . ($n['letzte_anmeldung'] ? date('d.m.Y H:i', (int) $n['letzte_anmeldung']) : '<span class="gedimmt">nie</span>') . '</td>'
            . '<td class="aktionen-zelle"><a class="knopf klein" href="?s=nutzer&amp;id=' . $n['id'] . '">Bearbeiten</a></td></tr>';
    }
    $html .= '</tbody></table></div>';
}
admin_seite('Mitarbeiter', $html, 'nutzer');
