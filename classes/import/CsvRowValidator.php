<?php

/**
 * Validazione di riga contro il descrittore della classe.
 * Nessun kernel eZ: i riferimenti si risolvono tramite un ReferenceResolver iniettato.
 *
 * Descrittore di attributo (array):
 *  identifier, type, name (nome italiano), required, options [['id','name']],
 *  classConstraints [identificatori di classe], min, max, maxLength, multiple, maxItems
 *
 * Tutto o niente: la riga restituisce i valori solo se NESSUN campo ha errori;
 * tutti gli errori della riga vengono segnalati, non solo il primo.
 */
class CsvRowValidator
{
    const DEFAULT_STRING_LENGTH = 255;

    const MULTI_SEPARATOR = '|';

    /** @var array identificatore => descrittore */
    private $attributes = [];

    /** @var ReferenceResolver */
    private $resolver;

    private $keyColumns = [];

    /** @var array indice di colonna => identificatore */
    private $columns = [];

    private $headerCount = 0;

    /** @var array chiave => numero di riga */
    private $seenKeys = [];

    public function __construct(array $attributes, ReferenceResolver $resolver)
    {
        foreach ($attributes as $attribute) {
            $this->attributes[$attribute['identifier']] = $attribute;
        }
        $this->resolver = $resolver;
    }

    public function setKeyColumns(array $keyColumns)
    {
        $this->keyColumns = array_values($keyColumns);
    }

    /**
     * @return array identificatore => tipo di dato (per ExistingRowMatcher)
     */
    public function types()
    {
        $types = [];
        foreach ($this->attributes as $id => $attribute) {
            $types[$id] = $attribute['type'];
        }

        return $types;
    }

    /**
     * Associa le colonne del file agli attributi. Riconosce sia l'identificatore
     * sia il nome italiano, senza distinzione di maiuscole e spazi.
     *
     * @param string[] $headers
     * @param CsvImportReport $report errori di file (riga 0)
     * @return bool false se ci sono errori che bloccano l'intero file
     */
    public function setHeaders(array $headers, CsvImportReport $report)
    {
        $errorsBefore = $report->errorCount();
        $this->columns = [];
        $this->seenKeys = [];
        $this->headerCount = count($headers);

        // solo gli attributi importabili: uno non supportato con lo stesso nome di uno supportato
        // (es. una tabella e un indirizzo web) non deve rendere ambigua la colonna importabile
        $byIdentifier = [];
        $byName = [];
        foreach ($this->attributes as $id => $attribute) {
            if (!ClassImportability::isImportable($attribute)) {
                continue;
            }
            $byIdentifier[CsvFileReader::normalizeHeader($id)] = $id;
            if (!empty($attribute['name'])) {
                $byName[CsvFileReader::normalizeHeader($attribute['name'])][$id] = true;
            }
        }
        // il nome tecnico è esatto e vince sul nome italiano; l'ambiguità resta solo tra nomi italiani uguali
        $lookup = [];
        foreach ($byName as $norm => $ids) {
            $lookup[$norm] = $ids;
        }
        foreach ($byIdentifier as $norm => $id) {
            $lookup[$norm] = [$id => true];
        }

        $mapped = [];
        foreach ($headers as $index => $header) {
            $label = trim($header);
            $norm = CsvFileReader::normalizeHeader($header);
            if ($norm === '') {
                $report->addWarning(0, '', 'column_unknown', ['colonna' => '(senza nome)']);
                continue;
            }
            if (in_array($norm, ['remoteid', 'remote_id', 'remote id'], true)) {
                $report->addError(0, $label, 'column_not_allowed', ['colonna' => $label]);
                continue;
            }
            // "Nome [identificatore]": conta solo l'identificatore (il nome si può anche modificare)
            if (preg_match('/\[([a-z0-9_]+)\]$/', $norm, $bracket)) {
                if (!isset($byIdentifier[$bracket[1]])) {
                    $report->addWarning(0, $label, 'column_unknown', ['colonna' => $label]);
                    continue;
                }
                $norm = $bracket[1];
            }
            if (!isset($lookup[$norm])) {
                $report->addWarning(0, $label, 'column_unknown', ['colonna' => $label]);
                continue;
            }
            $candidates = array_keys($lookup[$norm]);
            if (count($candidates) > 1) {
                $options = [];
                foreach ($candidates as $candidate) {
                    $name = !empty($this->attributes[$candidate]['name']) ? $this->attributes[$candidate]['name'] : $candidate;
                    $options[] = $name . ' [' . $candidate . ']';
                }
                $report->addError(0, $label, 'column_ambiguous', ['colonna' => $label, 'opzioni' => implode(', ', $options)]);
                continue;
            }
            $id = $candidates[0];
            if (isset($mapped[$id])) {
                $report->addError(0, $label, 'column_duplicate', ['colonna' => $label]);
                continue;
            }
            $mapped[$id] = true;
            $this->columns[$index] = $id;
        }

        $reported = [];
        foreach ($this->attributes as $id => $attribute) {
            if (!empty($attribute['required']) && !isset($mapped[$id])) {
                $report->addError(0, $attribute['name'], 'column_missing', ['colonna' => $attribute['name']]);
                $reported[$id] = true;
            }
        }
        foreach ($this->keyColumns as $id) {
            if (!isset($mapped[$id]) && !isset($reported[$id])) {
                $name = isset($this->attributes[$id]) ? $this->attributes[$id]['name'] : $id;
                $report->addError(0, $name, 'column_missing', ['colonna' => $name]);
            }
        }

        return $report->errorCount() === $errorsBefore;
    }

