<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

class Tasks extends \Piwik\Plugin\Tasks
{
    /** Seconds one night may take. What is left is read the next night, the oldest first. */
    public const SECONDS = 900;

    public function schedule()
    {
        $this->daily('check', null, self::LOWEST_PRIORITY);
    }

    public function check()
    {
        $watch = new Watch();
        $watch->read(self::SECONDS);
        $watch->warn();
    }
}
