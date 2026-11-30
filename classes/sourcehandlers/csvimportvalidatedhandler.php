<?php

/**
 * Handler della coda del flusso sicuro (sqliimport).
 *
 * - rivalida TUTTO il file prima di scrivere (D6): se cambia l'esito (ufficio cancellato, permesso
 *   revocato, nuovo conflitto) non scrive nulla;
 * - scrive con i permessi dell'utente che ha caricato, non con l'utente robot (D5);
 * - al primo errore di scrittura si ferma (R2) e annota l'esito reale: la factory segna comunque
 *   l'item come completato, quindi l'esito vero sta nel risultato salvato (SafeImportState);
 * - dopo ogni contenuto rilegge quanto salvato e lo confronta col valore controllato (R9).
 */
class CSVImportValidatedHandler extends SQLIImportAbstractHandler implements ISQLIImportHandler
{
    private $validationId;

    private $rows = [];

    private $position = 0;

    /** @var array risultato salvato in SafeImportStore */
    private $result;

    /** @var eZUser|null */
    private $requester;

    /** @var eZUser */
    private $robot;

    private $classIdentifier;

    private $nodeId;

    private $language;

    /** @var array[] descrittori per identificatore */
    private $descriptors = [];

    private $notes = '';

    private $startedAt;

    public function __construct(SQLIImportHandlerOptions $options = null)
    {
        parent::__construct($options);
        $this->options = $options;
        $this->language = eZContentObject::defaultLanguage();
        $this->result = [
            'expected' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'aborted' => false,
            'abort_code' => null, 'abort_params' => [], 'created_ids' => [], 'finished_at' => null,
        ];
    }

    public function initialize()
    {
        $this->startedAt = microtime(true);
        $this->robot = eZUser::currentUser();
        $this->validationId = (string)$this->options->attribute('validation_id');
        if (ImportGuard::isValidValidationId($this->validationId)) {
            // subito, prima della rivalidazione (può durare minuti): senza battito lo stato "in esecuzione" si
            // misura da quando è stato richiesto e un import partito in ritardo verrebbe scambiato per fermo
            SafeImportStore::heartbeat($this->validationId);
        }

        try {
            $config = SafeImportConfig::fromIni();
            $record = ImportGuard::isValidValidationId($this->validationId) ? SafeImportStore::loadRecord($this->validationId) : null;
            $csv = $record ? SafeImportStore::loadCsv($this->validationId) : null;
            if (!$record || $csv === null || !hash_equals((string)$record['hash'], hash('sha256', $csv))) {
                return $this->abort('validation_not_found');
            }

            $requester = eZUser::fetch((int)$record['user_id']);
            if (!$requester instanceof eZUser || !$requester->isEnabled()) {
                return $this->abort('permission_revoked');
            }
            $this->requester = $requester;
            $this->nodeId = (int)$record['node_id'];
            $this->classIdentifier = (string)$record['class'];

            $this->actAsRequester();
            $access = SafeImportAccess::authorize($this->nodeId, $this->classIdentifier);
            if (!$access['ok']) {
                return $this->abort($access['code'] === 'forbidden' ? 'permission_revoked' : $access['code']);
            }
            foreach ($access['descriptors'] as $descriptor) {
                $this->descriptors[$descriptor['identifier']] = $descriptor;
            }

            $existing = EzImportClass::existingChildrenForKeys($this->nodeId, $this->classIdentifier, $access['descriptors'], $access['keyColumns']);
            $check = SafeImportPipeline::run($csv, $access['descriptors'], $access['keyColumns'], new EzReferenceResolver(), $existing, $config, EzImportClass::lastPreload());
            if ($check['fatal'] || $check['report']->hasErrors()) {
                // il motivo preciso (che può contenere il valore di una cella, dato personale) NON va nel risultato:
                // lo legge chiunque abbia accesso a quella pagina. Resta solo il codice, nel log.
                $first = $check['report']->rows();
                SafeImportLog::event('revalidation_failed', ['validation' => substr($this->validationId, 0, 8), 'errors' => (int)$check['counts']['errors'], 'fatal' => $check['fatal'] ? (string)$check['fatal']['code'] : null, 'first' => !empty($first) && isset($first[0]['code']) ? (string)$first[0]['code'] : null]);

                return $this->abort('data_changed', ['motivo' => 'i dati del file non risultano più validi']);
            }

            $this->rows = $check['rows'];
            $this->result['expected'] = count($this->rows);
            $this->result['skipped'] = (int)$check['counts']['identical'];
            $this->saveResult();
            SafeImportLog::event('import_start', ['validation' => substr($this->validationId, 0, 8), 'node' => $this->nodeId, 'class' => $this->classIdentifier, 'actor' => (int)$requester->attribute('contentobject_id'), 'expected' => count($this->rows), 'skipped' => (int)$check['counts']['identical'], 'revalidation_ms' => (int)round((microtime(true) - $this->startedAt) * 1000)]);
        } catch (Throwable $e) {
            SafeImportLog::error('exception', ['where' => 'initialize', 'validation' => substr($this->validationId, 0, 8)] + SafeImportLog::exceptionContext($e));
            $this->abort('unexpected');
        } finally {
            $this->actAsRobot();
        }
    }