    /**
     * Intestazioni del modello: "Nome [identificatore]" (con * se obbligatorio). L'identificatore è unico e stabile:
     * distingue due campi con lo stesso nome e non cambia se cambia l'etichetta (o la lingua).
     *
     * @param array[] $attributes descrittori
     * @return array identificatore => intestazione
     */
    public static function headerLabels(array $attributes)
    {
        $labels = [];
        foreach ($attributes as $a) {
            if (!ClassImportability::isImportable($a)) {
                continue;
            }
            $name = $a['name'] !== '' ? $a['name'] : $a['identifier'];
            $labels[$a['identifier']] = $name . ' [' . $a['identifier'] . ']' . (!empty($a['required']) ? ' *' : '');
        }

        return $labels;
    }

    /**
     * Identificatori degli attributi associati a una colonna, nell'ordine delle colonne.
     *
     * @return string[]
     */
    public function mappedIdentifiers()
    {
        ksort($this->columns);

        return array_values($this->columns);
    }

    /**
     * @param int $rowNumber numero di riga come in Excel
     * @param string[] $cells
     * @param CsvImportReport $report
     * @return array{status:string,values:array,display:array} status: ok | error | blank
     */
    public function validate($rowNumber, array $cells, CsvImportReport $report)
    {
        if (self::isBlank($cells)) {
            return ['status' => 'blank', 'values' => [], 'display' => []];
        }

        $errorsBefore = $report->errorCount();
        $values = [];
        $display = [];

        if (count($cells) > $this->headerCount) {
            foreach (array_slice($cells, $this->headerCount) as $extra) {
                if (trim((string)$extra) !== '') {
                    $report->addError($rowNumber, '', 'row_too_many_cells', ['riga' => $rowNumber]);
                    break;
                }
            }
        }

        foreach ($this->columns as $index => $id) {
            $attribute = $this->attributes[$id];
            $raw = isset($cells[$index]) ? (string)$cells[$index] : '';
            $this->validateCell($rowNumber, $attribute, $raw, $report, $values, $display);
        }

        if ($report->errorCount() > $errorsBefore) {
            return ['status' => 'error', 'values' => [], 'display' => []];
        }

        if (!empty($this->keyColumns)) {
            $key = ExistingRowMatcher::keyOf($values, $this->keyColumns, $this->types());
            if (isset($this->seenKeys[$key])) {
                $report->addError($rowNumber, '', 'duplicate_row', ['riga' => $rowNumber, 'altra' => $this->seenKeys[$key]]);

                return ['status' => 'error', 'values' => [], 'display' => []];
            }
            $this->seenKeys[$key] = $rowNumber;
        }

        return ['status' => 'ok', 'values' => $values, 'display' => $display];
    }

