<?php

/**
 * Il controllo completo di un file CSV già estratto e decodificato, senza scrivere nulla.
 * Usato sia dalla vista "Controlla" sia dalla rivalidazione dell'handler (D6):
 * un solo percorso di codice, così quello che si controlla è quello che si importa.
 *
 * Logica pura: il resolver e i figli esistenti sono iniettati.
 */
class SafeImportPipeline
{
    const PREVIEW_ROWS = 5;

    /**
     * @param string $csvBytes contenuto grezzo del CSV
     * @param array[] $descriptors descrittori degli attributi della classe
     * @param string[] $keyColumns colonne della chiave (D8)
     * @param ReferenceResolver $resolver
     * @param array $existingChildren figli esistenti (vedi ExistingRowMatcher), già letti dal chiamante
     * @param array $limits ['MaxRows'=>int]
     * @return array
     *   fatal: ?array{code,params}  errore di file: nessuna riga analizzata
     *   report: CsvImportReport
     *   text: string                CSV decodificato (senza BOM): su questo si calcola l'hash
     *   headers: string[], originalRows: array
     *   rows: array                 righe da creare: ['row','values','display']
     *   counts: ['new','identical','errors','rows','warnings']
     *   preview: ['headers'=>string[], 'rows'=>array[]]
     */
    public static function run($csvBytes, array $descriptors, array $keyColumns, ReferenceResolver $resolver, array $existingChildren, array $limits, $preload = null)
    {
        $report = new CsvImportReport();
        $result = [
            'fatal' => null,
            'report' => $report,
            'text' => '',
            'headers' => [],
            'originalRows' => [],
            'rows' => [],
            'counts' => ['new' => 0, 'identical' => 0, 'errors' => 0, 'rows' => 0, 'warnings' => 0],
            'preview' => ['headers' => [], 'rows' => []],
        ];

        $encoding = ImportGuard::checkEncoding($csvBytes);
        if (!$encoding['ok']) {
            return self::fatal($result, $encoding);
        }
        $result['text'] = $encoding['text'];

        $delimiter = ImportGuard::checkDelimiter(ImportGuard::firstLine($encoding['text']));
        if (!$delimiter['ok']) {
            return self::fatal($result, $delimiter);
        }

        $parsed = CsvFileReader::parse($encoding['text']);
        if (!$parsed['ok']) {
            return self::fatal($result, $parsed);
        }
        $result['headers'] = $parsed['headers'];
        $result['originalRows'] = $parsed['rows'];

        $rowCount = ImportGuard::checkRowCount(count($parsed['rows']), (int)$limits['MaxRows']);
        if (!$rowCount['ok']) {
            return self::fatal($result, $rowCount);
        }

        $validator = new CsvRowValidator($descriptors, $resolver);
        $validator->setKeyColumns($keyColumns);
        if (!$validator->setHeaders($parsed['headers'], $report)) {
            // colonne sbagliate: le righe non si possono interpretare
            $result['counts']['warnings'] = $report->warningCount();

            return $result;
        }

        $types = $validator->types();
        $index = ExistingRowMatcher::index($existingChildren, $keyColumns, $types);

        $names = [];
        foreach ($descriptors as $descriptor) {
            $names[$descriptor['identifier']] = $descriptor['name'] !== '' ? $descriptor['name'] : $descriptor['identifier'];
        }
        $previewColumns = $validator->mappedIdentifiers();

        // prima passata: validazione di tutte le righe
        $validated = [];
        foreach ($parsed['rows'] as $number => $cells) {
            $res = $validator->validate($number, $cells, $report);
            if ($res['status'] === 'blank') {
                continue;
            }
            $result['counts']['rows']++;
            if ($res['status'] === 'ok') {
                $validated[$number] = $res;
            }
        }

        // i valori completi dei figli esistenti servono solo per quelli con la stessa chiave di una riga:
        // si chiedono tutti insieme (poche query) invece di caricare un oggetto alla volta
        if (is_callable($preload) && !empty($validated)) {
            $candidateIds = [];
            foreach ($validated as $res) {
                $key = ExistingRowMatcher::keyOf($res['values'], $keyColumns, $types);
                if (isset($index[$key])) {
                    foreach ($index[$key] as $child) {
                        $candidateIds[(int)$child['id']] = (int)$child['id'];
                    }
                }
            }
            if (!empty($candidateIds)) {
                // solo le colonne che hanno almeno un valore nel file: una colonna vuota ovunque non si scrive
                // e non si confronta, quindi non serve leggerla (tag e testi costerebbero un oggetto per figlio)
                $usedColumns = [];
                foreach ($validated as $res) {
                    foreach ($res['values'] as $identifier => $value) {
                        if ($value !== '' && $value !== null && $value !== []) {
                            $usedColumns[$identifier] = $identifier;
                        }
                    }
                }
                call_user_func($preload, array_values($candidateIds), array_values($usedColumns));
            }
        }

        // seconda passata: confronto con l'esistente
        foreach ($validated as $number => $res) {
            $match = ExistingRowMatcher::classifyIndexed($res['values'], $index, $keyColumns, $types);
            if ($match['status'] === 'conflict') {
                $report->addError($number, '', 'already_exists_different', ['riga' => $number]);
            } elseif ($match['status'] === 'identical') {
                $result['counts']['identical']++;
            } else {
                $result['counts']['new']++;
                $result['rows'][] = ['row' => $number, 'values' => $res['values'], 'display' => $res['display']];
            }
        }

        if ($report->errorCount() === 0 && $result['counts']['rows'] === 0) {
            return self::fatal($result, ['code' => 'file_empty', 'params' => []]);
        }

        $result['counts']['errors'] = count($report->errorRows());
        $result['counts']['warnings'] = $report->warningCount();

        if (!$report->hasErrors()) {
            $result['preview']['headers'] = array_map(function ($id) use ($names) {
                return $names[$id];
            }, $previewColumns);
            foreach (array_slice($result['rows'], 0, self::PREVIEW_ROWS) as $row) {
                $line = [];
                foreach ($previewColumns as $id) {
                    $line[] = isset($row['display'][$id]) ? $row['display'][$id] : '';
                }
                $result['preview']['rows'][] = ['row' => $row['row'], 'cells' => $line];
            }
        }

        return $result;
    }

    private static function fatal(array $result, array $failure)
    {
        $result['fatal'] = ['code' => $failure['code'], 'params' => isset($failure['params']) ? $failure['params'] : []];
        $result['report']->addError(0, '', $failure['code'], $result['fatal']['params']);

        return $result;
    }
}