    public function getProcessLength()
    {
        return count($this->rows);
    }

    public function getNextRow()
    {
        if ($this->result['aborted'] || !isset($this->rows[$this->position])) {
            return false;
        }

        return $this->rows[$this->position++];
    }

    public function process($row)
    {
        if ($this->result['aborted']) {
            return;
        }

        try {
            $this->actAsRequester();
            $objectId = $this->createContent($row['values']);
            $this->result['created']++;
            $this->result['created_ids'][] = $objectId;
            $this->saveResult();
            if ($this->result['created'] % 250 === 0) {
                SafeImportLog::event('import_progress', ['validation' => substr($this->validationId, 0, 8), 'created' => (int)$this->result['created'], 'expected' => (int)$this->result['expected'], 'seconds' => (int)round(microtime(true) - $this->startedAt), 'mem_mb' => round(memory_get_usage(true) / 1048576, 1), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);
            }
            $this->verify($objectId, $row['values']);
        } catch (Throwable $e) {
            SafeImportLog::error('row_failed', ['validation' => substr($this->validationId, 0, 8), 'row' => (int)$row['row']] + SafeImportLog::exceptionContext($e));
            $this->result['failed']++;
            $this->abort('unexpected');
        } finally {
            $this->actAsRobot();
            // non accumulare in memoria migliaia di oggetti creati: un import da 2000 righe arrivava a 290 MB
            eZContentObject::clearCache();
            if (function_exists('gc_collect_cycles') && $this->result['created'] % 50 === 0) {
                gc_collect_cycles();
            }
        }
    }

    public function cleanup()
    {
        $this->actAsRobot();
        if ($this->validationId !== '' && ImportGuard::isValidValidationId($this->validationId)) {
            $this->result['finished_at'] = time();
            $this->saveResult();
            SafeImportStore::deleteCsv($this->validationId); // dati personali: mai più del necessario
            // a ogni importazione (cioè a ogni esecuzione del cron di sqliimport che ne trova una) si ripulisce anche lo
            // stato scaduto di altri controlli abbandonati: nessun cron aggiuntivo
            try {
                SafeImportStore::purgeExpired(SafeImportConfig::fromIni());
            } catch (Throwable $e) {
                SafeImportLog::error('exception', ['where' => 'cleanup_purge'] + SafeImportLog::exceptionContext($e));
            }
            SafeImportLog::event('import_end', [
                'validation' => substr($this->validationId, 0, 8),
                'class' => $this->classIdentifier,
                'created' => (int)$this->result['created'],
                'skipped' => (int)$this->result['skipped'],
                'failed' => (int)$this->result['failed'],
                'aborted' => $this->result['aborted'] ? 1 : 0,
                'abort_code' => $this->result['abort_code'],
                'seconds' => $this->startedAt ? (int)round(microtime(true) - $this->startedAt) : null,
                'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            ]);
            // altri import confermati mentre questo girava: non partirebbero fino al prossimo cron
            if (SafeImportQueue::pendingCount() > 0) {
                SafeImportQueue::launch(6);
            }
        }
    }

    public function getHandlerName()
    {
        return $this->options->attribute('name');
    }

    public function getHandlerIdentifier()
    {
        return 'csvimportvalidatedhandler';
    }

    public function getProgressionNotes()
    {
        return $this->notes;
    }

    private function createContent(array $values)
    {
        $content = SQLIContent::create(new SQLIContentOptions([
            'class_identifier' => $this->classIdentifier,
            'language' => $this->language,
        ]));
        if (!isset($content->fields[$this->language])) {
            $content->addTranslation($this->language);
        }

        foreach ($values as $identifier => $value) {
            $formatted = $this->format($identifier, $value);
            if ($formatted !== null) {
                $content->fields[$this->language]->{$identifier} = $formatted;
            }
        }

        $content->addLocation(SQLILocation::fromNodeID($this->nodeId));
        SQLIContentPublisher::getInstance()->publish($content);

        return (int)$content->getRawContentObject()->attribute('id');
    }

    /**
     * Forma in cui eZ si aspetta il valore (fromString di ogni datatype). Vuoto = campo non impostato.
     */
    private function format($identifier, $value)
    {
        if ($value === '' || $value === null || $value === []) {
            return null;
        }
        $descriptor = $this->descriptors[$identifier];
        switch ($descriptor['type']) {
            case 'ezselection':
                $names = [];
                foreach ($descriptor['options'] as $option) {
                    if (in_array((string)$option['id'], array_map('strval', $value), true)) {
                        $names[] = $option['name'];
                    }
                }

                return implode('|', $names);
            case 'ezxmltext':
                // lo stesso convertitore HTML -> XML di eZ che usava già l'importatore vecchio, ma su HTML già controllato
                return SQLIContentUtils::getRichContent($value['html']);
            case 'eztags':
                return $this->formatTags($value);
            case 'ezobjectrelation':
                return (string)reset($value);
            case 'ezobjectrelationlist':
                return implode('-', $value);
            default:
                return $value; // numeri e testi come stringa, date come timestamp
        }
    }

    /**
     * Formato di eZTagsType::fromString: id|#...|#parola|#...|#padre|#...|#lingua|#... (tutti i tag, un gruppo per tipo).
     */
    private function formatTags(array $ids)
    {
        $keywords = [];
        $parents = [];
        $locales = [];
        foreach ($ids as $id) {
            $tag = eZTagsObject::fetch((int)$id);
            if (!$tag instanceof eZTagsObject) {
                throw new RuntimeException('Tag ' . $id . ' non trovato');
            }
            $locale = $this->language;
            $keyword = $tag->getKeyword($locale);
            if ($keyword === false || $keyword === '') {
                $locale = $tag->attribute('current_language');
                $keyword = $tag->getKeyword($locale);
            }
            $keywords[] = $keyword;
            $parents[] = (int)$tag->attribute('parent_id');
            $locales[] = $locale;
        }

        return implode('|#', array_merge($ids, $keywords, $parents, $locales));
    }

    /**
     * Rilegge il contenuto salvato e lo confronta con ciò che era stato controllato.
     * Qualunque differenza: il contenuto va nel cestino e l'import si ferma.
     */
    private function verify($objectId, array $expected)
    {
        $object = eZContentObject::fetch($objectId);
        $problem = null;
        if (!$object instanceof eZContentObject || (int)$object->attribute('status') !== eZContentObject::STATUS_PUBLISHED) {
            $problem = 'il contenuto non risulta pubblicato';
        } else {
            $dataMap = $object->attribute('data_map');
            foreach ($expected as $identifier => $value) {
                if ($value === '' || $value === null || $value === []) {
                    continue; // cella vuota: non si scrive nulla e eZ applica il suo predefinito, non c'è niente da confrontare
                }
                $type = $this->descriptors[$identifier]['type'];
                $actual = isset($dataMap[$identifier]) ? EzImportClass::value($type, $dataMap[$identifier]) : null;
                if (ExistingRowMatcher::canonical($type, $actual) !== ExistingRowMatcher::canonical($type, $value)) {
                    $problem = 'il campo ' . $identifier . ' è stato salvato diversamente da come era stato controllato';
                    break;
                }
            }
        }
        if ($problem === null) {
            SafeImportStore::heartbeat($this->validationId);

            return;
        }

        SafeImportLog::error('verify_failed', ['validation' => substr($this->validationId, 0, 8), 'object' => (int)$objectId, 'why' => $problem]);
        $outcome = $object instanceof eZContentObject ? SafeImportRemover::trash($objectId) : 'missing';
        if (ImportUndo::isGoneAfterTrash($outcome)) {
            $this->result['created_ids'] = array_values(array_diff($this->result['created_ids'], [$objectId]));
            $this->result['created']--;
        } else {
            // non si è potuto cestinare (es. permesso `remove` negato): resta pubblicato e resta tra i creati,
            // così il conteggio è onesto e l'annullamento lo vede
            SafeImportLog::error('verify_failed_not_removed', ['validation' => substr($this->validationId, 0, 8), 'object' => (int)$objectId, 'outcome' => $outcome]);
        }
        $this->result['failed']++;
        $this->abort('unexpected');
    }

    private function abort($code, array $params = [])
    {
        $this->result['aborted'] = true;
        $this->result['abort_code'] = $code;
        $this->result['abort_params'] = $params;
        $this->rows = [];
        $this->notes = CsvImportMessages::text($code, $params);
        $this->saveResult();
        SafeImportLog::error('import_abort', ['validation' => substr($this->validationId, 0, 8), 'code' => $code]);
    }

    private function saveResult()
    {
        if (ImportGuard::isValidValidationId($this->validationId)) {
            SafeImportStore::saveResult($this->validationId, $this->result);
            SafeImportStore::heartbeat($this->validationId);
        }
    }

    private function actAsRequester()
    {
        if ($this->requester instanceof eZUser) {
            eZUser::setCurrentlyLoggedInUser($this->requester, $this->requester->attribute('contentobject_id'));
        }
    }

    private function actAsRobot()
    {
        if ($this->robot instanceof eZUser) {
            eZUser::setCurrentlyLoggedInUser($this->robot, $this->robot->attribute('contentobject_id'));
        }
    }
}
