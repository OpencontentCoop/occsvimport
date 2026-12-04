<?php

/**
 * Lettura dal kernel eZ di ciò che serve al flusso sicuro:
 * descrittori degli attributi di una classe e valori normalizzati dei figli esistenti.
 * Nessuna scrittura.
 */
class EzImportClass
{
    /**
     * Categorie di attributi che il form di modifica nasconde al redattore: HideCategories del connettore
     * predefinito di ocopendata_forms (di norma `hidden`). Stessa fonte del form, non una lista nostra.
     *
     * @return string[]
     */
    public static function hiddenCategories()
    {
        $categories = ['hidden'];
        $ini = eZINI::instance('ocopendata_forms.ini');
        if ($ini->hasVariable('default_ConnectorSettings', 'HideCategories')) {
            $configured = array_filter((array)$ini->variable('default_ConnectorSettings', 'HideCategories'), 'strlen');
            if (!empty($configured)) {
                $categories = array_values($configured);
            }
        }

        return $categories;
    }

    /**
     * @param string $classIdentifier
     * @return array[]|null lista di descrittori (vedi CsvRowValidator), null se la classe non esiste
     */
    public static function descriptors($classIdentifier)
    {
        $class = eZContentClass::fetchByIdentifier($classIdentifier);
        if (!$class instanceof eZContentClass) {
            return null;
        }

        $descriptors = [];
        /** @var eZContentClassAttribute $attribute */
        foreach ($class->fetchAttributes() as $attribute) {
            $type = $attribute->attribute('data_type_string');
            $descriptor = [
                'id' => (int)$attribute->attribute('id'),
                'identifier' => $attribute->attribute('identifier'),
                'type' => $type,
                'name' => (string)$attribute->attribute('name'),
                'required' => (bool)$attribute->attribute('is_required'),
                'options' => [],
                'classConstraints' => [],
                'min' => null,
                'max' => null,
                'maxLength' => 0,
                'multiple' => false,
                'maxItems' => 0,
                'category' => (string)$attribute->attribute('category'),
                'hidden' => in_array((string)$attribute->attribute('category'), self::hiddenCategories(), true),
            ];

            switch ($type) {
                case 'ezinteger':
                    $state = (int)$attribute->attribute(eZIntegerType::INPUT_STATE_FIELD);
                    if ($state === eZIntegerType::HAS_MIN_VALUE || $state === eZIntegerType::HAS_MIN_MAX_VALUE) {
                        $descriptor['min'] = (int)$attribute->attribute(eZIntegerType::MIN_VALUE_FIELD);
                    }
                    if ($state === eZIntegerType::HAS_MAX_VALUE || $state === eZIntegerType::HAS_MIN_MAX_VALUE) {
                        $descriptor['max'] = (int)$attribute->attribute(eZIntegerType::MAX_VALUE_FIELD);
                    }
                    break;

                case 'ezfloat':
                    $state = (int)$attribute->attribute(eZFloatType::INPUT_STATE_FIELD);
                    if ($state === eZFloatType::HAS_MIN_VALUE || $state === eZFloatType::HAS_MIN_MAX_VALUE) {
                        $descriptor['min'] = (float)$attribute->attribute(eZFloatType::MIN_FIELD);
                    }
                    if ($state === eZFloatType::HAS_MAX_VALUE || $state === eZFloatType::HAS_MIN_MAX_VALUE) {
                        $descriptor['max'] = (float)$attribute->attribute(eZFloatType::MAX_FIELD);
                    }
                    break;

                case 'ezstring':
                    $descriptor['maxLength'] = (int)$attribute->attribute(eZStringType::MAX_LEN_FIELD);
                    break;

                case 'ezselection':
                    $content = $attribute->content();
                    $descriptor['multiple'] = !empty($content['is_multiselect']);
                    foreach ($content['options'] as $option) {
                        if ((string)$option['name'] !== '') {
                            $descriptor['options'][] = ['id' => (string)$option['id'], 'name' => (string)$option['name']];
                        }
                    }
                    break;

                case 'eztags':
                    $descriptor['rootTagId'] = (int)$attribute->attribute(eZTagsType::SUBTREE_LIMIT_FIELD);
                    $descriptor['hideRoot'] = (bool)$attribute->attribute(eZTagsType::HIDE_ROOT_TAG_FIELD);
                    $descriptor['maxItems'] = (int)$attribute->attribute(eZTagsType::MAX_TAGS_FIELD);
                    break;

                case 'ezobjectrelation':
                case 'ezobjectrelationlist':
                    $content = $attribute->content();
                    $descriptor['classConstraints'] = isset($content['class_constraint_list']) ? array_values((array)$content['class_constraint_list']) : [];
                    if ($type === 'ezobjectrelationlist') {
                        // stesso limite del form di modifica (openpa.ini [AttributeHandlers] MaxRelations)
                        $descriptor['maxItems'] = SafeImportConfig::maxRelationsFor(
                            SafeImportConfig::maxRelationsMapFromIni(),
                            $classIdentifier,
                            $descriptor['identifier']
                        );
                    }
                    break;
            }

            $descriptors[] = $descriptor;
        }

        return $descriptors;
    }

