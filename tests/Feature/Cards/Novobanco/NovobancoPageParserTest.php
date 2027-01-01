<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Novobanco\NovobancoPageParser;

it('reads the hidden fields of the first form only', function () {
    expect((new NovobancoPageParser)->hiddenFields(novobancoFixture('pin-form.html')))->toBe([
        'SRV' => 'srv-pin',
        'selo' => 'selo-pin',
        'AvisaBrowser' => '0',
        'pin' => '',
        'nx' => '',
    ]);
});

it('decodes entities in hidden values and keeps ASP.NET names as they are', function () {
    expect((new NovobancoPageParser)->hiddenFields(novobancoFixture('challenge.html')))->toBe([
        '__EVENTTARGET' => '',
        '__EVENTARGUMENT' => '',
        '__sf' => 'sf-challenge',
        '__VIEWSTATE' => 'viewstate-challenge',
        '__VIEWSTATEGENERATOR' => 'generator-challenge',
        '__EVENTVALIDATION' => 'validation-challenge',
        'M$ctl02$hfPushToken' => '',
    ])->and((new NovobancoPageParser)->hiddenFields(novobancoFixture('service.html'))['__VIEWSTATE'])->toBe('c3ludGhldGlj+dmlldw==');
});

it('tells whether a page has a named input', function () {
    $parser = new NovobancoPageParser;

    expect($parser->hasInput(novobancoFixture('pin-form.html'), 'nx'))->toBeTrue()
        ->and($parser->hasInput(novobancoFixture('pin-accepted.html'), 'nx'))->toBeFalse();
});

it('reads the key id and the key from the nx statement', function () {
    expect((new NovobancoPageParser)->pinEncoding(novobancoFixture('pin-form.html')))->toBe(['id' => '7', 'key' => 'SyntheticKey']);
});

it('reads each key id with its own key', function (string $statement, string $id, string $key) {
    expect((new NovobancoPageParser)->pinEncoding("<script>\n    {$statement}\n    frm.submit();\n</script>"))->toBe(['id' => $id, 'key' => $key]);
})->with([
    'id 1' => ["frm.nx.value='1'+cvt1('k1ExampleKeyOne', frm.pin.value);", '1', 'k1ExampleKeyOne'],
    'id 4' => ["frm.nx.value='4'+cvt1('k4ExampleKeyFour', frm.pin.value);", '4', 'k4ExampleKeyFour'],
    'id 8' => ["frm.nx.value='8'+cvt1('k8ExampleKeyEight', frm.pin.value);", '8', 'k8ExampleKeyEight'],
    'spaced, ended by a line break' => ["frm.nx.value = '8' + cvt1( 'k8ExampleKeyEight' , frm.pin.value )", '8', 'k8ExampleKeyEight'],
    'repeated alike' => ["frm.nx.value='4'+cvt1('k4ExampleKeyFour', frm.pin.value); frm.nx.value='4'+cvt1('k4ExampleKeyFour', frm.pin.value);", '4', 'k4ExampleKeyFour'],
]);

it('reads the redirect path from divUrl', function () {
    expect((new NovobancoPageParser)->redirectPath(novobancoFixture('pin-accepted.html')))->toBe('/web/PTPW3/service.aspx/2683?returnLogin=return-1');
});

it('reads the push token and the handler path', function () {
    expect((new NovobancoPageParser)->pushSettings(novobancoFixture('challenge.html')))->toBe([
        'token' => 'push-token-1',
        'handlerPush' => '/web/PTPW3/Handlers/Push.ashx?op=estado',
    ]);
});

it('reads the path of the window location', function () {
    expect((new NovobancoPageParser)->locationHref(novobancoFixture('home-redirect.html')))->toBe('/web/PTPW1/Inicio.aspx');
});

it('encodes a literal space in a path', function () {
    $html = '<div id="divUrl">/web/PTPW3/service.aspx/2683?returnLogin=a b</div>';

    expect((new NovobancoPageParser)->redirectPath($html))->toBe('/web/PTPW3/service.aspx/2683?returnLogin=a%20b')
        ->and((new NovobancoPageParser)->path('/web/PTPW1/tpl.asp?srv= 7'))->toBe('/web/PTPW1/tpl.asp?srv=%207');
});

