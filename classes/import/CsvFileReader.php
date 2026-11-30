<?php

/**
 * Lettore CSV unico, usato sia dal controllo (validate) sia dall'import:
 * così quello che si controlla è esattamente quello che si scrive.
 * Logica pura, compatibile PHP 7.4.
 *
 * I record sono numerati come in Excel: l'intestazione è la riga 1 (o la prima
 * riga non vuota), le righe vuote contano nella numerazione ma non compaiono.
 */
class CsvFileReader
{
    /**
     * @param string $text contenuto UTF-8
     * @param string $delimiter
     * @return array ['ok'=>bool, 'code'=>?string, 'params'=>array, 'headers'=>string[], 'headerRow'=>int, 'rows'=>array(numero => celle)]
     */
    public static function parse($text, $delimiter = ';')
    {
        $text = (string)$text;
        if (substr($text, 0, 3) === "\xEF\xBB\xBF") {
            $text = substr($text, 3);
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        if (trim($text) === '') {
            return self::failure('file_empty');
        }
        // virgolette non chiuse: fgetcsv inghiottirebbe tutto il resto del file in una cella
        if (substr_count($text, '"') % 2 !== 0) {
            return self::failure('csv_malformed');
        }

        $h = fopen('php://memory', 'r+');
        fwrite($h, $text);
        rewind($h);

        $headers = null;
        $headerRow = 0;
        $rows = [];
        $number = 0;
        while (($cells = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
            $number++;
            if (self::isBlank($cells)) {
                continue;
            }
            $cells = array_map([__CLASS__, 'unneutralize'], array_map('strval', $cells));
            if ($headers === null) {
                $headers = array_map('trim', $cells);
                $headerRow = $number;
                continue;
            }
            $rows[$number] = $cells;
        }
        fclose($h);

        if ($headers === null) {
            return self::failure('file_empty');
        }

        return ['ok' => true, 'code' => null, 'params' => [], 'headers' => $headers, 'headerRow' => $headerRow, 'rows' => $rows];
    }

    /**
     * Intestazione normalizzata per il confronto: spazi, maiuscole e asterisco
     * finale (usato dal modello per i campi obbligatori) non contano.
     *
     * @param string $header
     * @return string
     */
    /**
     * Il file con gli errori segnati mette un apice davanti alle celle che iniziano con = + - @ (così Excel non le
     * esegue come formule, vedi CsvImportReport::neutralize). Ricaricandolo l'apice va tolto, altrimenti finirebbe
     * nei dati (es. un telefono "+39 ...").
     *
     * @param string $cell
     * @return string
     */
    public static function unneutralize($cell)
    {
        $cell = (string)$cell;
        if (strlen($cell) > 1 && $cell[0] === "'" && strpos("=+-@\t\r", $cell[1]) !== false) {
            return substr($cell, 1);
        }

        return $cell;
    }

    public static function normalizeHeader($header)
    {
        $h = preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$header);
        $h = trim($h);
        $h = preg_replace('/\s*\*$/u', '', $h);

        return mb_strtolower(trim($h), 'UTF-8');
    }

    private static function isBlank($cells)
    {
        foreach ($cells as $cell) {
            if ($cell !== null && trim(str_replace("\xc2\xa0", ' ', $cell)) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function failure($code)
    {
        return ['ok' => false, 'code' => $code, 'params' => [], 'headers' => [], 'headerRow' => 0, 'rows' => []];
    }
}
