<?php

/**
 * Controllo del testo formattato di una cella (ezxmltext). Logica pura (DOMDocument, nessun kernel eZ).
 *
 * Accetta testo semplice (diventa paragrafi) oppure HTML. Per l'HTML la regola è: mai in silenzio.
 * Un elemento o un attributo pericoloso è un ERRORE segnalato al redattore, non qualcosa che il
 * convertitore scarta senza dirlo:
 *   - elementi: script, style, iframe, object, embed, form e campi, link, meta, base, svg, math, ...
 *   - attributi: qualunque on* (onclick, onerror, ...)
 *   - indirizzi (href, src, ...) con schema javascript:, vbscript: o data: (anche mascherati da entità o spazi)
 *   - immagini, audio, video: non si possono inserire nel testo
 * Il resto dell'HTML (anche il rumore di Word: div, span, style="...") passa e lo appiattisce il convertitore di eZ.
 *
 * Restituisce anche il testo semplice, usato per verificare dopo la scrittura che nulla sia andato perso.
 */
class RichTextChecker
{
    const DEFAULT_MAX_LENGTH = 100000;

    private static $forbiddenElements = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select',
        'textarea', 'option', 'link', 'meta', 'base', 'svg', 'math', 'template', 'noscript', 'dialog', 'portal', 'xml',
    ];

    private static $blockElements = ['p', 'div', 'li', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'tr', 'td', 'th', 'ul', 'ol', 'table', 'blockquote', 'pre', 'dt', 'dd'];

    private static $mediaElements = ['img', 'picture', 'source', 'video', 'audio', 'track', 'canvas', 'map', 'area'];

    private static $urlAttributes = ['href', 'src', 'action', 'formaction', 'xlink:href', 'data', 'poster', 'srcset', 'background', 'cite', 'longdesc'];

    /**
     * @param string $raw
     * @param int $maxLength caratteri di testo (non di markup)
     * @return array ok, code, params, html, plain
     */
    public static function check($raw, $maxLength = self::DEFAULT_MAX_LENGTH)
    {
        $raw = (string)$raw;
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return self::fail('text_encoding');
        }
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw)) {
            return self::fail('text_control_char');
        }
        if (trim($raw) === '') {
            return ['ok' => true, 'code' => null, 'params' => [], 'html' => '', 'plain' => ''];
        }

        if (!self::looksLikeHtml($raw)) {
            return self::finish(self::plainToHtml($raw), $maxLength);
        }

        return self::checkHtml($raw, $maxLength);
    }

    /**
     * Testo semplice di un contenuto HTML o già semplice (spazi normalizzati).
     *
     * @param string $value
     * @return string
     */
    public static function plainText($value)
    {
        $value = (string)$value;
        if (self::looksLikeHtml($value)) {
            $dom = self::load($value);
            if (!$dom) {
                return '';
            }
            // i blocchi (paragrafi, righe di elenco, celle, a capo) sono separati da uno spazio: senza, "Uno" e "Due" diventano "UnoDue"
            foreach (self::$blockElements as $tag) {
                foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $element) {
                    $element->parentNode->insertBefore($dom->createTextNode(' '), $element->nextSibling);
                }
            }

            return self::normalizeSpaces($dom->documentElement->textContent);
        }

        return self::normalizeSpaces($value);
    }

    public static function looksLikeHtml($raw)
    {
        return (bool)preg_match('/<\/?[a-z][a-z0-9:-]*(?:\s[^<>]*)?\/?>/i', (string)$raw)
            || (bool)preg_match('/<!--|<!\[CDATA\[|<\?/', (string)$raw);
    }

    private static function checkHtml($raw, $maxLength)
    {
        $dom = self::load($raw);
        if ($dom === null) {
            return self::fail('text_encoding');
        }

        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//*') as $element) {
            /** @var DOMElement $element */
            $tag = strtolower($element->localName);
            if ($element === $dom->documentElement) {
                continue;
            }
            if (in_array($tag, self::$forbiddenElements, true)) {
                return self::fail('richtext_forbidden', ['tag' => $tag]);
            }
            if (in_array($tag, self::$mediaElements, true)) {
                return self::fail('richtext_media');
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = strtolower($attribute->nodeName);
                if (strpos($name, 'on') === 0) {
                    return self::fail('richtext_forbidden', ['tag' => $tag . ' ' . $name]);
                }
                if (in_array($name, self::$urlAttributes, true) && self::dangerousUrl($attribute->nodeValue)) {
                    return self::fail('richtext_forbidden', ['tag' => $tag . ' ' . $name]);
                }
            }
        }
        // commenti, istruzioni di elaborazione e CDATA non servono e possono nascondere altro
        foreach ($xpath->query('//comment() | //processing-instruction()') as $node) {
            $node->parentNode->removeChild($node);
        }

        $html = '';
        foreach ($dom->documentElement->childNodes as $child) {
            $html .= $dom->saveHTML($child);
        }

        return self::finish(trim($html), $maxLength);
    }

    private static function finish($html, $maxLength)
    {
        $plain = self::plainText($html);
        $length = mb_strlen($plain, 'UTF-8');
        if ($maxLength > 0 && $length > $maxLength) {
            return self::fail('text_too_long', ['massimo' => $maxLength, 'scritti' => $length]);
        }

        return ['ok' => true, 'code' => null, 'params' => [], 'html' => $plain === '' ? '' : $html, 'plain' => $plain];
    }

    /**
     * Paragrafi separati da righe vuote, a capo singoli come <br />; tutto il resto è testo (escapato).
     */
    private static function plainToHtml($raw)
    {
        $paragraphs = preg_split('/\n{2,}/', trim($raw));
        $html = '';
        foreach ($paragraphs as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $html .= '<p>' . str_replace("\n", '<br />', htmlspecialchars($p, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        }

        return $html;
    }

    private static function dangerousUrl($value)
    {
        // il DOM ha già decodificato le entità (java&#x73;cript: diventa javascript:); i browser ignorano spazi e controlli
        $v = strtolower(preg_replace('/[\x00-\x20\x7F\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', '', (string)$value));

        return (bool)preg_match('/^(javascript|vbscript|data|livescript|mocha):/', $v);
    }

    private static function load($html)
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return null;
        }
        $wrapper = $dom->getElementsByTagName('div')->item(0);
        if (!$wrapper) {
            return null;
        }
        $new = new DOMDocument('1.0', 'UTF-8');
        $root = $new->importNode($wrapper, true);
        $new->appendChild($root);

        return $new;
    }

    private static function normalizeSpaces($text)
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$text));
    }

    private static function fail($code, array $params = [])
    {
        return ['ok' => false, 'code' => $code, 'params' => $params, 'html' => '', 'plain' => ''];
    }
}