it('fails without the item, naming it but nothing of the page', function (string $method, string $html, string $message) {
    expect(fn () => (new NovobancoPageParser)->{$method}($html))
        ->toThrow(fn (ProviderResponseChanged $e) => expect($e->getMessage())->toBe($message)->not->toContain('secret-content'));
})->with([
    'no form' => ['hiddenFields', '<p>secret-content</p>', 'the page has no form.'],
    'no PIN encoding' => ['pinEncoding', '<script>frm.pin.value = "secret-content";</script>', 'the page has no PIN encoding.'],
    'no key id' => ['pinEncoding', "<script>frm.nx.value=cvt1('secret-content', frm.pin.value);</script>", 'the page has no PIN encoding.'],
    'a key id of two digits' => ['pinEncoding', "<script>frm.nx.value='12'+cvt1('secret-content', frm.pin.value);</script>", 'the page has no PIN encoding.'],
    'an unquoted key id' => ['pinEncoding', "<script>frm.nx.value=9+cvt1('secret-content', frm.pin.value);</script>", 'the page has no PIN encoding.'],
    'a letter as key id' => ['pinEncoding', "<script>frm.nx.value='Q'+cvt1('secret-content', frm.pin.value);</script>", 'the page has no PIN encoding.'],
    'a key id from another statement' => ['pinEncoding', "<script>var id = '5'; frm.nx.value=id+cvt1('secret-content', frm.pin.value);</script>", 'the page has no PIN encoding.'],
    'more after cvt1' => ['pinEncoding', "<script>frm.nx.value='5'+cvt1('secret-content', frm.pin.value)+'0';</script>", 'the page has no PIN encoding.'],
    'an empty key' => ['pinEncoding', "<script>frm.nx.value='5'+cvt1('', frm.pin.value); // secret-content</script>", 'the page has no PIN encoding.'],
    'a PIN encoding outside a script' => ['pinEncoding', "<p>frm.nx.value='5'+cvt1('secret-content', frm.pin.value);</p>", 'the page has no PIN encoding.'],
    'two different PIN encodings' => ['pinEncoding', "<script>// frm.nx.value='0'+cvt1('secret-content', frm.pin.value);\nfrm.nx.value='5'+cvt1('secret-content-2', frm.pin.value);</script>", 'the page has more than one PIN encoding.'],
    'no divUrl' => ['redirectPath', '<div id="other">/web/secret-content</div>', 'the page has no redirect path.'],
    'an empty divUrl' => ['redirectPath', '<div id="divUrl"> </div><p>secret-content</p>', 'the page has no redirect path.'],
    'no push token' => ['pushSettings', '<script>var x = {"handlerPush":"/web/secret-content"};</script>', 'the page has no push token.'],
    'no push handler' => ['pushSettings', '<script>var x = {"token":"secret-content"};</script>', 'the page has no push handler.'],
    'push settings split across scripts' => ['pushSettings', '<script>var a = {"token":"secret-content"};</script><script>var b = {"handlerPush":"/web/x"};</script>', 'the page has no push handler.'],
    'no location' => ['locationHref', '<script>window.location = "/web/secret-content";</script>', 'the page has no location redirect.'],
]);

it('refuses a URL that is not a /web/ path, without showing it', function (string $url) {
    expect(fn () => (new NovobancoPageParser)->path($url))
        ->toThrow(fn (ProviderResponseChanged $e) => expect($e->getMessage())->toBe('a URL outside /web/ was sent.')->not->toContain('elsewhere'));
})->with([
    'absolute on another host' => 'https://elsewhere.test/web/PTPW1/tpl.asp',
    'absolute on the Novobanco host' => 'https://sec.novobanco.pt/web/PTPW1/tpl.asp',
    'protocol relative' => '//elsewhere.test/web/PTPW1/tpl.asp',
    'outside /web/' => '/elsewhere/web/PTPW1/tpl.asp',
    'relative' => 'web/PTPW1/tpl.asp',
    'a bare /web' => '/web',
    'a script URL' => 'javascript:alert("elsewhere")',
    'empty' => '',
]);

it('refuses a URL read from a page that is not a /web/ path', function (string $method, string $html) {
    (new NovobancoPageParser)->{$method}($html);
})->with([
    'divUrl' => ['redirectPath', '<div id="divUrl">https://elsewhere.test/web/PTPW3/service.aspx/2683</div>'],
    'handlerPush' => ['pushSettings', '<script>var x = {"token":"t","handlerPush":"\/\/elsewhere.test\/web\/push"};</script>'],
    'location' => ['locationHref', '<script>window.location.href= "https://elsewhere.test/web/PTPW1/Inicio.aspx";</script>'],
])->throws(ProviderResponseChanged::class, 'a URL outside /web/ was sent.');
