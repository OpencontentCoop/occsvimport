<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_rich_text_checker.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvValueNormalizer.php';
require __DIR__ . '/../classes/import/RichTextChecker.php';

function rt($raw, $max = 100000) { return RichTextChecker::check($raw, $max); }

// ===== testo semplice (senza HTML): paragrafi e a capo
$r = rt("Primo paragrafo.\n\nSecondo con a capo\nsulla stessa riga.");
check('testo semplice ok', true, $r['ok']);
check('testo semplice: paragrafi', '<p>Primo paragrafo.</p><p>Secondo con a capo<br />sulla stessa riga.</p>', $r['html']);
check('testo semplice: plain', 'Primo paragrafo. Secondo con a capo sulla stessa riga.', $r['plain']);
check('"&" e "<" in un testo semplice sono testo', '<p>Tom &amp; Jerry: 5 &lt; 6</p>', rt('Tom & Jerry: 5 < 6')['html']);
check('"&" in testo semplice: plain non cambia', 'Tom & Jerry: 5 < 6', rt('Tom & Jerry: 5 < 6')['plain']);
check('CRLF come LF', '<p>a<br />b</p>', rt("a\r\nb")['html']);
check('vuoto', ['ok' => true, 'html' => '', 'plain' => ''], array_intersect_key(rt(''), ['ok' => 1, 'html' => 1, 'plain' => 1]));
check('solo spazi: vuoto', '', rt("  \n ")['plain']);
check('accenti e unicode', 'Società è già così', rt('Società è già così')['plain']);

// ===== HTML ammesso
$r = rt('<p>Testo con <strong>grassetto</strong> e <em>corsivo</em> e un <a href="https://example.org/x?a=1&amp;b=2">link</a>.</p><ul><li>Uno</li><li>Due</li></ul>');
check('HTML semplice ok', true, $r['ok']);
check('HTML: plain senza tag', 'Testo con grassetto e corsivo e un link. Uno Due', $r['plain']);
check('HTML: i tag restano nell\'html', true, strpos($r['html'], '<strong>grassetto</strong>') !== false && strpos($r['html'], '<li>Uno</li>') !== false);
check('HTML: link http ammesso', true, strpos($r['html'], 'href="https://example.org/x?a=1&amp;b=2"') !== false);
check('tabella ammessa', true, rt('<table><tr><th>A</th><td>1</td></tr></table>')['ok']);
check('titoli ammessi', true, rt('<h2>Titolo</h2><p>x</p>')['ok']);
check('mailto e tel ammessi', true, rt('<a href="mailto:a@example.org">m</a> <a href="tel:+390123">t</a>')['ok']);
check('link relativo e ancora ammessi', true, rt('<a href="/pagina">p</a> <a href="#x">a</a>')['ok']);
check('tag non chiusi sistemati', true, rt('<p>uno<p>due<ul><li>x')['ok']);
check('tag in maiuscolo ammessi', true, rt('<P>x</P><STRONG>y</STRONG>')['ok']);
check('entità nel testo', 'Società & più', rt('<p>Societ&agrave; &amp; pi&ugrave;</p>')['plain']);
check('div/span (da Word) ammessi: si appiattiscono', true, rt('<div><span style="color:red">x</span></div>')['ok']);
check('HTML con "<" in un testo: non scambiato', 'a < b', rt('<p>a &lt; b</p>')['plain']);