    /**
     * Figli diretti già presenti nella pagina, con i valori nelle stesse forme del validatore.
     * I contenuti nel cestino non compaiono (non sono nell'albero).
     *
     * @param int $parentNodeId
     * @param string $classIdentifier
     * @param array[] $descriptors
     * @return array lista di ['id'=>int,'values'=>array]
     */
    public static function existingChildren($parentNodeId, $classIdentifier, array $descriptors)
    {
        $nodes = eZContentObjectTreeNode::subTreeByNodeID([
            'Depth' => 1,
            'DepthOperator' => 'eq',
            'ClassFilterType' => 'include',
            'ClassFilterArray' => [$classIdentifier],
            'Limitation' => [],
            'AsObject' => true,
        ], (int)$parentNodeId);

        $children = [];
        foreach ((array)$nodes as $node) {
            $object = $node->attribute('object');
            $dataMap = $object->attribute('data_map');
            $values = [];
            foreach ($descriptors as $descriptor) {
                if (!ClassImportability::isImportable($descriptor) || !isset($dataMap[$descriptor['identifier']])) {
                    continue;
                }
                $values[$descriptor['identifier']] = self::value($descriptor['type'], $dataMap[$descriptor['identifier']]);
            }
            $children[] = ['id' => (int)$object->attribute('id'), 'values' => $values];
        }

        return $children;
    }

    /** tipi la cui chiave si legge con una query (senza caricare gli oggetti) */
    private static $sqlKeyTypes = ['ezstring', 'eztext', 'ezinteger', 'ezfloat', 'ezdate', 'ezobjectrelation', 'ezobjectrelationlist', 'ezselection', 'ezurl', 'ezboolean'];

