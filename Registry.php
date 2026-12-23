<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Exception;
use Piwik\Cache;
use Piwik\Config;
use Piwik\Http;

/**
 * Asks a domain's own registry when it expires, over RDAP, the public service that replaced WHOIS.
 */
class Registry
{
    /** The list, kept by IANA, of the registry that answers for each ending. */
    public const LIST = 'https://data.iana.org/rdap/dns.json';
    public const TIMEOUT = 10;

    /**
     * @param string $host the domain itself or any name under it
     * @return array{domain: ?string, expires: ?int, note: string} the note is empty, or the reason there is no date:
     *     "unpublished", "unknown" (no such domain) or "unreachable"
     */
    public function read($host)
    {
        try {
            $servers = $this->servers();
        } catch (Exception $e) {
            return ['domain' => null, 'expires' => null, 'note' => 'unreachable'];
        }

        $labels = explode('.', $host);
        $server = $servers[end($labels)] ?? null;

        if ($server === null) {
            return ['domain' => null, 'expires' => null, 'note' => 'unpublished'];
        }

        $found = ['domain' => null, 'expires' => null, 'note' => 'unknown'];

        // shop.example.co.uk: first co.uk, which is nobody's domain, then example.co.uk. Some registries answer for co.uk
        // too, without a date, so an answer like that is only taken when no longer name has one.
        for ($take = 2; $take <= min(count($labels), 4); $take++) {
            $domain = implode('.', array_slice($labels, -$take));

            try {
                $answer = $this->get($server . 'domain/' . $domain);
            } catch (Exception $e) {
                return ['domain' => null, 'expires' => null, 'note' => 'unreachable'];
            }

            if ($answer['status'] === 200 && ($answer['body']['objectClassName'] ?? '') === 'domain') {
                foreach ((array) ($answer['body']['events'] ?? []) as $event) {
                    if (($event['eventAction'] ?? '') === 'expiration' && ($time = strtotime((string) ($event['eventDate'] ?? '')))) {
                        return ['domain' => $domain, 'expires' => $time, 'note' => ''];
                    }
                }

                $found = ['domain' => $domain, 'expires' => null, 'note' => 'unpublished'];
            } elseif (!in_array($answer['status'], [200, 400, 404, 422], true)) {
                return ['domain' => null, 'expires' => null, 'note' => 'unreachable'];
            }
        }

        return $found;
    }

    /** @return array<string, string> the ending and its registry's address */
    private function servers()
    {
        $cache = Cache::getLazyCache();
        $servers = $cache->fetch('DomainExpiry.servers');

        if (is_array($servers) && $servers !== []) {
            return $servers;
        }

        $settings = Config::getInstance()->DomainExpiry;
        // Another list is only for tests: [DomainExpiry] registries = "…" in config.ini.php.
        $answer = $this->get(is_array($settings) && !empty($settings['registries']) ? $settings['registries'] : self::LIST);
        $servers = [];

        foreach ((array) ($answer['body']['services'] ?? []) as $service) {
            $addresses = array_values(array_filter((array) ($service[1] ?? []), 'is_string'));
            usort($addresses, static function ($a, $b) {
                return strpos($b, 'https://') === 0 ? 1 : -1;
            });

            foreach ($addresses === [] ? [] : (array) ($service[0] ?? []) as $ending) {
                $servers[strtolower((string) $ending)] = rtrim($addresses[0], '/') . '/';
            }
        }

        if ($servers === []) {
            throw new Exception('The list of registries could not be read.');
        }

        $cache->save('DomainExpiry.servers', $servers, 7 * 86400);

        return $servers;
    }

    /** @return array{status: int, body: array} */
    private function get($address)
    {
        $answer = Http::sendHttpRequestBy(
            Http::getTransportMethod(),
            $address,
            self::TIMEOUT,
            null,
            null,
            null,
            0,
            false,
            false,
            false,
            true,
            'GET',
            null,
            null,
            null,
            ['Accept: application/rdap+json, application/json']
        );
        $body = json_decode(is_array($answer) && isset($answer['data']) ? (string) $answer['data'] : '', true);

        return ['status' => (int) ($answer['status'] ?? 0), 'body' => is_array($body) ? $body : []];
    }
}