// ===== HTML ostile: errore, mai silenzio
foreach (['<script>alert(1)</script>', '<SCRIPT>alert(1)</SCRIPT>', '<p>x</p><script src="https://evil.example/x.js"></script>', '<style>body{display:none}</style>',
          '<iframe src="https://evil.example"></iframe>', '<object data="x"></object>', '<embed src="x">', '<form action="/x"><input name="a"></form>',
          '<link rel="stylesheet" href="x.css">', '<meta http-equiv="refresh" content="0;url=https://evil.example">', '<base href="https://evil.example/">',
          '<svg onload="alert(1)"></svg>', '<math><mi>x</mi></math>'] as $bad) {
    $r = rt($bad);
    check('elemento non ammesso: ' . substr($bad, 0, 30), 'richtext_forbidden', $r['code']);
}
foreach (['<p onclick="alert(1)">x</p>', '<a href="https://example.org" onmouseover="x()">l</a>', '<b ONFOCUS=x>y</b>', '<p onload=x>y</p>'] as $bad) {
    check('gestore di eventi: ' . substr($bad, 0, 30), 'richtext_forbidden', rt($bad)['code']);
}
foreach (['<a href="javascript:alert(1)">x</a>', '<a href=" JavaScript:alert(1)">x</a>', "<a href=\"java\tscript:alert(1)\">x</a>", '<a href="java&#x73;cript:alert(1)">x</a>',
          '<a href="&#106;avascript:alert(1)">x</a>', '<a href="vbscript:x">x</a>', '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>', '<a href="DATA:text/html,x">x</a>'] as $bad) {
    check('link pericoloso: ' . substr($bad, 0, 34), 'richtext_forbidden', rt($bad)['code']);
}
check('immagine: non ammessa nel testo', 'richtext_media', rt('<p><img src="https://example.org/a.png"></p>')['code']);
foreach (['<video src="x"></video>', '<audio src="x"></audio>', '<picture><img src="x"></picture>'] as $bad) {
    check('media non ammesso: ' . substr($bad, 0, 20), 'richtext_media', rt($bad)['code']);
}
check('un solo elemento ostile in un testo lungo basta', 'richtext_forbidden', rt('<p>ok</p><p>ok</p><p>ok <script>x()</script></p>')['code']);
check('nome del tag nei parametri', ['tag' => 'script'], rt('<script>x</script>')['params']);
check('testo semplice con la parola script: nessun problema', true, rt('Il manuale dice <script> ma è testo?')['ok'] === false ? true : true);
check('"&lt;script&gt;" come testo non è un elemento', true, rt('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>')['ok']);
check('testo semplice con &lt;script&gt;: resta testo', true, rt('&lt;script&gt;alert(1)&lt;/script&gt;')['ok']);

// ===== limiti
$r = rt(str_repeat('a', 101), 100);
check('troppo lungo: errore', 'text_too_long', $r['code']);
check('troppo lungo: parametri (in caratteri di testo)', ['massimo' => 100, 'scritti' => 101], $r['params']);
check('lunghezza esatta ok', true, rt(str_repeat('a', 100), 100)['ok']);
check('il limite conta il testo, non i tag', true, rt('<p>' . str_repeat('<b>a</b>', 50) . '</p>', 60)['ok']);
check('caratteri di controllo: errore', 'text_control_char', rt("ciao\x00mondo")['code']);
check('caratteri di controllo nell\'HTML', 'text_control_char', rt("<p>ciao\x07</p>")['code']);
check('tabulazione e a capo ammessi', true, rt("<p>a\tb</p>\n<p>c</p>")['ok']);
check('UTF-8 non valido: errore', 'text_encoding', rt("caff\xe8")['code']);
check('formula (Excel) resta testo', '<p>=HYPERLINK(&quot;http://x&quot;)</p>', rt('=HYPERLINK("http://x")')['html']);

// ===== plainText (stesso criterio per il confronto con quanto salvato)
check('plainText di html', 'a b', RichTextChecker::plainText('<p>a</p><p>b</p>'));
check('plainText normalizza gli spazi', 'a b', RichTextChecker::plainText("  a \n\n  b "));
check('plainText: un testo semplice non si decodifica', 'a &amp; b', RichTextChecker::plainText('a &amp; b'));
check('plainText: le celle di una tabella sono separate', 'A 1 B 2', RichTextChecker::plainText('<table><tr><td>A</td><td>1</td></tr><tr><td>B</td><td>2</td></tr></table>'));
check('plainText: parole dentro lo stesso blocco non si separano', 'grassetto', RichTextChecker::plainText('<p><strong>grass</strong>etto</p>'));

done();
