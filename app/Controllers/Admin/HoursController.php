<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\Audit;
use App\Libraries\Settings;
use CodeIgniter\HTTP\RedirectResponse;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Admin → Business hours: the calendars SLA clocks run on, and the two
 * site-wide settings shown on the same tab (time zone, language).
 */
class HoursController extends AdminBaseController
{
    /**
     * Holiday dates are what the SLA clock actually skips, so they are stored as
     * a JSON array of YYYY-MM-DD. Accepts a comma- or newline-separated list and
     * quietly drops anything that is not a real date.
     */
    private function holidayDates(?string $raw): string
    {
        $out = [];

        foreach (preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) as $bit) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $bit);
            if ($d && $d->format('Y-m-d') === $bit) {
                $out[$bit] = true;
            }
        }
        $dates = array_keys($out);
        sort($dates);

        return json_encode($dates);
    }

    public function create(): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.hours.nameRequired'), 'warn');
        } else {
            $this->db->table('business_hours')->insert([
                'name'          => $p['name'], 'tz' => ($p['tz'] ?? '') ?: 'UTC', 'days' => ($p['days'] ?? '') ?: 'Mon-Fri',
                'time_range'    => ($p['time_range'] ?? '') ?: '09:00 - 17:00', 'holidays' => ($p['holidays'] ?? '') ?: 'None',
                'holiday_dates' => $this->holidayDates($p['holiday_dates'] ?? ''),
            ]);
            Audit::log('admin.hours_added', $p['name']);
            $this->toast(lang('Admin.msg.hours.added'));
        }

        return redirect()->to('/app/admin/hours');
    }

    public function update(int $id): RedirectResponse
    {
        $p = $this->request->getPost();
        if (empty($p['name'])) {
            $this->toast(lang('Admin.msg.hours.nameRequired'), 'warn');
        } else {
            $this->db->table('business_hours')->where('id', $id)->update([
                'name'          => $p['name'], 'tz' => ($p['tz'] ?? '') ?: 'UTC', 'days' => ($p['days'] ?? '') ?: 'Mon-Fri',
                'time_range'    => ($p['time_range'] ?? '') ?: '09:00 - 17:00', 'holidays' => ($p['holidays'] ?? '') ?: 'None',
                'holiday_dates' => $this->holidayDates($p['holiday_dates'] ?? ''),
            ]);
            Audit::log('admin.hours_updated', $p['name']);
            $this->toast(lang('Admin.msg.hours.updated'));
        }

        return redirect()->to('/app/admin/hours');
    }

    public function saveLocale(): RedirectResponse
    {
        $locale = (string) $this->request->getPost('app_locale');
        if (! in_array($locale, config('App')->supportedLocales, true)) {
            $this->toast(lang('Admin.msg.hours.localeUnavailable'), 'warn');
        } else {
            Settings::set('app_locale', $locale);
            Audit::log('admin.locale_changed', $locale);
            $this->toast(lang('Admin.msg.hours.localeSet', [strtoupper($locale)]));
        }

        return redirect()->to('/app/admin/hours');
    }

    public function saveTimezone(): RedirectResponse
    {
        $tz = (string) $this->request->getPost('app_timezone');

        try {
            new DateTimeZone($tz);
            Settings::set('app_timezone', $tz);
            Audit::log('admin.timezone_changed', $tz);
            $this->toast(lang('Admin.msg.hours.timezoneSet', [$tz]));
        } catch (Throwable) {
            $this->toast(lang('Admin.msg.hours.timezoneInvalid'), 'warn');
        }

        return redirect()->to('/app/admin/hours');
    }
}
