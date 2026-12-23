<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Piwik\Option;

class DomainExpiry extends \Piwik\Plugin
{
    public function uninstall()
    {
        Option::delete(Dates::OPTION);
    }
}
