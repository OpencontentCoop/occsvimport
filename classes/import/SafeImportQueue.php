<?php

/**
 * Coda del flusso sicuro: crea il record di sqliimport_item (con blocco contro gli import doppi, D12),
 * elenca gli import di una pagina, avvia l'esecuzione in background (C7).
 */
class SafeImportQueue
{
    const HANDLER = 'csvimportvalidatedhandler';

    /**
     * Accoda l'import. Dentro una transazione e con un lock di PostgreSQL per pagina e classe:
     * il secondo clic (o un secondo utente) trova l'import già in coda e viene rifiutato.
     *
     * @param array $record metadati di validazione
     * @param int $userId
     * @param array $config
     * @return array ok, code, params, item (SQLIImportItem)
     */
    public static function enqueue(array $record, $userId, array $config)
    {
        self::recoverStale($config);

        $db = eZDB::instance();
        $db->begin();

        $lockKey = 'csvimport:' . (int)$record['node_id'] . ':' . $record['class'];
        $rows = $db->arrayQuery("SELECT pg_try_advisory_xact_lock(hashtext('" . $db->escapeString($lockKey) . "')) AS locked");
        $locked = !empty($rows) && in_array($rows[0]['locked'], ['t', true, 1, '1'], true);
        if (!$locked) {
            $db->rollback();

            return ['ok' => false, 'code' => 'import_running_now', 'params' => [], 'item' => null];
        }

        // il record riletto DENTRO il blocco: la richiesta può essere rimasta ferma mentre un'altra confermava
        // (e l'import è anche già finito), quindi non basta il controllo fatto prima dalla vista
        $fresh = SafeImportStore::loadRecord($record['id']);
        $conflict = ImportGuard::confirmedConflict($fresh);
        if ($conflict !== null) {
            $db->rollback();

            return ['ok' => false, 'code' => $conflict['code'], 'params' => $conflict['params'], 'item' => null];
        }

        foreach (self::itemsFor($record['node_id'], $record['class'], $config, 50) as $existing) {
            if ($existing['state']['blocking']) {
                $db->rollback();

                return ['ok' => false, 'code' => $existing['state']['state'] === 'undoing' ? 'undo_running' : 'import_running', 'params' => ['codice' => $existing['item']->attribute('id')], 'item' => null];
            }
        }

        $item = new SQLIImportItem([
            'handler' => self::HANDLER,
            'user_id' => (int)$userId,
        ]);
        $item->setAttribute('options', new SQLIImportHandlerOptions([
            'validation_id' => $record['id'],
            'node_id' => (int)$record['node_id'],
            'class_identifier' => $record['class'],
            'name' => 'Caricamento massivo ' . $record['class'],
        ]));
        $item->store();

        $record['confirmed_at'] = time();
        $record['import_id'] = (int)$item->attribute('id');
        SafeImportStore::saveRecord($record['id'], $record);

        $db->commit();

        return ['ok' => true, 'code' => null, 'params' => [], 'item' => $item];
    }

    /**
     * C'è un annullamento attivo su questa pagina e classe? Se sì, Controlla non deve partire: confronterebbe il file
     * con contenuti che stanno finendo nel cestino.
     *
     * @return int|null codice IMP dell'annullamento in corso
     */
    public static function undoInProgress($nodeId, $classIdentifier, array $config)
    {
        foreach (self::itemsFor($nodeId, $classIdentifier, $config, 50) as $existing) {
            if ($existing['state']['state'] === 'undoing' && $existing['state']['blocking']) {
                return (int)$existing['item']->attribute('id');
            }
        }

        return null;
    }

    /**
     * Ci sono import nostri in attesa? (confermati mentre un altro girava: l'esecutore carica la lista all'avvio e
     * non li vede). Chiamata a fine import: se ce n'è, riparte l'esecutore dopo qualche secondo.
     *
     * @return int quanti in attesa
     */
    public static function pendingCount()
    {
        $pending = eZPersistentObject::fetchObjectList(SQLIImportItem::definition(), null, ['status' => SQLIImportItem::STATUS_PENDING, 'handler' => self::HANDLER], null, null, true);

        return count((array)$pending);
    }

