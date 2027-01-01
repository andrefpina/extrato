<?php

namespace App\Cards\Providers\Novobanco;

use App\Cards\Exceptions\ProviderResponseChanged;
use Dom\HTMLDocument;

/**
 * Reads the Novobanco login pages. Every URL it returns is a /web/ path,
 * so a page can never send the login, and its cookies, to another host.
 * Its messages name what is missing, and never quote the page.
 */
final class NovobancoPageParser
{
    /**
     * @return array<string, string> each hidden input's name and its value, entities decoded, in page order
     *
     * @throws ProviderResponseChanged when the page has no form
     */
    public function hiddenFields(string $html): array
    {
        $form = $this->document($html)->querySelector('form');

        if ($form === null) {
            throw new ProviderResponseChanged('the page has no form.');
        }

        $fields = [];

        foreach ($form->querySelectorAll('input[type=hidden][name]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value') ?? '';
        }

        return $fields;
    }

    public function hasInput(string $html, string $name): bool
    {
        foreach ($this->document($html)->querySelectorAll('input[name]') as $input) {
            if ($input->getAttribute('name') === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * The key id and the RC4 key, both from the login script's single
     * `frm.nx.value='9'+cvt1('key', frm.pin.value)` statement. Any other
     * shape, or two statements that disagree, is refused rather than
     * guessed, as a wrong id costs a failed login attempt.
     *
     * @return array{id: string, key: string}
     *
     * @throws ProviderResponseChanged when the page has no such statement, or two that disagree
     */
    public function pinEncoding(string $html): array
    {
        $encodings = [];

        foreach ($this->scripts($html) as $script) {
            preg_match_all(
                "/\\bfrm\\.nx\\.value\\s*=\\s*'(\\d)'\\s*\\+\\s*cvt1\\(\\s*'([^']+)'\\s*,\\s*frm\\.pin\\.value\\s*\\)(?=[ \\t]*(?:[;}\\r\\n]|$))/",
                $script,
                $matches,
                PREG_SET_ORDER,
            );

            foreach ($matches as $match) {
                $encodings["{$match[1]}:{$match[2]}"] = ['id' => $match[1], 'key' => $match[2]];
            }
        }

        if ($encodings === []) {
            throw new ProviderResponseChanged('the page has no PIN encoding.');
        }

        if (count($encodings) > 1) {
            throw new ProviderResponseChanged('the page has more than one PIN encoding.');
        }

        return array_values($encodings)[0];
    }

    /**
     * The path in the `#divUrl` element that the page of an accepted PIN
     * redirects to.
     *
     * @throws ProviderResponseChanged when there is none, or it is not a /web/ path
     */
    public function redirectPath(string $html): string
    {
        $path = trim($this->document($html)->getElementById('divUrl')->textContent ?? '');

        if ($path === '') {
            throw new ProviderResponseChanged('the page has no redirect path.');
        }

        return $this->path($path);
    }

    /**
     * The push token and the handler path, from the script that holds both
     * as `"token":"..."` and `"handlerPush":"..."`.
     *
     * @return array{token: string, handlerPush: string}
     *
     * @throws ProviderResponseChanged when they are not in one script, or the handler is not a /web/ path
     */
    public function pushSettings(string $html): array
    {
        foreach ($this->scripts($html) as $script) {
            $token = $this->jsonString($script, 'token');

            if ($token === null) {
                continue;
            }

            $handler = $this->jsonString($script, 'handlerPush');

            if ($handler === null) {
                throw new ProviderResponseChanged('the page has no push handler.');
            }

            return ['token' => $token, 'handlerPush' => $this->path($handler)];
        }

        throw new ProviderResponseChanged('the page has no push token.');
    }

    /**
     * The path in the page's `window.location.href= "/web/..."` script.
     *
     * @throws ProviderResponseChanged when there is none, or it is not a /web/ path
     */
    public function locationHref(string $html): string
    {
        foreach ($this->scripts($html) as $script) {
            if (preg_match('/\bwindow\.location\.href\s*=\s*(["\'])(.*?)\1/', $script, $match) === 1) {
                return $this->path($match[2]);
            }
        }

        throw new ProviderResponseChanged('the page has no location redirect.');
    }

    /**
     * The URL as a request path on the Novobanco host: it must start with
     * /web/, which rules out absolute and protocol-relative URLs. A literal
     * space becomes %20.
     *
     * @throws ProviderResponseChanged when it does not start with /web/
     */
    public function path(string $url): string
    {
        if (! str_starts_with($url, '/web/')) {
            throw new ProviderResponseChanged('a URL outside /web/ was sent.');
        }

        return str_replace(' ', '%20', $url);
    }

    private function jsonString(string $script, string $key): ?string
    {
        if (preg_match('/"'.preg_quote($key, '/').'"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $script, $match) !== 1) {
            return null;
        }

        $value = json_decode('"'.$match[1].'"') ?? $match[1];

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function scripts(string $html): array
    {
        $scripts = [];

        foreach ($this->document($html)->querySelectorAll('script') as $script) {
            $scripts[] = $script->textContent ?? '';
        }

        return $scripts;
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }
}
