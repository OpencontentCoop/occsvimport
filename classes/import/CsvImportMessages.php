<?php

/**
 * Catalogo unico dei messaggi per i redattori (solo italiano).
 * Stessa fonte per schermo, file con colonna "Esito" e log.
 * Segnaposto: {riga} {colonna} {valore} e quelli specifici di ogni messaggio.
 * Niente gergo tecnico: si dice "ufficio", "colonna", "codice".
 */
class CsvImportMessages
{
    private static $catalog = [
        // --- File (bloccano subito, nessuna riga analizzata)
        'file_not_csv' => 'Il file deve essere un CSV (estensione .csv). Se lavori con Excel: Salva con nome → CSV UTF-8.',
        'file_is_html' => 'Il file non sembra un CSV: sembra una pagina web. Esporta di nuovo i dati in formato CSV.',
        'sheet_url_invalid' => 'Il link non è quello di un foglio Google Fogli. Copia l\'indirizzo dalla barra del browser, deve iniziare con https://docs.google.com/spreadsheets/d/.',
        'sheet_not_accessible' => 'Il foglio non è accessibile: condividilo con "chiunque abbia il link" (almeno come lettore) e riprova.',
        'source_missing' => 'Scegli un file CSV oppure incolla il link a un foglio Google Fogli.',
        'file_empty' => 'Il file non contiene righe da importare.',
        'file_too_big' => 'Il file è troppo grande: il massimo è {massimo} MB.',
        'too_many_rows' => 'Il file ha {righe} righe: il massimo è {massimo}. Dividilo in più file.',
        'encoding_not_utf8' => 'Il file non è salvato in UTF-8. In Excel: Salva con nome → CSV UTF-8.',
        'delimiter_wrong' => 'Le colonne devono essere separate da punto e virgola (;).',
        'csv_malformed' => 'Il file non è un CSV valido: controlla che ogni virgolette aperta sia chiusa.',
        'column_missing' => 'Manca la colonna {colonna}. Usa il modello per avere le intestazioni giuste.',
        'column_unknown' => 'La colonna {colonna} non è prevista e verrà ignorata.',
        'column_not_allowed' => 'La colonna {colonna} non è ammessa: questo caricamento crea solo nuovi contenuti.',
        'column_ambiguous' => 'Nel file c\'è una colonna chiamata {colonna}, ma nel sito ci sono più campi con questo nome. Scrivi il nome seguito dal codice tra parentesi quadre, come nel modello: {opzioni}.',
        'column_duplicate' => 'La colonna {colonna} compare più di una volta.',
        'row_too_many_cells' => 'Riga {riga}: ci sono più valori delle colonne dell\'intestazione.',

        // --- Righe
        'required' => 'Riga {riga} · {colonna}: è obbligatoria.',
        'number_invalid' => 'Riga {riga} · {colonna}: «{valore}» non è un numero. Si accettano 12,5 e 12.5.',
        'number_ambiguous' => 'Riga {riga} · {colonna}: «{valore}» si può leggere in due modi (migliaia o decimali). Scrivi il numero senza separatore delle migliaia.',
        'number_too_big' => 'Riga {riga} · {colonna}: «{valore}» è un numero troppo grande.',
        'boolean_invalid' => 'Riga {riga} · {colonna}: «{valore}» non è valido, scrivi sì oppure no.',
        'integer_required' => 'Riga {riga} · {colonna}: deve essere un numero intero (hai scritto «{valore}»).',
        'number_too_small' => 'Riga {riga} · {colonna}: il valore minimo è {minimo} (hai scritto «{valore}»).',
        'number_too_large' => 'Riga {riga} · {colonna}: il valore massimo è {massimo} (hai scritto «{valore}»).',
        'date_invalid' => 'Riga {riga} · {colonna}: «{valore}» non è una data valida. Usa gg/mm/aaaa.',
        'text_too_long' => 'Riga {riga} · {colonna}: massimo {massimo} caratteri (ne hai scritti {scritti}).',
        'text_control_char' => 'Riga {riga} · {colonna}: il testo contiene caratteri non ammessi.',
        'text_encoding' => 'Riga {riga} · {colonna}: il testo contiene caratteri non leggibili. Salva il file in UTF-8.',
        'url_invalid' => 'Riga {riga} · {colonna}: «{valore}» non è un indirizzo web valido (deve iniziare con http:// o https://, senza spazi e senza il carattere |).',
        'selection_invalid' => 'Riga {riga} · {colonna}: «{valore}» non è tra i valori ammessi: {ammessi}.',
        'selection_too_many' => 'Riga {riga} · {colonna}: si può scegliere un solo valore.',
        'relation_none' => 'Riga {riga} · {colonna}: non trovo «{valore}» tra i contenuti del sito. Controlla l\'elenco dei nomi validi.',
        'relation_ambiguous' => 'Riga {riga} · {colonna}: esistono {quanti} contenuti chiamati «{valore}». Indica il codice del contenuto.',
        'relation_too_many' => 'Riga {riga} · {colonna}: hai indicato troppi contenuti (il massimo consentito è {massimo}).',
        'richtext_forbidden' => 'Riga {riga} · {colonna}: il testo contiene elementi non ammessi ({tag}). Toglili o sostituiscili e ricarica il file.',
        'richtext_media' => 'Riga {riga} · {colonna}: immagini, audio e video non si possono inserire nel testo.',
        'tag_none' => 'Riga {riga} · {colonna}: non trovo «{valore}» tra le voci ammesse. Controlla l\'elenco dei valori ammessi.',
        'tag_ambiguous' => 'Riga {riga} · {colonna}: «{valore}» esiste in {quanti} punti: {percorsi}. Scrivi il percorso, per esempio {esempio}.',
        'tag_too_many' => 'Riga {riga} · {colonna}: si possono indicare al massimo {massimo} voci.',
        'duplicate_row' => 'Riga {riga}: stessa riga della {altra}.',
        'already_exists_different' => 'Riga {riga}: esiste già un contenuto con la stessa chiave ma con dati diversi. Non viene modificato.',

        // --- Sistema (dopo Conferma)
        'forbidden' => 'Non hai il permesso di creare questi contenuti qui.',
        'class_not_enabled' => 'Il caricamento massivo non è attivo per questo tipo di contenuto.',
        'class_not_importable' => 'Il caricamento massivo non è disponibile per questo tipo di contenuto.',
        'validation_not_found' => 'Il controllo del file non è più valido. Carica di nuovo il file.',
        'validation_expired' => 'Il controllo del file è scaduto. Carica di nuovo il file.',
        'validation_has_errors' => 'Il file contiene errori: correggili e ricarica il file.',
        'import_running' => 'Un altro caricamento è in corso (IMP-{codice}). Attendi che finisca.',
        'data_changed' => 'Non è stato importato nulla: nel frattempo {motivo}. Ricontrolla il file.',
        'undo_running' => 'Un annullamento è ancora in corso su questa pagina (IMP-{codice}). Attendi che finisca prima di caricare un nuovo file.',
        'node_invalid' => 'La richiesta non è valida: ricarica la pagina e riprova.',
        'warnings_more' => '…e {plurale:altri:un altro avviso:altri {altri} avvisi}.',
        'import_running_now' => 'Un altro caricamento è in corso. Attendi che finisca.',
        'permission_revoked' => 'Non è stato importato nulla: nel frattempo il tuo permesso di creare questi contenuti è stato tolto.',
        'queue_waiting_other' => 'In coda: un altro caricamento è in corso sul sito, questo partirà al termine (IMP-{codice}).',
        'queue_waiting_cron' => 'In coda: partirà a breve (IMP-{codice}).',
        'queue_delayed' => 'L\'importazione è in attesa da {minuti} minuti. Contatta l\'assistenza indicando IMP-{codice}.',
        'running' => 'In corso: {fatti} {plurale:fatti:contenuto:contenuti} su {totale} (IMP-{codice}).',
        'completed' => 'Completato: {plurale:creati:creato:creati} {creati} {plurale:creati:contenuto:contenuti} (IMP-{codice}).',
        'completed_skipped' => 'Completato: {plurale:creati:creato:creati} {creati} {plurale:creati:contenuto:contenuti}, {saltati} già {plurale:saltati:presente e saltato:presenti e saltati} (IMP-{codice}).',
        'interrupted' => 'L\'importazione si è interrotta: {plurale:creati:creato:creati} {creati} {plurale:creati:contenuto:contenuti} su {totale}. Ricarica lo stesso file: le righe già create verranno riconosciute e saltate. Se si ripete, contatta l\'assistenza indicando IMP-{codice}.',
        'undo_progress' => 'Spostamento nel cestino in corso: {fatti} {plurale:fatti:contenuto:contenuti} su {totale}.',
        'undo_busy' => 'Un annullamento di questo caricamento è già in corso. Riprova tra qualche secondo.',
        'undo_confirm' => '{plurale:quanti:Verrà spostato:Verranno spostati} nel cestino {quanti} {plurale:quanti:contenuto creato:contenuti creati} da IMP-{codice}. Continuare?',
        'undo_done' => 'Annullato: {rimossi} {plurale:rimossi:contenuto:contenuti} nel cestino.',
        'undo_done_modified' => 'Annullato: {rimossi} {plurale:rimossi:contenuto:contenuti} nel cestino. {modificati} {plurale:modificati:contenuto è stato modificato dopo l\'importazione e non è stato toccato:contenuti sono stati modificati dopo l\'importazione e non sono stati toccati}.',
        'undo_already' => 'Questo caricamento è già stato annullato.',
        'undo_not_found' => 'Caricamento non trovato.',
        'undo_nothing' => 'Non c\'è niente da annullare.',
        'values_empty' => 'Non ci sono ancora contenuti che si possono indicare in questa colonna.',
        'column_unknown_values' => 'Per la colonna {colonna} non c\'è un elenco di valori ammessi.',
        'undo_disabled' => 'L\'annullamento non è attivo su questo sito. Per togliere i contenuti creati usa la gestione dei contenuti.',
        'undo_expired' => 'L\'annullamento non è più disponibile.',
        'undo_forbidden' => 'Non hai il permesso di annullare questo caricamento.',
        'upload_failed' => 'Il caricamento del file non è riuscito. Riprova; se si ripete, contatta l\'assistenza.',
        'unexpected' => 'Si è verificato un errore imprevisto. Se si ripete, contatta l\'assistenza.',
    ];

