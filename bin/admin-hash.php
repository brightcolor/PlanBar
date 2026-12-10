<?php
declare(strict_types=1);

// Erzeugt einen Passwort-Hash für config.php → admin → passwort_hash (Docker: TB_ADMIN_PASSWORT_HASH in der .env).
// Aufruf: php bin/admin-hash.php   (fragt das Passwort ab)

if (PHP_SAPI !== 'cli') {
    exit;
}
// Einfacher: deploy/hetzner-deploy.sh admin-passwort (setzt den Hash in der .env und startet neu).
function verdeckt_lesen(string $frage): string
{
    fwrite(STDOUT, $frage);
    $tty = DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($tty) {
        system('stty -echo');
    }
    $pw = trim((string) fgets(STDIN));
    if ($tty) {
        system('stty echo');
    }
    fwrite(STDOUT, "\n");
    return $pw;
}
$pw = verdeckt_lesen('Neues Admin-Passwort: ');
if ($pw !== verdeckt_lesen('Noch einmal: ')) {
    fwrite(STDERR, "Die beiden Eingaben stimmen nicht überein.\n");
    exit(1);
}
if (strlen($pw) < 10) {
    fwrite(STDERR, "Bitte mindestens 10 Zeichen verwenden.\n");
    exit(1);
}
$hash = password_hash($pw, PASSWORD_DEFAULT);
fwrite(STDOUT, "config.php:  'passwort_hash' => '$hash',\n");
fwrite(STDOUT, ".env:        TB_ADMIN_PASSWORT_HASH='$hash'\n");
