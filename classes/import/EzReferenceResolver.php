<?php

/**
 * Implementazione eZ di ReferenceResolver: l'unica parte (con EzImportClass) che tocca il kernel.
 *
 * - Cerca solo contenuti PUBBLICATI (stato 1: quelli nel cestino sono archiviati).
 * - Prima il codice (remote id), poi il nome identico senza distinzione di maiuscole né spazi multipli.
 * - Conta solo i contenuti che l'utente corrente può LEGGERE: un redattore non può usare l'import
 *   per scoprire o agganciare contenuti che non vede (nessuna enumerazione).
 * - Memoria per richiesta: l'elenco dei nomi di un insieme di classi si legge una volta sola.
 */
class EzReferenceResolver implements ReferenceResolver
{
    /** @var array classi => (chiave nome => [id => nome]) */
    private $nameIndex = [];

    /** @var array id => bool */
    private $readable = [];

    public function relation($nameOrCode, array $classIdentifiers)
    {
        $value = trim((string)$nameOrCode);
        if ($value === '') {
            return self::result('none', null, 0, null);
        }

        $classIds = $this->classIds($classIdentifiers);
        if ($classIds === null) {
            // una classe ammessa che non esiste: nessun contenuto può essere valido
            return self::result('none', null, 0, null);
        }

        $byCode = eZContentObject::fetchByRemoteID($value);
        if ($byCode instanceof eZContentObject && $this->isCandidate($byCode, $classIds)) {
            return self::result('ok', (int)$byCode->attribute('id'), 1, $byCode->attribute('name'));
        }

        $index = $this->index($classIds);
        $key = CsvValueNormalizer::compareKey($value);
        $found = [];
        if (isset($index[$key])) {
            foreach ($index[$key] as $id => $name) {
                if ($this->canRead($id)) {
                    $found[$id] = $name;
                }
            }
        }

        if (count($found) === 0) {
            return self::result('none', null, 0, null);
        }
        if (count($found) > 1) {
            return self::result('ambiguous', null, count($found), null);
        }
        $id = key($found);

        return self::result('ok', (int)$id, 1, $found[$id]);
    }

    /**
     * Contenuti collegabili (solo leggibili), per l'elenco dei valori ammessi: nome e codice.
     * Il codice serve a distinguere due contenuti con lo stesso nome.
     *
     * @param string[] $classIdentifiers
     * @param int $limit
     * @return array[] lista di ['name'=>string,'code'=>string]
     */
    public function entries(array $classIdentifiers, $limit = 5000)
    {
        $classIds = $this->classIds($classIdentifiers);
        if ($classIds === null) {
            return [];
        }
        $found = [];
        foreach ($this->index($classIds) as $byId) {
            foreach ($byId as $id => $name) {
                if (count($found) >= $limit) {
                    break 2;
                }
                if ($this->canRead($id)) {
                    $found[$id] = $name;
                }
            }
        }
        $entries = [];
        foreach ($found as $id => $name) {
            if (trim((string)$name) === '') {
                continue; // senza nome non si può scrivere in un file (resta indicabile per codice)
            }
            $object = eZContentObject::fetch((int)$id);
            $entries[] = ['name' => $name, 'code' => $object ? (string)$object->attribute('remote_id') : ''];
        }
        usort($entries, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']) ?: strcmp($a['code'], $b['code']);
        });

