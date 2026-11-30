<?php

/**
 * Sposta nel cestino un contenuto creato dall'import (annulla import / verifica fallita).
 * Mai cancellazione definitiva. Controlla il permesso `remove` dell'utente corrente sull'oggetto.
 */
class SafeImportRemover
{
    /**
     * @param int $objectId
     * @return string 'trashed' | 'forbidden' | 'missing' | 'has_children'
     */
    public static function trash($objectId)
    {
        $object = eZContentObject::fetch((int)$objectId);
        if (!$object instanceof eZContentObject) {
            return 'missing';
        }
        $node = $object->attribute('main_node');
        if (!$node instanceof eZContentObjectTreeNode) {
            return 'missing';
        }
        if (!$object->attribute('can_remove') || !$node->canRemove()) {
            return 'forbidden';
        }
        // removeSubtrees porta nel cestino anche tutti i figli: se dopo l'import qualcuno ha aggiunto contenuti sotto
        // questo (e la sua data di modifica non cambia), non si toglie il lavoro altrui. Conteggio senza filtri di permesso.
        $below = eZContentObjectTreeNode::subTreeCountByNodeID(['Limitation' => [], 'IgnoreVisibility' => true], (int)$node->attribute('node_id'));
        if ((int)$below > 0) {
            return 'has_children';
        }
        eZContentObjectTreeNode::removeSubtrees([(int)$node->attribute('node_id')], true);

        return 'trashed';
    }
}
