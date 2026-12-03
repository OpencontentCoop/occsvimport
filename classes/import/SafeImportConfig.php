<?php

/**
 * Configurazione del flusso sicuro: blocco [SafeImport] di csvimport.ini.
 * Spento di default: nessuna classe abilitata. Una classe senza ImportKey non si abilita.
 */
class SafeImportConfig
{
    private static $defaults = [
        'MaxRows' => 2000,
        'MaxFileSizeBytes' => 5242880,
        'RetentionMinutes' => 60,
        'UndoRetentionHours' => 24,
        'QueueAlertMinutes' => 15,
        'StaleRunningMinutes' => 30,
        'UndoBatchSize' => 50,
        'UndoBatchSeconds' => 15,
        'MaxPendingValidations' => 3,
    ];

    /**
     * Legge csvimport.ini (kernel eZ).
     *
     * @return array
     */
    public static function fromIni()
    {
        $ini = eZINI::instance('csvimport.ini');
        $raw = $ini->hasGroup('SafeImport') ? $ini->group('SafeImport') : [];

        return self::normalize($raw);
    }

    /**
     * @param array $raw valori grezzi del blocco
     * @return array
     */
    public static function normalize(array $raw)
    {
        $config = [];
        foreach (self::$defaults as $key => $default) {
            $value = isset($raw[$key]) ? $raw[$key] : null;
            $config[$key] = (is_numeric($value) && (int)$value >= 1 && (string)(int)$value === trim((string)$value)) ? (int)$value : $default;
        }

        // annullamento: acceso salvo valore esplicito di spegnimento (un valore sconosciuto non toglie la rete di sicurezza)
        $undo = isset($raw['UndoEnabled']) ? $raw['UndoEnabled'] : true;
        $config['UndoEnabled'] = $undo !== false && !in_array(strtolower(trim((string)$undo)), ['false', 'disabled', '0', 'no', 'off'], true);

        $classes = [];
        foreach ((array)(isset($raw['EnabledClasses']) ? $raw['EnabledClasses'] : []) as $class) {
            $class = trim((string)$class);
            if ($class !== '') {
                $classes[] = $class;
            }
        }
        $config['EnabledClasses'] = array_values(array_unique($classes));

        $keys = [];
        foreach ((array)(isset($raw['ImportKey']) ? $raw['ImportKey'] : []) as $class => $columns) {
            $list = array_values(array_filter(array_map('trim', explode(',', (string)$columns)), function ($c) {
                return $c !== '';
            }));
            if (!empty($list)) {
                $keys[(string)$class] = $list;
            }
        }
        $config['ImportKey'] = $keys;

        $urls = [];
        foreach ((array)(isset($raw['TemplateUrl']) ? $raw['TemplateUrl'] : []) as $class => $url) {
            $url = trim((string)$url);
            if (self::isHttpsUrl($url)) {
                $urls[(string)$class] = $url;
            }
        }
        $config['TemplateUrl'] = $urls;

        return $config;
    }

    /**
     * Solo indirizzi https con un host e senza spazi o caratteri di controllo: il valore finisce in un
     * link che il redattore apre, quindi niente javascript:, data:, http:. Un valore non valido si scarta
     * e il modale torna al download automatico del modello.
     *
     * @param string $url
     * @return bool
     */
    private static function isHttpsUrl($url)
    {
        if ($url === '' || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && isset($parts['scheme'], $parts['host'])
            && strtolower($parts['scheme']) === 'https'
            && $parts['host'] !== '';
    }

    /**
     * Indirizzo del modello alternativo al CSV scaricabile per una classe (TemplateUrl[<classe>]).
     *
     * @param array $config risultato di normalize()
     * @param string $classIdentifier
     * @return string|null
     */
    public static function templateUrl(array $config, $classIdentifier)
    {
        return isset($config['TemplateUrl'][$classIdentifier]) ? $config['TemplateUrl'][$classIdentifier] : null;
    }

    /**
     * Numero massimo di oggetti di un campo relazione, dalla mappa di openpa.ini
     * [AttributeHandlers] MaxRelations[classe/attributo]=N (la stessa che applica il form di modifica).
     * 0 = nessun limite (voce assente, non numerica, negativa o decimale).
     *
     * @param array $map chiave "classe/attributo" => valore
     * @param string $classIdentifier
     * @param string $attributeIdentifier
     * @return int
     */
    public static function maxRelationsFor(array $map, $classIdentifier, $attributeIdentifier)
    {
        $key = $classIdentifier . '/' . $attributeIdentifier;
        if (!isset($map[$key])) {
            return 0;
        }
        $value = trim((string)$map[$key]);

        return ctype_digit($value) ? (int)$value : 0;
    }

    /**
     * La stessa mappa letta da openpa.ini, se il blocco esiste: l'estensione non dipende da openpa,
     * senza il blocco (o senza openpa) nessun limite.
     *
     * @return array
     */
    public static function maxRelationsMapFromIni()
    {
        $ini = eZINI::instance('openpa.ini');
        if (!$ini->hasVariable('AttributeHandlers', 'MaxRelations')) {
            return [];
        }

        return (array)$ini->variable('AttributeHandlers', 'MaxRelations');
    }

    /**
     * Abilitata = elencata in EnabledClasses E con una chiave configurata.
     *
     * @param array $config risultato di normalize()
     * @param string $classIdentifier
     * @return bool
     */
    public static function isEnabled(array $config, $classIdentifier)
    {
        return in_array($classIdentifier, $config['EnabledClasses'], true)
            && !empty($config['ImportKey'][$classIdentifier]);
    }
}
