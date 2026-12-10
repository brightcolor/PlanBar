<?php
declare(strict_types=1);

function akzentfarbe(): string
{
    $f = einstellung('farbe', '#1f6f8b');
    return preg_match('/^#[0-9a-fA-F]{6}$/', $f) ? $f : '#1f6f8b';
}

function asset(string $datei): string
{
    $pfad = __DIR__ . '/../public/assets/' . $datei;
    $v = is_file($pfad) ? (string) filemtime($pfad) : TB_VERSION;
    return basis_url() . '/assets/' . $datei . '?v=' . $v;
}

/**
 * Öffentliche Seite ausgeben.
 * @param array{schritte?:array<string,string>,aktiv?:string,breit?:bool,vorlage?:?array,vorspann?:string,skript?:string} $opt
 */
function seite(string $titel, string $inhalt, array $opt = []): void
{
    $vorlage = array_key_exists('vorlage', $opt) ? $opt['vorlage'] : Vorlagen::aktiv();
    $firma = $vorlage && $vorlage['firma'] !== '' ? $vorlage['firma'] : einstellung('firma');
    $logo = $vorlage && $vorlage['logo_url'] !== '' ? $vorlage['logo_url'] : einstellung('logo_url');
    $schritte = '';
    if (!empty($opt['schritte'])) {
        $schritte = '<ol class="schritte" aria-label="Fortschritt">';
        $erreicht = true;
        $nr = 1;
        foreach ($opt['schritte'] as $key => $label) {
            $aktiv = $key === ($opt['aktiv'] ?? '');
            $klasse = $aktiv ? 'aktiv' : ($erreicht ? 'erledigt' : '');
            $schritte .= '<li class="' . $klasse . '"' . ($aktiv ? ' aria-current="step"' : '') . '><span class="nr">' . $nr++ . '</span><span class="label">' . e($label) . '</span></li>';
            if ($aktiv) {
                $erreicht = false;
            }
        }
        $schritte .= '</ol>';
    }
    $fuss = [];
    if (($u = einstellung('impressum_url')) !== '') {
        $fuss[] = '<a href="' . e($u) . '" target="_blank" rel="noopener">Impressum</a>';
    }
    if (($u = einstellung('datenschutz_url')) !== '') {
        $fuss[] = '<a href="' . e($u) . '" target="_blank" rel="noopener">Datenschutz</a>';
    }
    $fusszeile = einstellung('fusszeile');
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($titel . ($firma !== '' ? ' – ' . $firma : '')) ?></title>
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
<style>:root{--akzent:<?= akzentfarbe() ?>}</style>
<?php if ($vorlage): ?><style><?= Vorlagen::css($vorlage) ?></style><?php endif ?>
<?php if (!empty($opt['skript'])): ?><script src="<?= e(asset($opt['skript'])) ?>" defer></script><?php endif ?>
</head>
<body<?= $vorlage ? ' class="vorlage vorlage-' . (int) ($vorlage['id'] ?? 0) . '"' : '' ?>>
<?= $opt['vorspann'] ?? '' ?>
<div class="rahmen">
<header class="kopf">
<?php if ($logo !== ''): ?><img class="logo" src="<?= e($logo) ?>" alt="<?= e($firma) ?>"><?php elseif ($firma !== ''): ?><span class="firma"><?= e($firma) ?></span><?php endif ?>
</header>
<?= $schritte ?>
<main class="karte<?= !empty($opt['breit']) ? ' breit' : '' ?>">
<?= $inhalt ?>
</main>
<footer class="fuss">
<?php if ($fusszeile !== ''): ?><div><?= absatz($fusszeile) ?></div><?php endif ?>
<?php if ($fuss): ?><nav><?= implode(' · ', $fuss) ?></nav><?php endif ?>
</footer>
</div>
</body>
</html>
<?php
}

