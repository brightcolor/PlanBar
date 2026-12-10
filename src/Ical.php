<?php
declare(strict_types=1);

/** Minimaler iCalendar-Parser (VEVENT-Zeiten) und -Generator (RFC 5545). */
final class Ical
{
    private const WINDOWS_ZONEN = [
        'W. Europe Standard Time' => 'Europe/Berlin',
        'Central Europe Standard Time' => 'Europe/Budapest',
        'Romance Standard Time' => 'Europe/Paris',
        'Central European Standard Time' => 'Europe/Warsaw',
        'GMT Standard Time' => 'Europe/London',
        'UTC' => 'UTC',
    ];

    /** @return list<string> entfaltete Zeilen */
    public static function zeilen(string $ics): array
    {
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        $ics = preg_replace("/\n[ \t]/", '', $ics);
        return array_values(array_filter(explode("\n", $ics), fn ($z) => $z !== ''));
    }

    /** @return array{0:string,1:array<string,string>,2:string}|null [Name, Parameter, Wert] */
    public static function eigenschaft(string $zeile): ?array
    {
        // Kopf (Name;Parameter) und Wert am ersten Doppelpunkt außerhalb von Anführungszeichen trennen
        $teile = [];
        $aktuell = '';
        $inQ = false;
        $wert = null;
        $len = strlen($zeile);
        for ($i = 0; $i < $len; $i++) {
            $c = $zeile[$i];
            if ($c === '"') {
                $inQ = !$inQ;
            } elseif (!$inQ && $c === ';') {
                $teile[] = $aktuell;
                $aktuell = '';
                continue;
            } elseif (!$inQ && $c === ':') {
                $wert = substr($zeile, $i + 1);
                break;
            }
            $aktuell .= $c;
        }
        if ($wert === null) {
            return null;
        }
        $teile[] = $aktuell;
        $name = strtoupper(array_shift($teile));
        if (!preg_match('/^[A-Z0-9-]+$/', $name)) {
            return null;
        }
        $params = [];
        foreach ($teile as $p) {
            $pos = strpos($p, '=');
            if ($pos !== false) {
                $params[strtoupper(substr($p, 0, $pos))] = trim(substr($p, $pos + 1), '"');
            }
        }
        return [$name, $params, $wert];
    }

    /**
     * Alle VEVENTs mit Zeitraum.
     * @return list<array{uid:string,beginn:int,ende:int,ganztags:bool,transparent:bool,abgesagt:bool,titel:string}>
     */
    public static function termine(string $ics, DateTimeZone $standard): array
    {
        $termine = [];
        $stapel = [];
        $ev = null;
        foreach (self::zeilen($ics) as $zeile) {
            $e = self::eigenschaft($zeile);
            if ($e === null) {
                continue;
            }
            [$name, $params, $wert] = $e;
            if ($name === 'BEGIN') {
                $stapel[] = strtoupper(trim($wert));
                if (end($stapel) === 'VEVENT') {
                    $ev = [];
                }
                continue;
            }
            if ($name === 'END') {
                $komp = array_pop($stapel);
                if ($komp === 'VEVENT' && $ev !== null) {
                    $t = self::termin_auswerten($ev, $standard);
                    if ($t !== null) {
                        $termine[] = $t;
                    }
                    $ev = null;
                }
                continue;
            }
            if ($ev !== null && end($stapel) === 'VEVENT') {
                $ev[$name] = [$params, $wert];
            }
        }
        return $termine;
    }

    private static function termin_auswerten(array $ev, DateTimeZone $standard): ?array
    {
        if (!isset($ev['DTSTART'])) {
            return null;
        }
        try {
            [$beginn, $ganztags] = self::zeit($ev['DTSTART'][1], $ev['DTSTART'][0], $standard);
            if (isset($ev['DTEND'])) {
                [$ende] = self::zeit($ev['DTEND'][1], $ev['DTEND'][0], $standard);
            } elseif (isset($ev['DURATION'])) {
                $ende = $beginn + self::dauer($ev['DURATION'][1]);
            } elseif ($ganztags) {
                $ende = (new DateTimeImmutable('@' . $beginn))->setTimezone($standard)->modify('+1 day')->getTimestamp();
            } else {
                $ende = $beginn;
            }
        } catch (Throwable) {
            return null;
        }
        return [
            'uid' => trim($ev['UID'][1] ?? ''),
            'beginn' => $beginn,
            'ende' => max($ende, $beginn),
            'ganztags' => $ganztags,
            'transparent' => strtoupper(trim($ev['TRANSP'][1] ?? '')) === 'TRANSPARENT',
            'abgesagt' => strtoupper(trim($ev['STATUS'][1] ?? '')) === 'CANCELLED',
            'titel' => self::text_lesen($ev['SUMMARY'][1] ?? ''),
        ];
    }

