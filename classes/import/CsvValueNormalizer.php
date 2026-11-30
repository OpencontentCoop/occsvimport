<?php

/**
 * Normalizzatori di valori per l'import CSV sicuro.
 * Logica pura (nessun kernel eZ), compatibile PHP 7.4.
 *
 * Ogni metodo restituisce:
 *   ['ok' => bool, 'value' => mixed, 'code' => ?string, 'params' => array]
 * dove `code` è un codice del catalogo CsvImportMessages.
 * Rigoroso per scelta: nel dubbio errore, mai un valore "indovinato".
 */
class CsvValueNormalizer
{
    const MAX_INTEGER_DIGITS = 18;

    /** ezinteger: la colonna data_int di eZ è a 32 bit */
    const MAX_INT4 = 2147483647;

    const MIN_YEAR = 1900;

    const MAX_YEAR = 2100;

    const MAX_URL_LENGTH = 2048;

    /**
     * @param string $raw
     * @param bool $integer
     * @return array value: stringa canonica con il punto come separatore ('12.5', '7') oppure ''
     */
    public static function number($raw, $integer)
    {
        $v = self::trimAll($raw);
        if ($v === '') {
            return self::ok('');
        }
        if (!preg_match('/^([+-]?)(\d+)(?:([.,])(\d+))?$/', $v, $m)) {
            return self::fail('number_invalid', ['valore' => $v]);
        }
        $hasDecimals = isset($m[3]);
        if ($integer && $hasDecimals) {
            return self::fail('integer_required', ['valore' => $v]);
        }
        $int = ltrim($m[2], '0');
        if ($int === '') {
            $int = '0';
        }
        if (strlen($int) > self::MAX_INTEGER_DIGITS) {
            return self::fail('number_too_big', ['valore' => $v]);
        }
        $dec = '';
        if ($hasDecimals) {
            // "1.250" / "1,250": migliaia o decimali? Non si indovina.
            if (strlen($m[4]) === 3 && $int !== '0' && strlen($int) <= 3) {
                return self::fail('number_ambiguous', ['valore' => $v]);
            }
            $dec = rtrim($m[4], '0');
        }
        $value = $int . ($dec !== '' ? '.' . $dec : '');
        if ($m[1] === '-' && $value !== '0') {
            $value = '-' . $value;
        }
        if ($integer && ((int)$value > self::MAX_INT4 || (int)$value < -self::MAX_INT4 - 1)) {
            return self::fail('number_too_big', ['valore' => $v]);
        }

        return self::ok($value);
    }

    /**
     * Solo gg/mm/aaaa (giorno e mese anche a una cifra) e aaaa-mm-gg.
     *
     * @param string $raw
     * @return array value: timestamp della mezzanotte locale, oppure null se vuoto
     */
    public static function date($raw)
    {
        $v = self::trimAll($raw);
        if ($v === '') {
            return self::ok(null);
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) {
            list(, $d, $mo, $y) = $m;
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            list(, $y, $mo, $d) = $m;
        } else {
            return self::fail('date_invalid', ['valore' => $v]);
        }
        $d = (int)$d;
        $mo = (int)$mo;
        $y = (int)$y;
        if ($y < self::MIN_YEAR || $y > self::MAX_YEAR || !checkdate($mo, $d, $y)) {
            return self::fail('date_invalid', ['valore' => $v]);
        }

        return self::ok(mktime(0, 0, 0, $mo, $d, $y));
    }

    /**
     * Solo http e https.
     *
     * @param string $raw
     * @return array
     */
    public static function url($raw)
    {
        $v = self::trimAll($raw);
        if ($v === '') {
            return self::ok('');
        }
        if (strlen($v) > self::MAX_URL_LENGTH
            || preg_match('/[\x00-\x20\x7F]/', $v)
            || strpos($v, '|') !== false // eZURLType::fromString lo usa per separare indirizzo e testo
            || !preg_match('#^https?://#i', $v)
            || filter_var($v, FILTER_VALIDATE_URL) === false
        ) {
            return self::fail('url_invalid', ['valore' => mb_substr($v, 0, 100)]);
        }
        $host = parse_url($v, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return self::fail('url_invalid', ['valore' => mb_substr($v, 0, 100)]);
        }

        return self::ok($v);
    }

    /**
     * @param string $raw
     * @param int $maxLength in caratteri, 0 = illimitato
     * @param bool $multiline ammette a capo e tabulazioni (eztext)
     * @return array
     */
    public static function text($raw, $maxLength, $multiline = false)
    {
        $raw = (string)$raw;
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return self::fail('text_encoding');
        }
        $v = str_replace(["\r\n", "\r"], "\n", $raw);
        $controls = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (preg_match($controls, $v)) {
            return self::fail('text_control_char');
        }
        $v = self::trimAll($v);
        if (!$multiline) {
            $v = preg_replace('/[ \x{00A0}]+/u', ' ', $v);
        }
        $length = mb_strlen($v, 'UTF-8');
        if ($maxLength > 0 && $length > $maxLength) {
            return self::fail('text_too_long', ['massimo' => $maxLength, 'scritti' => $length]);
        }

        return self::ok($v);
    }

    /**
     * Chiave di confronto per nomi e testi: spazi normalizzati, senza distinzione
     * di maiuscole. Gli accenti restano distinti ("Societa" != "Società").
     *
     * @param string $value
     * @return string
     */
    /**
     * Sì/no. Accetta sì/si/s/vero/true/yes/y/1/x e no/n/falso/false/0 (maiuscole e spazi ininfluenti).
     * Vuoto = non specificato (come per ogni altra colonna). Qualsiasi altra cosa è un errore: mai indovinare.
     *
     * @param string $raw
     * @return array value: '1', '0' oppure ''
     */
    public static function boolean($raw)
    {
        $v = self::trimAll($raw);
        if ($v === '') {
            return self::ok('');
        }
        $key = mb_strtolower($v, 'UTF-8');
        if (in_array($key, ['sì', 'si', 's', 'vero', 'true', 'yes', 'y', '1', 'x'], true)) {
            return self::ok('1');
        }
        if (in_array($key, ['no', 'n', 'falso', 'false', '0'], true)) {
            return self::ok('0');
        }

        return self::fail('boolean_invalid', ['valore' => $v]);
    }

    public static function compareKey($value)
    {
        $v = preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$value);

        return mb_strtolower(trim($v), 'UTF-8');
    }

    private static function trimAll($value)
    {
        return preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string)$value);
    }

    private static function ok($value)
    {
        return ['ok' => true, 'value' => $value, 'code' => null, 'params' => []];
    }

    private static function fail($code, array $params = [])
    {
        return ['ok' => false, 'value' => null, 'code' => $code, 'params' => $params];
    }
}
