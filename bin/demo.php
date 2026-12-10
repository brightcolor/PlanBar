<?php
declare(strict_types=1);

// Legt eine Beispiel-Aktion an (Staging/Test). Aufruf: php bin/demo.php [kalender-url]
// Zeitfenster: die nächsten drei Werktage ab übermorgen, 08:00–17:00 Uhr.

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

// Demo-Mitarbeiter (ohne Passwort – in der Nutzerverwaltung „Passwort zurücksetzen“, um sich anzumelden)
$nutzer = Nutzer::nachBenutzername('demo@example.invalid') ?? Nutzer::nachBenutzername('demo');
$nutzerId = $nutzer ? (int) $nutzer['id'] : Db::einfuegen('nutzer', [
    'benutzername' => 'demo@example.invalid', 'name' => 'Demo Mitarbeiter', 'email' => 'demo@example.invalid',
    'passwort_hash' => '', 'passwort_aendern' => 1, 'aktiv' => 1, 'erstellt' => time(),
]);

if (Db::wert('SELECT 1 FROM aktionen WHERE slug = ?', ['demo'])) {
    Db::ausfuehren("UPDATE aktionen SET nutzer_id = ? WHERE slug = 'demo' AND nutzer_id IS NULL", [$nutzerId]);
    echo "Aktion „demo“ existiert bereits.\n";
    exit;
}

$tag = (new DateTimeImmutable('today', tz()))->modify('+2 days');
$tage = [];
while (count($tage) < 3) {
    if ((int) $tag->format('N') <= 5) {
        $tage[] = $tag->format('Y-m-d');
    }
    $tag = $tag->modify('+1 day');
}

Db::pdo()->beginTransaction();
$id = Db::einfuegen('aktionen', [
    'slug' => 'demo',
    'nutzer_id' => $nutzerId,
    'titel' => 'Mietergespräch und Bestandsaufnahme',
    'einleitung' => "In der Wohnanlage Musterweg 1 führen wir Mietergespräche und eine Bestandsaufnahme der Wohnungen durch. "
        . "Das Gespräch dauert etwa 30 bis 45 Minuten und findet in Ihrer Wohnung statt.\n\nBitte wählen Sie einen passenden Termin.",
    'ort' => 'In Ihrer Wohnung, Musterweg 1, 12345 Musterstadt',
    'dauer' => 45,
    'raster' => 45,
    'puffer' => 0,
    'vorlauf' => 12,
    'plaetze' => 1,
    'storno_bis' => 24,
    'kalender_url' => $argv[1] ?? '',
    'benachrichtigung' => 'verwaltung@example.invalid',
    'bestaetigung' => 'Bitte halten Sie Ihren Mietvertrag bereit.',
    'aktiv' => 1,
    'erstellt' => time(),
]);
Db::einfuegen('zeitfenster', ['aktion_id' => $id, 'datum_von' => $tage[0], 'datum_bis' => $tage[2], 'zeit_von' => '08:00', 'zeit_bis' => '17:00', 'wochentage' => '12345']);
$felder = [
    ['fragen', 'optionen', 'Worum geht es bei Ihrem Termin?', "Mietergespräch und Bestandsaufnahme der Wohnung\nFolgetermin / Zweitgespräch", 1, ''],
    ['daten', 'text', 'Wohnungsnummer bzw. Lage', '', 1, 'z. B. „3. OG links“ oder „Whg. 12“'],
    ['daten', 'tel', 'Telefonnummer', '', 1, 'Für Rückfragen zum Termin.'],
    ['daten', 'textarea', 'Anmerkungen', '', 0, ''],
];
foreach ($felder as $i => [$schritt, $typ, $bez, $opt, $pflicht, $hinweis]) {
    Db::einfuegen('felder', ['aktion_id' => $id, 'sortierung' => ($i + 1) * 10, 'schritt' => $schritt, 'typ' => $typ,
        'bezeichnung' => $bez, 'optionen' => $opt, 'pflicht' => $pflicht, 'hinweis' => $hinweis]);
}
if (einstellung('firma') === '') {
    einstellung_setzen('firma', 'Muster Hausverwaltung GmbH');
    einstellung_setzen('kontakt_hinweis', 'Telefonische Terminvereinbarung: 0123 456789 (Mo–Do 9–17 Uhr)');
}
Db::pdo()->commit();
echo "Aktion „demo“ angelegt: " . implode(', ', $tage) . ", 08:00–17:00 Uhr\n";