    private function validateCell($row, array $attribute, $raw, CsvImportReport $report, array &$values, array &$display)
    {
        $id = $attribute['identifier'];
        $name = $attribute['name'] !== '' ? $attribute['name'] : $id;
        $type = $attribute['type'];
        $isEmpty = self::trimAll($raw) === '';

        if ($isEmpty) {
            if (!empty($attribute['required'])) {
                $report->addError($row, $name, 'required', ['riga' => $row, 'colonna' => $name]);
            }
            $values[$id] = self::emptyValue($type);
            $display[$id] = '';

            return;
        }

        $fail = function ($code, array $params = []) use ($report, $row, $name) {
            $report->addError($row, $name, $code, array_merge(['riga' => $row, 'colonna' => $name], $params));
        };

        switch ($type) {
            case 'ezboolean':
                $res = CsvValueNormalizer::boolean($raw);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['value'];
                $display[$id] = $res['value'] === '1' ? 'Sì' : 'No';
                break;

            case 'ezinteger':
            case 'ezfloat':
                $res = CsvValueNormalizer::number($raw, $type === 'ezinteger');
                if (!$res['ok']) {
                    // per un intero il suggerimento "12,5" non ha senso: si dice che serve un intero
                    $code = ($type === 'ezinteger' && $res['code'] === 'number_invalid') ? 'integer_required' : $res['code'];

                    return $fail($code, $res['params']);
                }
                $number = (float)$res['value'];
                if ($attribute['min'] !== null && $number < (float)$attribute['min']) {
                    return $fail('number_too_small', ['valore' => trim($raw), 'minimo' => self::fmt($attribute['min'])]);
                }
                if ($attribute['max'] !== null && $number > (float)$attribute['max']) {
                    return $fail('number_too_large', ['valore' => trim($raw), 'massimo' => self::fmt($attribute['max'])]);
                }
                $values[$id] = $res['value'];
                $display[$id] = str_replace('.', ',', $res['value']);
                break;

            case 'ezdate':
                $res = CsvValueNormalizer::date($raw);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['value'];
                $display[$id] = date('d/m/Y', $res['value']);
                break;

            case 'ezurl':
                $res = CsvValueNormalizer::url($raw);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['value'];
                $display[$id] = $res['value'];
                break;

            case 'ezstring':
            case 'eztext':
                $multiline = $type === 'eztext';
                $max = $multiline ? 0 : ((int)$attribute['maxLength'] > 0 ? (int)$attribute['maxLength'] : self::DEFAULT_STRING_LENGTH);
                $res = CsvValueNormalizer::text($raw, $max, $multiline);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['value'];
                $display[$id] = $res['value'];
                break;

            case 'ezselection':
                $res = $this->resolveSelection($raw, $attribute);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['ids'];
                $display[$id] = implode(', ', $res['names']);
                break;

            case 'ezxmltext':
                $res = RichTextChecker::check($raw, RichTextChecker::DEFAULT_MAX_LENGTH);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                if ($res['plain'] === '') {
                    // "<p></p>" e simili: nessun testo, come una cella vuota
                    if (!empty($attribute['required'])) {
                        return $fail('required');
                    }
                    $values[$id] = '';
                    $display[$id] = '';
                    break;
                }
                $values[$id] = ['html' => $res['html'], 'plain' => $res['plain']];
                $display[$id] = mb_strlen($res['plain'], 'UTF-8') > 80 ? mb_substr($res['plain'], 0, 80, 'UTF-8') . '…' : $res['plain'];
                break;

            case 'eztags':
                $res = $this->resolveTags($raw, $attribute);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['ids'];
                $display[$id] = implode(', ', $res['names']);
                break;

            case 'ezobjectrelation':
            case 'ezobjectrelationlist':
                $max = $type === 'ezobjectrelation' ? 1 : (int)$attribute['maxItems'];
                $res = $this->resolveRelations($raw, $attribute, $max);
                if (!$res['ok']) {
                    return $fail($res['code'], $res['params']);
                }
                $values[$id] = $res['ids'];
                $display[$id] = implode(', ', $res['names']);
                break;
        }
    }

    private function resolveSelection($raw, array $attribute)
    {
        $raw = self::trimAll($raw);
        $options = $attribute['options'];
        $allowed = implode(', ', array_map(function ($o) {
            return $o['name'];
        }, $options));
        $invalid = function ($value) use ($allowed) {
            return ['ok' => false, 'code' => 'selection_invalid', 'params' => ['valore' => $value, 'ammessi' => $allowed]];
        };

        $find = function ($token) use ($options) {
            $key = CsvValueNormalizer::compareKey($token);
            foreach ($options as $option) {
                if (CsvValueNormalizer::compareKey($option['name']) === $key) {
                    return $option;
                }
            }
            foreach ($options as $option) {
                if ((string)$option['id'] === trim($token)) {
                    return $option;
                }
            }

            return null;
        };

        $whole = $find($raw);
        if ($whole) {
            return ['ok' => true, 'ids' => [(string)$whole['id']], 'names' => [$whole['name']]];
        }
        if (strpos($raw, self::MULTI_SEPARATOR) === false) {
            return $invalid($raw);
        }
        if (empty($attribute['multiple'])) {
            return ['ok' => false, 'code' => 'selection_too_many', 'params' => []];
        }
        $ids = [];
        $names = [];
        foreach (explode(self::MULTI_SEPARATOR, $raw) as $token) {
            $token = self::trimAll($token);
            if ($token === '') {
                continue;
            }
            $option = $find($token);
            if (!$option) {
                return $invalid($token);
            }
            $ids[(string)$option['id']] = (string)$option['id'];
            $names[(string)$option['id']] = $option['name'];
        }

        return ['ok' => true, 'ids' => array_values($ids), 'names' => array_values($names)];
    }

