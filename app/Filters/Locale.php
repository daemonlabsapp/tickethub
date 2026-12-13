<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\Settings;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Picks the locale for this request, in order of preference:
 *   1. ?lang=xx on the URL (stored in the session and, for a signed-in user, in
 *      users.locale; then stripped with a redirect). ?lang=auto forgets both.
 *   2. the session's saved 'locale' (so a choice lasts for the browser session)
 *   3. the signed-in user's saved preference (users.locale; NULL = Automatic)
 *   4. the browser's Accept-Language, when it names a supported locale
 *   5. the Settings key app_locale (site default, set on Admin → Business hours
 *      → Default language)
 *   6. Config\App::$defaultLocale.
 *
 * Steps 2–6 are pick(). Accept-Language is matched here rather than read back
 * from IncomingRequest::getLocale(), because CodeIgniter's negotiation falls back
 * to $defaultLocale when nothing matches and so can't tell "the browser asked for
 * English" from "the browser asked for something we don't have".
 *
 * Register in app/Config/Filters.php:
 *   $aliases['locale'] = \App\Filters\Locale::class;
 *   $globals['before'][] = 'locale';   // or 'locale' => ['except' => ['api/*']]
 */
class Locale implements FilterInterface
{
    /**
     * Did this request come from one of our own pages (or the address bar)?
     * Sec-Fetch-Site where the browser sends it, else the Referer's host.
     */
    public static function sameSite(IncomingRequest $request): bool
    {
        $site = strtolower($request->getHeaderLine('Sec-Fetch-Site'));
        if ($site !== '') {
            return in_array($site, ['same-origin', 'none'], true);
        }
        $referer = $request->getHeaderLine('Referer');
        if ($referer === '') {
            return false;
        }

        return strtolower((string) parse_url($referer, PHP_URL_HOST)) === strtolower((string) parse_url(site_url(), PHP_URL_HOST));
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }
        $config    = config('App');
        $supported = $config->supportedLocales;

        // 1. Explicit choice on the URL; "auto" goes back to Automatic.
        $chosen = $request->getGet('lang');
        if (is_string($chosen) && ($chosen === 'auto' || in_array($chosen, $supported, true))) {
            // The account's saved language changes only when the person chose it
            // here: a link or image on another site must not change it (a GET
            // carries no CSRF token). The session follows either way.
            $persist = self::sameSite($request);
            if ($chosen === 'auto') {
                session()->remove('locale');
                if ($persist) {
                    self::saveForUser(null);
                }
                $chosen = self::pick(
                    null,
                    null,
                    self::fromAcceptLanguage($request->getHeaderLine('Accept-Language'), $supported),
                    self::siteDefault(),
                    $supported,
                    $config->defaultLocale,
                );
            } else {
                session()->set('locale', $chosen);
                if ($persist) {
                    self::saveForUser($chosen);
                }
            }
            self::apply($request, $chosen);

            // Drop the parameter so it does not stick to pagination/filter links.
            if ($request->getMethod() === 'GET' || $request->getMethod() === 'get') {
                $uri = clone $request->getUri();
                $uri->stripQuery('lang');

                return redirect()->to((string) $uri);
            }

            return null;
        }

        $session    = session()->get('locale');
        $hasSession = is_string($session) && in_array($session, $supported, true);

        // The user's saved preference and the site default are only looked up
        // when nothing earlier applies (guarded: the DB may be unavailable).
        $saved   = $hasSession ? null : self::savedForUser();
        $browser = self::fromAcceptLanguage($request->getHeaderLine('Accept-Language'), $supported);

        $siteDefault = null;
        if (! $hasSession && ! ($saved !== null && in_array($saved, $supported, true)) && $browser === null) {
            $siteDefault = self::siteDefault();
        }

        self::apply($request, self::pick(
            is_string($session) ? $session : null,
            $saved,
            $browser,
            $siteDefault,
            $supported,
            $config->defaultLocale,
        ));

        return null;
    }

    /**
     * Steps 2–6: session choice > the user's saved preference > browser language
     * (already matched) > site default > config default. Unsupported values are
     * skipped.
     *
     * @param list<string> $supported
     */
    public static function pick(?string $session, ?string $saved, ?string $browser, ?string $siteDefault, array $supported, string $configDefault): string
    {
        foreach ([$session, $saved, $browser, $siteDefault] as $candidate) {
            if (is_string($candidate) && in_array($candidate, $supported, true)) {
                return $candidate;
            }
        }

        return $configDefault;
    }

    /**
     * The best supported locale for an Accept-Language header, or null when the
     * browser asks for nothing we have. Highest q first (header order on ties);
     * a tag matches a supported locale exactly, else by its primary language
     * ("fr-CA" → "fr"). "*" and q=0 entries are ignored.
     *
     * @param list<string> $supported
     */
    public static function fromAcceptLanguage(string $header, array $supported): ?string
    {
        $tags = [];

        foreach (explode(',', $header) as $part) {
            $bits = array_map('trim', explode(';', $part));
            $tag  = strtolower(str_replace('_', '-', $bits[0]));
            if ($tag === '' || $tag === '*') {
                continue;
            }
            $q = 1.0;

            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^q\s*=\s*([0-9.]+)$/i', $param, $m)) {
                    $q = (float) $m[1];
                }
            }
            if ($q > 0) {
                $tags[] = [$tag, $q];
            }
        }
        usort($tags, static fn ($a, $b) => $b[1] <=> $a[1]); // stable: ties keep header order

        foreach ($tags as [$tag]) {
            $primary = explode('-', $tag)[0];

            foreach ($supported as $loc) {
                if (strtolower($loc) === $tag) {
                    return $loc;
                }
            }

            foreach ($supported as $loc) {
                if (explode('-', strtolower($loc))[0] === $primary) {
                    return $loc;
                }
            }
        }

        return null;
    }

    /**
     * The signed-in user's saved locale, or null for Automatic / signed out / no database.
     */
    private static function savedForUser(): ?string
    {
        $userId = (int) session()->get('user_id');
        if ($userId <= 0) {
            return null;
        }

        try {
            $row = db_connect()->table('users')->select('locale')->where('id', $userId)->get()->getRowArray();
        } catch (DatabaseException) {
            return null;
        }
        $locale = $row['locale'] ?? null;

        return is_string($locale) && $locale !== '' ? $locale : null;
    }

    /**
     * Remember the choice for the signed-in user (null = Automatic). Silent when signed out or the DB is down.
     */
    private static function saveForUser(?string $locale): void
    {
        $userId = (int) session()->get('user_id');
        if ($userId <= 0) {
            return;
        }

        try {
            db_connect()->table('users')->where('id', $userId)->update(['locale' => $locale]);
        } catch (DatabaseException) {
            // The session choice still applies for this browser.
        }
    }

    private static function siteDefault(): ?string
    {
        try {
            return Settings::get('app_locale', '');
        } catch (DatabaseException) {
            return null;
        }
    }

    /**
     * Set the locale on the request and on the (possibly already instantiated) language service.
     */
    private static function apply(IncomingRequest $request, string $locale): void
    {
        $request->setLocale($locale);
        service('language')->setLocale($request->getLocale());
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