function admin_seite(string $titel, string $inhalt, string $aktiv = ''): void
{
    $bereich = defined('TB_BEREICH') ? TB_BEREICH : 'planer';
    $nav = $bereich === 'admin'
        ? ['nutzer' => 'Mitarbeiter', 'vorlagen' => 'Vorlagen', 'einstellungen' => 'Einstellungen']
        : ['aktionen' => 'Aktionen', 'buchungen' => 'Buchungen', 'profil' => 'Profil'];
    $marke = $bereich === 'admin' ? 'Nutzerverwaltung' : 'Terminplaner';
    $angemeldet = !empty($_SESSION['angemeldet']) && empty($_SESSION['passwort_aendern']);
    $wer = (string) ($_SESSION['anzeigename'] ?? '');
    $meldungen = $_SESSION['meldungen'] ?? [];
    unset($_SESSION['meldungen']);
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($titel) ?> – <?= e($marke) ?></title>
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('admin.css')) ?>">
<style>:root{--akzent:<?= akzentfarbe() ?>}</style>
<script src="<?= e(asset('admin.js')) ?>" defer></script>
</head>
<body class="admin">
<header class="admin-kopf">
<a class="marke" href="./"><?= e($marke) ?></a>
<?php if ($angemeldet): ?>
<nav>
<?php foreach ($nav as $k => $l): ?><a href="?s=<?= $k ?>"<?= $k === $aktiv ? ' class="aktiv" aria-current="page"' : '' ?>><?= e($l) ?></a><?php endforeach ?>
</nav>
<?php endif ?>
<?php if (!empty($_SESSION['angemeldet'])): ?>
<form method="post" action="?s=abmelden" class="abmelden"><?php if ($wer !== ''): ?><span class="wer"><?= e($wer) ?></span> <?php endif ?><?= csrf_feld() ?><button type="submit" class="link">Abmelden</button></form>
<?php endif ?>
</header>
<main class="admin-inhalt">
<?php foreach ($meldungen as [$typ, $text]): ?><div class="meldung <?= e($typ) ?>" role="status"><?= e($text) ?></div><?php endforeach ?>
<?= $inhalt ?>
</main>
</body>
</html>
<?php
}

function meldung(string $typ, string $text): void
{
    $_SESSION['meldungen'][] = [$typ, $text];
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= zufall(24);
}

function csrf_feld(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_pruefen(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        admin_seite('Sitzung abgelaufen', '<h1>Sitzung abgelaufen</h1><p>Bitte laden Sie die Seite neu und versuchen Sie es noch einmal.</p><p><a class="knopf" href="./">Zur Übersicht</a></p>');
        exit;
    }
}

/**
 * Terminauswahl: Monatskalender mit hervorgehobenen freien Tagen, daneben die Uhrzeiten des gewählten Tags.
 * Ohne JavaScript schicken Tag- und Monatsknöpfe das Formular ab (Felder „tag“ bzw. „monat“),
 * mit assets/buchung.js wird ohne Neuladen umgeschaltet. Ein Klick auf eine Uhrzeit sendet „slot“.
 *
 * @param list<array{beginn:int,frei?:int}> $frei freie Termine, aufsteigend
 * @param string $tag   gewünschter Tag (Y-m-d), sonst Tag des gewählten Termins bzw. erster freier Tag
 * @param string $monat angezeigter Monat (Y-m); ohne gültigen Tag wird dessen erster freier Tag gewählt
 */
