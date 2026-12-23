<?php

/**
 * Domain Expiry, a plugin for Matomo.
 *
 * @link    https://github.com/arabyhost/matomo-domain-expiry
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DomainExpiry;

use Exception;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Mail;
use Piwik\Piwik;
use Piwik\SettingsPiwik;
use Piwik\Translation\Translator;
use Piwik\View;

/**
 * Reads the dates that are due, and writes to the people who want to know.
 */
class Watch
{
    /** A date this many days away, or closer, is read every day; a later one every week. */
    public const SOON = 60;

    /** @var Dates */
    private $dates;

    public function __construct(?Dates $dates = null)
    {
        $this->dates = $dates ?: new Dates();
    }

    /**
     * @param int $seconds how long it may take; the rest is read the next time
     * @param bool $all read also what is not due yet
     * @return int how many websites are left to read
     */
    public function read($seconds, $all = false)
    {
        if (!SettingsPiwik::isInternetEnabled()) {
            return 0;
        }

        $end = microtime(true) + $seconds;
        $start = Date::getNowTimestamp();
        $hosts = array_keys($this->dates->hosts());
        $left = 0;
        $done = [];
        $registry = new Registry();
        $certificate = new Certificate();

        $this->dates->keep('hosts', $hosts);
        // First the ones never read, then the ones read the longest ago.
        usort($hosts, function ($a, $b) {
            return (int) $this->dates->of($a)['checked'] <=> (int) $this->dates->of($b)['checked'];
        });

        foreach ($hosts as $host) {
            $known = $this->dates->of($host);

            if (!$all && !$this->due($known, $start)) {
                continue;
            }

            if (microtime(true) > $end) {
                $left++;
                continue;
            }

            $name = $this->dates->name($host);
            $domain = $this->under($name, $done);

            if ($domain === null) {
                $answer = $registry->read($name);

                if ($answer['note'] === 'unreachable' && $known['domain'] !== null) {
                    // A registry that is down for a day does not erase the date it gave before.
                    $domain = $known['domain'];
                } else {
                    $domain = $answer['domain'];
                    $this->dates->set('domains', $domain ?? $name, ['expires' => $answer['expires'], 'note' => $answer['note']]);
                }

                if ($domain !== null) {
                    $done[] = $domain;
                }
            }

            $this->dates->set('hosts', $host, $certificate->read($host) + ['domain' => $domain, 'checked' => $start]);
        }

        $this->dates->keep('domains', array_merge(array_column($this->dates->all('hosts'), 'domain'), array_map([$this->dates, 'name'], $hosts)));
        $this->dates->save();

        return $left;
    }

    /** The domain, of those just read, that a name belongs to. */
    private function under($name, array $domains)
    {
        foreach ($domains as $domain) {
            if (substr('.' . $name, -strlen($domain) - 1) === '.' . $domain) {
                return $domain;
            }
        }

        return null;
    }

    private function due(array $known, $now)
    {
        if ($known['checked'] === null) {
            return true;
        }

        $nearest = min($known['domain_expires'] ?? PHP_INT_MAX, $known['certificate_expires'] ?? PHP_INT_MAX);
        $every = $nearest === PHP_INT_MAX || $nearest - $now <= self::SOON * 86400 ? 1 : 7;

        return $now - $known['checked'] >= $every * 86400 - 3600;
    }

    /**
     * Writes one email about everything that came closer to its date than the days chosen in the settings.
     * Each step is told once; a renewed domain or certificate starts again.
     */
    public function warn()
    {
        $settings = new SystemSettings();
        $now = Date::getNowTimestamp();
        $steps = ['domain' => $settings->steps($settings->domainDays), 'certificate' => $settings->steps($settings->certificateDays)];
        $news = $seen = [];

        foreach ($this->rows() as $row) {
            foreach ($steps as $what => $days) {
                $expires = $row[$what . '_expires'];
                $name = $what . ' ' . ($what === 'domain' ? $row['domain'] : $row['host']);

                if (isset($seen[$name])) {
                    continue;
                }

                $seen[$name] = true;

                if ($expires === null) {
                    continue;
                }

                $left = (int) floor(($expires - $now) / 86400);
                $step = $this->step($left, $days);
                $told = $this->dates->all('warned')[$name] ?? null;

                if ($step === null || ($told !== null && $told['expires'] === $expires && $told['step'] <= $step)) {
                    continue;
                }

                $news[] = ['what' => $what, 'name' => $what === 'domain' ? $row['domain'] : $row['host'], 'expires' => $expires, 'days' => $left];
                $this->dates->set('warned', $name, ['expires' => $expires, 'step' => $step]);
            }
        }

        $this->dates->keep('warned', array_keys($seen));

        if ($news !== [] && $this->write($news, $settings->people())) {
            $this->dates->save();
        }

        return $news;
    }

