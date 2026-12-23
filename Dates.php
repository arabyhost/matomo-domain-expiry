<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Piwik\Option;
use Piwik\Plugins\SitesManager\Model as SitesModel;

/**
 * The addresses of the websites in Matomo, and the dates last read for them.
 */
class Dates
{
    public const OPTION = 'DomainExpiry.dates';

    /** @var array{hosts: array, domains: array, warned: array} */
    private $data;

    public function __construct()
    {
        $data = json_decode((string) Option::get(self::OPTION), true);
        $this->data = (is_array($data) ? $data : []) + ['hosts' => [], 'domains' => [], 'warned' => []];
    }

    public function save()
    {
        Option::set(self::OPTION, json_encode($this->data));
    }

    /**
     * @return array<string, int[]> each host, as "example.org" or "example.org:8443", and the websites that use it
     */
    public function hosts()
    {
        $model = new SitesModel();
        $hosts = [];

        foreach ($model->getAllSites() as $site) {
            foreach ($model->getSiteUrlsFromId($site['idsite']) as $url) {
                $host = self::host($url);

                if ($host !== null) {
                    $hosts[$host][(int) $site['idsite']] = (int) $site['idsite'];
                }
            }
        }

        return array_map('array_values', $hosts);
    }

    /**
     * The host of an address, or null when it cannot have a domain: an IP address, "localhost", a name inside a network.
     */
    public static function host($url)
    {
        $url = trim((string) $url);
        $parts = parse_url(strpos($url, '://') === false ? 'https://' . $url : $url);
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $host)) {
            $host = (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        }

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        if (strlen($host) > 253 || !preg_match("/^(?:$label\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/", $host)) {
            return null;
        }

        if (preg_match('/\.(?:local|localhost|test|example|invalid|internal|intranet|lan|home|corp|onion|arpa)$/', $host)) {
            return null;
        }

        $port = ($parts['scheme'] ?? '') === 'https' ? (int) ($parts['port'] ?? 443) : 443;

        return $port === 443 ? $host : $host . ':' . $port;
    }

    /**
     * What is known about a host.
     *
     * @return array{host: string, domain: ?string, domain_expires: ?int, domain_note: string, certificate_expires: ?int, certificate_note: string, checked: ?int}
     */
    public function of($host)
    {
        $read = $this->data['hosts'][$host] ?? [];
        $domain = $read['domain'] ?? null;
        $registered = $this->data['domains'][$domain ?? $this->name($host)] ?? [];

        return [
            'host' => $host,
            'domain' => $domain,
            'domain_expires' => $registered['expires'] ?? null,
            'domain_note' => $registered['note'] ?? 'waiting',
            'certificate_expires' => $read['expires'] ?? null,
            'certificate_note' => $read['note'] ?? 'waiting',
            'checked' => $read['checked'] ?? null,
        ];
    }

    public function name($host)
    {
        return explode(':', $host)[0];
    }

    /** @return array one of "hosts", "domains", "warned" */
    public function all($what)
    {
        return $this->data[$what];
    }

    public function set($what, $name, array $value)
    {
        $this->data[$what][$name] = $value;
    }

    /**
     * Forgets what no website uses any more.
     */
    public function keep($what, array $names)
    {
        $this->data[$what] = array_intersect_key($this->data[$what], array_flip($names));
    }
}
