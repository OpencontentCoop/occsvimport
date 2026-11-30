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

        return $config;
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