    /**
     * The smallest of the chosen days that has been reached: 9 days left and [30, 14, 7] give 14. An expired one gives -1.
     */
    private function step($left, array $days)
    {
        if ($left < 0) {
            return -1;
        }

        $reached = array_filter($days, static function ($day) use ($left) {
            return $left <= $day;
        });

        return $reached === [] ? null : min($reached);
    }

    private function write(array $news, array $people)
    {
        usort($news, static function ($a, $b) {
            return $a['expires'] <=> $b['expires'];
        });
        $first = $news[0];
        $subject = count($news) > 1
            ? Piwik::translate('DomainExpiry_SubjectMany', count($news))
            : Piwik::translate('DomainExpiry_Subject' . ($first['days'] < 0 ? 'Expired' : 'Soon') . ucfirst($first['what']), [$first['name'], Date::factory($first['expires'])->getLocalized(Date::DATE_FORMAT_LONG)]);
        $language = StaticContainer::get(Translator::class)->getCurrentLanguage();
        $sent = false;

        foreach ($people as $person) {
            $view = new View('@DomainExpiry/email');
            $view->news = $this->readable($news);
            $view->direction = in_array($language, ['ar', 'fa', 'he', 'ur', 'ckb'], true) ? 'rtl' : 'ltr';
            $view->address = SettingsPiwik::getPiwikUrl() . 'index.php?module=DomainExpiry&action=index';

            $mail = new Mail();
            $mail->setDefaultFromPiwik();
            $mail->addTo($person);
            $mail->setSubject($subject);
            $mail->setWrappedHtmlBody($view);

            try {
                $sent = $mail->send() !== false || $sent;
            } catch (Exception $e) {
                // What could not be sent is not marked as told, so the next night tries again.
                StaticContainer::get(LoggerInterface::class)->warning('DomainExpiry could not send an email: {exception}', ['exception' => $e]);
            }
        }

        return $sent;
    }

    private function readable(array $news)
    {
        foreach ($news as &$one) {
            $one['date'] = Date::factory($one['expires'])->getLocalized(Date::DATE_FORMAT_LONG);
        }

        return $news;
    }

    /**
     * Everything known, the nearest date first.
     *
     * @param int|null $idSite only this website's
     */
    public function rows($idSite = null)
    {
        $rows = [];

        foreach ($this->dates->hosts() as $host => $sites) {
            if ($idSite === null || in_array((int) $idSite, $sites, true)) {
                $rows[] = $this->dates->of($host) + ['sites' => $sites];
            }
        }

        usort($rows, static function ($a, $b) {
            $nearest = static function ($row) {
                return min($row['domain_expires'] ?? PHP_INT_MAX, $row['certificate_expires'] ?? PHP_INT_MAX);
            };

            return [$nearest($a), $a['host']] <=> [$nearest($b), $b['host']];
        });

        return $rows;
    }

    /**
     * The same rows with what a page shows: dates in the reader's language, days left and how pressing it is.
     */
    public function table($idSite = null)
    {
        $now = Date::getNowTimestamp();
        $settings = new SystemSettings();

        return array_map(static function ($row) use ($now, $settings) {
            foreach (['domain' => $settings->domainDays, 'certificate' => $settings->certificateDays] as $what => $setting) {
                $expires = $row[$what . '_expires'];
                $left = $expires === null ? null : (int) floor(($expires - $now) / 86400);
                $row[$what . '_days'] = $left;
                $row[$what . '_date'] = $expires === null ? null : Date::factory($expires)->getLocalized(Date::DATE_FORMAT_SHORT);
                $row[$what . '_state'] = $left === null ? 'none' : ($left < 0 ? 'expired' : ($left <= max($settings->steps($setting)) ? 'soon' : 'fine'));
            }

            return $row;
        }, $this->rows($idSite));
    }
}
