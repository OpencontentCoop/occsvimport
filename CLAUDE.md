# occsvimport — guida tecnica

Estensione eZ Publish per importare/esportare contenuti da CSV. Contiene due cose separate:

1. **Import legacy** (`csvimport/import`, `export`, `configure`, `import_tag`, handler `csvimporthandler*`): invariato, usato da chi lo usa già.
2. **Import massivo sicuro** (questa guida): «tutto o niente», due fasi *Controlla* e *Conferma*, esecuzione in background, annullamento a lotti. Pensato per redattori non admin.

## Import sicuro: come funziona

```
Controlla  (sincrono, NON scrive nulla)
  validate ── legge CSV o link Google Fogli ── SafeImportPipeline ── report + anteprima
Conferma
  confirm ── mette in coda (sqliimport) ── cron `runcronjobs sqliimport_run`
Esecuzione (handler csvimportvalidatedhandler)
  rivalida TUTTO ── se cambia l'esito non scrive nulla ── crea i contenuti come l'utente che ha caricato
  dopo ogni contenuto rilegge il salvato e lo confronta col valore controllato
Annullamento
  undo ── a lotti, sposta nel cestino i contenuti creati e non modificati dopo l'import
```

Un solo percorso di codice per il controllo (`SafeImportPipeline::run`), usato sia da *Controlla* sia dalla rivalidazione dell'handler: quello che si controlla è quello che si importa.

### Viste (JSON, mai HTML)

Tutte rispondono sempre in JSON, anche per errori, 403 e sessione scaduta. Le scritture sono POST con token CSRF (`X-CSRF-Token`).

| Vista | Ruolo |
|---|---|
| `classes` | tipi di contenuto che l'utente può caricare nel nodo corrente (decide se il pulsante compare) |
| `template` | modello CSV della classe |
| `valid_values` | elenco dei valori ammessi di una colonna (selezioni e collegamenti) |
| `value_counts` | quanti valori ammessi ha ogni colonna con un elenco; serve a nascondere i link degli elenchi vuoti |
| `validate` | controllo del file, nessuna scrittura |
| `confirm` | accoda l'import controllato |
| `status` | avanzamento e esito |
| `undo` | annullamento a lotti |
| `error_report` | CSV con la colonna «Esito» (solo se ci sono errori) |

## ⛔ Permessi: funzione `safe_import`

Le viste del flusso sicuro richiedono la funzione **`csvimport/safe_import`**, aggiunta apposta e **separata** da `import`.

