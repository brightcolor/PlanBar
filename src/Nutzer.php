<?php
declare(strict_types=1);

/** Mitarbeiter-Konten: Laden, Passwörter, verschlüsselte Nextcloud-Zugangsdaten. */
final class Nutzer
{
    public const MIN_PASSWORT = 10;

    public static function finden(int $id): ?array
    {
        return Db::eine('SELECT * FROM nutzer WHERE id = ?', [$id]);
    }

    public static function nachBenutzername(string $benutzername): ?array
    {
        return Db::eine('SELECT * FROM nutzer WHERE benutzername = ?', [self::anmeldename($benutzername)]);
    }

    /** Anmeldename der Mitarbeiter = E-Mail-Adresse, klein geschrieben (Spalte benutzername). */
    public static function anmeldename(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function passwortFehler(string $pw): ?string
    {
        return mb_strlen($pw) < self::MIN_PASSWORT ? 'Das Passwort muss mindestens ' . self::MIN_PASSWORT . ' Zeichen lang sein.' : null;
    }

    /** Lesbares Zufallspasswort (ohne verwechselbare Zeichen). */
    public static function zufallsPasswort(): string
    {
        $zeichen = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $pw = '';
        for ($i = 0; $i < 14; $i++) {
            $pw .= $zeichen[random_int(0, strlen($zeichen) - 1)];
        }
        return $pw;
    }

    /** Ist ein Schlüssel für die Verschlüsselung der App-Passwörter hinterlegt? */
    public static function verschluesselungBereit(): bool
    {
        return self::schluessel() !== null;
    }

    private static function schluessel(): ?string
    {
        $roh = trim((string) (config()['schluessel'] ?? ''));
        if ($roh === '') {
            return null;
        }
        return hash('sha256', $roh, true);
    }

    public static function verschluesseln(string $klartext): string
    {
        $k = self::schluessel();
        if ($k === null) {
            throw new RuntimeException('In config.php ist kein „schluessel“ hinterlegt.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($klartext, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function entschluesseln(string $wert): string
    {
        if ($wert === '') {
            return '';
        }
        $k = self::schluessel();
        $roh = str_starts_with($wert, 'v1:') ? base64_decode(substr($wert, 3), true) : false;
        if ($k === null || $roh === false || strlen($roh) < 29) {
            throw new RuntimeException('Gespeichertes App-Passwort kann nicht entschlüsselt werden (Schlüssel in config.php geändert?).');
        }
        $klar = openssl_decrypt(substr($roh, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($roh, 0, 12), substr($roh, 12, 16));
        if ($klar === false) {
            throw new RuntimeException('Gespeichertes App-Passwort kann nicht entschlüsselt werden (Schlüssel in config.php geändert?).');
        }
        return $klar;
    }

    /**
     * Nextcloud-Zugang für Kalenderzugriffe: der des Mitarbeiters, sonst der globale aus config.php.
     * @return array{0:string,1:string,2:string} [Benutzer, Passwort, Herkunft]
     */
    public static function caldavZugang(?int $nutzerId): array
    {
        if ($nutzerId) {
            $n = self::finden($nutzerId);
            if ($n && $n['caldav_benutzer'] !== '' && $n['caldav_passwort'] !== '') {
                return [$n['caldav_benutzer'], self::entschluesseln($n['caldav_passwort']), 'nutzer'];
            }
        }
        $c = config()['caldav'];
        return [(string) $c['benutzer'], (string) $c['passwort'], 'config'];
    }
}
