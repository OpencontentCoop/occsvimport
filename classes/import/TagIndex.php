<?php

/**
 * Risoluzione esatta dei tag dentro il ramo di un campo (logica pura: le righe le legge EzReferenceResolver).
 *
 * Regole:
 *  - si cerca solo sotto la radice del campo (la radice si può nascondere, come nel form di modifica);
 *  - un nome vale se coincide con una delle traduzioni del tag (senza maiuscole né spazi multipli);
 *  - un percorso "Padre/Figlio" vale se coincide con la parte finale del percorso del tag: basta il minimo
 *    che toglie l'ambiguità;
 *  - i sinonimi si risolvono nel tag principale;
 *  - se più tag corrispondono, è ambiguo e si restituiscono i percorsi per dire al redattore cosa scrivere;
 *  - mai creazione di tag nuovi.
 *
 * Riga attesa: ['id'=>int,'main'=>int (0 se non è un sinonimo),'parent'=>int,'path'=>'/377/378/','names'=>[locale=>nome]]
 */
class TagIndex
{
    /** @var array id => riga (solo tag principali, non sinonimi) */
    private $tags = [];

    /** @var array id principale => nomi aggiuntivi dei sinonimi */
    private $synonymNames = [];

    private $rootId;

    private $hideRoot;

    private $locale;

    /** @var array id => lista di segmenti del percorso (nomi mostrati) */
    private $segments = [];

    /** @var array id => bool selezionabile */
    private $selectable = [];

    public function __construct(array $rows, $rootId, $hideRoot, $preferredLocale)
    {
        $this->rootId = (int)$rootId;
        $this->hideRoot = (bool)$hideRoot;
        $this->locale = (string)$preferredLocale;

        $all = [];
        foreach ($rows as $row) {
            $row['id'] = (int)$row['id'];
            $row['main'] = (int)$row['main'];
            $all[$row['id']] = $row;
        }
        foreach ($all as $row) {
            if ($row['main'] > 0) {
                foreach ($row['names'] as $name) {
                    $this->synonymNames[$row['main']][] = $name;
                }
            } elseif ($this->inScope($row)) {
                $this->tags[$row['id']] = $row;
            }
        }
        foreach ($this->tags as $id => $row) {
            $this->selectable[$id] = !($this->rootId > 0 && $id === $this->rootId && $this->hideRoot);
            $this->segments[$id] = $this->buildSegments($row, $all);
        }
    }

    /**
     * @param string $token nome o percorso
     * @return array{status:string,id:?int,count:int,name:?string,candidates:string[]}
     */
    public function resolve($token)
    {
        $token = trim((string)$token);
        if ($token === '') {
            return self::result('none', null, [], []);
        }

        // prima il testo intero (un nome può contenere "/")
        $found = $this->byName($token);
        if (empty($found) && strpos($token, '/') !== false) {
            $found = $this->byPath($token);
        }
        $ids = array_keys($found);
        if (count($ids) === 1) {
            return self::result('ok', $ids[0], [$this->label($ids[0])], [$this->label($ids[0])]);
        }
        if (count($ids) > 1) {
            $labels = array_map([$this, 'label'], $ids);
            sort($labels, SORT_NATURAL | SORT_FLAG_CASE);

            return self::result('ambiguous', null, $labels, $labels);
        }

        return self::result('none', null, [], []);
    }

    /**
     * Percorso mostrato (relativo alla radice) di un tag.
     *
     * @param int $id
     * @return string
     */
    public function label($id)
    {
        return isset($this->segments[$id]) ? implode('/', $this->segments[$id]) : '';
    }

    /**
     * Elenco dei valori ammessi: percorsi dei tag selezionabili, in ordine.
     *
     * @return string[]
     */
    public function entries()
    {
        $list = [];
        foreach ($this->tags as $id => $row) {
            if ($this->selectable[$id]) {
                $list[] = $this->label($id);
            }
        }
        natcasesort($list);

        return array_values($list);
    }

    private function inScope(array $row)
    {
        // la radice può stare a qualsiasi profondità: i discendenti hanno /<radice>/ ovunque nel percorso
        return $this->rootId === 0 || strpos($row['path'], '/' . $this->rootId . '/') !== false;
    }

    private function buildSegments(array $row, array $all)
    {
        $ids = array_values(array_filter(explode('/', $row['path']), 'strlen'));
        $segments = [];
        $started = $this->rootId === 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if (!$started) {
                if ($id === $this->rootId) {
                    $started = true;
                    // la radice è un segmento solo quando è lei il tag (altrimenti il percorso parte da sotto)
                    if ($row['id'] !== $this->rootId) {
                        continue;
                    }
                } else {
                    continue;
                }
            }
            $segments[] = isset($all[$id]) ? $this->displayName($all[$id]) : (string)$id;
        }

        return $segments;
    }

    private function displayName(array $row)
    {
        if (!empty($row['names'][$this->locale])) {
            return $row['names'][$this->locale];
        }
        foreach ($row['names'] as $locale => $name) {
            if (!preg_match('#^https?://#i', $name)) {
                return $name;
            }
        }

        return (string)reset($row['names']);
    }

    private function byName($token)
    {
        $key = CsvValueNormalizer::compareKey($token);
        $found = [];
        foreach ($this->tags as $id => $row) {
            if (!$this->selectable[$id]) {
                continue;
            }
            $names = array_merge(array_values($row['names']), isset($this->synonymNames[$id]) ? $this->synonymNames[$id] : []);
            foreach ($names as $name) {
                if (CsvValueNormalizer::compareKey($name) === $key) {
                    $found[$id] = true;
                    break;
                }
            }
        }

        return $found;
    }

    private function byPath($token)
    {
        $wanted = array_map(['CsvValueNormalizer', 'compareKey'], array_map('trim', explode('/', $token)));
        $wanted = array_values(array_filter($wanted, 'strlen'));
        $n = count($wanted);
        $found = [];
        foreach ($this->tags as $id => $row) {
            if (!$this->selectable[$id] || count($this->segments[$id]) < $n) {
                continue;
            }
            $tail = array_slice($this->segments[$id], -$n);
            if (array_map(['CsvValueNormalizer', 'compareKey'], $tail) === $wanted) {
                $found[$id] = true;
            }
        }

        return $found;
    }

    private static function result($status, $id, array $names, array $candidates)
    {
        return [
            'status' => $status,
            'id' => $id,
            'count' => $status === 'ambiguous' ? count($candidates) : ($status === 'ok' ? 1 : 0),
            'name' => $status === 'ok' ? $names[0] : null,
            'candidates' => $candidates,
        ];
    }
}
