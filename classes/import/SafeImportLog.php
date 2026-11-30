<?php

/**
 * Log applicativo del flusso sicuro: una riga JSON per evento in var/log/csvimport_safe.log.
 *
 * Regole (dati personali): nel log vanno SOLO identificativi, conteggi, durate e codici. Mai il contenuto
 * del file, mai valori delle celle, mai nomi di persone. Le stringhe sono troncate e i valori non scalari scartati.
 *
 * Eventi: validate, confirm, confirm_rejected, import_start, import_end, import_abort, row_failed, verify_failed,
 *         undo_batch, undo_done, undo_busy, stale_recovered, purge, access_denied, exception.
 */
class SafeImportLog
{
    const FILE = 'csvimport_safe.log';

    /** Prefisso della riga sullo standard error: Loki (Boat) raccoglie stdout/stderr dei container, non i file. */
    const STDERR_PREFIX = 'csvimport_safe ';

    const MAX_STRING = 200;

    /**
     * @param string $event
     * @param array $context solo scalari (e liste di scalari)
     */
    public static function event($event, array $context = [])
    {
        self::write($event, $context, false);
    }

    /**
     * Come event(), e in più una riga breve in error.log (per chi guarda solo quello / gli alert).
     */
    public static function error($event, array $context = [])
    {
        self::write($event, $context, true);
    }

    /**
     * Pezzo di eccezione adatto al log: classe e messaggio troncato, mai lo stack con dati.
     */
    public static function exceptionContext($e)
    {
        return ['exception' => get_class($e), 'message' => self::clean($e->getMessage())];
    }

    public static function line($event, array $context)
    {
        $record = ['t' => date('c'), 'event' => (string)$event];
        foreach ($context as $key => $value) {
            $clean = self::clean($value);
            if ($clean !== null) {
                $record[(string)$key] = $clean;
            }
        }

        return json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * La stessa riga JSON per lo standard error, con il prefisso fisso e un solo a capo finale.
     */
    public static function stderrLine($event, array $context)
    {
        return self::STDERR_PREFIX . self::line($event, $context) . "\n";
    }

    private static function write($event, array $context, $alsoError)
    {
        try {
            if (class_exists('eZUser') && !isset($context['user'])) {
                $context['user'] = (int)eZUser::currentUserID();
            }
            $line = self::line($event, $context);
            // standard error: è ciò che il monitoraggio raccoglie (il file resta solo nel container).
            // Lo standard output no: nel cron è l'output del comando e nelle richieste web è la risposta.
            if (defined('STDERR')) {
                @fwrite(STDERR, self::STDERR_PREFIX . $line . "\n");
            } else {
                @file_put_contents('php://stderr', self::STDERR_PREFIX . $line . "\n");
            }
            if (class_exists('eZLog')) {
                eZLog::write($line, self::FILE);
                if ($alsoError) {
                    eZLog::write('[csvimport safe] ' . $event . ' ' . $line, 'error.log');
                }
            }
        } catch (Throwable $ignored) {
            // il log non deve mai far fallire un import
        }
    }

    private static function clean($value)
    {
        if (is_array($value)) {
            $list = [];
            foreach (array_slice($value, 0, 20) as $item) {
                if (is_scalar($item)) {
                    $list[] = is_string($item) ? mb_substr($item, 0, self::MAX_STRING, 'UTF-8') : $item;
                }
            }

            return $list;
        }
        if (is_string($value)) {
            return mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value), 0, self::MAX_STRING, 'UTF-8');
        }

        return is_scalar($value) || $value === null ? $value : null;
    }
}
