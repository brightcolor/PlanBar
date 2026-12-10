<?php
declare(strict_types=1);

/** SQLite-Zugriff mit automatischer Migration. Datei: <daten_dir>/termine.sqlite */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dir = config()['daten_dir'];
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException("Datenverzeichnis $dir lässt sich nicht anlegen.");
        }
        // Falls var/ versehentlich im Webroot landet
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        $pdo = new PDO('sqlite:' . $dir . '/termine.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 10000');
        self::$pdo = $pdo;
        self::migrieren($pdo);
        return $pdo;
    }

    private static function migrieren(PDO $pdo): void
    {
        $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version < 1) {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS einstellungen (
                    schluessel TEXT PRIMARY KEY,
                    wert TEXT NOT NULL DEFAULT ''
                );
                CREATE TABLE IF NOT EXISTS aktionen (
                    id INTEGER PRIMARY KEY,
                    slug TEXT NOT NULL UNIQUE,
                    titel TEXT NOT NULL,
                    einleitung TEXT NOT NULL DEFAULT '',
                    ort TEXT NOT NULL DEFAULT '',
                    dauer INTEGER NOT NULL DEFAULT 30,
                    raster INTEGER NOT NULL DEFAULT 30,
                    puffer INTEGER NOT NULL DEFAULT 0,
                    vorlauf INTEGER NOT NULL DEFAULT 12,
                    plaetze INTEGER NOT NULL DEFAULT 1,
                    storno_bis INTEGER NOT NULL DEFAULT 24,
                    kalender_url TEXT NOT NULL DEFAULT '',
                    konflikt_urls TEXT NOT NULL DEFAULT '',
                    benachrichtigung TEXT NOT NULL DEFAULT '',
                    bestaetigung TEXT NOT NULL DEFAULT '',
                    aktiv INTEGER NOT NULL DEFAULT 1,
                    erstellt INTEGER NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS zeitfenster (
                    id INTEGER PRIMARY KEY,
                    aktion_id INTEGER NOT NULL REFERENCES aktionen(id) ON DELETE CASCADE,
                    datum_von TEXT NOT NULL,
                    datum_bis TEXT NOT NULL,
                    zeit_von TEXT NOT NULL,
                    zeit_bis TEXT NOT NULL,
                    wochentage TEXT NOT NULL DEFAULT '1234567'
                );
                CREATE TABLE IF NOT EXISTS felder (
                    id INTEGER PRIMARY KEY,
                    aktion_id INTEGER NOT NULL REFERENCES aktionen(id) ON DELETE CASCADE,
                    sortierung INTEGER NOT NULL DEFAULT 0,
                    schritt TEXT NOT NULL DEFAULT 'daten',
                    typ TEXT NOT NULL DEFAULT 'text',
                    bezeichnung TEXT NOT NULL,
                    optionen TEXT NOT NULL DEFAULT '',
                    pflicht INTEGER NOT NULL DEFAULT 0,
                    hinweis TEXT NOT NULL DEFAULT ''
                );
                CREATE TABLE IF NOT EXISTS buchungen (
                    id INTEGER PRIMARY KEY,
                    aktion_id INTEGER NOT NULL REFERENCES aktionen(id),
                    beginn INTEGER NOT NULL,
                    ende INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL,
                    angaben TEXT NOT NULL DEFAULT '[]',
                    uid TEXT NOT NULL UNIQUE,
                    token TEXT NOT NULL UNIQUE,
                    status TEXT NOT NULL DEFAULT 'bestaetigt',
                    kalender_status TEXT NOT NULL DEFAULT '',
                    erstellt INTEGER NOT NULL,
                    storniert INTEGER
                );
                CREATE INDEX IF NOT EXISTS buchungen_zeit ON buchungen (aktion_id, status, beginn);
                CREATE TABLE IF NOT EXISTS drossel (
                    art TEXT NOT NULL,
                    ip TEXT NOT NULL,
                    zeit INTEGER NOT NULL
                );
                CREATE INDEX IF NOT EXISTS drossel_idx ON drossel (art, ip, zeit);
                PRAGMA user_version = 1;
                SQL);
        }
        if ($version < 2) {
            // Mitarbeiter-Konten; jede Aktion gehört einem Mitarbeiter
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS nutzer (
                    id INTEGER PRIMARY KEY,
                    benutzername TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL DEFAULT '',
                    passwort_hash TEXT NOT NULL DEFAULT '',
                    passwort_aendern INTEGER NOT NULL DEFAULT 1,
                    aktiv INTEGER NOT NULL DEFAULT 1,
                    caldav_benutzer TEXT NOT NULL DEFAULT '',
                    caldav_passwort TEXT NOT NULL DEFAULT '',
                    erstellt INTEGER NOT NULL DEFAULT 0,
                    letzte_anmeldung INTEGER
                );
                ALTER TABLE aktionen ADD COLUMN nutzer_id INTEGER REFERENCES nutzer(id);
                CREATE INDEX IF NOT EXISTS aktionen_nutzer ON aktionen (nutzer_id);
                PRAGMA user_version = 2;
                SQL);
        }
        if ($version < 3) {
            // Design-Vorlagen für die Buchungsseiten; jede Aktion kann eine wählen
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS vorlagen (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL,
                    daten TEXT NOT NULL DEFAULT '{}',
                    erstellt INTEGER NOT NULL DEFAULT 0
                );
                ALTER TABLE aktionen ADD COLUMN vorlage_id INTEGER REFERENCES vorlagen(id) ON DELETE SET NULL;
                SQL);
            if ((int) $pdo->query('SELECT COUNT(*) FROM vorlagen')->fetchColumn() === 0) {
                $st = $pdo->prepare('INSERT INTO vorlagen (name, daten, erstellt) VALUES (?, ?, ?)');
                foreach (Vorlagen::mitgeliefert() as $v) {
                    $z = Vorlagen::zuZeile($v);
                    $st->execute([$z['name'], $z['daten'], time()]);
                }
            }
            $pdo->exec('PRAGMA user_version = 3');
        }
        if ($version < 4) {
            // Anmeldename = E-Mail-Adresse. Konten ohne E-Mail oder mit bereits vergebener Adresse behalten
            // ihren alten Benutzernamen, bis die Verwaltung eine E-Mail-Adresse einträgt.
            $pdo->exec("UPDATE nutzer SET email = lower(trim(email)) WHERE email <> ''");
            $belegt = $pdo->prepare('SELECT 1 FROM nutzer WHERE benutzername = ? AND id <> ?');
            $setzen = $pdo->prepare('UPDATE nutzer SET benutzername = ? WHERE id = ?');
            foreach ($pdo->query("SELECT id, email FROM nutzer WHERE email <> '' AND benutzername <> email ORDER BY id")->fetchAll() as $z) {
                $belegt->execute([$z['email'], $z['id']]);
                if (!$belegt->fetchColumn()) {
                    $setzen->execute([$z['email'], $z['id']]);
                }
            }
            $pdo->exec('PRAGMA user_version = 4');
        }
    }

    public static function alle(string $sql, array $p = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public static function eine(string $sql, array $p = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $z = $st->fetch();
        return $z === false ? null : $z;
    }

    public static function wert(string $sql, array $p = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $w = $st->fetchColumn();
        return $w === false ? null : $w;
    }

    public static function ausfuehren(string $sql, array $p = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }

    public static function einfuegen(string $tabelle, array $daten): int
    {
        $spalten = array_keys($daten);
        $sql = 'INSERT INTO ' . $tabelle . ' (' . implode(', ', $spalten) . ') VALUES ('
            . implode(', ', array_fill(0, count($spalten), '?')) . ')';
        self::ausfuehren($sql, array_values($daten));
        return (int) self::pdo()->lastInsertId();
    }

    public static function aendern(string $tabelle, int $id, array $daten): void
    {
        $set = implode(', ', array_map(fn ($s) => "$s = ?", array_keys($daten)));
        self::ausfuehren("UPDATE $tabelle SET $set WHERE id = ?", [...array_values($daten), $id]);
    }
}
