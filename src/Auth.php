<?php
declare(strict_types=1);

/** Sitzungen für die Bereiche „planer“ (Mitarbeiter) und „admin“ (Nutzerverwaltung). */
final class Auth
{
    private const ABLAUF = 8 * 3600;

    public static function sitzung(string $bereich): void
    {
        $https = ist_https();
        session_name('tb_' . $bereich);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => (parse_url(basis_url(), PHP_URL_PATH) ?: '') . '/' . $bereich . '/',
            'httponly' => true,
            'secure' => $https,
            // In Nextcloud „Externe Seiten“ läuft die Seite in einem iframe einer anderen Domain
            'samesite' => $https ? 'None' : 'Lax',
        ]);
        session_start();
        if (!empty($_SESSION['angemeldet']) && time() - (int) ($_SESSION['zuletzt'] ?? 0) > self::ABLAUF) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        if (!empty($_SESSION['angemeldet'])) {
            $_SESSION['zuletzt'] = time();
        }
    }

    public static function angemeldet(): bool
    {
        return !empty($_SESSION['angemeldet']);
    }

    public static function anmelden(array $daten): void
    {
        session_regenerate_id(true);
        $_SESSION = ['angemeldet' => true, 'zuletzt' => time()] + $daten;
    }

    public static function abmelden(): never
    {
        $_SESSION = [];
        session_destroy();
        weiterleiten('./');
    }

    /** Drosselung prüfen; liefert Fehlermeldung oder null. */
    public static function gesperrt(): ?string
    {
        return drossel('login', 5, 900, false) ? null : 'Zu viele Fehlversuche. Bitte warten Sie 15 Minuten.';
    }

    public static function fehlversuch(): string
    {
        drossel('login', 5, 900);
        usleep(500000);
        return 'Anmeldename oder Passwort ist falsch.';
    }

    public static function formular(string $titel, string $fehler, string $hinweis = '', string $feld = 'Benutzername'): string
    {
        return '<form method="post" action="?s=anmelden" class="schmal anmeldung">' . csrf_feld()
            . '<h1>' . e($titel) . '</h1>' . ($hinweis !== '' ? '<p class="hilfe">' . e($hinweis) . '</p>' : '')
            . ($fehler ? '<div class="meldung fehler" role="alert">' . e($fehler) . '</div>' : '')
            . '<div class="feld"><label for="benutzer">' . e($feld) . '</label><input id="benutzer" name="benutzer" autocomplete="username"' . ($feld === 'Benutzername' ? '' : ' inputmode="email"') . ' required autofocus value="' . e($_POST['benutzer'] ?? '') . '"></div>'
            . '<div class="feld"><label for="passwort">Passwort</label><input id="passwort" name="passwort" type="password" autocomplete="current-password" required></div>'
            . '<div class="aktionen links"><button class="knopf primaer" type="submit">Anmelden</button></div></form>';
    }
}
