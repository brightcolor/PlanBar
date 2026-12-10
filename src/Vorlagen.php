<?php
declare(strict_types=1);

/**
 * Design-Vorlagen für die öffentlichen Buchungsseiten.
 * Der Administrator legt Vorlagen an (Farben, Schrift, Kopfbereich, Logo …),
 * Mitarbeiter wählen je Aktion eine Vorlage aus. Ohne Vorlage gelten die globalen Einstellungen.
 */
final class Vorlagen
{
    /** Schlüssel => [Bezeichnung, Schrift für Text, Schrift für Überschriften, Stärke der Überschriften] */
    public const SCHRIFTEN = [
        'system' => ['Systemschrift (wie bisher)', '', '', 0],
        'montserrat' => ['Montserrat + Open Sans (modern)', "'Open Sans', Arial, sans-serif", "'Montserrat', Arial, sans-serif", 500],
        'hanken' => ['Hanken Grotesk (sachlich)', "'Hanken Grotesk', Arial, sans-serif", "'Hanken Grotesk', Arial, sans-serif", 700],
        'serif' => ['Georgia (klassisch, mit Serifen)', 'Georgia, "Times New Roman", serif', 'Georgia, "Times New Roman", serif', 600],
    ];

    public const KOPF_STILE = [
        'schlicht' => 'Schlicht (Logo bzw. Firmenname ohne Hintergrund)',
        'balken' => 'Farbiger Balken über die ganze Breite',
    ];

    /** Felder mit Standardwerten (entsprechen dem bisherigen Aussehen) */
    public const STANDARD = [
        'name' => '',
        'beschreibung' => '',
        'akzent' => '#1f6f8b',
        'akzent2' => '#1f6f8b',
        'ueberschrift' => '#1d2430',
        'text' => '#1d2430',
        'grund' => '#f3f5f8',
        'flaeche' => '#ffffff',
        'kopf_stil' => 'schlicht',
        'kopf_grund' => '#ffffff',
        'kopf_text' => '#1d2430',
        'schrift' => 'system',
        'radius' => 10,
        'knopf_versal' => 0,
        'zierleiste' => 0,
        'firma' => '',
        'logo_url' => '',
        'css' => '',
    ];

    public const FARBEN = [
        'akzent' => ['Hauptfarbe', 'Knöpfe, Links, ausgewählte Termine.'],
        'akzent2' => ['Zweitfarbe', 'Knöpfe beim Darüberfahren und Zierleiste. Gleich der Hauptfarbe = nur eine Farbe.'],
        'ueberschrift' => ['Überschriften', ''],
        'text' => ['Text', ''],
        'grund' => ['Seitenhintergrund', 'Hintergrund hinter der Inhaltskarte.'],
        'flaeche' => ['Inhaltskarte', 'Hintergrund der Karte mit dem Buchungsformular. Meist Weiß.'],
    ];

    private static ?array $aktiv = null;

    /** Vorlage für die aktuelle Seite festlegen (null = globale Einstellungen). */
    public static function verwenden(?array $vorlage): void
    {
        self::$aktiv = $vorlage;
    }

    public static function aktiv(): ?array
    {
        return self::$aktiv;
    }

    /** Vorlage einer Aktion verwenden, falls eine gewählt ist und noch existiert. */
    public static function fuerAktion(array $aktion): void
    {
        $id = (int) ($aktion['vorlage_id'] ?? 0);
        self::verwenden($id > 0 ? self::finden($id) : null);
    }

    public static function finden(int $id): ?array
    {
        $z = Db::eine('SELECT * FROM vorlagen WHERE id = ?', [$id]);
        return $z ? self::ausZeile($z) : null;
    }

    /** @return list<array> alle Vorlagen, nach Name sortiert, jeweils mit id */
    public static function alle(): array
    {
        return array_map([self::class, 'ausZeile'], Db::alle('SELECT * FROM vorlagen ORDER BY name COLLATE NOCASE'));
    }

    public static function ausZeile(array $z): array
    {
        $daten = json_decode((string) $z['daten'], true);
        [$v] = self::normalisieren(is_array($daten) ? $daten : []);
        $v['name'] = (string) $z['name'];
        $v['id'] = (int) $z['id'];
        return $v;
    }