    /** @return array{0:int,1:bool} [Zeitstempel, ganztägig] */
    public static function zeit(string $wert, array $params, DateTimeZone $standard): array
    {
        $wert = trim($wert);
        if (strtoupper($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $wert)) {
            $d = DateTimeImmutable::createFromFormat('!Ymd', substr($wert, 0, 8), $standard);
            if (!$d) {
                throw new InvalidArgumentException("Ungültiges Datum: $wert");
            }
            return [$d->getTimestamp(), true];
        }
        if (!preg_match('/^(\d{8}T\d{6})(Z?)$/i', $wert, $m)) {
            throw new InvalidArgumentException("Ungültige Zeit: $wert");
        }
        $zone = $m[2] !== '' ? new DateTimeZone('UTC') : (self::zone($params['TZID'] ?? '') ?? $standard);
        $d = DateTimeImmutable::createFromFormat('!Ymd\THis', strtoupper($m[1]), $zone);
        if (!$d) {
            throw new InvalidArgumentException("Ungültige Zeit: $wert");
        }
        return [$d->getTimestamp(), false];
    }

    public static function zone(string $tzid): ?DateTimeZone
    {
        $tzid = trim($tzid);
        if ($tzid === '') {
            return null;
        }
        if (isset(self::WINDOWS_ZONEN[$tzid])) {
            $tzid = self::WINDOWS_ZONEN[$tzid];
        } elseif (preg_match('~([A-Z][A-Za-z_]+/[A-Z][A-Za-z_+-]+(?:/[A-Za-z_]+)?)$~', $tzid, $m)) {
            $tzid = $m[1]; // z. B. /freeassociation.sourceforge.net/Europe/Berlin
        }
        try {
            return new DateTimeZone($tzid);
        } catch (Throwable) {
            return null;
        }
    }

    /** ISO-8601-Dauer (P1DT2H30M) in Sekunden. */
    public static function dauer(string $wert): int
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($wert), $m)) {
            throw new InvalidArgumentException("Ungültige Dauer: $wert");
        }
        $s = ((int) ($m[2] ?? 0)) * 604800 + ((int) ($m[3] ?? 0)) * 86400 + ((int) ($m[4] ?? 0)) * 3600
            + ((int) ($m[5] ?? 0)) * 60 + ((int) ($m[6] ?? 0));
        return ($m[1] ?? '') === '-' ? -$s : $s;
    }

    public static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $s);
    }

    public static function text_lesen(string $s): string
    {
        return strtr($s, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
    }

    /** Zeile nach 75 Oktetten falten, ohne UTF-8-Zeichen zu zerteilen. */
    public static function falten(string $zeile): string
    {
        if (strlen($zeile) <= 75) {
            return $zeile;
        }
        $teile = [];
        $aktuell = '';
        $grenze = 75;
        foreach (mb_str_split($zeile) as $zeichen) {
            if (strlen($aktuell) + strlen($zeichen) > $grenze) {
                $teile[] = $aktuell;
                $aktuell = '';
                $grenze = 74; // Folgezeilen beginnen mit einem Leerzeichen
            }
            $aktuell .= $zeichen;
        }
        $teile[] = $aktuell;
        return implode("\r\n ", $teile);
    }

    public static function utc(int $ts): string
    {
        return gmdate('Ymd\THis\Z', $ts);
    }

    /**
     * VCALENDAR mit einem Termin (Zeiten in UTC).
     * @param array{uid:string,beginn:int,ende:int,titel:string,beschreibung?:string,ort?:string,methode?:string,status?:string,sequenz?:int} $t
     */
    public static function kalender(array $t): string
    {
        $z = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//PlanBar//DE',
            'CALSCALE:GREGORIAN',
        ];
        if (!empty($t['methode'])) {
            $z[] = 'METHOD:' . $t['methode'];
        }
        $z[] = 'BEGIN:VEVENT';
        $z[] = 'UID:' . $t['uid'];
        $z[] = 'DTSTAMP:' . self::utc(time());
        $z[] = 'DTSTART:' . self::utc($t['beginn']);
        $z[] = 'DTEND:' . self::utc($t['ende']);
        $z[] = 'SUMMARY:' . self::text($t['titel']);
        if (($t['beschreibung'] ?? '') !== '') {
            $z[] = 'DESCRIPTION:' . self::text($t['beschreibung']);
        }
        if (($t['ort'] ?? '') !== '') {
            $z[] = 'LOCATION:' . self::text($t['ort']);
        }
        $z[] = 'STATUS:' . ($t['status'] ?? 'CONFIRMED');
        $z[] = 'SEQUENCE:' . (int) ($t['sequenz'] ?? 0);
        $z[] = 'TRANSP:OPAQUE';
        $z[] = 'END:VEVENT';
        $z[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'falten'], $z)) . "\r\n";
    }
}
