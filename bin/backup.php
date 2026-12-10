<?php
declare(strict_types=1);

// Konsistente Kopie der SQLite-Datenbank (auch während des Betriebs).
// Aufruf: php bin/backup.php <zieldatei>   Exit 2 = noch keine Datenbank vorhanden.

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../src/bootstrap.php';

$ziel = $argv[1] ?? '';
if ($ziel === '') {
    fwrite(STDERR, "Aufruf: php bin/backup.php <zieldatei>\n");
    exit(1);
}
$quelle = config()['daten_dir'] . '/termine.sqlite';
if (!is_file($quelle)) {
    fwrite(STDERR, "Noch keine Datenbank vorhanden: $quelle\n");
    exit(2);
}
if (file_exists($ziel)) {
    unlink($ziel);
}
$pdo = new PDO('sqlite:' . $quelle, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA busy_timeout = 10000');
$st = $pdo->prepare('VACUUM INTO ?');
$st->execute([$ziel]);
echo "Gesichert: $ziel (" . filesize($ziel) . " Bytes)\n";
