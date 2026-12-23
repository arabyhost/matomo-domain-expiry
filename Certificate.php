<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

/**
 * Reads the certificate a website shows to its visitors.
 */
class Certificate
{
    public const TIMEOUT = 8;

    /**
     * @param string $host "example.org" or "example.org:8443"
     * @return array{expires: ?int, note: string} the note is empty, or "none" when no certificate could be read
     */
    public function read($host)
    {
        [$name, $port] = explode(':', $host) + [1 => '443'];
        // The date of an expired or wrong certificate is exactly what is wanted, so it is not refused here. Nothing is sent.
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'SNI_enabled' => true,
            'peer_name' => $name,
        ]]);
        $connection = @stream_socket_client("ssl://$name:$port", $code, $reason, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);

        if ($connection === false) {
            return ['expires' => null, 'note' => 'none'];
        }

        $options = stream_context_get_params($connection)['options'];
        fclose($connection);
        $certificate = isset($options['ssl']['peer_certificate']) ? openssl_x509_parse($options['ssl']['peer_certificate']) : false;

        return empty($certificate['validTo_time_t'])
            ? ['expires' => null, 'note' => 'none']
            : ['expires' => (int) $certificate['validTo_time_t'], 'note' => ''];
    }
}
