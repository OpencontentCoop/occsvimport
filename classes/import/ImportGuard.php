<?php

/**
 * Controlli di sicurezza e di forma sul file caricato e sullo stato di validazione.
 * Logica pura (nessun kernel eZ), compatibile PHP 7.4.
 *
 * Ogni controllo restituisce ['ok'=>bool, 'code'=>?string, ...] con un codice di CsvImportMessages.
 */
class ImportGuard
{
    /**
     * Il nodo arriva dal browser: solo cifre (un intero positivo). `(int)'4346 OR 1=1'` darebbe 4346: meglio rifiutare
     * ciò che non è un numero che interpretarlo. Il modale invia sempre un numero.
     *
     * @param mixed $raw
     * @return int|null null se non valido
     */
    public static function parseNodeId($raw)
    {
        if (is_int($raw)) {
            $raw = (string)$raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $raw) || (int)$raw > 2147483647) {
            return null;
        }

        return (int)$raw;
    }

    /**
     * @param int $count righe di dati (intestazione esclusa)
     * @param int $max
     * @return array{ok:bool,code:?string,params:array}
     */
    public static function checkRowCount($count, $max)
    {
        if ($count < 1) {
            return self::fail('file_empty');
        }
        if ($count > $max) {
            return self::fail('too_many_rows', ['righe' => $count, 'massimo' => $max]);
        }

        return ['ok' => true, 'code' => null, 'params' => []];
    }

    /**
     * Accetta solo UTF-8 (con o senza BOM). Rifiuta Windows-1252, UTF-16 e byte nulli.
     *
     * @param string $bytes
     * @return array{ok:bool,code:?string,params:array,text:string}
     */
    public static function checkEncoding($bytes)
    {
        $bytes = (string)$bytes;
        $first2 = substr($bytes, 0, 2);
        if ($first2 === "\xFF\xFE" || $first2 === "\xFE\xFF" || strpos($bytes, "\0") !== false || !mb_check_encoding($bytes, 'UTF-8')) {
            return self::fail('encoding_not_utf8') + ['text' => ''];
        }
        if (substr($bytes, 0, 3) === "\xEF\xBB\xBF") {
            $bytes = substr($bytes, 3);
        }

        return ['ok' => true, 'code' => null, 'params' => [], 'text' => $bytes];
    }

    /**
     * @param string $headerLine prima riga non vuota
     * @return array{ok:bool,code:?string,params:array}
     */
    public static function checkDelimiter($headerLine)
    {
        $headerLine = (string)$headerLine;
        if (strpos($headerLine, ';') === false && (strpos($headerLine, ',') !== false || strpos($headerLine, "\t") !== false)) {
            return self::fail('delimiter_wrong');
        }

        return ['ok' => true, 'code' => null, 'params' => []];
    }

    public static function firstLine($text)
    {
        foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
            if (trim($line) !== '') {
                return $line;
            }
        }

        return '';
    }

    public static function isExpired($createdAt, $now, $retentionMinutes)
    {
        return ($now - $createdAt) > ($retentionMinutes * 60);
    }

    /**
     * Identificatore non indovinabile: finisce in un percorso e in un URL.
     */
    public static function newValidationId()
    {
        return bin2hex(random_bytes(16));
    }

    public static function isValidValidationId($id)
    {
        return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
    }

    /**
     * Chi può confermare cosa: solo chi ha caricato, con il file che è stato controllato,
     * senza errori e non scaduto. Un id di un altro utente è "non trovato", non "vietato"
     * (non si rivela che esiste).
     *
     * @param array|null $record contenuto di validation.json
     * @param int $userId
     * @param string $csvHash SHA-256 del CSV riletto dal server
     * @param int $now
     * @param int $retentionMinutes
     * @return array{ok:bool,code:?string}
     */
    public static function checkValidation($record, $userId, $csvHash, $now, $retentionMinutes)
    {
        $required = ['id', 'user_id', 'node_id', 'class', 'hash', 'created', 'errors'];
        if (!is_array($record) || count(array_diff($required, array_keys($record))) > 0) {
            return ['ok' => false, 'code' => 'validation_not_found'];
        }
        if ((int)$record['user_id'] !== (int)$userId) {
            return ['ok' => false, 'code' => 'validation_not_found'];
        }
        if (self::isExpired((int)$record['created'], $now, $retentionMinutes)) {
            return ['ok' => false, 'code' => 'validation_expired'];
        }
        if (!hash_equals((string)$record['hash'], (string)$csvHash)) {
            return ['ok' => false, 'code' => 'validation_not_found'];
        }
        if ((int)$record['errors'] > 0) {
            return ['ok' => false, 'code' => 'validation_has_errors'];
        }

        return ['ok' => true, 'code' => null];
    }

    /**
     * Il controllo è già stato confermato? Si chiama sul record riletto DENTRO il blocco della coda: una richiesta
     * rimasta ferma mentre un'altra confermava (e l'import finiva) non deve riaccodare lo stesso controllo,
     * altrimenti il suo esito sovrascriverebbe il risultato del primo e si perderebbe l'elenco dei creati.
     *
     * @param array|null $record
     * @return array|null null = si può accodare; altrimenti ['code' => string, 'params' => array]
     */
    public static function confirmedConflict($record)
    {
        if (!is_array($record)) {
            return ['code' => 'validation_not_found', 'params' => []];
        }
        if (empty($record['confirmed_at'])) {
            return null;
        }

        return isset($record['import_id'])
            ? ['code' => 'import_running', 'params' => ['codice' => $record['import_id']]]
            : ['code' => 'import_running_now', 'params' => []];
    }

    /**
     * PHP rifiuta un upload oltre upload_max_filesize / post_max_size PRIMA che arrivi al nostro codice:
     * senza questo il redattore vedrebbe "scegli un file" invece di "il file è troppo grande".
     *
     * @param array|null $fileInfo voce di $_FILES['ImportFile'] (solo 'error') o null
     * @param int $contentLength CONTENT_LENGTH della richiesta
     * @param bool $hasPost $_POST o $_FILES non vuoti
     * @return array ok, [code]
     */
    public static function checkUpload($fileInfo, $contentLength, $hasPost)
    {
        if (is_array($fileInfo) && isset($fileInfo['error'])) {
            switch ((int)$fileInfo['error']) {
                case 1: // UPLOAD_ERR_INI_SIZE
                case 2: // UPLOAD_ERR_FORM_SIZE
                    return ['ok' => false, 'code' => 'file_too_big'];
                case 3: // PARTIAL
                case 6: // NO_TMP_DIR
                case 7: // CANT_WRITE
                case 8: // EXTENSION
                    return ['ok' => false, 'code' => 'upload_failed'];
            }
        }
        // oltre post_max_size PHP svuota $_POST e $_FILES e lascia solo il corpo
        if (!$hasPost && (int)$contentLength > 0) {
            return ['ok' => false, 'code' => 'file_too_big'];
        }

        return ['ok' => true];
    }

    /**
     * "2M", "512K", "1G", "8388608" (formato di php.ini) in byte. null = nessun limite (0, -1, vuoto).
     *
     * @param string|int $value
     * @return int|null
     */
    public static function iniBytes($value)
    {
        $v = strtolower(trim((string)$value));
        if ($v === '' || !preg_match('/^(-?\d+)\s*([kmg]?)$/', $v, $m)) {
            return null;
        }
        $n = (int)$m[1];
        if ($n <= 0) {
            return null;
        }
        $mult = ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824];

        return $n * $mult[$m[2]];
    }

    /**
     * Dimensione massima davvero accettabile: la più bassa tra configurazione e limiti di PHP.
     */
    public static function effectiveMax($configBytes, $uploadMax, $postMax)
    {
        $limits = array_filter([(int)$configBytes, $uploadMax, $postMax], function ($v) {
            return $v !== null && (int)$v > 0;
        });

        return (int)min($limits);
    }

    private static function fail($code, array $params = [])
    {
        return ['ok' => false, 'code' => $code, 'params' => $params];
    }
}