    /** Für die Datenbank: [name, daten-JSON] */
    public static function zuZeile(array $v): array
    {
        $daten = array_diff_key($v, ['id' => 1, 'name' => 1]);
        return ['name' => $v['name'], 'daten' => json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * Eingaben prüfen und auf gültige Werte bringen.
     * @return array{0:array,1:list<string>} [Werte, Fehlermeldungen]
     */
    public static function normalisieren(array $ein): array
    {
        $v = self::STANDARD;
        $fehler = [];
        foreach (['name', 'beschreibung', 'firma', 'logo_url'] as $k) {
            $v[$k] = trim(str_replace("\r\n", "\n", (string) ($ein[$k] ?? '')));
        }
        $v['name'] = mb_substr($v['name'], 0, 80);
        foreach (['akzent', 'akzent2', 'ueberschrift', 'text', 'grund', 'flaeche', 'kopf_grund', 'kopf_text'] as $k) {
            $f = strtolower(trim((string) ($ein[$k] ?? '')));
            $v[$k] = preg_match('/^#[0-9a-f]{6}$/', $f) ? $f : self::STANDARD[$k];
        }
        $v['kopf_stil'] = isset(self::KOPF_STILE[$ein['kopf_stil'] ?? '']) ? (string) $ein['kopf_stil'] : 'schlicht';
        $v['schrift'] = isset(self::SCHRIFTEN[$ein['schrift'] ?? '']) ? (string) $ein['schrift'] : 'system';
        $v['radius'] = max(0, min(24, (int) ($ein['radius'] ?? self::STANDARD['radius'])));
        $v['knopf_versal'] = !empty($ein['knopf_versal']) ? 1 : 0;
        $v['zierleiste'] = !empty($ein['zierleiste']) ? 1 : 0;
        if ($v['logo_url'] !== '' && !preg_match('~^https?://\S+$~', $v['logo_url'])) {
            $fehler[] = 'Logo-Adresse: bitte eine vollständige Adresse mit https:// angeben.';
            $v['logo_url'] = '';
        }
        // Eigenes CSS darf den <style>-Block nicht verlassen
        $v['css'] = str_replace('<', '', trim(str_replace("\r\n", "\n", (string) ($ein['css'] ?? ''))));
        if ($v['name'] === '') {
            $fehler[] = 'Bitte einen Namen für die Vorlage angeben.';
        }
        return [$v, $fehler];
    }

    /** CSS für eine Vorlage (Inhalt eines <style>-Blocks). */
    public static function css(array $v): string
    {
        [, $schrift, $schriftKopf, $staerke] = self::SCHRIFTEN[$v['schrift']] ?? self::SCHRIFTEN['system'];
        $klein = (int) round($v['radius'] * 0.7);
        $css = '';
        if ($v['schrift'] === 'montserrat') {
            foreach ([['Montserrat', 500], ['Montserrat', 600], ['Open Sans', 400], ['Open Sans', 600]] as [$familie, $gewicht]) {
                $datei = str_replace(' ', '', $familie) . '-' . $gewicht . '.woff';
                $css .= "@font-face{font-family:'$familie';font-weight:$gewicht;font-display:swap;src:url(" . asset('fonts/' . $datei) . ") format('woff')}";
            }
        }
        if ($v['schrift'] === 'hanken') {
            // Variable Schrift: eine Datei für alle Stärken
            $css .= "@font-face{font-family:'Hanken Grotesk';font-weight:100 900;font-display:swap;src:url(" . asset('fonts/HankenGrotesk.woff2') . ") format('woff2')}";
        }
        $css .= ':root{--akzent:' . $v['akzent'] . ';--akzent2:' . $v['akzent2'] . ';--text:' . $v['text'] . ';--ueberschrift:' . $v['ueberschrift']
            . ';--grund:' . $v['grund'] . ';--flaeche:' . $v['flaeche'] . ';--radius:' . $v['radius'] . 'px;--radius-klein:' . $klein . 'px'
            . ';--kopf-grund:' . $v['kopf_grund'] . ';--kopf-text:' . $v['kopf_text'] . '}';
        if ($schrift !== '') {
            $css .= 'body{font-family:' . $schrift . '}';
        }
        if ($schriftKopf !== '') {
            $css .= 'h1,h2,.kopf .firma,.knopf,.slot,.schritte{font-family:' . $schriftKopf . '}h1,h2{font-weight:' . $staerke . '}';
        }
        $css .= 'h1,h2{color:var(--ueberschrift)}'
            . '.knopf,.slot,.tag-knopf,.kalender,.wahl-option,.meldung,.gewaehlt,.feld-hinweistext,input,select,textarea{border-radius:var(--radius-klein)}'
            . '.knopf.primaer:hover{background:var(--akzent2);border-color:var(--akzent2);filter:none}'
            . '.knopf:hover{border-color:var(--akzent2);color:var(--akzent2)}';
        if ($v['kopf_stil'] === 'balken') {
            // Balken über die volle Fensterbreite, obwohl der Kopf im schmalen Rahmen sitzt
            $css .= '.rahmen{padding-top:0}.kopf{background:var(--kopf-grund);color:var(--kopf-text);padding:14px 0;margin-bottom:24px;'
                . 'box-shadow:0 0 0 100vmax var(--kopf-grund);clip-path:inset(0 -100vmax)}.kopf .firma{color:var(--kopf-text)}';
        }
        if ($v['knopf_versal']) {
            $css .= '.knopf{text-transform:uppercase;letter-spacing:.12em;font-size:.8rem;padding:.85rem 1.4rem}.knopf.klein{font-size:.72rem}';
        }
        if ($v['zierleiste']) {
            $css .= '.karte h1::after{content:"";display:block;width:102px;height:3px;margin-top:14px;'
                . 'background:linear-gradient(90deg,var(--akzent) 0 48px,transparent 48px 54px,var(--akzent2) 54px 102px)}';
        }
        if ($v['css'] !== '') {
            $css .= "\n" . $v['css'];
        }
        return $css;
    }

    /** Anzahl der Aktionen je Vorlage: [vorlage_id => Anzahl] */
    public static function verwendung(): array
    {
        $r = [];
        foreach (Db::alle('SELECT vorlage_id, COUNT(*) AS n FROM aktionen WHERE vorlage_id IS NOT NULL GROUP BY vorlage_id') as $z) {
            $r[(int) $z['vorlage_id']] = (int) $z['n'];
        }
        return $r;
    }

    /** Mitgelieferte Beispiel-Vorlagen, werden bei der Einrichtung einmalig angelegt (nur wenn noch keine Vorlage existiert). */
    public static function mitgeliefert(): array
    {
        return [
            array_replace(self::STANDARD, [
                'name' => 'Beispiel: Modern',
                'beschreibung' => 'Königsblau mit rotem Akzent, Montserrat-Überschriften, farbiger Kopfbalken, Knöpfe in Großbuchstaben und Zierleiste. Als Ausgangspunkt für eigene Hausfarben gedacht.',
                'akzent' => '#0601a5',
                'akzent2' => '#b70100',
                'ueberschrift' => '#1e1e28',
                'text' => '#34343f',
                'grund' => '#f4f4f7',
                'flaeche' => '#ffffff',
                'kopf_stil' => 'balken',
                'kopf_grund' => '#ffffff',
                'kopf_text' => '#1e1e28',
                'schrift' => 'montserrat',
                'radius' => 6,
                'knopf_versal' => 1,
                'zierleiste' => 1,
                'css' => '.karte{border-color:#dcdce4;box-shadow:0 8px 30px rgba(20,20,40,.08)}',
            ]),
            array_replace(self::STANDARD, [
                'name' => 'Beispiel: Sachlich',
                'beschreibung' => 'Navy-Blau mit rotem Akzent, Hanken Grotesk, klare eckige Formen. Als Ausgangspunkt für eigene Hausfarben gedacht; Logo und Firmenname kommen aus den Einstellungen oder werden hier eingetragen.',
                'akzent' => '#1c3b8e',
                'akzent2' => '#b70100',
                'ueberschrift' => '#1c3b8e',
                'text' => '#2b2b2b',
                'grund' => '#f7f9fb',
                'flaeche' => '#ffffff',
                'kopf_stil' => 'balken',
                'kopf_grund' => '#ffffff',
                'kopf_text' => '#1c3b8e',
                'schrift' => 'hanken',
                'radius' => 0,
                'knopf_versal' => 0,
                'zierleiste' => 0,
                'css' => '.kopf .logo{max-height:64px}.karte{border-color:#e4e9f1}.knopf{font-weight:600}.slot{border-radius:0}',
            ]),
        ];
    }
}