- Per far comparire il modale a un ruolo basta assegnare la policy `csvimport/safe_import`. Non servono limitazioni sulla policy: classe e sottoalbero si controllano nel codice con `checkAccess('create')` (`SafeImportAccess`, punto unico di autorizzazione).
- Le viste legacy (`import`, `export`, `configure`, `import_tag`) **non dichiarano funzioni e i loro script non fanno nessun controllo**: il solo filtro è quello di modulo, `hasAccessTo('csvimport')` senza funzione, che vale solo per chi ha `csvimport/*` (o `*/*`). Quindi la sola `csvimport/safe_import` **non** apre le viste legacy (verificato: rispondono 410). Per questo agli editor non si concede `csvimport/*` né `csvimport/import`: aprirebbe il form legacy, senza validazione, senza «tutto o niente», senza annullamento e senza log.
- Chi ha già `csvimport/*` (è la policy del ruolo `Editor Backend` dell'assistente di migrazione, quindi admin e tenant che usano il legacy) continua a usare le viste legacy come prima, e passa anche i controlli di accesso delle viste nuove: vede il modale, ma solo se la classe è abilitata in `[SafeImport]` e ha `create` sul nodo, perché i controlli del codice restano. Una policy `csvimport/import` da sola non apre nemmeno le viste legacy (il filtro di modulo non guarda le funzioni).
- Nel template, `fetch('user', 'has_access_to', hash('module','csvimport','function','safe_import'))` (il parametro si chiama `function`, non `view`).

Il ruolo `Editor Trasparenza` non ha la policy: **non va aggiunta lì**, perché lo step `role` dell'installer riscrive tutte le policy del ruolo dal suo yml a ogni applicazione e una policy aggiunta a mano sparisce. I permessi di import si danno con un ruolo dedicato fornito dal modulo installer che porta la classe (es. `Editor Procedimenti Amministrativi` in `trasparenza-additional-anac-schemes`), con `csvimport/safe_import` e le policy della classe limitate alla pagina giusta.

## Configurazione (`settings/csvimport.ini`, blocco `[SafeImport]`)

**Spento di default.** Una classe si abilita solo se è in `EnabledClasses[]` **e** ha una chiave in `ImportKey[<classe>]` (colonne che identificano una riga, separate da virgola, es. `anno,organizzazione`).

| Chiave | Default | Significato |
|---|---|---|
| `TemplateUrl[<classe>]` | — | indirizzo di un modello alternativo al CSV (es. un Google Fogli): se presente la vista `classes` lo restituisce come `template_url` e il modale mostra il link al posto del download. Solo `https://` (senza spazi); un valore diverso si scarta e si torna al download automatico. La vista `template` resta disponibile |
| `MaxRows` | 2000 | righe massime per file |
| `MaxFileSizeBytes` | 5242880 | dimensione massima (5 MB) |
| `RetentionMinutes` | 60 | validità di un controllo non confermato |
| `UndoEnabled` | enabled | l'annullamento si può spegnere (`disabled`/`false`): senza, niente pulsante e la vista `undo` risponde 403. Un valore sconosciuto lo lascia acceso |
| `UndoRetentionHours` | 24 | entro quante ore dalla fine dell'importazione si può annullare: dopo, altri possono aver già lavorato sui contenuti (modifiche, figli, riferimenti) e l'annullamento diventerebbe rischioso |
| `QueueAlertMinutes` | 15 | oltre, il modale segnala che l'import in coda non è partito |
| `StaleRunningMinutes` | 30 | oltre, un import «in esecuzione» senza battito è considerato fermo e recuperato |
| `UndoBatchSize` / `UndoBatchSeconds` | 50 / 15 | contenuti e secondi massimi per richiesta di annullamento |
| `MaxPendingValidations` | 3 | controlli non confermati per utente (oltre, i più vecchi si scartano) |

**Limite di oggetti nei campi relazione:** per gli `ezobjectrelationlist` il Controlla applica lo stesso limite del form di modifica, letto da `openpa.ini` `[AttributeHandlers] MaxRelations[classe/attributo]=N` (se il blocco non esiste, nessun limite: l'estensione non dipende da `openpa`). Una cella con più contenuti del massimo dà `relation_too_many` e, come ogni errore, blocca tutto il file (`SafeImportConfig::maxRelationsFor`).

Una classe viene accettata solo se `ClassImportability` la giudica sicura: attributi nascosti esclusi, e **un attributo obbligatorio di tipo non supportato blocca la classe**.

### Tipi di attributo supportati

`ezstring`, `eztext`, `ezxmltext`, `ezinteger`, `ezfloat`, `ezdate`, `ezurl`, `ezselection`, `ezboolean`, `eztags`, `ezobjectrelation`, `ezobjectrelationlist`.

- **Cella vuota = «non specificato»**: non viene scritta né confrontata con l'esistente.
- `ezboolean`: accetta `sì/si/s/vero/true/yes/y/1/x` e `no/n/falso/false/0` (senza distinzione di maiuscole); altro valore → errore `boolean_invalid`.
- `ezinteger`: tra −2.147.483.648 e 2.147.483.647 (la colonna `data_int` di eZ è a 32 bit); oltre, errore al Controlla. `ezurl`: gli indirizzi con `|` sono rifiutati (eZ li spezzerebbe in indirizzo e testo). `ezdate`: dal 1900; le date prima del 1970 sono timestamp negativi e non vanno trattate come vuote (`ExistingRowMatcher::timestampFromDb`).
- File con gli errori segnati: le celle che iniziano con `= + - @` ricevono un apice davanti (contro le formule di Excel) e **in lettura l'apice viene tolto** (`CsvFileReader::unneutralize`), così ricaricare il file corretto non altera i dati (es. un telefono `+39 …`).
- Non coperti: allegati e immagini, mappe (`ezgmaplocation`), matrici.

## Stato e dati (nessuna tabella nuova)

Righe di `ezsite_data` (condivisa tra container, anche quello del cron di ripiego), chiave `csvv:<id>:<parte>`:

| Parte | Contenuto |
|---|---|
| `m` | metadati (utente, nodo, classe, hash, conteggi, `created`, `confirmed_at`) |
| `c` | CSV decodificato (**dati personali**: si cancella appena non serve) |
| `a` | file annotato con la colonna «Esito» |
| `r` | risultato (creati, ids, avanzamento dell'annullamento) |
| `h` | battito dell'handler |

`SafeImportStore::purgeExpired` ripulisce lo stato scaduto a ogni controllo, a ogni conferma e alla fine di ogni importazione (`cleanup()` dell'handler, che gira dentro il cron di sqliimport già esistente): **nessun cron aggiuntivo**. Resta un limite noto: un controllo abbandonato su un ente dove poi nessuno usa più la funzione resta in `ezsite_data` (al massimo `MaxPendingValidations` per utente, ciascuno fino a `MaxFileSizeBytes`) finché qualcuno non esegue un nuovo controllo, una conferma o un'importazione. L'`id` è sempre validato (`ImportGuard::isValidValidationId`: 32 esadecimali) prima di entrare in un nome.

## Sicurezza (cose da non rompere)

- Nodo e classe arrivano dal browser e **non sono fidati**: si rivalidano sempre (`SafeImportAccess::authorize`).
- L'import gira **come l'utente che ha caricato**, non come utente robot, e ogni oggetto viene verificato dopo la scrittura.
- Link Google Fogli: l'unico indirizzo scaricato è `https://docs.google.com/spreadsheets/d/<id>/export?format=csv[&gid=N]`, **costruito da noi** dopo aver estratto id e gid con espressioni rigide. L'URL dell'utente non è mai usato per la richiesta. Limiti di dimensione, niente zip/HTML.
- Annullamento: solo chi ha caricato; blocco per import (advisory lock PostgreSQL, un lotto alla volta anche con doppio clic); per ogni contenuto si ricontrolla che sia pubblicato, non modificato dopo l'import e rimovibile dall'utente. **Un contenuto sotto cui qualcuno ha aggiunto altri contenuti non si cestina** (`has_children`, `SafeImportRemover`): `removeSubtrees` porterebbe via anche il lavoro altrui, quindi resta e viene segnalato come «modificato».
- Codifica solo UTF-8 (BOM tollerato), separatore `;`.
- **Google Fogli esporta sempre con la virgola**: `SafeImportSource::commaToSemicolon` ricodifica il CSV con il `;` subito dopo il download, così da lì in poi è identico a un file caricato. Senza, ogni foglio veniva rifiutato con «le colonne devono essere separate da punto e virgola» (difetto trovato solo provando un foglio vero).
- **Colonne con lo stesso nome** (es. `bando` ha sei campi «Tipologia documento»): il modello scarica le intestazioni come `Nome [codice]`, che è univoco e non cambia se cambia l'etichetta; anche il solo codice (`finanza_types`) funziona. Un nome ambiguo scritto a mano dà `column_ambiguous` con l'elenco delle intestazioni possibili.
- Conferma: lo stato del controllo si rilegge **dentro il blocco della coda** (`ImportGuard::confirmedConflict`): una richiesta rimasta ferma non può riaccodare un controllo già confermato.
- Annullamento in corso: finché un annullamento è attivo (un lotto negli ultimi `StaleRunningMinutes`, campo `undo_last_at`) *Controlla* e *Conferma* sulla stessa pagina e classe rispondono `undo_running` (409): il confronto con l'esistente vedrebbe contenuti a metà strada e un import ricreerebbe righe che stanno per sparire. Se l'annullamento resta fermo (pagina chiusa) smette di bloccare, ma si può ancora riprendere (`SafeImportState`, `SafeImportQueue::undoInProgress`).
- Parametri dal browser: il nodo è accettato solo se è un numero (`ImportGuard::parseNodeId`, altrimenti 400 `node_invalid`); un `.csv` che in realtà è una pagina HTML riceve `file_is_html`; gli avvisi mostrati sono al massimo 20 più una riga «…e altri N avvisi» (`CsvImportReport::limitWarnings`).
- Token CSRF scaduto o mancante: lo rifiuta l'estensione di piattaforma (`ezformtoken`) con un 500 HTML, prima del nostro codice. Comportamento di tutto il sito, non lo cambiamo: nei grafici compare come errore 500.
- **Limite noto, dimensione della richiesta**: nginx riceve per intero un corpo molto più grande del nostro limite (provato con 90 MB: 7,8 s) e solo dopo PHP lo rifiuta. Serve un utente con il permesso `safe_import`, quindi il rischio è basso; un `client_max_body_size` di pochi MB sull'indirizzo `/csvimport/validate` è la mitigazione, da decidere a livello di infrastruttura (non è nel codice di questa estensione).
- Upload: i limiti di PHP (`upload_max_filesize`, `post_max_size`) li applica PHP prima del nostro codice; `validate.php` li riconosce (`ImportGuard::checkUpload`) e risponde «troppo grande» con il limite effettivo (il più basso tra configurazione e PHP). Oltre i limiti di nginx (`client_max_body_size`) risponde nginx con un 413 HTML e il JS mostra l'errore generico: il modale avvisa comunque prima dell'invio se il file supera il massimo configurato.

## Log

`var/log/csvimport_safe.log` **e standard error** (riga con prefisso `csvimport_safe `, così Loki su Boat la raccoglie: i file dentro il container non sono raccolti e si perdono a ogni rilascio; non lo standard output, che nel cron è l'output del comando). L'esecuzione in background (`SafeImportQueue::launchCommand`) scarta solo lo standard output: con `2>&1` anche `import_start`, `import_end` e gli errori di riga andrebbero persi. Una riga JSON per evento (`validate`, `confirm`, `undo_*`, `access_denied`, `purge`, `trim_pending`, `exception`, …). **Nessun dato personale**: ci sono id, conteggi, classe, durata in ms; mai valori delle celle. Gli errori vanno anche in `error.log`.

## Test

Logica pura, senza database, PHP 7.4:

```bash
docker cp . sito-comunale-dev-app-1:/tmp/occ
docker exec -w /tmp/occ sito-comunale-dev-app-1 sh -c 'for f in tests/test_csv_*.php; do php $f || exit 1; done'
```

I test coprono normalizzazione dei valori, validazione riga, riconoscimento dell'esistente, importabilità, sorgenti, pipeline, stato, annullamento, log. **Non c'è un test automatico nel browser**: le prove end-to-end sono manuali (vedi il documento dei risultati nel repo `openpa_bootstrapitalia`, `docs/superpowers/plans/`).

## Come aggiungere un tipo di attributo

1. `CsvValueNormalizer`: metodo di normalizzazione + errore in `CsvImportMessages`.
2. `ClassImportability::SUPPORTED`.
3. `CsvRowValidator` (normalizza e produce il testo per l'anteprima), `EzImportClass` (lettura dal DB e `value()`), `ExistingRowMatcher` (forma canonica per il confronto).
4. Esempio nel modello in `template.php`.
5. Test per ogni punto sopra, prima del codice.

## Messaggi

Tutti in italiano, senza gergo, nel catalogo `CsvImportMessages` (con segnaposto `{riga}`, `{colonna}`, `{valore}`). Un test impedisce parole tecniche nei messaggi.
