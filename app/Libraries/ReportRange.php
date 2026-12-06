<?php

declare(strict_types=1);

namespace App\Libraries;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;

/**
 * The window the Reports page covers: one of the fixed presets ("last 30
 * days", counted back from now in seconds, exactly as the page always has) or
 * a custom From–To pair of calendar dates read from the query string.
 *
 * Custom dates are days in the display timezone (Admin → Display timezone;
 * storage stays UTC): From starts at 00:00 local and To runs to the end of
 * that day, so [start, end) is half-open in Unix seconds. Bad input never
 * throws: it falls back to the default preset with an error to show.
 *
 * Pure: no database, no request, no clock unless one is passed in.
 */
final class ReportRange
{
    /**
     * Preset windows in days => label. Order is the order of the menu.
     */
    public const PRESETS = [
        7   => 'Last 7 days',
        30  => 'Last 30 days',
        90  => 'Last 90 days',
        180 => 'Last 6 months',
        365 => 'Last 12 months',
    ];

    public const DEFAULT_PRESET = 30;

    /**
     * Longest custom range, in years.
     */
    public const MAX_YEARS = 3;

    /**
     * Up to this many days the time series is daily, up to WEEKLY_MAX_DAYS weekly, then monthly.
     */
    public const DAILY_MAX_DAYS = 31;

    public const WEEKLY_MAX_DAYS = 184; // six calendar months at their longest

    /**
     * @var list<array{start:int,end:int,label:string,title:string}>|null
     */
    private ?array $bucketCache = null;

    private function __construct(
        /**
         * Preset length in days, or 0 for a custom range.
         */
        public readonly int $preset,
        /**
         * First second inside the window (Unix time).
         */
        public readonly int $start,
        /**
         * First second after the window; null for presets, which run up to now and beyond.
         */
        public readonly ?int $end,
        public readonly int $now,
        public readonly DateTimeZone $tz,
        /**
         * Custom range only: Y-m-d in $tz, inclusive at both ends (To after clamping).
         */
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        /**
         * range=custom was asked for (even if it fell back): keep the date fields on screen.
         */
        public readonly bool $customRequested = false,
        /**
         * Why the custom dates were rejected; the window is then the default preset.
         */
        public readonly ?string $error = null,
        /**
         * A correction that was applied, such as a future To clamped to today.
         */
        public readonly ?string $notice = null,
        /**
         * What was typed, to put back in the fields after an error.
         */
        public readonly string $rawFrom = '',
        public readonly string $rawTo = '',
    ) {
    }

    /**
     * Read ?range=7|30|90|180|365 or ?range=custom&from=Y-m-d&to=Y-m-d.
     *
     * @param array<string,mixed> $query the GET parameters
     */
    public static function fromQuery(array $query, DateTimeZone $tz, ?int $now = null): self
    {
        $now ??= time();
        $range = is_string($query['range'] ?? null) ? trim($query['range']) : '';

        if ($range === 'custom') {
            return self::custom(
                is_string($query['from'] ?? null) ? trim($query['from']) : '',
                is_string($query['to'] ?? null) ? trim($query['to']) : '',
                $tz,
                $now,
            );
        }

        // Unchanged from the presets-only page: anything unknown is 30 days.
        return self::preset((int) ($range ?: self::DEFAULT_PRESET), $tz, $now);
    }

    public static function preset(int $days, DateTimeZone $tz, ?int $now = null): self
    {
        $now ??= time();
        $days = array_key_exists($days, self::PRESETS) ? $days : self::DEFAULT_PRESET;

        return new self($days, $now - $days * 86400, null, $now, $tz);
    }

    public static function custom(string $rawFrom, string $rawTo, DateTimeZone $tz, ?int $now = null): self
    {
        $now ??= time();
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);

        $fail = static function (string $why) use ($tz, $now, $rawFrom, $rawTo): self {
            $d = self::preset(self::DEFAULT_PRESET, $tz, $now);

            return new self($d->preset, $d->start, $d->end, $now, $tz, null, null, true, $why, null, $rawFrom, $rawTo);
        };

        if ($rawFrom === '' && $rawTo === '') {
            // "Custom…" just picked from the menu: start from the last 30
            // calendar days so the fields are filled in and the page has data.
            $from = $today->modify('-' . (self::DEFAULT_PRESET - 1) . ' days');

            return self::build($from, $today, $tz, $now, null, $rawFrom, $rawTo);
        }

