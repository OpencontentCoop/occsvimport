<?php

/**
 * Confronta una riga normalizzata con i figli già presenti nella pagina di
 * destinazione (D8): nuova / già presente e identica / stessa chiave ma dati diversi.
 * Logica pura: i figli esistenti li legge il chiamante (nessun kernel qui).
 *
 * Valori attesi (stesse forme prodotte da CsvRowValidator e lette dagli oggetti):
 *  ezinteger/ezfloat: numero o stringa numerica; ezdate: timestamp o null;
 *  ezselection: elenco di id; relazioni: elenco di id oggetto; testi: stringa.
 */
class ExistingRowMatcher
{
    /**
     * @param array $row identificatore => valore normalizzato (solo le colonne presenti nel file)
     * @param array $existingChildren lista di ['id'=>int,'values'=>array,'trashed'=>bool?]
     * @param string[] $keyColumns
     * @param array $types identificatore => tipo di dato eZ
     * @return array{status:string,existingId:?int}
     */
    public static function classify(array $row, array $existingChildren, array $keyColumns, array $types)
    {
        return self::classifyIndexed($row, self::index($existingChildren, $keyColumns, $types), $keyColumns, $types);
    }

    /**
     * Indice dei figli per chiave (una volta sola per file: evita righe x figli confronti).
     *
     * @return array chiave => lista di figli
     */
    public static function index(array $existingChildren, array $keyColumns, array $types)
    {
        $index = [];
        foreach ($existingChildren as $child) {
            if (!empty($child['trashed'])) {
                continue;
            }
            $index[self::keyOf($child['values'], $keyColumns, $types)][] = $child;
        }

        return $index;
    }

    public static function classifyIndexed(array $row, array $index, array $keyColumns, array $types)
    {
        $key = self::keyOf($row, $keyColumns, $types);
        if (empty($index[$key])) {
            return ['status' => 'new', 'existingId' => null];
        }
        $sameKey = $index[$key];

        foreach ($sameKey as $child) {
            if (self::sameValues($row, self::fullValues($child), $types)) {
                return ['status' => 'identical', 'existingId' => (int)$child['id']];
            }
        }

        return ['status' => 'conflict', 'existingId' => (int)$sameKey[0]['id']];
    }

    /**
     * Valori completi di un figlio. Per un file grande su una pagina con migliaia di figli non si caricano
     * tutti: l'indice usa solo i valori della chiave e i valori completi (callable `load`) si chiedono solo
     * per i figli che hanno la stessa chiave di una riga del file.
     */
    private static function fullValues(array $child)
    {
        return isset($child['load']) ? call_user_func($child['load']) : $child['values'];
    }

    /**
     * Chiave di una riga. Il separatore è un carattere che non può comparire
     * nei valori canonici: ("1","23") e ("12","3") non collidono.
     *
     * @param array $values
     * @param string[] $keyColumns
     * @param array $types
     * @return string
     */
    /**
     * Data letta dal database (timestamp). Vuota = 0 o assente; i timestamp NEGATIVI sono date prima del 1970
     * e non sono vuote (con il fuso orario italiano anche il 1° gennaio 1970 vale -3600).
     *
     * @param mixed $value
     * @return int|null
     */
    public static function timestampFromDb($value)
    {
        if ($value === null || $value === '' || (int)$value === 0) {
            return null;
        }

        return (int)$value;
    }

    public static function keyOf(array $values, array $keyColumns, array $types)
    {
        $parts = [];
        foreach ($keyColumns as $column) {
            $type = isset($types[$column]) ? $types[$column] : 'ezstring';
            $parts[] = self::canonical($type, isset($values[$column]) ? $values[$column] : null);
        }

        return implode("\x1F", $parts);
    }

    private static function sameValues(array $row, array $existing, array $types)
    {
        foreach ($row as $identifier => $value) {
            $type = isset($types[$identifier]) ? $types[$identifier] : 'ezstring';
            $other = isset($existing[$identifier]) ? $existing[$identifier] : null;
            $mine = self::canonical($type, $value);
            if ($mine === '') {
                continue; // cella vuota = non specificata: l'import non scrive i vuoti (eZ mette il suo predefinito, es. 0)
            }
            if ($mine !== self::canonical($type, $other)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Forma canonica confrontabile (sempre stringa).
     */
    public static function canonical($type, $value)
    {
        switch ($type) {
            case 'ezinteger':
            case 'ezfloat':
                if ($value === null || $value === '') {
                    return '';
                }
                $s = rtrim(rtrim(sprintf('%.9F', (float)$value), '0'), '.');

                return ($s === '' || $s === '-0') ? '0' : $s;

            case 'ezboolean':
                return ($value === null || $value === '') ? '' : ((int)$value === 0 ? '0' : '1');

            case 'ezdate':
                // si confronta il giorno, non il timestamp: immune a fuso e ora legale
                return ($value === null || $value === '' || (int)$value === 0) ? '' : date('Y-m-d', (int)$value + 12 * 3600);

            case 'ezxmltext':
                // si confronta il testo, non il markup (eZ lo riscrive nel suo formato)
                $plain = is_array($value) ? (isset($value['plain']) ? $value['plain'] : '') : RichTextChecker::plainText((string)$value);

                return CsvValueNormalizer::compareKey($plain);

            case 'ezselection':
                // l'id 0 è una scelta valida (la prima opzione): solo il vuoto si scarta
                $list = array_values(array_filter(array_map('strval', (array)$value), function ($v) {
                    return $v !== '';
                }));
                sort($list, SORT_STRING);

                return implode(',', $list);

            case 'eztags':
            case 'ezobjectrelation':
            case 'ezobjectrelationlist':
                $list = array_values(array_filter(array_map('strval', (array)$value), function ($v) {
                    return $v !== '' && $v !== '0';
                }));
                sort($list, SORT_STRING);

                return implode(',', $list);

            default:
                return CsvValueNormalizer::compareKey((string)$value);
        }
    }
}
