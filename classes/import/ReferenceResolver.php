<?php

/**
 * Risoluzione esatta dei riferimenti (D3). Mai ricerca full-text, mai "primo risultato".
 * L'implementazione eZ è EzReferenceResolver; i test usano un resolver finto.
 *
 * Nota: le selezioni si risolvono in CsvRowValidator (le opzioni sono nel
 * descrittore, nessun kernel); i tag sono fuori dalla v1 (tipo non supportato).
 */
interface ReferenceResolver
{
    /**
     * Cerca un contenuto pubblicato per codice (remote id) oppure per nome
     * identico (senza distinzione di maiuscole né spazi multipli) tra le classi ammesse.
     *
     * @param string $nameOrCode
     * @param string[] $classIdentifiers vuoto = qualsiasi classe
     * @return array{status:string,id:?int,count:int,name:?string} status: ok | none | ambiguous
     */
    public function relation($nameOrCode, array $classIdentifiers);

    /**
     * Cerca un tag nome o percorso ("Padre/Figlio") nel ramo del campo, mai fuori e mai creandone.
     *
     * @param string $token
     * @param int $rootTagId radice del ramo (0 = tutto l'albero)
     * @param bool $hideRoot la radice non è selezionabile
     * @return array{status:string,id:?int,count:int,name:?string,candidates:string[]} status: ok | none | ambiguous
     */
    public function tag($token, $rootTagId, $hideRoot);
}
