<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Exception;
use Piwik\Piwik;
use Piwik\Settings\FieldConfig;
use Piwik\Settings\Plugin\SystemSetting;

class SystemSettings extends \Piwik\Settings\Plugin\SystemSettings
{
    /** @var SystemSetting */
    public $domainDays;

    /** @var SystemSetting */
    public $certificateDays;

    /** @var SystemSetting */
    public $emails;

    protected function init()
    {
        $this->domainDays = $this->days('domainDays', '30, 14, 7, 3, 1', 'DomainExpiry_DomainDays');
        $this->certificateDays = $this->days('certificateDays', '7, 3, 1', 'DomainExpiry_CertificateDays');
        $this->emails = $this->makeSetting('emails', '', FieldConfig::TYPE_STRING, function (FieldConfig $field) {
            $field->title = Piwik::translate('DomainExpiry_Emails');
            $field->description = Piwik::translate('DomainExpiry_EmailsHelp');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->validate = function ($value) {
                foreach (self::list($value) as $email) {
                    if (!Piwik::isValidEmailString($email)) {
                        throw new Exception(Piwik::translate('DomainExpiry_NotAnEmail', $email));
                    }
                }
            };
        });
    }

    private function days($name, $default, $title)
    {
        return $this->makeSetting($name, $default, FieldConfig::TYPE_STRING, function (FieldConfig $field) use ($title) {
            $field->title = Piwik::translate($title);
            $field->description = Piwik::translate('DomainExpiry_DaysHelp');
            $field->uiControl = FieldConfig::UI_CONTROL_TEXT;
            $field->validate = function ($value) {
                foreach (self::list($value) as $day) {
                    if (!ctype_digit($day) || (int) $day > 365) {
                        throw new Exception(Piwik::translate('DomainExpiry_NotADay', $day));
                    }
                }

                if (self::list($value) === []) {
                    throw new Exception(Piwik::translate('DomainExpiry_DaysHelp'));
                }
            };
        });
    }

    /** @return int[] */
    public function steps(SystemSetting $setting)
    {
        return array_map('intval', self::list($setting->getValue())) ?: [7];
    }

    /** @return string[] */
    public function people()
    {
        return self::list($this->emails->getValue()) ?: array_values(array_unique(Piwik::getAllSuperUserAccessEmailAddresses()));
    }

    private static function list($text)
    {
        return array_values(array_unique(array_filter(preg_split('/[\s,;]+/', (string) $text), 'strlen')));
    }
}
