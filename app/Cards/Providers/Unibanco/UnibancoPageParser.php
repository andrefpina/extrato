<?php

namespace App\Cards\Providers\Unibanco;

use App\Cards\Exceptions\ProviderResponseChanged;
use Dom\HTMLDocument;

final class UnibancoPageParser
{
    /**
     * The B2C authorize URL from the home page, carrying the page's real nonce and our login hint.
     */
    public function authorizeUrl(string $html, #[\SensitiveParameter] string $username): string
    {
        if (preg_match('/var endpoint = "([^"]+)"/', $html, $endpoint) !== 1) {
            throw new ProviderResponseChanged('the home page has no authorize endpoint.');
        }

        if (preg_match('/\bnonce = "([^"]+)"/', $html, $nonce) !== 1) {
            throw new ProviderResponseChanged('the home page has no nonce.');
        }

        $url = html_entity_decode($endpoint[1], ENT_QUOTES | ENT_HTML5);
        $base = strstr($url, '?', true);

        if ($base === false) {
            throw new ProviderResponseChanged('the authorize endpoint has no query string.');
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $query['nonce'] = $nonce[1];
        $query['login_hint'] = $username;

        return $base.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{csrf: string, transId: string, tenant: string, policy: string}
     */
    public function b2cSettings(string $html): array
    {
        $settings = [];

        if (preg_match_all('/"(csrf|transId|tenant|policy)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $html, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $decoded = json_decode('"'.$match[2].'"');
                $settings[$match[1]] ??= is_string($decoded) ? $decoded : $match[2];
            }
        }

        foreach (['csrf', 'transId', 'tenant', 'policy'] as $key) {
            if (! isset($settings[$key]) || $settings[$key] === '') {
                throw new ProviderResponseChanged("the B2C settings have no {$key}.");
            }
        }

        return [
            'csrf' => $settings['csrf'],
            'transId' => $settings['transId'],
            'tenant' => $settings['tenant'],
            'policy' => $settings['policy'],
        ];
    }

    public function cardId(string $html): string
    {
        $option = $this->document($html)->querySelector('select#currentCardId option[selected]');
        $value = $option?->getAttribute('value');

        if ($value === null || $value === '') {
            throw new ProviderResponseChanged('the client area has no selected card.');
        }

        return $value;
    }

    /**
     * One array of hidden input name to raw (entity-decoded) value per movement block. A results page
     * without any block is an empty window; a page without the results marker is an error.
     *
     * @return list<array<string, string>>
     */
    public function movements(string $html): array
    {
        $rows = [];

        foreach ($this->document($html)->querySelectorAll('[movement-data]') as $block) {
            $row = [];

            foreach ($block->querySelectorAll('input[name]') as $input) {
                $row[(string) $input->getAttribute('name')] = $input->getAttribute('value') ?? '';
            }

            if ($row !== []) {
                $rows[] = $row;
            }
        }

        if ($rows === [] && ! str_contains($html, 'literal="pesquisa_movimentos_resultado"')) {
            throw new ProviderResponseChanged('the movements page has no results.');
        }

        return $rows;
    }

    public function asksForSmsToken(string $html): bool
    {
        return preg_match('/\berror\s*=\s*"need_new_smstoken"/', $html) === 1;
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }
}
