<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Piwik\Piwik;

/**
 * The dates on which the domain and the SSL certificate of a website expire.
 *
 * @method static \Piwik\Plugins\DomainExpiry\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    /**
     * Returns the dates last read for each address of a website. It reads nothing from outside Matomo.
     *
     * @param int $idSite
     * @return array
     */
    public function getExpiry($idSite)
    {
        Piwik::checkUserHasViewAccess($idSite);

        return array_map(static function ($row) {
            unset($row['sites']);

            foreach (['domain_expires', 'certificate_expires', 'checked'] as $time) {
                $row[$time] = $row[$time] === null ? null : gmdate('Y-m-d\TH:i:s\Z', $row[$time]);
            }

            return $row;
        }, (new Watch())->rows((int) $idSite));
    }
}
