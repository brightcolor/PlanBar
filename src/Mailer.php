<?php
declare(strict_types=1);

/**
 * Mailversand ohne Abhängigkeiten.
 * - testmodus = true: Mail wird nur als .eml unter var/mails/ abgelegt (Staging, Tests).
 * - smtp_host gesetzt: Versand per SMTP (STARTTLS oder SSL, AUTH LOGIN).
 * - sonst: PHP mail() (funktioniert auf Hetzner-Webhosting).
 */
final class Mailer
{
    /**
     * @param list<array{name:string,typ:string,inhalt:string}> $anhaenge
     */
    public static function senden(string $an, string $betreff, string $text, array $anhaenge = [], ?string $antwortAn = null): void
    {
        $m = config()['mail'];
        if (!filter_var($an, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Ungültige Empfängeradresse: $an");
        }
        $absender = (string) $m['absender'];
        $absenderName = einstellung('firma', (string) $m['absender_name']);
        $domain = substr(strrchr($absender, '@') ?: '@localhost', 1);

        $kopf = [
            'Date' => date(DATE_RFC2822),
            'From' => self::adresse($absender, $absenderName),
            'To' => $an,
            'Subject' => self::kodieren($betreff),
            'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version' => '1.0',
            'Auto-Submitted' => 'auto-generated',
        ];
        if ($antwortAn && filter_var($antwortAn, FILTER_VALIDATE_EMAIL)) {
            $kopf['Reply-To'] = $antwortAn;
        }

        $textTeil = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode(str_replace(["\r\n", "\n"], ["\n", "\r\n"], $text));
        if ($anhaenge) {
            $grenze = 'tb-' . bin2hex(random_bytes(8));
            $kopf['Content-Type'] = 'multipart/mixed; boundary="' . $grenze . '"';
            $rumpf = "--$grenze\r\n$textTeil\r\n";
            foreach ($anhaenge as $a) {
                $rumpf .= "--$grenze\r\nContent-Type: {$a['typ']}; name=\"{$a['name']}\"\r\n"
                    . "Content-Disposition: attachment; filename=\"{$a['name']}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($a['inhalt'])) . "\r\n";
            }
            $rumpf .= "--$grenze--\r\n";
        } else {
            [$k, $rumpf] = explode("\r\n\r\n", $textTeil, 2);
            foreach (explode("\r\n", $k) as $zeile) {
                [$n, $v] = explode(': ', $zeile, 2);
                $kopf[$n] = $v;
            }
        }

        if (!empty($m['testmodus'])) {
            self::ablegen($kopf, $rumpf);
            return;
        }
        if (trim((string) $m['smtp_host']) !== '') {
            self::smtp($m, $absender, $an, $kopf, $rumpf);
            return;
        }
        $zusatz = $kopf;
        unset($zusatz['To'], $zusatz['Subject']);
        $kopfText = implode("\r\n", array_map(fn ($n, $v) => "$n: $v", array_keys($zusatz), $zusatz));
        if (!mail($an, $kopf['Subject'], $rumpf, $kopfText, '-f' . $absender)) {
            throw new RuntimeException('mail() ist fehlgeschlagen.');
        }
    }

    private static function adresse(string $mail, string $name): string
    {
        return $name !== '' ? self::kodieren($name) . ' <' . $mail . '>' : $mail;
    }

    private static function kodieren(string $s): string
    {
        $s = str_replace(["\r", "\n"], ' ', $s);
        return preg_match('/[^\x20-\x7e]/', $s) ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
    }

    private static function ablegen(array $kopf, string $rumpf): void
    {
        $dir = config()['daten_dir'] . '/mails';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $inhalt = implode("\r\n", array_map(fn ($n, $v) => "$n: $v", array_keys($kopf), $kopf)) . "\r\n\r\n" . $rumpf;
        file_put_contents($dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', $inhalt);
        // höchstens 200 Mails aufbewahren
        $dateien = glob($dir . '/*.eml') ?: [];
        sort($dateien);
        foreach (array_slice($dateien, 0, max(0, count($dateien) - 200)) as $alt) {
            @unlink($alt);
        }
    }

    private static function smtp(array $m, string $von, string $an, array $kopf, string $rumpf): void
    {
        $sicherheit = strtolower((string) $m['smtp_sicherheit']);
        $host = (string) $m['smtp_host'];
        $port = (int) $m['smtp_port'];
        $ziel = ($sicherheit === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $kontext = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true]]);
        $s = @stream_socket_client($ziel, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $kontext);
        if (!$s) {
            throw new RuntimeException("SMTP-Verbindung zu $host:$port fehlgeschlagen: $errstr");
        }
        stream_set_timeout($s, 20);
        $befehl = function (?string $zeile, array $erwartet) use ($s): string {
            if ($zeile !== null) {
                fwrite($s, $zeile . "\r\n");
            }
            $antwort = '';
            while (($l = fgets($s, 1024)) !== false) {
                $antwort .= $l;
                if (strlen($l) < 4 || $l[3] !== '-') {
                    break;
                }
            }
            $code = (int) substr($antwort, 0, 3);
            if (!in_array($code, $erwartet, true)) {
                $befehlText = $zeile !== null && str_starts_with($zeile, 'AUTH') ? 'AUTH' : (string) $zeile;
                throw new RuntimeException('SMTP-Fehler bei „' . substr($befehlText, 0, 20) . '“: ' . trim($antwort));
            }
            return $antwort;
        };
        try {
            $ich = gethostname() ?: 'localhost';
            $befehl(null, [220]);
            $ehlo = $befehl('EHLO ' . $ich, [250]);
            if ($sicherheit === 'tls') {
                $befehl('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new RuntimeException('STARTTLS fehlgeschlagen.');
                }
                $ehlo = $befehl('EHLO ' . $ich, [250]);
            }
            if ((string) $m['smtp_benutzer'] !== '') {
                $befehl('AUTH LOGIN', [334]);
                $befehl(base64_encode((string) $m['smtp_benutzer']), [334]);
                $befehl(base64_encode((string) $m['smtp_passwort']), [235]);
            }
            $befehl('MAIL FROM:<' . $von . '>', [250]);
            $befehl('RCPT TO:<' . $an . '>', [250, 251]);
            $befehl('DATA', [354]);
            $daten = implode("\r\n", array_map(fn ($n, $v) => "$n: $v", array_keys($kopf), $kopf)) . "\r\n\r\n" . $rumpf;
            $daten = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $daten));
            $befehl($daten . "\r\n.", [250]);
            $befehl('QUIT', [221]);
        } finally {
            fclose($s);
        }
    }
}
