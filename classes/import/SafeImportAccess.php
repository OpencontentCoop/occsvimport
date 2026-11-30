<?php

/**
 * Punto unico di autorizzazione del flusso sicuro (D5).
 * Il nodo di destinazione e la classe arrivano dal browser e NON sono fidati:
 * si verifica sempre sul server che la classe sia abilitata e importabile e che
 * l'utente corrente possa crearla in quel nodo (le policy dei ruoli limitano già
 * classe, sottoalbero e classe padre: checkAccess è l'unica fonte di verità).
 */
class SafeImportAccess
{
    /**
     * @param int $nodeId
     * @param string $classIdentifier
     * @param bool $logReasons scrive nel log perché una classe non è importabile (spento per i controlli ripetuti)
     * @return array ok, code, status (HTTP), config, node, descriptors, keyColumns
     */
    public static function authorize($nodeId, $classIdentifier, $logReasons = true)
    {
        $config = SafeImportConfig::fromIni();
        $classIdentifier = (string)$classIdentifier;

        $user = eZUser::currentUser();
        if (!$user instanceof eZUser || !$user->isRegistered() || !$user->isEnabled()) {
            return self::deny('forbidden', 403, $logReasons, $nodeId, $classIdentifier);
        }
        if (!SafeImportConfig::isEnabled($config, $classIdentifier)) {
            return self::deny('class_not_enabled', 403, $logReasons, $nodeId, $classIdentifier);
        }

        // lo stesso errore per nodo inesistente e per nodo non autorizzato: nessuna enumerazione
        $node = eZContentObjectTreeNode::fetch((int)$nodeId);
        if (!$node instanceof eZContentObjectTreeNode) {
            return self::deny('forbidden', 403, $logReasons, $nodeId, $classIdentifier);
        }

        $descriptors = EzImportClass::descriptors($classIdentifier);
        if ($descriptors === null) {
            return self::deny('class_not_enabled', 403, $logReasons, $nodeId, $classIdentifier);
        }
        $keyColumns = $config['ImportKey'][$classIdentifier];
        $importability = ClassImportability::evaluate($descriptors, $keyColumns);
        if (!$importability['importable']) {
            if ($logReasons) {
                eZLog::write('[csvimport safe] classe ' . $classIdentifier . ' non importabile: ' . implode('; ', $importability['reasons']), 'warning.log');
            }

            return self::deny('class_not_importable', 403, $logReasons, $nodeId, $classIdentifier);
        }

        $class = eZContentClass::fetchByIdentifier($classIdentifier);
        $parentClassId = $node->attribute('object')->attribute('contentclass_id');
        if (!$node->checkAccess('create', $class->attribute('id'), $parentClassId)) {
            return self::deny('forbidden', 403, $logReasons, $nodeId, $classIdentifier);
        }

        return [
            'ok' => true,
            'code' => null,
            'status' => 200,
            'config' => $config,
            'node' => $node,
            'class' => $class,
            'descriptors' => $descriptors,
            'keyColumns' => $keyColumns,
        ];
    }

    private static function deny($code, $status, $log = false, $nodeId = 0, $classIdentifier = '')
    {
        if ($log) {
            SafeImportLog::event('access_denied', ['code' => $code, 'node' => (int)$nodeId, 'class' => (string)$classIdentifier]);
        }

        return ['ok' => false, 'code' => $code, 'status' => $status];
    }
}