    public static function has($code)
    {
        return isset(self::$catalog[$code]);
    }

    public static function codes()
    {
        return array_keys(self::$catalog);
    }

    /**
     * Testo grezzo con i segnaposto (per i test e per le revisioni).
     */
    public static function template($code)
    {
        return isset(self::$catalog[$code]) ? self::$catalog[$code] : null;
    }

    /**
     * @param string $code
     * @param array $params segnaposto => valore (senza le graffe)
     * @return string
     */
    public static function text($code, array $params = [])
    {
        $template = self::template($code);
        if ($template === null) {
            // mai un messaggio vuoto o in inglese al redattore
            return self::$catalog['unexpected'] . ' [' . $code . ']';
        }
        // {plurale:param:testo se 1:testo altrimenti}
        $template = preg_replace_callback('/\{plurale:([a-z]+):([^:}]*):((?:[^{}]|\{[a-z]+\})*)\}/', function ($m) use ($params) {
            return isset($params[$m[1]]) && (int)$params[$m[1]] === 1 ? $m[2] : $m[3];
        }, $template);
        $replace = [];
        foreach ($params as $key => $value) {
            $replace['{' . $key . '}'] = is_scalar($value) || $value === null ? (string)$value : '';
        }

        return strtr($template, $replace);
    }
}