        $from = self::parseDate($rawFrom, $tz);
        $to   = self::parseDate($rawTo, $tz);
        if ($from === null || $to === null) {
            return $fail(self::t('Reports.range.badDates', 'Enter both dates as real calendar dates (YYYY-MM-DD). Showing the last 30 days instead.'));
        }
        if ($from > $to) {
            return $fail(self::t('Reports.range.fromAfterTo', 'The From date is after the To date. Showing the last 30 days instead.'));
        }
        if ($from > $today) {
            return $fail(self::t('Reports.range.fromFuture', 'The From date is in the future. Showing the last 30 days instead.'));
        }

        $notice = null;
        if ($to > $today) {
            $to     = $today;
            $notice = self::t('Reports.range.toClamped', 'The To date was in the future, so the report runs to today.');
        }
        if ($from < $to->modify('-' . self::MAX_YEARS . ' years')) {
            return $fail(self::t('Reports.range.tooLong', 'A custom range can cover at most {0} years. Showing the last 30 days instead.', [self::MAX_YEARS]));
        }

        return self::build($from, $to, $tz, $now, $notice, $rawFrom, $rawTo);
    }

    private static function build(DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $tz, int $now, ?string $notice, string $rawFrom, string $rawTo): self
    {
        // Midnight to midnight in local time, so a DST change makes the day
        // 23 or 25 hours long rather than shifting the boundary.
        $start = $from->setTime(0, 0)->getTimestamp();
        $end   = $to->modify('+1 day')->setTime(0, 0)->getTimestamp();

        return new self(0, $start, $end, $now, $tz, $from->format('Y-m-d'), $to->format('Y-m-d'), true, null, $notice, $rawFrom, $rawTo);
    }

    /**
     * A strict Y-m-d calendar date at local midnight, or null (2026-02-30, 2026-2-1, "yesterday" are all null).
     */
    public static function parseDate(string $raw, DateTimeZone $tz): ?DateTimeImmutable
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
            return null;
        }
        [, $y, $mo, $d] = array_map('intval', $m);
        if ($y < 1970 || ! checkdate($mo, $d, $y)) {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);

        return $dt === false ? null : $dt;
    }

    public function isCustom(): bool
    {
        return $this->preset === 0;
    }

    /**
     * Value for the range menu: the preset's days, or "custom".
     */
    public function key(): string
    {
        return $this->isCustom() ? 'custom' : (string) $this->preset;
    }

    /**
     * GET parameters that reproduce this window (for the export link, bookmarks).
     */
    public function query(): array
    {
        return $this->isCustom()
            ? ['range' => 'custom', 'from' => $this->from, 'to' => $this->to]
            : ['range' => $this->preset];
    }

    /**
     * Length in days: the preset's, or the number of calendar days From–To inclusive.
     */
    public function days(): int
    {
        if (! $this->isCustom()) {
            return $this->preset;
        }

        return (int) (new DateTimeImmutable($this->from, $this->tz))->diff(new DateTimeImmutable($this->to, $this->tz))->days + 1;
    }

    /**
     * The window in words, in the current locale: "Last 30 days",
     * "1 March 2026 to 15 April 2026", "4 July 2026".
     */
    public function label(): string
    {
        if (! $this->isCustom()) {
            return self::t('Reports.range.preset.' . $this->preset, self::PRESETS[$this->preset]);
        }
        [$from, $to] = $this->customDates();

        return $to === null ? $from : self::t('Reports.range.between', '{from} to {to}', ['from' => $from, 'to' => $to]);
    }

    /**
     * The window as a phrase that fits inside a sentence: "in the last 30 days",
     * "on 4 July 2026", "from 1 March to 15 April 2026".
     */
    public function during(): string
    {
        if (! $this->isCustom()) {
            return self::t('Reports.range.during.' . $this->preset, 'in the ' . mb_strtolower(self::PRESETS[$this->preset]));
        }
        [$from, $to] = $this->customDates();

        return $to === null
            ? self::t('Reports.range.duringOn', 'on {0}', [$from])
            : self::t('Reports.range.duringBetween', 'from {from} to {to}', ['from' => $from, 'to' => $to]);
    }

    /**
     * The custom range's ends as display dates: [day] for a single day, else
     * [from, to] with the year left off From when both fall in the same year.
     *
     * @return array{0:string,1:?string}
     */
    private function customDates(): array
    {
        $f = new DateTimeImmutable($this->from, $this->tz);
        $t = new DateTimeImmutable($this->to, $this->tz);
        if ($this->from === $this->to) {
            return [self::fmt($f, 'j F Y', 'd MMMM y'), null];
        }

        return [
            $f->format('Y') === $t->format('Y') ? self::fmt($f, 'j F', 'd MMMM') : self::fmt($f, 'j F Y', 'd MMMM y'),
            self::fmt($t, 'j F Y', 'd MMMM y'),
        ];
    }

    /**
     * A UI string in the current locale, or the English $fallback (with
     * {placeholders} filled in) when the language layer has no such line.
     */
    private static function t(string $key, string $fallback, array $args = []): string
    {
        if (function_exists('lang')) {
            $out = lang($key, $args);
            if (is_string($out) && $out !== '' && $out !== $key) {
                return $out;
            }
        }
        $pairs = [];

        foreach ($args as $k => $v) {
            $pairs['{' . $k . '}'] = (string) $v;
        }

        return strtr($fallback, $pairs);
    }

    /**
     * A date: the PHP pattern in English, the ICU pattern (localised names) in other locales.
     */
    private static function fmt(DateTimeImmutable $d, string $php, string $icu): string
    {
        $locale = function_exists('service') ? (string) service('language')->getLocale() : 'en';
        if ($locale === '' || $locale === 'en' || ! class_exists(IntlDateFormatter::class)) {
            return $d->format($php);
        }
        $f   = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $d->getTimezone(), null, $icu);
        $out = $f->format($d);

        return $out === false ? $d->format($php) : $out;
    }

    /**
     * Is this Unix timestamp inside the window?
     */
    public function containsTs(int $ts): bool
    {
        return $ts >= $this->start && ($this->end === null || $ts < $this->end);
    }

    /**
     * Time-series bucket for this window: "day", "week" or "month".
     */
    public function bucket(): string
    {
        return self::chooseBucket($this->days());
    }

    public static function chooseBucket(int $days): string
    {
        if ($days <= self::DAILY_MAX_DAYS) {
            return 'day';
        }

        return $days <= self::WEEKLY_MAX_DAYS ? 'week' : 'month';
    }

    /**
     * Consecutive buckets covering the window, cut at local midnight (weeks
     * start on Monday, months on the 1st) and clipped to the window's ends.
     * A preset window ends now.
     *
     * @return list<array{start:int,end:int,label:string,title:string}>
     */
    public function buckets(): array
    {
        if ($this->bucketCache !== null) {
            return $this->bucketCache;
        }
        $unit  = $this->bucket();
        $last  = $this->end ?? $this->now;
        $local = (new DateTimeImmutable('@' . $this->start))->setTimezone($this->tz)->setTime(0, 0);
        $c     = match ($unit) {
            'week'  => $local->modify('-' . ((int) $local->format('N') - 1) . ' days'),
            'month' => $local->modify('first day of this month'),
            default => $local,
        };
        $step = ['day' => '+1 day', 'week' => '+1 week', 'month' => 'first day of next month'][$unit];

        $out = [];

        while ($c->getTimestamp() < $last) {
            $next  = $c->modify($step)->setTime(0, 0);
            $s     = max($c->getTimestamp(), $this->start);
            $sd    = (new DateTimeImmutable('@' . $s))->setTimezone($this->tz);
            $out[] = [
                'start' => $s,
                'end'   => min($next->getTimestamp(), $last),
                'label' => $unit === 'month' ? self::fmt($c, 'M Y', 'MMM y') : self::fmt($sd, 'j M', 'd MMM'),
                'title' => match ($unit) {
                    'day'   => self::fmt($sd, 'D j M Y', 'EEE d MMM y'),
                    'week'  => self::t('Reports.range.weekOf', 'Week of {0}', [self::fmt($sd, 'j M Y', 'd MMM y')]),
                    default => self::fmt($c, 'F Y', 'MMMM y'), // month
                },
            ];
            $c = $next;
        }

        return $this->bucketCache = $out;
    }

    /**
     * Index into buckets() for a UTC timestamp, or null when it falls outside them.
     */
    public function bucketIndex(int $ts): ?int
    {
        $b  = $this->buckets();
        $lo = 0;
        $hi = count($b) - 1;

        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($ts < $b[$mid]['start']) {
                $hi = $mid - 1;
            } elseif ($ts >= $b[$mid]['end']) {
                $lo = $mid + 1;
            } else {
                return $mid;
            }
        }

        return null;
    }
}
