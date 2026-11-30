<?php

/**
 * Cosa si può annullare di un import (D9). Logica pura.
 * Si annullano solo i contenuti non modificati dopo l'import; entro UndoRetentionHours (di norma 24 ore: dopo, altri possono aver lavorato sui contenuti).
 */
class ImportUndo
{
    /**
     * Un contenuto creato dall'import, al momento di toglierlo: si rimuove solo se è ancora pubblicato
     * e non è stato modificato dopo la fine dell'import (la verifica avviene al momento, lotto per lotto:
     * tra un lotto e l'altro qualcuno può averlo modificato).
     *
     * @param bool $exists l'oggetto esiste
     * @param bool $published è pubblicato (non già nel cestino)
     * @param int $modified timestamp dell'ultima modifica
     * @param int $importCompletedAt
     * @return string 'remove' | 'modified' | 'gone'
     */
    public static function classify($exists, $published, $modified, $importCompletedAt)
    {
        if (!$exists || !$published) {
            return 'gone';
        }

        return (int)$modified > (int)$importCompletedAt ? 'modified' : 'remove';
    }

    /**
     * Dopo aver provato a cestinare un contenuto creato (verifica fallita): è davvero uscito di scena?
     * Se non lo è (permesso `remove` negato) resta pubblicato e DEVE restare tra i creati, altrimenti
     * né il conteggio né l'annullamento lo vedrebbero più.
     *
     * @param string $outcome esito di SafeImportRemover::trash
     * @return bool
     */
    public static function isGoneAfterTrash($outcome)
    {
        return $outcome === 'trashed' || $outcome === 'missing';
    }

    /**
     * Cosa fare del contenuto dopo il tentativo di cestinarlo (SafeImportRemover::trash).
     * `has_children`: qualcuno ci ha aggiunto sotto dei contenuti; cestinarlo porterebbe via anche il lavoro altrui.
     *
     * @param string $outcome
     * @return string 'removed' | 'left' | 'gone'
     */
    public static function undoAction($outcome)
    {
        if ($outcome === 'trashed') {
            return 'removed';
        }

        return $outcome === 'missing' ? 'gone' : 'left';
    }

    /**
     * Prossimo lotto di una coda di id da togliere.
     *
     * @param int[] $queue
     * @param int $size
     * @return array{batch:int[],rest:int[]}
     */
    public static function nextBatch(array $queue, $size)
    {
        $size = max(1, (int)$size);
        $queue = array_values($queue);

        return ['batch' => array_slice($queue, 0, $size), 'rest' => array_slice($queue, $size)];
    }

    /**
     * Si può iniziare ad annullare? (finestra di UndoRetentionHours dalla fine dell'import).
     */
    public static function canStart($importCompletedAt, $now, $retentionHours)
    {
        return ($now - $importCompletedAt) <= $retentionHours * 3600;
    }

    /**
     * @param array $createdObjects lista di ['id'=>int,'modified'=>int]
     * @param int $importCompletedAt
     * @param int $now
     * @param int $retentionHours
     * @return array{removable:int[],modified:int[],expired:bool}
     */
    public static function plan(array $createdObjects, $importCompletedAt, $now, $retentionHours)
    {
        if (($now - $importCompletedAt) > $retentionHours * 3600) {
            return ['removable' => [], 'modified' => [], 'expired' => true];
        }
        $removable = [];
        $modified = [];
        foreach ($createdObjects as $object) {
            if ((int)$object['modified'] > (int)$importCompletedAt) {
                $modified[] = (int)$object['id'];
            } else {
                $removable[] = (int)$object['id'];
            }
        }

        return ['removable' => $removable, 'modified' => $modified, 'expired' => false];
    }
}
