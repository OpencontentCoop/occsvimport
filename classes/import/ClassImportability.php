<?php

/**
 * Decide se una classe di contenuto si può importare con il flusso sicuro.
 * Logica pura: lavora su descrittori ['identifier','type','required'].
 *
 * Un attributo obbligatorio di tipo non supportato blocca la classe (nessun
 * contenuto "a metà" per colpa di un campo che l'import non sa riempire);
 * uno facoltativo non supportato viene ignorato e segnalato come colonna
 * non importabile.
 */
class ClassImportability
{
    /**
     * Tipi di dato eZ gestiti. ezdatetime è fuori dalla v1: non c'è un formato
     * definito per l'ora. Da estendere solo con un test dedicato.
     */
    const SUPPORTED = [
        'ezstring',
        'eztext',
        'ezxmltext',
        'ezinteger',
        'ezfloat',
        'ezdate',
        'ezurl',
        'ezselection',
        'ezboolean',
        'eztags',
        'ezobjectrelation',
        'ezobjectrelationlist',
    ];

    public static function isSupported($type)
    {
        return in_array($type, self::SUPPORTED, true);
    }

    /**
     * Importabile = tipo supportato E visibile al redattore. Un attributo nascosto nel form di modifica
     * (categoria `hidden`, come per HideCategories del connettore predefinito) non si importa: l'import non
     * deve scrivere ciò che il redattore non può nemmeno vedere.
     *
     * @param array $attribute descrittore
     * @return bool
     */
    public static function isImportable(array $attribute)
    {
        return self::isSupported($attribute['type']) && empty($attribute['hidden']);
    }

    /**
     * @param array $attributes lista di ['identifier','type','required']
     * @param string[]|null $keyColumns colonne della chiave (null = nessun controllo)
     * @return array{importable:bool,blocking:string[],ignored:string[],reasons:string[]}
     */
    public static function evaluate(array $attributes, array $keyColumns = null)
    {
        $blocking = [];
        $ignored = [];
        $reasons = [];
        $byId = [];

        foreach ($attributes as $attribute) {
            $byId[$attribute['identifier']] = $attribute;
            if (self::isImportable($attribute)) {
                continue;
            }
            if (!empty($attribute['required'])) {
                $blocking[] = $attribute['identifier'];
                $reasons[] = 'attributo obbligatorio ' . $attribute['identifier'] . (!empty($attribute['hidden']) ? ' nascosto al redattore' : ' di tipo non supportato (' . $attribute['type'] . ')');
            } else {
                $ignored[] = $attribute['identifier'];
            }
        }

        if (empty($attributes)) {
            $reasons[] = 'la classe non ha attributi';
        }

        if ($keyColumns !== null) {
            if (empty($keyColumns)) {
                $reasons[] = 'chiave di import non configurata';
            }
            foreach ($keyColumns as $column) {
                if (!isset($byId[$column])) {
                    $reasons[] = 'colonna della chiave ' . $column . ' inesistente nella classe';
                    $blocking[] = $column;
                } elseif (!self::isImportable($byId[$column])) {
                    $reasons[] = 'colonna della chiave ' . $column . ' non importabile (tipo ' . $byId[$column]['type'] . (!empty($byId[$column]['hidden']) ? ', nascosta al redattore' : '') . ')';
                    if (!in_array($column, $blocking, true)) {
                        $blocking[] = $column;
                    }
                }
            }
        }

        $importable = !empty($attributes) && empty($blocking) && ($keyColumns === null || !empty($keyColumns));

        return ['importable' => $importable, 'blocking' => $blocking, 'ignored' => $ignored, 'reasons' => $reasons];
    }
}