        return $entries;
    }

    /**
     * C'è almeno un contenuto collegabile (e leggibile)? Si ferma al primo: serve solo a nascondere i link
     * degli elenchi vuoti, senza caricare migliaia di contenuti a ogni apertura del modale.
     *
     * @param string[] $classIdentifiers
     * @return bool
     */
    public function hasEntries(array $classIdentifiers)
    {
        $classIds = $this->classIds($classIdentifiers);
        if ($classIds === null) {
            return false;
        }
        foreach ($this->index($classIds) as $byId) {
            foreach ($byId as $id => $name) {
                if (trim((string)$name) !== '' && $this->canRead($id)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param string[] $classIdentifiers vuoto = qualsiasi classe
     * @return int[]|null null se una classe indicata non esiste
     */
    private function classIds(array $classIdentifiers)
    {
        $ids = [];
        foreach ($classIdentifiers as $identifier) {
            $class = eZContentClass::fetchByIdentifier($identifier);
            if (!$class) {
                return null;
            }
            $ids[] = (int)$class->attribute('id');
        }
        sort($ids);

        return $ids;
    }

    private function isCandidate(eZContentObject $object, array $classIds)
    {
        if ((int)$object->attribute('status') !== eZContentObject::STATUS_PUBLISHED) {
            return false;
        }
        if (!empty($classIds) && !in_array((int)$object->attribute('contentclass_id'), $classIds, true)) {
            return false;
        }

        return $this->canRead((int)$object->attribute('id'));
    }

    private function canRead($id)
    {
        if (!isset($this->readable[$id])) {
            $object = eZContentObject::fetch((int)$id);
            $this->readable[$id] = $object instanceof eZContentObject
                && (int)$object->attribute('status') === eZContentObject::STATUS_PUBLISHED
                && $object->attribute('main_node_id') > 0
                && $object->canRead();
        }

        return $this->readable[$id];
    }

    /**
     * @param int[] $classIds
     * @return array chiave nome => [id => nome]
     */
    private function index(array $classIds)
    {
        $cacheKey = implode(',', $classIds);
        if (isset($this->nameIndex[$cacheKey])) {
            return $this->nameIndex[$cacheKey];
        }

        $db = eZDB::instance();
        $classFilter = empty($classIds) ? '' : ' AND o.contentclass_id IN (' . implode(',', array_map('intval', $classIds)) . ')';
        $rows = $db->arrayQuery(
            'SELECT DISTINCT o.id AS id, n.name AS name FROM ezcontentobject o '
            . 'JOIN ezcontentobject_name n ON n.contentobject_id = o.id AND n.content_version = o.current_version '
            . 'WHERE o.status = ' . (int)eZContentObject::STATUS_PUBLISHED . $classFilter
        );

        $index = [];
        foreach ($rows as $row) {
            // il confronto si fa in PHP (maiuscole Unicode corrette indipendentemente dalla collation del database)
            $index[CsvValueNormalizer::compareKey($row['name'])][(int)$row['id']] = $row['name'];
        }

        return $this->nameIndex[$cacheKey] = $index;
    }

    /** @var TagIndex[] */
    private $tagIndexes = [];

    public function tag($token, $rootTagId, $hideRoot)
    {
        $r = $this->tagIndex((int)$rootTagId, (bool)$hideRoot)->resolve($token);

        return $r;
    }

    /**
     * Percorsi dei tag ammessi in un campo (elenco dei valori ammessi).
     *
     * @return string[]
     */
    public function tagEntries($rootTagId, $hideRoot)
    {
        return $this->tagIndex((int)$rootTagId, (bool)$hideRoot)->entries();
    }

    private function tagIndex($rootId, $hideRoot)
    {
        $key = $rootId . ':' . (int)$hideRoot;
        if (!isset($this->tagIndexes[$key])) {
            $db = eZDB::instance();
            // radice a qualsiasi profondità: i suoi discendenti hanno /<radice>/ ovunque nel percorso
            $where = $rootId > 0 ? "t.path_string LIKE '%/" . (int)$rootId . "/%'" : '1 = 1';
            $rows = $db->arrayQuery(
                'SELECT t.id, t.main_tag_id, t.parent_id, t.path_string, k.keyword, k.locale FROM eztags t '
                . 'JOIN eztags_keyword k ON k.keyword_id = t.id AND k.status = 1 WHERE ' . $where
            );
            $tags = [];
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                if (!isset($tags[$id])) {
                    $tags[$id] = ['id' => $id, 'main' => (int)$row['main_tag_id'], 'parent' => (int)$row['parent_id'], 'path' => $row['path_string'], 'names' => []];
                }
                $tags[$id]['names'][$row['locale']] = $row['keyword'];
            }
            $this->tagIndexes[$key] = new TagIndex(array_values($tags), $rootId, $hideRoot, eZContentObject::defaultLanguage());
        }

        return $this->tagIndexes[$key];
    }

    private static function result($status, $id, $count, $name)
    {
        return ['status' => $status, 'id' => $id, 'count' => $count, 'name' => $name];
    }
}
