<?php

/**
 * "Che esito mostro al redattore?" Logica pura (nessun kernel).
 *
 * Perché non basta lo stato dell'item di sqliimport: la factory segna COMPLETED
 * anche quando una riga è fallita, e lascia RUNNING per sempre un import il cui
 * processo è morto. L'esito reale si ricava da stato item + risultato scritto dall'handler
 * + battito (heartbeat).
 */
class SafeImportState
{
    const ITEM_PENDING = 0;

    const ITEM_RUNNING = 1;

    const ITEM_FAILED = 2;

    const ITEM_COMPLETED = 3;

    const ITEM_CANCELED = 4;

    const ITEM_INTERRUPTED = 5;

    /**
     * @param array $in item_status, code (numero IMP), requested_time, now, result (array|null),
     *                  heartbeat (int|null), other_running (bool)
     * @param array $config QueueAlertMinutes, StaleRunningMinutes, UndoRetentionHours
     * @return array state, message, delayed, blocking, created, undo_available, undo_expired
     */
    public static function derive(array $in, array $config)
    {
        $code = $in['code'];
        $now = (int)$in['now'];
        $result = is_array($in['result']) ? $in['result'] : null;
        $created = $result ? (int)$result['created'] : 0;
        $skipped = $result ? (int)$result['skipped'] : 0;
        $expected = $result ? (int)$result['expected'] : 0;

        $out = ['state' => 'queued', 'message' => '', 'delayed' => false, 'blocking' => false, 'created' => $created,
            'undo_available' => false, 'undo_expired' => false];

        $interrupted = function () use (&$out, $code, $created, $expected) {
            $out['state'] = 'interrupted';
            $out['blocking'] = false;
            $out['message'] = CsvImportMessages::text('interrupted', ['creati' => $created, 'totale' => $expected, 'codice' => $code]);
        };

        switch ((int)$in['item_status']) {
            case self::ITEM_PENDING:
                $out['blocking'] = true;
                $waited = (int)floor(($now - (int)$in['requested_time']) / 60);
                if ($waited > (int)$config['QueueAlertMinutes']) {
                    $out['delayed'] = true;
                    $out['message'] = CsvImportMessages::text('queue_delayed', ['minuti' => $waited, 'codice' => $code]);
                } elseif (!empty($in['other_running'])) {
                    $out['message'] = CsvImportMessages::text('queue_waiting_other', ['codice' => $code]);
                } else {
                    $out['message'] = CsvImportMessages::text('queue_waiting_cron', ['codice' => $code]);
                }

                return $out;

            case self::ITEM_RUNNING:
                $last = !empty($in['heartbeat']) ? (int)$in['heartbeat'] : (int)$in['requested_time'];
                if (($now - $last) > (int)$config['StaleRunningMinutes'] * 60) {
                    $interrupted();

                    return self::undo($out, $result, $config, $now);
                }
                $out['state'] = 'running';
                $out['blocking'] = true;
                $out['message'] = CsvImportMessages::text('running', ['fatti' => $created + $skipped, 'totale' => $expected, 'codice' => $code]);

                return $out;

            case self::ITEM_FAILED:
            case self::ITEM_CANCELED:
            case self::ITEM_INTERRUPTED:
                if ($created > 0) {
                    $interrupted();

                    return self::undo($out, $result, $config, $now);
                }
                $out['state'] = 'failed';
                $out['message'] = CsvImportMessages::text('unexpected');

                return $out;
        }

        // COMPLETED per la factory: va verificato
        if ($result === null) {
            $interrupted();

            return $out;
        }
        if (!empty($result['undo_queue']) && empty($result['undone_at'])) {
            // annullamento iniziato e non finito (interrotto o in corso): si può riprendere
            $total = isset($result['created']) ? (int)$result['created'] : 0;
            $left = count((array)$result['undo_queue']);
            $out['state'] = 'undoing';
            // finché l'annullamento è attivo (un lotto negli ultimi StaleRunningMinutes) non si accettano nuovi controlli
            // né conferme sulla stessa pagina e classe: il confronto con l'esistente vedrebbe contenuti a metà strada.
            // Se resta fermo (pagina chiusa) smette di bloccare, ma si può ancora riprendere.
            $lastActivity = !empty($result['undo_last_at']) ? (int)$result['undo_last_at'] : (!empty($result['undo_started_at']) ? (int)$result['undo_started_at'] : 0);
            $out['blocking'] = $lastActivity > 0 && ($now - $lastActivity) <= (int)$config['StaleRunningMinutes'] * 60;
            $out['undo_available'] = self::undoEnabled($config);
            $out['undo_progress'] = ['done' => max(0, $total - $left), 'total' => $total];
            $out['message'] = CsvImportMessages::text('undo_progress', ['fatti' => max(0, $total - $left), 'totale' => $total]);

            return $out;
        }
        if (!empty($result['undone_at'])) {
            $out['state'] = 'undone';
            $removed = isset($result['undone_count']) ? (int)$result['undone_count'] : $created;
            $left = isset($result['undone_left']) ? (int)$result['undone_left'] : 0;
            $out['message'] = $left > 0
                ? CsvImportMessages::text('undo_done_modified', ['rimossi' => $removed, 'modificati' => $left])
                : CsvImportMessages::text('undo_done', ['rimossi' => $removed]);

            return $out;
        }
        if (!empty($result['aborted']) && (int)$result['failed'] === 0 && $created === 0 && !empty($result['abort_code'])) {
            $out['state'] = 'rejected';
            $out['message'] = CsvImportMessages::text($result['abort_code'], isset($result['abort_params']) ? (array)$result['abort_params'] : []);

            return $out;
        }
        if (!empty($result['aborted']) || (int)$result['failed'] > 0 || ($created + $skipped) < $expected) {
            $interrupted();

            return self::undo($out, $result, $config, $now);
        }

        $out['state'] = 'completed';
        $out['message'] = $skipped > 0
            ? CsvImportMessages::text('completed_skipped', ['creati' => $created, 'saltati' => $skipped, 'codice' => $code])
            : CsvImportMessages::text('completed', ['creati' => $created, 'codice' => $code]);

        return self::undo($out, $result, $config, $now);
    }

    /**
     * L'annullamento si può spegnere da configurazione (UndoEnabled); senza la chiave è acceso.
     */
    private static function undoEnabled(array $config)
    {
        return !array_key_exists('UndoEnabled', $config) || (bool)$config['UndoEnabled'];
    }

    private static function undo(array $out, $result, array $config, $now)
    {
        if (!self::undoEnabled($config) || !$result || (int)$result['created'] < 1 || !empty($result['undone_at'])) {
            return $out;
        }
        $finished = !empty($result['finished_at']) ? (int)$result['finished_at'] : $now;
        if (($now - $finished) > (int)$config['UndoRetentionHours'] * 3600) {
            $out['undo_expired'] = true;

            return $out;
        }
        $out['undo_available'] = true;

        return $out;
    }
}