    /**
     * Figli esistenti per il confronto, SENZA caricare tutti gli oggetti: i valori delle colonne della chiave si
     * leggono con poche query e i valori completi di un figlio si caricano solo se serve (stessa chiave di una
     * riga del file). Con migliaia di figli la lettura completa costava decine di secondi e centinaia di MB.
     * Se una colonna della chiave ha un tipo che non si legge con una query, si ricade sulla lettura completa.
     *
     * @param int $parentNodeId
     * @param string $classIdentifier
     * @param array[] $descriptors
     * @param string[] $keyColumns
     * @return array lista di ['id'=>int,'values'=>chiave,'load'=>callable]
     */
    public static function existingChildrenForKeys($parentNodeId, $classIdentifier, array $descriptors, array $keyColumns)
    {
        $byId = [];
        foreach ($descriptors as $d) {
            $byId[$d['identifier']] = $d;
        }
        foreach ($keyColumns as $column) {
            if (!isset($byId[$column]) || !in_array($byId[$column]['type'], self::$sqlKeyTypes, true)) {
                return self::existingChildren($parentNodeId, $classIdentifier, $descriptors);
            }
        }

        $db = eZDB::instance();
        $rows = $db->arrayQuery(
            'SELECT o.id AS id, o.current_version AS version FROM ezcontentobject_tree t '
            . 'JOIN ezcontentobject o ON o.id = t.contentobject_id AND o.status = ' . (int)eZContentObject::STATUS_PUBLISHED . ' '
            . 'JOIN ezcontentclass c ON c.id = o.contentclass_id AND c.version = 0 '
            . "WHERE t.parent_node_id = " . (int)$parentNodeId . " AND c.identifier = '" . $db->escapeString($classIdentifier) . "'"
        );
        $versions = [];
        foreach ($rows as $row) {
            $versions[(int)$row['id']] = (int)$row['version'];
        }
        if (empty($versions)) {
            return [];
        }

        $values = [];
        foreach (array_keys($versions) as $id) {
            $values[$id] = [];
        }
        foreach ($keyColumns as $column) {
            foreach (self::readColumn($byId[$column], array_keys($versions)) as $oid => $v) {
                $values[$oid][$column] = $v;
            }
        }

        // valori completi: prima quelli precaricati con poche query (solo i figli con la stessa chiave di una riga),
        // l'oggetto intero si carica solo per le colonne che non si leggono con una query
        $bulk = [];
        $objectColumns = [];
        $preload = function (array $ids, array $columns) use (&$bulk, &$objectColumns, $byId) {
            foreach ($columns as $column) {
                if (!isset($byId[$column]) || !ClassImportability::isImportable($byId[$column])) {
                    continue;
                }
                if (!in_array($byId[$column]['type'], self::$sqlKeyTypes, true)) {
                    $objectColumns[$column] = true;
                    continue;
                }
                $read = self::readColumn($byId[$column], $ids);
                foreach ($ids as $oid) {
                    $bulk[$oid][$column] = array_key_exists($oid, $read) ? $read[$oid] : self::emptyFor($byId[$column]['type']);
                }
            }
            foreach ($ids as $oid) {
                if (!isset($bulk[$oid])) {
                    $bulk[$oid] = [];
                }
            }
        };

        $loader = function ($id) use (&$bulk, &$objectColumns, $descriptors) {
            $values = isset($bulk[$id]) ? $bulk[$id] : null;
            if ($values !== null && empty($objectColumns)) {
                return $values; // tutto precaricato: nessun oggetto da caricare
            }
            $values = $values === null ? [] : $values;
            $object = eZContentObject::fetch((int)$id);
            if ($object instanceof eZContentObject) {
                $dataMap = $object->attribute('data_map');
                foreach ($descriptors as $d) {
                    $wanted = isset($bulk[$id]) ? isset($objectColumns[$d['identifier']]) : true;
                    if ($wanted && ClassImportability::isImportable($d) && isset($dataMap[$d['identifier']])) {
                        $values[$d['identifier']] = self::value($d['type'], $dataMap[$d['identifier']]);
                    }
                }
                eZContentObject::clearCache((int)$id); // non accumulare migliaia di oggetti in memoria
            }

            return $values;
        };

        $children = [];
        foreach ($versions as $id => $version) {
            $children[] = [
                'id' => $id,
                'values' => $values[$id],
                'load' => function () use ($loader, $id) {
                    return $loader($id);
                },
            ];
        }
        self::$lastPreload = $preload;

        return $children;
    }

    /** funzione di precaricamento dell'ultima lettura (vedi existingChildrenForKeys) */
    private static $lastPreload = null;

    /**
     * @return callable|null function (int[] $ids, string[] $columns): void
     */
    public static function lastPreload()
    {
        return self::$lastPreload;
    }

    private static function emptyFor($type)
    {
        return in_array($type, ['ezselection', 'ezobjectrelation', 'ezobjectrelationlist'], true) ? [] : ($type === 'ezdate' ? null : '');
    }

