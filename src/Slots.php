<?php
declare(strict_types=1);

/** Berechnet buchbare Termine aus Zeitfenstern, belegten Kalenderzeiten und vorhandenen Buchungen. */
final class Slots
{
    /**
     * @param array $aktion     Zeile aus „aktionen“ (dauer, raster, puffer in Minuten; vorlauf in Stunden; plaetze)
     * @param list<array> $fenster  Zeilen aus „zeitfenster“ (datum_von/bis Y-m-d, zeit_von/bis H:i, wochentage „12345“)
     * @param list<array{0:int,1:int}> $belegt   blockierende Zeiträume (Kalender), komplett gesperrt
     * @param list<array{0:int,1:int}> $gebucht  eigene Buchungen, zählen gegen „plaetze“
     * @return array<int, array{beginn:int,ende:int,frei:int}> nach Beginn sortiert, Schlüssel = Beginn
     */
    public static function berechnen(array $aktion, array $fenster, array $belegt, array $gebucht, int $jetzt, DateTimeZone $tz): array
    {
        $dauer = max(5, (int) $aktion['dauer']) * 60;
        $raster = max(5, (int) $aktion['raster']) * 60;
        $puffer = max(0, (int) $aktion['puffer']) * 60;
        $fruehestens = $jetzt + max(0, (int) $aktion['vorlauf']) * 3600;
        $plaetze = max(1, (int) $aktion['plaetze']);

        $slots = [];
        foreach ($fenster as $f) {
            foreach (self::tagesfenster($f, $tz) as [$a, $b]) {
                for ($t = $a; $t + $dauer <= $b; $t += $raster) {
                    if ($t < $fruehestens || isset($slots[$t])) {
                        continue;
                    }
                    $lo = $t - $puffer;
                    $hi = $t + $dauer + $puffer;
                    foreach ($belegt as [$s, $e]) {
                        if ($s < $hi && $e > $lo) {
                            continue 2;
                        }
                    }
                    $anzahl = 0;
                    foreach ($gebucht as [$s, $e]) {
                        if ($s < $hi && $e > $lo) {
                            $anzahl++;
                        }
                    }
                    if ($anzahl < $plaetze) {
                        $slots[$t] = ['beginn' => $t, 'ende' => $t + $dauer, 'frei' => $plaetze - $anzahl];
                    }
                }
            }
        }
        ksort($slots);
        return $slots;
    }

    /**
     * Ein Zeitfenster in konkrete Tageszeiträume zerlegen.
     * @return list<array{0:int,1:int}>
     */
    public static function tagesfenster(array $f, DateTimeZone $tz): array
    {
        $tag = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['datum_von'], $tz);
        $letzter = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $f['datum_bis'], $tz);
        $von = self::uhrzeit((string) $f['zeit_von']);
        $bis = self::uhrzeit((string) $f['zeit_bis']);
        if (!$tag || !$letzter || $von === null || $bis === null) {
            return [];
        }
        $wochentage = (string) ($f['wochentage'] ?? '1234567');
        $liste = [];
        $schutz = 0;
        while ($tag <= $letzter && $schutz++ < 800) {
            if (str_contains($wochentage, $tag->format('N'))) {
                $a = $tag->setTime($von[0], $von[1])->getTimestamp();
                $b = ($bis === [24, 0] ? $tag->modify('+1 day') : $tag->setTime($bis[0], $bis[1]))->getTimestamp();
                if ($b > $a) {
                    $liste[] = [$a, $b];
                }
            }
            $tag = $tag->modify('+1 day');
        }
        return $liste;
    }

    /** Gesamtzeitraum aller Fenster (für die Kalenderabfrage) oder null. */
    public static function zeitraum(array $fenster, DateTimeZone $tz): ?array
    {
        $min = null;
        $max = null;
        foreach ($fenster as $f) {
            foreach (self::tagesfenster($f, $tz) as [$a, $b]) {
                $min = $min === null ? $a : min($min, $a);
                $max = $max === null ? $b : max($max, $b);
            }
        }
        return $min === null ? null : [$min, $max];
    }

    /** „8:00“, „08:00“, „17:30“, „24:00“ → [h, m] */
    public static function uhrzeit(string $s): ?array
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($s), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 24 || $min > 59 || ($h === 24 && $min !== 0)) {
            return null;
        }
        return [$h, $min];
    }
}
