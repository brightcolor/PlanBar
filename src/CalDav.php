<?php
declare(strict_types=1);

/**
 * CalDAV-Zugriff auf einen Kalender (Nextcloud: https://<host>/remote.php/dav/calendars/<benutzer>/<kalender>/).
 * Zugangsdaten: Nextcloud-Benutzer + App-Passwort aus config.php.
 */
final class CalDav
{
    private string $url;

    public function __construct(string $url, private string $benutzer, private string $passwort)
    {
        $url = trim($url);
        if (!preg_match('~^https?://~i', $url)) {
            throw new InvalidArgumentException('Die Kalender-Adresse muss mit https:// beginnen.');
        }
        $this->url = rtrim($url, '/') . '/';
    }

    /** Zugang des Mitarbeiters, dem die Aktion gehört (sonst global aus config.php). */
    public static function fuerAktion(array $aktion, string $url): self
    {
        [$benutzer, $passwort] = Nutzer::caldavZugang(isset($aktion['nutzer_id']) ? (int) $aktion['nutzer_id'] : null);
        return new self($url, $benutzer, $passwort);
    }

    /** Prüft die Verbindung und liefert den Anzeigenamen des Kalenders. */
    public function pruefen(): string
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?>'
            . '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><d:displayname/><d:resourcetype/><d:current-user-privilege-set/></d:prop></d:propfind>';
        [$status, $body] = $this->anfrage('PROPFIND', $this->url, $xml, ['Depth: 0']);
        if ($status !== 207) {
            throw new RuntimeException(self::statusText($status));
        }
        $dom = self::xml($body);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('d', 'DAV:');
        $xp->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
        if ($xp->query('//d:resourcetype/c:calendar')->length === 0) {
            throw new RuntimeException('Die Adresse zeigt nicht auf einen Kalender. In Nextcloud: Kalender → „…“ → „Link kopieren“ bzw. „Interne Adresse kopieren“.');
        }
        $privilegien = $xp->query('//d:current-user-privilege-set//d:privilege/*');
        if ($privilegien->length > 0) {
            $namen = [];
            foreach ($privilegien as $p) {
                $namen[] = $p->localName;
            }
            if (!array_intersect($namen, ['write', 'write-content', 'all', 'bind'])) {
                throw new RuntimeException('Kalender gefunden, aber ohne Schreibrecht für den Buchungs-Benutzer.');
            }
        }
        $name = trim((string) $xp->evaluate('string(//d:displayname)'));
        return $name !== '' ? $name : basename(rtrim($this->url, '/'));
    }

    /**
     * Termine im Zeitraum; Serientermine löst der Server auf (expand).
     * @return list<array{uid:string,beginn:int,ende:int,ganztags:bool,transparent:bool,abgesagt:bool,titel:string}>
     */
    public function termine(int $von, int $bis): array
    {
        $s = Ical::utc($von);
        $e = Ical::utc($bis);
        $xml = '<?xml version="1.0" encoding="utf-8"?>'
            . '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            . '<d:prop><c:calendar-data><c:expand start="' . $s . '" end="' . $e . '"/></c:calendar-data></d:prop>'
            . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
            . '<c:time-range start="' . $s . '" end="' . $e . '"/>'
            . '</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
        [$status, $body] = $this->anfrage('REPORT', $this->url, $xml, ['Depth: 1']);
        if ($status !== 207) {
            throw new RuntimeException(self::statusText($status));
        }
        $dom = self::xml($body);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
        $termine = [];
        foreach ($xp->query('//c:calendar-data') as $knoten) {
            foreach (Ical::termine($knoten->textContent, tz()) as $t) {
                if ($t['ende'] > $von && $t['beginn'] < $bis) {
                    $termine[] = $t;
                }
            }
        }
        return $termine;
    }

    public function anlegen(string $uid, string $ics): void
    {
        [$status] = $this->anfrage('PUT', $this->url . rawurlencode($uid) . '.ics', $ics,
            ['Content-Type: text/calendar; charset=utf-8', 'If-None-Match: *']);
        if (!in_array($status, [201, 204], true)) {
            throw new RuntimeException(self::statusText($status));
        }
    }

    public function loeschen(string $uid): void
    {
        [$status] = $this->anfrage('DELETE', $this->url . rawurlencode($uid) . '.ics', null, []);
        if (!in_array($status, [200, 204, 404, 410], true)) {
            throw new RuntimeException(self::statusText($status));
        }
    }

    /** @return array{0:int,1:string} */
    private function anfrage(string $methode, string $url, ?string $body, array $header): array
    {
        $ch = curl_init($url);
        $header[] = 'User-Agent: PlanBar/' . TB_VERSION;
        if ($body !== null && !preg_grep('/^Content-Type:/i', $header)) {
            $header[] = 'Content-Type: application/xml; charset=utf-8';
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $header,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($this->benutzer !== '') {
            curl_setopt($ch, CURLOPT_USERPWD, $this->benutzer . ':' . $this->passwort);
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $antwort = curl_exec($ch);
        if ($antwort === false) {
            $fehler = curl_error($ch);
            throw new RuntimeException('Kalender nicht erreichbar: ' . $fehler);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, (string) $antwort];
    }

    private static function xml(string $body): DOMDocument
    {
        $dom = new DOMDocument();
        if ($body === '' || !@$dom->loadXML($body, LIBXML_NONET)) {
            throw new RuntimeException('Ungültige Antwort vom Kalender-Server.');
        }
        return $dom;
    }

    private static function statusText(int $status): string
    {
        return match (true) {
            $status === 401 => 'Anmeldung am Kalender fehlgeschlagen (Nextcloud-Benutzer/App-Passwort im Profil prüfen).',
            $status === 403 => 'Kein Zugriff auf diesen Kalender (Freigabe mit Bearbeitungsrecht nötig).',
            $status === 404 => 'Kalender nicht gefunden (Adresse prüfen).',
            $status === 412 => 'Termin existiert bereits im Kalender.',
            $status >= 300 && $status < 400 => "Kalender-Adresse leitet um (HTTP $status), bitte die vollständige CalDAV-Adresse angeben.",
            default => "Kalender-Server antwortet mit HTTP $status.",
        };
    }
}
