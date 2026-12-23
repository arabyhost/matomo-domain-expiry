<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Piwik\Nonce;
use Piwik\Piwik;
use Piwik\SettingsPiwik;
use Piwik\Url;

class Controller extends \Piwik\Plugin\ControllerAdmin
{
    public const NONCE = 'DomainExpiry.check';

    /** Seconds the button may take. */
    public const SECONDS = 20;

    public function index()
    {
        Piwik::checkUserHasSuperUserAccess();

        return $this->renderTemplate('index', [
            'rows' => (new Watch())->table(),
            'nonce' => Nonce::getNonce(self::NONCE),
            'internet' => SettingsPiwik::isInternetEnabled(),
        ]);
    }

    /**
     * The button "Check now".
     */
    public function check()
    {
        Piwik::checkUserHasSuperUserAccess();
        $nonce = $_POST['nonce'] ?? '';
        Nonce::checkNonce(self::NONCE, is_string($nonce) ? $nonce : '');

        (new Watch())->read(self::SECONDS, true);
        Url::redirectToUrl('index.php' . Url::getCurrentQueryStringWithParametersModified(['action' => 'index']));
    }
}