    private function resolveRelations($raw, array $attribute, $maxItems)
    {
        $raw = self::trimAll($raw);
        $classes = (array)$attribute['classConstraints'];

        $notFound = function ($status, $value, $count) {
            if ($status === 'ambiguous') {
                return ['ok' => false, 'code' => 'relation_ambiguous', 'params' => ['valore' => $value, 'quanti' => $count]];
            }

            return ['ok' => false, 'code' => 'relation_none', 'params' => ['valore' => $value]];
        };

        // prima la cella intera: un nome può contenere virgole
        $whole = $this->resolver->relation($raw, $classes);
        if ($whole['status'] === 'ok') {
            $ids = [(int)$whole['id']];
            $names = [(string)$whole['name']];
        } elseif ($whole['status'] === 'ambiguous') {
            return $notFound('ambiguous', $raw, $whole['count']);
        } elseif (strpos($raw, self::MULTI_SEPARATOR) === false) {
            return $notFound('none', $raw, 0);
        } else {
            $ids = [];
            $names = [];
            foreach (explode(self::MULTI_SEPARATOR, $raw) as $token) {
                $token = self::trimAll($token);
                if ($token === '') {
                    continue;
                }
                $r = $this->resolver->relation($token, $classes);
                if ($r['status'] !== 'ok') {
                    return $notFound($r['status'], $token, $r['count']);
                }
                $ids[(int)$r['id']] = (int)$r['id'];
                $names[(int)$r['id']] = (string)$r['name'];
            }
            $ids = array_values($ids);
            $names = array_values($names);
        }

        if ($maxItems > 0 && count($ids) > $maxItems) {
            return ['ok' => false, 'code' => 'relation_too_many', 'params' => ['massimo' => $maxItems]];
        }

        return ['ok' => true, 'ids' => $ids, 'names' => $names];
    }

    /**
     * Come per le relazioni: prima la cella intera (un nome può contenere "|"), poi i valori separati da "|".
     */
    private function resolveTags($raw, array $attribute)
    {
        $raw = self::trimAll($raw);
        $root = isset($attribute['rootTagId']) ? (int)$attribute['rootTagId'] : 0;
        $hideRoot = !empty($attribute['hideRoot']);
        $max = (int)$attribute['maxItems'];

        $problem = function (array $r, $value) {
            if ($r['status'] === 'ambiguous') {
                $paths = array_slice($r['candidates'], 0, 5);

                return ['ok' => false, 'code' => 'tag_ambiguous', 'params' => [
                    'valore' => $value, 'quanti' => $r['count'], 'percorsi' => implode(', ', $paths), 'esempio' => $paths[0],
                ]];
            }

            return ['ok' => false, 'code' => 'tag_none', 'params' => ['valore' => $value]];
        };

        $whole = $this->resolver->tag($raw, $root, $hideRoot);
        if ($whole['status'] === 'ok') {
            $ids = [(int)$whole['id']];
            $names = [(string)$whole['name']];
        } elseif ($whole['status'] === 'ambiguous') {
            return $problem($whole, $raw);
        } elseif (strpos($raw, self::MULTI_SEPARATOR) === false) {
            return $problem($whole, $raw);
        } else {
            $ids = [];
            $names = [];
            foreach (explode(self::MULTI_SEPARATOR, $raw) as $token) {
                $token = self::trimAll($token);
                if ($token === '') {
                    continue;
                }
                $r = $this->resolver->tag($token, $root, $hideRoot);
                if ($r['status'] !== 'ok') {
                    return $problem($r, $token);
                }
                $ids[(int)$r['id']] = (int)$r['id'];
                $names[(int)$r['id']] = (string)$r['name'];
            }
            $ids = array_values($ids);
            $names = array_values($names);
        }

        if ($max > 0 && count($ids) > $max) {
            return ['ok' => false, 'code' => 'tag_too_many', 'params' => ['massimo' => $max]];
        }

        return ['ok' => true, 'ids' => $ids, 'names' => $names];
    }

    private static function emptyValue($type)
    {
        switch ($type) {
            case 'ezdate':
                return null;
            case 'ezselection':
            case 'eztags':
            case 'ezobjectrelation':
            case 'ezobjectrelationlist':
                return [];
            default:
                return '';
        }
    }

    private static function isBlank(array $cells)
    {
        foreach ($cells as $cell) {
            if (self::trimAll((string)$cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function trimAll($value)
    {
        return preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string)$value);
    }

    private static function fmt($number)
    {
        return rtrim(rtrim(sprintf('%.9F', (float)$number), '0'), '.');
    }
}