function terminwahl_html(array $frei, int $slot = 0, string $tag = '', string $monat = '', bool $mehrere = false): string
{
    $tage = [];
    foreach ($frei as $s) {
        $tage[lokal((int) $s['beginn'])->format('Y-m-d')][] = $s;
    }
    if (!$tage) {
        return '';
    }
    // Alle Monate vom ersten bis zum letzten freien Tag
    $monate = [];
    $m = new DateTimeImmutable(substr((string) array_key_first($tage), 0, 7) . '-01', tz());
    $bis = new DateTimeImmutable(substr((string) array_key_last($tage), 0, 7) . '-01', tz());
    for (; $m <= $bis; $m = $m->modify('+1 month')) {
        $monate[$m->format('Y-m')] = $m;
    }
    $monatGueltig = isset($monate[$monat]);
    if (!isset($tage[$tag])) {
        $tag = '';
        if ($monatGueltig) {
            foreach (array_keys($tage) as $t) {
                if (str_starts_with($t, $monat . '-')) {
                    $tag = $t;
                    break;
                }
            }
        }
        if ($tag === '' && $slot > 0 && isset($tage[lokal($slot)->format('Y-m-d')])) {
            $tag = lokal($slot)->format('Y-m-d');
        }
        if ($tag === '') {
            $tag = (string) array_key_first($tage);
        }
    }
    if (!$monatGueltig) {
        $monat = substr($tag, 0, 7);
    }

    $schluessel = array_keys($monate);
    $h = '<div class="terminwahl"><div class="kalender">';
    foreach ($schluessel as $i => $k) {
        $erster = $monate[$k];
        $nav = function (int $j, string $klasse, string $zeichen, string $text) use ($schluessel): string {
            return isset($schluessel[$j])
                ? '<button type="submit" name="monat" value="' . $schluessel[$j] . '" class="monat-nav ' . $klasse . '" formnovalidate aria-label="' . $text . '">' . $zeichen . '</button>'
                : '<span class="monat-nav ' . $klasse . '" aria-hidden="true"></span>';
        };
        $h .= '<div class="monat" data-monat="' . $k . '"' . ($k === $monat ? '' : ' hidden') . '>'
            . '<div class="monat-kopf">' . $nav($i - 1, 'zurueck', '‹', 'Vorheriger Monat')
            . '<span class="monat-name">' . TB_MONATE[(int) $erster->format('n')] . ' ' . $erster->format('Y') . '</span>'
            . $nav($i + 1, 'vor', '›', 'Nächster Monat') . '</div>'
            . '<table class="monat-tabelle"><thead><tr>';
        foreach (TB_WOCHENTAGE_KURZ as $nr => $kurz) {
            $h .= '<th scope="col" abbr="' . TB_WOCHENTAGE[$nr] . '">' . $kurz . '</th>';
        }
        $h .= '</tr></thead><tbody><tr>';
        $versatz = (int) $erster->format('N') - 1;
        $h .= str_repeat('<td></td>', $versatz);
        $anzahl = (int) $erster->format('t');
        for ($d = 1; $d <= $anzahl; $d++) {
            $spalte = ($versatz + $d - 1) % 7;
            if ($spalte === 0 && $d > 1) {
                $h .= '</tr><tr>';
            }
            $datum = $k . '-' . sprintf('%02d', $d);
            if (isset($tage[$datum])) {
                $n = count($tage[$datum]);
                $an = $datum === $tag;
                $h .= '<td><button type="submit" name="tag" value="' . $datum . '" class="tag-knopf' . ($an ? ' ausgewaehlt' : '') . '"'
                    . ' aria-pressed="' . ($an ? 'true' : 'false') . '" formnovalidate'
                    . ' aria-label="' . e(datum_lang((int) $tage[$datum][0]['beginn']) . ': ' . $n . ($n === 1 ? ' freier Termin' : ' freie Termine')) . '">' . $d . '</button></td>';
            } else {
                $h .= '<td><span class="tag-leer' . ($spalte >= 5 ? ' wochenende' : '') . '">' . $d . '</span></td>';
            }
        }
        $h .= str_repeat('<td></td>', (7 - ($versatz + $anzahl) % 7) % 7) . '</tr></tbody></table></div>';
    }
    $h .= '<ul class="legende" aria-hidden="true"><li><span class="muster frei"></span>Freie Termine</li>'
        . '<li><span class="muster ausgewaehlt"></span>Ausgewählter Tag</li></ul></div>';

    $h .= '<div class="zeiten">';
    foreach ($tage as $t => $liste) {
        $h .= '<section class="zeiten-tag" data-tag="' . $t . '"' . ($t === $tag ? '' : ' hidden') . '>'
            . '<h2>Freie Termine am <span class="datum">' . e(datum_lang((int) $liste[0]['beginn'])) . '</span></h2><div class="slots">';
        foreach ($liste as $s) {
            $b = (int) $s['beginn'];
            $h .= '<button type="submit" name="slot" value="' . $b . '" class="slot' . ($b === $slot ? ' aktiv' : '') . '"'
                . ' aria-label="' . e(datum_lang($b) . ', ' . uhrzeit($b) . ' Uhr') . '">'
                . uhrzeit($b) . ($mehrere ? '<small>' . (int) ($s['frei'] ?? 1) . ' frei</small>' : '') . '</button>';
        }
        $h .= '</div></section>';
    }
    return $h . '</div></div>';
}
