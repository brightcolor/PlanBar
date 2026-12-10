<?php
declare(strict_types=1);

/** Frei definierbare Formularfelder einer Aktion: Darstellung, Prüfung, Textausgabe. */
final class Felder
{
    public const TYPEN = [
        'text' => 'Textzeile',
        'textarea' => 'Mehrzeiliger Text',
        'email' => 'E-Mail-Adresse',
        'tel' => 'Telefonnummer',
        'zahl' => 'Zahl',
        'datum' => 'Datum',
        'auswahl' => 'Auswahlliste',
        'optionen' => 'Optionen (eine wählbar)',
        'mehrfach' => 'Mehrfachauswahl',
        'checkbox' => 'Bestätigung (Häkchen)',
        'hinweis' => 'Nur Hinweistext',
    ];

    public const MIT_OPTIONEN = ['auswahl', 'optionen', 'mehrfach'];

    public const SCHRITTE = [
        'fragen' => 'Vor der Terminauswahl',
        'daten' => 'Nach der Terminauswahl',
    ];

    /** @return list<array> */
    public static function fuerAktion(int $aktionId): array
    {
        return Db::alle('SELECT * FROM felder WHERE aktion_id = ? ORDER BY sortierung, id', [$aktionId]);
    }

    /** @return list<string> */
    public static function optionen(array $feld): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $feld['optionen'])), fn ($o) => $o !== ''));
    }

    /** Eingabe normalisieren: string oder Liste (mehrfach). */
    public static function wert(array $feld, mixed $roh): string|array
    {
        if ($feld['typ'] === 'mehrfach') {
            $liste = is_array($roh) ? $roh : [];
            $erlaubt = self::optionen($feld);
            return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $liste), fn ($v) => in_array($v, $erlaubt, true)));
        }
        if (is_array($roh)) {
            return '';
        }
        $wert = trim(str_replace("\r\n", "\n", (string) $roh));
        if ($feld['typ'] !== 'textarea') {
            $wert = preg_replace('/\s+/u', ' ', $wert);
        }
        return mb_substr($wert, 0, $feld['typ'] === 'textarea' ? 4000 : 300);
    }

    /** @return array<int, string|array> Feld-ID → Wert */
    public static function werte(array $felder, array $eingabe): array
    {
        $werte = [];
        foreach ($felder as $f) {
            if ($f['typ'] !== 'hinweis') {
                $werte[(int) $f['id']] = self::wert($f, $eingabe[$f['id']] ?? null);
            }
        }
        return $werte;
    }

    public static function pruefen(array $feld, string|array $wert): ?string
    {
        $leer = $wert === '' || $wert === [];
        if ($feld['typ'] === 'hinweis') {
            return null;
        }
        if ($leer) {
            if ((int) $feld['pflicht'] === 1) {
                return in_array($feld['typ'], ['checkbox', 'auswahl', 'optionen', 'mehrfach'], true)
                    ? 'Bitte treffen Sie eine Auswahl.' : 'Bitte ausfüllen.';
            }
            return null;
        }
        return match ($feld['typ']) {
            'email' => filter_var($wert, FILTER_VALIDATE_EMAIL) ? null : 'Bitte eine gültige E-Mail-Adresse angeben.',
            'tel' => preg_match('/^[+()\d\s\/.-]{5,30}$/', $wert) ? null : 'Bitte eine gültige Telefonnummer angeben.',
            'zahl' => is_numeric(str_replace(',', '.', $wert)) ? null : 'Bitte eine Zahl angeben.',
            'datum' => DateTimeImmutable::createFromFormat('!Y-m-d', $wert) ? null : 'Bitte ein gültiges Datum angeben.',
            'auswahl', 'optionen' => in_array($wert, self::optionen($feld), true) ? null : 'Bitte eine der Möglichkeiten wählen.',
            'checkbox' => $wert === 'ja' ? null : 'Bitte bestätigen.',
            default => null,
        };
    }

    /** @return array<int,string> Feld-ID → Fehlermeldung */
    public static function fehler(array $felder, array $werte): array
    {
        $fehler = [];
        foreach ($felder as $f) {
            $meldung = self::pruefen($f, $werte[(int) $f['id']] ?? '');
            if ($meldung !== null) {
                $fehler[(int) $f['id']] = $meldung;
            }
        }
        return $fehler;
    }

    public static function text(array $feld, string|array $wert): string
    {
        if (is_array($wert)) {
            return implode(', ', $wert);
        }
        return match ($feld['typ']) {
            'checkbox' => $wert === 'ja' ? 'Ja' : 'Nein',
            'datum' => $wert !== '' ? datum_de($wert) : '',
            default => $wert,
        };
    }

    /** Angaben für Speicherung/Mail: Liste [Bezeichnung, Text], ohne Hinweisfelder und leere optionale Felder. */
    public static function angaben(array $felder, array $werte): array
    {
        $liste = [];
        foreach ($felder as $f) {
            if ($f['typ'] === 'hinweis') {
                continue;
            }
            $text = self::text($f, $werte[(int) $f['id']] ?? '');
            if ($text !== '' || (int) $f['pflicht'] === 1) {
                $liste[] = [$f['bezeichnung'], $text];
            }
        }
        return $liste;
    }

    public static function html(array $feld, string|array $wert, ?string $fehler): string
    {
        // Feste Felder (Name, E-Mail) übergeben einen eigenen Feldnamen
        $id = isset($feld['name']) ? 'feld-' . $feld['name'] : 'f' . (int) $feld['id'];
        $name = $feld['name'] ?? 'f[' . (int) $feld['id'] . ']';
        $pflicht = (int) $feld['pflicht'] === 1;
        $stern = $pflicht ? ' <span class="pflicht" aria-hidden="true">*</span>' : '';
        $req = $pflicht ? ' required' : '';
        $aria = $fehler ? ' aria-invalid="true" aria-describedby="' . $id . '-fehler"' : '';
        $hinweis = trim((string) $feld['hinweis']) !== '' ? '<div class="feld-hinweis">' . absatz((string) $feld['hinweis']) . '</div>' : '';
        $fehlerHtml = $fehler ? '<p class="feld-fehler" id="' . $id . '-fehler">' . e($fehler) . '</p>' : '';
        $label = e($feld['bezeichnung']);
        $klasse = 'feld feld-' . e($feld['typ']) . ($fehler ? ' hat-fehler' : '');

        switch ($feld['typ']) {
            case 'hinweis':
                return '<div class="feld feld-hinweistext"><strong>' . $label . '</strong>' . $hinweis . '</div>';

            case 'textarea':
                $control = '<textarea id="' . $id . '" name="' . $name . '" rows="4"' . $req . $aria . '>' . e($wert) . '</textarea>';
                break;

            case 'auswahl':
                $control = '<select id="' . $id . '" name="' . $name . '"' . $req . $aria . '><option value="">Bitte wählen …</option>';
                foreach (self::optionen($feld) as $o) {
                    $control .= '<option' . ($o === $wert ? ' selected' : '') . '>' . e($o) . '</option>';
                }
                $control .= '</select>';
                break;

            case 'optionen':
            case 'mehrfach':
                $multi = $feld['typ'] === 'mehrfach';
                $html = '<fieldset class="' . $klasse . '"' . $aria . '><legend>' . $label . $stern . '</legend>' . $hinweis . '<div class="wahl">';
                foreach (self::optionen($feld) as $i => $o) {
                    $an = $multi ? in_array($o, (array) $wert, true) : $o === $wert;
                    $html .= '<label class="wahl-option"><input type="' . ($multi ? 'checkbox' : 'radio') . '" name="' . $name . ($multi ? '[]' : '')
                        . '" value="' . e($o) . '"' . ($an ? ' checked' : '') . ($pflicht && !$multi && $i === 0 ? ' required' : '') . '> <span>' . e($o) . '</span></label>';
                }
                return $html . '</div>' . $fehlerHtml . '</fieldset>';

            case 'checkbox':
                return '<div class="' . $klasse . '"><label class="wahl-option einzel"><input type="checkbox" id="' . $id . '" name="' . $name . '" value="ja"'
                    . ($wert === 'ja' ? ' checked' : '') . $req . $aria . '> <span>' . $label . $stern . '</span></label>' . $hinweis . $fehlerHtml . '</div>';

            default:
                $typ = ['email' => 'email', 'tel' => 'tel', 'zahl' => 'text', 'datum' => 'date'][$feld['typ']] ?? 'text';
                $extra = match ($feld['typ']) {
                    'email' => ' autocomplete="email"',
                    'tel' => ' autocomplete="tel"',
                    'zahl' => ' inputmode="decimal"',
                    default => isset($feld['autocomplete']) ? ' autocomplete="' . e($feld['autocomplete']) . '"' : '',
                };
                $control = '<input type="' . $typ . '" id="' . $id . '" name="' . $name . '" value="' . e($wert) . '"' . $req . $aria . $extra . '>';
        }
        return '<div class="' . $klasse . '"><label for="' . $id . '">' . $label . $stern . '</label>' . $hinweis . $control . $fehlerHtml . '</div>';
    }

    /** Werte als versteckte Felder weitergeben (Zustand zwischen den Schritten). */
    public static function versteckt(array $felder, array $werte): string
    {
        $html = '';
        foreach ($felder as $f) {
            $w = $werte[(int) $f['id']] ?? '';
            if (is_array($w)) {
                foreach ($w as $v) {
                    $html .= '<input type="hidden" name="f[' . (int) $f['id'] . '][]" value="' . e($v) . '">';
                }
            } elseif ($w !== '') {
                $html .= '<input type="hidden" name="f[' . (int) $f['id'] . ']" value="' . e($w) . '">';
            }
        }
        return $html;
    }
}
