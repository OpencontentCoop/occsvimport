<?php

/**
 * Sorgenti del file: CSV oppure link a Google Fogli. Ogni sorgente produce soltanto
 * i byte del CSV; da lì in poi il controllo è identico (SafeImportPipeline).
 *
 * Link Google Fogli: l'unico indirizzo scaricato dal server è
 * https://docs.google.com/spreadsheets/d/<id>/export?format=csv[&gid=N], costruito da noi
 * dopo aver estratto id e gid con espressioni rigide. L'indirizzo scritto dall'utente
 * non viene mai usato per la richiesta.
 */
class SafeImportSource
{
    const SHEET_PATTERN = '#^https://docs\.google\.com/spreadsheets/d/([A-Za-z0-9_-]{20,100})(?:/[^?\#\s]*)?(?:\?([^\#\s]*))?(?:\#(\S*))?$#D';

    /**
     * @param string $url
     * @return array ok, code, exportUrl
     */
    public static function parseSheetUrl($url)
    {
        $url = trim((string)$url);
        if (!preg_match(self::SHEET_PATTERN, $url, $m)) {
            return ['ok' => false, 'code' => 'sheet_url_invalid', 'exportUrl' => null];
        }
        $gid = null;
        foreach ([isset($m[2]) ? $m[2] : '', isset($m[3]) ? $m[3] : ''] as $part) {
            if (preg_match('/(?:^|&)gid=(\d{1,12})(?:&|$)/', $part, $g)) {
                $gid = $g[1];
                break;
            }
        }
        $export = 'https://docs.google.com/spreadsheets/d/' . $m[1] . '/export?format=csv' . ($gid !== null ? '&gid=' . $gid : '');

        return ['ok' => true, 'code' => null, 'exportUrl' => $export];
    }

    /**
     * Host verso cui si accetta di seguire un redirect dell'esportazione.
     */
    public static function isAllowedHost($host)
    {
        $host = strtolower(trim((string)$host));

        return $host === 'docs.google.com'
            || (bool)preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.googleusercontent\.com$/D', $host);
    }

    /**
     * Google Fogli esporta SEMPRE con la virgola come separatore, il resto del flusso (e il modello CSV) usa il
     * punto e virgola. Si ricodifica qui, subito dopo il download: da lì in poi il file è identico a un CSV caricato.
     * fgetcsv/fputcsv gestiscono celle tra virgolette, a capo e separatori dentro le celle.
     *
     * @param string $bytes CSV con la virgola (UTF-8, anche con BOM)
     * @return string CSV con il punto e virgola, senza BOM
     */
    public static function commaToSemicolon($bytes)
    {
        $text = (string)$bytes;
        if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
            $text = substr($text, 3);
        }
        if ($text === '') {
            return '';
        }
        $in = fopen('php://temp', 'r+');
        fwrite($in, $text);
        rewind($in);
        $out = fopen('php://temp', 'r+');
        while (($cells = fgetcsv($in, 0, ',', '"', '')) !== false) {
            if ($cells === [null]) {
                continue; // riga vuota
            }
            fputcsv($out, $cells, ';', '"', '');
        }
        fclose($in);
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    public static function looksLikeZip($bytes)
    {
        $head = substr((string)$bytes, 0, 4);

        return $head === "PK\x03\x04" || $head === "PK\x05\x06";
    }

    /**
     * Un foglio non condiviso risponde con la pagina HTML di accesso, non con un CSV.
     */
    public static function looksLikeHtml($bytes)
    {
        return (bool)preg_match('/^\s*<(?:!doctype\s+html|html)\b/i', substr((string)$bytes, 0, 200));
    }

    /**
     * Scarica l'esportazione CSV di un foglio (kernel/rete: non coperto dai test puri).
     * Redirect seguiti a mano solo verso host Google, massimo 3; tetto di dimensione in lettura.
     *
     * @param string $exportUrl costruito da parseSheetUrl
     * @param int $maxBytes
     * @return array ok, code, params, bytes
     */
    public static function fetchSheet($exportUrl, $maxBytes)
    {
        $fail = function ($code, array $params = []) {
            return ['ok' => false, 'code' => $code, 'params' => $params, 'bytes' => ''];
        };
        if (!function_exists('curl_init')) {
            return $fail('unexpected');
        }

        $url = $exportUrl;
        for ($hop = 0; $hop <= 3; $hop++) {
            $host = parse_url($url, PHP_URL_HOST);
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !self::isAllowedHost((string)$host)) {
                return $fail('sheet_not_accessible');
            }
            $body = '';
            $tooBig = false;
            $headers = [];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'opencity-csvimport',
                CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, &$tooBig, $maxBytes) {
                    $body .= $chunk;
                    if (strlen($body) > $maxBytes) {
                        $tooBig = true;

                        return 0; // interrompe il download
                    }

                    return strlen($chunk);
                },
            ]);
            curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($tooBig) {
                return $fail('file_too_big', ['massimo' => (int)floor($maxBytes / 1048576)]);
            }
            if ($status >= 300 && $status < 400 && !empty($headers['location'])) {
                $url = $headers['location'];
                continue;
            }
            if ($status !== 200 || self::looksLikeHtml($body)) {
                return $fail('sheet_not_accessible');
            }

            return ['ok' => true, 'code' => null, 'params' => [], 'bytes' => $body];
        }

        return $fail('sheet_not_accessible');
    }
}