    /**
     * Valore di una colonna per più contenuti, con una query (o due per le relazioni).
     *
     * @param array $descriptor
     * @param int[] $ids
     * @return array id => valore nella forma canonica del validatore
     */
    private static function readColumn(array $descriptor, array $ids)
    {
        $db = eZDB::instance();
        $out = [];
        foreach (array_chunk(array_values($ids), 2000) as $chunk) {
            $list = implode(',', array_map('intval', $chunk));
            if ($descriptor['type'] === 'ezobjectrelationlist') {
                $links = $db->arrayQuery(
                    'SELECT l.from_contentobject_id AS id, l.to_contentobject_id AS target FROM ezcontentobject_link l '
                    . 'JOIN ezcontentobject o ON o.id = l.from_contentobject_id AND o.current_version = l.from_contentobject_version '
                    . 'WHERE l.contentclassattribute_id = ' . (int)$descriptor['id'] . ' AND l.from_contentobject_id IN (' . $list . ')'
                );
                foreach ($links as $l) {
                    $out[(int)$l['id']][] = (int)$l['target'];
                }
                continue;
            }
            if ($descriptor['type'] === 'ezurl') {
                $urls = $db->arrayQuery(
                    'SELECT a.contentobject_id AS id, u.url AS url FROM ezcontentobject_attribute a '
                    . 'JOIN ezcontentobject o ON o.id = a.contentobject_id AND o.current_version = a.version '
                    . 'LEFT JOIN ezurl u ON u.id = a.data_int '
                    . 'WHERE a.contentclassattribute_id = ' . (int)$descriptor['id'] . ' AND a.contentobject_id IN (' . $list . ') '
                    . 'ORDER BY a.language_id'
                );
                foreach ($urls as $u) {
                    if (!array_key_exists((int)$u['id'], $out)) {
                        $out[(int)$u['id']] = (string)$u['url'];
                    }
                }
                continue;
            }
            $attrs = $db->arrayQuery(
                'SELECT a.contentobject_id AS id, a.data_text, a.data_int, a.data_float FROM ezcontentobject_attribute a '
                . 'JOIN ezcontentobject o ON o.id = a.contentobject_id AND o.current_version = a.version '
                . 'WHERE a.contentclassattribute_id = ' . (int)$descriptor['id'] . ' AND a.contentobject_id IN (' . $list . ') '
                . 'ORDER BY a.language_id'
            );
            foreach ($attrs as $a) {
                $oid = (int)$a['id'];
                if (array_key_exists($oid, $out)) {
                    continue; // altre lingue: vale la prima
                }
                switch ($descriptor['type']) {
                    case 'ezinteger':
                    case 'ezboolean':
                        $out[$oid] = (string)(int)$a['data_int'];
                        break;
                    case 'ezobjectrelation':
                        $out[$oid] = (int)$a['data_int'] > 0 ? [(int)$a['data_int']] : [];
                        break;
                    case 'ezfloat':
                        $out[$oid] = (string)$a['data_float'];
                        break;
                    case 'ezdate':
                        $out[$oid] = ExistingRowMatcher::timestampFromDb($a['data_int']);
                        break;
                    case 'ezselection':
                        $out[$oid] = $a['data_text'] === '' || $a['data_text'] === null ? [] : explode('-', $a['data_text']);
                        break;
                    default:
                        $out[$oid] = (string)$a['data_text'];
                }
            }
        }

        return $out;
    }

    /**
     * Valore di un attributo eZ nella forma canonica del validatore.
     *
     * @param string $type
     * @param eZContentObjectAttribute $attribute
     * @return mixed
     */
    public static function value($type, eZContentObjectAttribute $attribute)
    {
        switch ($type) {
            case 'ezboolean':
                return (string)(int)$attribute->attribute('data_int');
            case 'ezinteger':
                return $attribute->hasContent() ? (string)$attribute->attribute('data_int') : '';
            case 'ezfloat':
                return $attribute->hasContent() ? (string)$attribute->attribute('data_float') : '';
            case 'ezdate':
                return ExistingRowMatcher::timestampFromDb($attribute->attribute('data_int'));
            case 'ezurl':
                $content = $attribute->content();

                return is_string($content) ? $content : '';
            case 'ezselection':
                return array_map('strval', (array)$attribute->content());
            case 'ezxmltext':
                $content = $attribute->content();
                $html = $content instanceof eZXMLText ? (string)$content->attribute('output')->attribute('output_text') : '';

                return ['plain' => RichTextChecker::plainText($html)];
            case 'eztags':
                $tags = $attribute->content();
                $idString = $tags instanceof eZTags ? (string)$tags->attribute('id_string') : '';

                return $idString === '' ? [] : array_map('intval', explode('|#', $idString));
            case 'ezobjectrelation':
                $object = $attribute->content();

                return $object instanceof eZContentObject ? [(int)$object->attribute('id')] : [];
            case 'ezobjectrelationlist':
                $content = $attribute->content();
                $ids = [];
                foreach ((array)(isset($content['relation_list']) ? $content['relation_list'] : []) as $relation) {
                    if (!empty($relation['contentobject_id'])) {
                        $ids[] = (int)$relation['contentobject_id'];
                    }
                }

                return $ids;
            default:
                return (string)$attribute->attribute('data_text');
        }
    }
}
