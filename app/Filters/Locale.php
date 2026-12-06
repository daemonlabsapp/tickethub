<?php

namespace App\Filters;

use App\Libraries\Settings;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Picks the locale for this request, in order of preference:
 *   1. ?lang=xx on the URL (stored in the session, then stripped with a redirect)
 *   2. the session's saved 'locale' (so a choice lasts for the browser session)
 *   3. the browser's Accept-Language, when it names a supported locale
 *   4. the Settings key app_locale (site default, set on Admin → Business hours
 *      → Default language)
 *   5. Config\App::$defaultLocale.
 *
 * Steps 2–5 are pick(). Accept-Language is matched here rather than read back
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
    public function before(RequestInterface $request, $arguments = null)
    {
        $config    = config('App');
        $supported = $config->supportedLocales;

        // 1. Explicit choice on the URL.
        $chosen = $request->getGet('lang');
        if (is_string($chosen) && in_array($chosen, $supported, true)) {
            session()->set('locale', $chosen);
            self::apply($request, $chosen);

            // Drop the parameter so it does not stick to pagination/filter links.
            if ($request->getMethod() === 'GET' || $request->getMethod() === 'get') {
                $uri = clone $request->getUri();
                $uri->stripQuery('lang');

                return redirect()->to((string) $uri);
            }

            return null;
        }

        $session = session()->get('locale');
        $browser = self::fromAcceptLanguage($request->getHeaderLine('Accept-Language'), $supported);

        // Site default from Settings, only needed when nothing better applies
        // (guarded: the DB may be unavailable on early requests).
        $siteDefault = null;
        if (! (is_string($session) && in_array($session, $supported, true)) && $browser === null) {
            try {
                $siteDefault = Settings::get('app_locale', '');
            } catch (Throwable) {
                $siteDefault = null;
            }
        }

        self::apply($request, self::pick(
            is_string($session) ? $session : null,
            $browser,
            is_string($siteDefault) ? $siteDefault : null,
            $supported,
            $config->defaultLocale,
        ));

        return null;
    }

    /**
     * Steps 2–5: session choice > browser language (already matched) > site
     * default > config default. Unsupported values are skipped.
     *
     * @param list<string> $supported
     */
    public static function pick(?string $session, ?string $browser, ?string $siteDefault, array $supported, string $configDefault): string
    {
        foreach ([$session, $browser, $siteDefault] as $candidate) {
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

    /** Set the locale on the request and on the (possibly already instantiated) language service. */
    private static function apply(RequestInterface $request, string $locale): void
    {
        $request->setLocale($locale);
        service('language')->setLocale($request->getLocale());
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
