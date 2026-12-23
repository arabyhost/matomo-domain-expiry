<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry\Widgets;

use Piwik\Common;
use Piwik\Piwik;
use Piwik\Plugins\DomainExpiry\Watch;
use Piwik\Widget\Widget;
use Piwik\Widget\WidgetConfig;

class GetExpiry extends Widget
{
    public static function configure(WidgetConfig $config)
    {
        $config->setCategoryId('DomainExpiry_Title');
        $config->setName('DomainExpiry_Title');
        $config->setOrder(99);
    }

    public function render()
    {
        $idSite = Common::getRequestVar('idSite', 0, 'int');
        Piwik::checkUserHasViewAccess($idSite);

        return $this->renderTemplate('widget', ['rows' => (new Watch())->table($idSite)]);
    }
}