    /**
     * Import "morti": il processo è stato ucciso (riavvio del container, memoria, timeout) e l'item è rimasto
     * RUNNING per sempre, tenendo bloccato anche il token globale di sqliimport (nessun altro import parte più).
     * Un nostro item RUNNING senza battito da StaleRunningMinutes viene segnato come interrotto; se poi non
     * resta nessun item in corso, il token si libera. Il lavoro già fatto non si perde: è ripetibile per chiave.
     *
     * @return int item recuperati
     */
    public static function recoverStale(array $config)
    {
        $recovered = 0;
        $running = eZPersistentObject::fetchObjectList(SQLIImportItem::definition(), null, ['status' => SQLIImportItem::STATUS_RUNNING], null, null, true);
        foreach ((array)$running as $item) {
            if ($item->attribute('handler') !== self::HANDLER) {
                continue;
            }
            $vid = (string)$item->attribute('options')->attribute('validation_id');
            $state = self::describe($item, $vid, $config);
            if ($state['state'] === 'interrupted') {
                $item->setAttribute('status', SQLIImportItem::STATUS_INTERRUPTED);
                $item->store();
                if (ImportGuard::isValidValidationId($vid)) {
                    $result = SafeImportStore::loadResult($vid);
                    if (is_array($result) && empty($result['finished_at'])) {
                        $result['finished_at'] = time();
                        SafeImportStore::saveResult($vid, $result);
                    }
                    SafeImportStore::deleteCsv($vid); // dati personali: non servono più a un import morto
                }
                SafeImportLog::error('stale_recovered', ['import' => (int)$item->attribute('id')]);
                $recovered++;
            }
        }
        if ($recovered > 0) {
            $stillRunning = eZPersistentObject::fetchObjectList(SQLIImportItem::definition(), null, ['status' => SQLIImportItem::STATUS_RUNNING], null, null, true);
            if (empty($stillRunning)) {
                SQLIImportToken::cleanAll();
                SafeImportLog::event('token_released', ['recovered' => $recovered]);
            }
        }

        return $recovered;
    }

    /**
     * Gli import di una pagina e classe, dal più recente, con l'esito da mostrare.
     *
     * @return array lista di ['item'=>SQLIImportItem,'state'=>array,'validation_id'=>string]
     */
    public static function itemsFor($nodeId, $classIdentifier, array $config, $limit = 10)
    {
        self::recoverStale($config);
        $items = eZPersistentObject::fetchObjectList(
            SQLIImportItem::definition(),
            null,
            ['handler' => self::HANDLER],
            ['id' => 'desc'],
            ['offset' => 0, 'limit' => 50],
            true
        );
        $running = SQLIImportToken::importIsRunning();
        $list = [];
        foreach ((array)$items as $item) {
            $options = $item->attribute('options');
            if ((int)$options->attribute('node_id') !== (int)$nodeId || $options->attribute('class_identifier') !== $classIdentifier) {
                continue;
            }
            $vid = (string)$options->attribute('validation_id');
            $list[] = ['item' => $item, 'validation_id' => $vid, 'state' => self::describe($item, $vid, $config, $running)];
            if (count($list) >= $limit) {
                break;
            }
        }

        return $list;
    }

    public static function describe(SQLIImportItem $item, $validationId, array $config, $otherRunning = false)
    {
        $valid = ImportGuard::isValidValidationId($validationId);

        return SafeImportState::derive([
            'item_status' => (int)$item->attribute('status'),
            'code' => (int)$item->attribute('id'),
            'requested_time' => (int)$item->attribute('requested_time'),
            'now' => time(),
            'result' => $valid ? SafeImportStore::loadResult($validationId) : null,
            'heartbeat' => $valid ? SafeImportStore::loadHeartbeat($validationId) : null,
            'other_running' => $otherRunning,
        ], $config);
    }

    /**
     * Il comando che lancia l'esecutore in background. Si scarta solo lo standard output: lo standard error resta
     * quello del processo che lo lancia (il container), perché è dove l'esecutore scrive il registro
     * (import_start, import_end, errori di riga) che il monitoraggio raccoglie.
     *
     * @param string $siteAccess
     * @param int $delaySeconds con ritardo serve a ripartire DOPO che l'esecutore in corso ha finito e liberato il blocco globale
     * @return string
     */
    public static function launchCommand($siteAccess, $delaySeconds = 0)
    {
        $run = 'php runcronjobs.php -q -s' . escapeshellarg($siteAccess) . ' sqliimport_run';

        return $delaySeconds > 0
            ? '(sleep ' . (int)$delaySeconds . '; ' . $run . ') > /dev/null &'
            : $run . ' > /dev/null &';
    }

    /**
     * Lancia sqliimport_run in background, come fa già l'assistente migrazione
     * (OCMigrationSpreadsheet). Se non parte, resta il cron: il widget lo dice dopo QueueAlertMinutes.
     *
     * @return bool true se il comando è stato lanciato (non garantisce che l'import parta)
     */
    public static function launch($delaySeconds = 0)
    {
        try {
            if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
                return false;
            }
            $access = eZSiteAccess::current();
            $siteAccess = is_array($access) && !empty($access['name']) ? $access['name'] : null;
            if ($siteAccess === null) {
                return false;
            }
            exec(self::launchCommand($siteAccess, $delaySeconds));
            SafeImportLog::event('launch', ['site_access' => $siteAccess, 'delay' => (int)$delaySeconds]);

            return true;
        } catch (Throwable $e) {
            SafeImportLog::error('launch_failed', SafeImportLog::exceptionContext($e));

            return false;
        }
    }
}
