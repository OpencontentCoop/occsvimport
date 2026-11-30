<?php

/**
 * Raccolta di errori e avvisi per riga e colonna.
 * Numerazione come in Excel: la riga 1 è l'intestazione, la prima riga di dati è la 2.
 * Riga 0 = errore del file (non di una riga).
 */
class CsvImportReport
{
    private $entries = [];

    public function addError($row, $column, $code, array $params = [])
    {
        $this->add('error', $row, $column, $code, $params);
    }

    public function addWarning($row, $column, $code, array $params = [])
    {
        $this->add('warning', $row, $column, $code, $params);
    }

    private function add($level, $row, $column, $code, array $params)
    {
        $params = array_merge(['riga' => $row, 'colonna' => $column], $params);
        $this->entries[] = [
            'row' => (int)$row,
            'column' => (string)$column,
            'level' => $level,
            'code' => $code,
            'message' => CsvImportMessages::text($code, $params),
        ];
    }

    public function hasErrors()
    {
        return $this->errorCount() > 0;
    }

    public function errorCount()
    {
        return count(array_filter($this->entries, function ($e) {
            return $e['level'] === 'error';
        }));
    }

    public function warningCount()
    {
        return count($this->entries) - $this->errorCount();
    }

    /**
     * Numeri delle righe di dati con almeno un errore (l'errore di file, riga 0, non conta).
     *
     * @return int[]
     */
    public function errorRows()
    {
        $rows = [];
        foreach ($this->entries as $e) {
            if ($e['level'] === 'error' && $e['row'] > 0) {
                $rows[$e['row']] = $e['row'];
            }
        }
        sort($rows);

        return array_values($rows);
    }

    /**
     * Gli avvisi mostrati al redattore: i primi $max e, se ce ne sono di più, una riga finale con quanti mancano
     * (un file con migliaia di colonne sconosciute non deve produrre una risposta enorme). Il conteggio resta in `counts`.
     *
     * @param array $warnings righe come in rows() (row, column, code, message)
     * @param int $max
     * @return array
     */
    public static function limitWarnings(array $warnings, $max)
    {
        $max = max(1, (int)$max);
        if (count($warnings) <= $max) {
            return array_values($warnings);
        }
        $cut = array_slice(array_values($warnings), 0, $max);
        $more = count($warnings) - $max;
        $cut[] = ['row' => 0, 'column' => '', 'code' => 'warnings_more', 'message' => CsvImportMessages::text('warnings_more', ['altri' => $more])];

        return $cut;
    }

    public function rows()
    {
        return $this->entries;
    }

    /**
     * Elenco errori: riga;colonna;messaggio (UTF-8 con BOM).
     *
     * @return string
     */
    public function toCsv()
    {
        $lines = [['riga', 'colonna', 'messaggio']];
        foreach ($this->entries as $e) {
            $lines[] = [$e['row'] > 0 ? (string)$e['row'] : '', $e['column'], $e['message']];
        }

        return self::encode($lines);
    }

    /**
     * Il file originale con una colonna "Esito" in più, riga per riga.
     * Gli errori di file (riga 0) vanno sulla prima riga.
     *
     * @param string[] $headers
     * @param array $originalRows numero di riga => celle
     * @return string
     */
    public function toAnnotatedCsv(array $headers, array $originalRows)
    {
        $byRow = [];
        foreach ($this->entries as $e) {
            $byRow[$e['row']][] = $e['message'];
        }
        $fileLevel = isset($byRow[0]) ? $byRow[0] : [];

        $lines = [array_merge(array_values($headers), ['Esito'])];
        ksort($originalRows);
        $first = true;
        foreach ($originalRows as $number => $cells) {
            $messages = isset($byRow[$number]) ? $byRow[$number] : [];
            if ($first) {
                $messages = array_merge($fileLevel, $messages);
                $first = false;
            }
            $lines[] = array_merge(array_values($cells), [empty($messages) ? 'OK' : implode(' | ', $messages)]);
        }

        return self::encode($lines);
    }

    /**
     * Neutralizza le formule (Excel/LibreOffice): una cella che inizia con = + - @
     * o con tabulazione/ritorno a capo viene preceduta da un apice.
     *
     * @param string $cell
     * @return string
     */
    public static function neutralize($cell)
    {
        $cell = (string)$cell;
        if ($cell !== '' && preg_match('/^[=+\-@\t\r]/', $cell)) {
            return "'" . $cell;
        }

        return $cell;
    }

    private static function encode(array $lines)
    {
        $h = fopen('php://temp', 'r+');
        foreach ($lines as $cells) {
            fputcsv($h, array_map([__CLASS__, 'neutralize'], $cells), ';', '"', '');
        }
        rewind($h);
        $out = stream_get_contents($h);
        fclose($h);

        return "\xEF\xBB\xBF" . $out;
    }
}
