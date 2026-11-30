<?php

/**
 * Stato del flusso sicuro tra "Controlla", "Conferma" e il cron, senza nuove tabelle:
 * righe di ezsite_data (condivisa tra tutti i container, anche quello del cron di ripiego).
 *
 *   csvv:<id>:m  metadati (JSON): utente, nodo, classe, hash, conteggi, created, confirmed_at
 *   csvv:<id>:c  CSV decodificato (dati personali: si cancella appena non serve)
 *   csvv:<id>:a  file con la colonna "Esito" (solo se ci sono errori)
 *   csvv:<id>:r  risultato dell'import (JSON): creati, saltati, ids, esito
 *   csvv:<id>:h  battito dell'handler (timestamp)
 *
 * L'id è sempre validato con ImportGuard::isValidValidationId prima dell'uso.
 */
class SafeImportStore
{
    const PREFIX = 'csvv:';

    /** un import confermato aspetta il cron: tetto massimo prima di buttarlo via */
    const CONFIRMED_MAX_DAYS = 7;

    public static function saveRecord($id, array $record)
    {
        self::put($id, 'm', json_encode($record));
    }

    public static function loadRecord($id)
    {
        $json = self::get($id, 'm');
        $record = $json === null ? null : json_decode($json, true);

        return is_array($record) ? $record : null;
    }

    public static function saveCsv($id, $csv)
    {
        self::put($id, 'c', $csv);
    }

    public static function loadCsv($id)
    {
        return self::get($id, 'c');
    }

    public static function deleteCsv($id)
    {
        self::remove($id, 'c');
    }

    public static function saveAnnotated($id, $csv)
    {
        self::put($id, 'a', $csv);
    }

    public static function loadAnnotated($id)
    {
        return self::get($id, 'a');
    }

    public static function saveResult($id, array $result)
    {
        self::put($id, 'r', json_encode($result));
    }

    public static function loadResult($id)
    {
        $json = self::get($id, 'r');
        $result = $json === null ? null : json_decode($json, true);

        return is_array($result) ? $result : null;
    }

    public static function heartbeat($id)
    {
        self::put($id, 'h', (string)time());
    }

    public static function loadHeartbeat($id)
    {
        $value = self::get($id, 'h');

        return $value === null ? null : (int)$value;
    }

    /**
     * Cancella tutto ciò che riguarda un id.
     */
    public static function delete($id)
    {
        foreach (['m', 'c', 'a', 'r', 'h'] as $part) {
            self::remove($id, $part);
        }
    }

    /**
     * Ripulisce lo stato scaduto. Chiamata a ogni "Controlla" e "Conferma".
     * - non confermati: dopo RetentionMinutes
     * - confermati: solo dopo CONFIRMED_MAX_DAYS (il cron può partire dopo ore)
     * - risultati: dopo UndoRetentionHours dalla fine
     *
     * @param array $config
     * @param int|null $now
     * @return int numero di id ripuliti
     */
    public static function purgeExpired(array $config, $now = null)
    {
        $now = $now ?: time();
        $db = eZDB::instance();
        $rows = $db->arrayQuery("SELECT name, value FROM ezsite_data WHERE name LIKE 'csvv:%:m'");
        $purged = 0;
        foreach ($rows as $row) {
            $id = substr($row['name'], strlen(self::PREFIX), 32);
            if (!ImportGuard::isValidValidationId($id)) {
                continue;
            }
            $record = json_decode($row['value'], true);
            if (!is_array($record) || !isset($record['created'])) {
                self::delete($id);
                $purged++;
                continue;
            }
            if (empty($record['confirmed_at'])) {
                if (ImportGuard::isExpired((int)$record['created'], $now, (int)$config['RetentionMinutes'])) {
                    self::delete($id);
                    $purged++;
                }
                continue;
            }
            $result = self::loadResult($id);
            $finished = $result && !empty($result['finished_at']) ? (int)$result['finished_at'] : null;
            if ($finished !== null && ($now - $finished) > (int)$config['UndoRetentionHours'] * 3600) {
                self::delete($id);
                $purged++;
            } elseif ($finished === null && ($now - (int)$record['confirmed_at']) > self::CONFIRMED_MAX_DAYS * 86400) {
                self::delete($id);
                $purged++;
            }
        }

        if ($purged > 0) {
            SafeImportLog::event('purge', ['purged' => $purged]);
        }

        return $purged;
    }

    /**
     * Quota di controlli in sospeso (non confermati) per utente: un redattore (o uno script) non può riempire la
     * tabella di CSV da 5 MB. Si tengono i più recenti, i più vecchi si scartano.
     *
     * @param int $userId
     * @param int $keep
     * @return int quanti scartati
     */
    public static function trimUser($userId, $keep)
    {
        $rows = eZDB::instance()->arrayQuery("SELECT name, value FROM ezsite_data WHERE name LIKE 'csvv:%:m'");
        $mine = [];
        foreach ($rows as $row) {
            $record = json_decode($row['value'], true);
            if (is_array($record) && (int)$record['user_id'] === (int)$userId && empty($record['confirmed_at'])) {
                $mine[substr($row['name'], strlen(self::PREFIX), 32)] = (int)$record['created'];
            }
        }
        if (count($mine) < $keep) {
            return 0; // si sta per aggiungerne uno: con $keep già presenti il più vecchio va scartato
        }
        asort($mine);
        $drop = array_slice(array_keys($mine), 0, count($mine) - $keep + 1);
        foreach ($drop as $id) {
            if (ImportGuard::isValidValidationId($id)) {
                self::delete($id);
            }
        }
        SafeImportLog::event('trim_pending', ['user' => (int)$userId, 'dropped' => count($drop)]);

        return count($drop);
    }

    private static function name($id, $part)
    {
        if (!ImportGuard::isValidValidationId($id)) {
            throw new InvalidArgumentException('Identificativo di validazione non valido');
        }

        return self::PREFIX . $id . ':' . $part;
    }

    private static function put($id, $part, $value)
    {
        $name = self::name($id, $part);
        $db = eZDB::instance();
        $db->begin();
        $db->query("DELETE FROM ezsite_data WHERE name = '" . $db->escapeString($name) . "'");
        $data = eZSiteData::create($name, (string)$value);
        $data->store();
        $db->commit();
    }

    private static function get($id, $part)
    {
        $data = eZSiteData::fetchByName(self::name($id, $part));

        return $data ? (string)$data->attribute('value') : null;
    }

    private static function remove($id, $part)
    {
        $db = eZDB::instance();
        $db->query("DELETE FROM ezsite_data WHERE name = '" . $db->escapeString(self::name($id, $part)) . "'");
    }
}
