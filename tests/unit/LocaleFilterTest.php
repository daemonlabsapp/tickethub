<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\Locale;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Language order: explicit choice (session) > the user's saved preference
 * (users.locale) > browser Accept-Language when supported > site default
 * (app_locale) > Config\App::$defaultLocale.
 *
 * @internal
 */
final class LocaleFilterTest extends CIUnitTestCase
{
    private const SUPPORTED = ['en', 'fr'];

    public function testSessionChoiceBeatsBrowserAndSiteDefault(): void
    {
        $this->assertSame('en', Locale::pick('en', null, 'fr', 'fr', self::SUPPORTED, 'en'));
        $this->assertSame('fr', Locale::pick('fr', null, 'en', 'en', self::SUPPORTED, 'en'));
    }

    public function testBrowserLanguageBeatsSiteDefault(): void
    {
        $this->assertSame('fr', Locale::pick(null, null, 'fr', 'en', self::SUPPORTED, 'en'));
        $this->assertSame('en', Locale::pick(null, null, 'en', 'fr', self::SUPPORTED, 'en'));
    }

    public function testSiteDefaultAppliesWhenBrowserHasNoSupportedLanguage(): void
    {
        $this->assertSame('fr', Locale::pick(null, null, null, 'fr', self::SUPPORTED, 'en'));
    }

    public function testConfigDefaultIsTheLastResort(): void
    {
        $this->assertSame('en', Locale::pick(null, null, null, null, self::SUPPORTED, 'en'));
        $this->assertSame('en', Locale::pick(null, null, null, '', self::SUPPORTED, 'en'));
    }

    public function testUnsupportedValuesAreSkipped(): void
    {
        $this->assertSame('fr', Locale::pick('de', null, null, 'fr', self::SUPPORTED, 'en'));
        $this->assertSame('en', Locale::pick('xx', 'ww', 'yy', 'zz', self::SUPPORTED, 'en'));
    }

    public function testSessionChoiceBeatsSavedPreference(): void
    {
        $this->assertSame('en', Locale::pick('en', 'fr', 'fr', 'fr', self::SUPPORTED, 'en'));
    }

    public function testSavedPreferenceBeatsBrowserAndSiteDefault(): void
    {
        $this->assertSame('fr', Locale::pick(null, 'fr', 'en', 'en', self::SUPPORTED, 'en'));
        $this->assertSame('en', Locale::pick(null, 'en', 'fr', 'fr', self::SUPPORTED, 'fr'));
    }

    public function testAutomaticSavedPreferenceFallsThroughToBrowser(): void
    {
        // NULL (Automatic) and a stale, no-longer-supported value both defer to the browser.
        $this->assertSame('fr', Locale::pick(null, null, 'fr', 'en', self::SUPPORTED, 'en'));
        $this->assertSame('fr', Locale::pick(null, 'de', 'fr', 'en', self::SUPPORTED, 'en'));
        $this->assertSame('fr', Locale::pick(null, '', null, 'fr', self::SUPPORTED, 'en'));
    }

    public function testAcceptLanguageMatchesRegionalVariantToPrimaryLanguage(): void
    {
        $this->assertSame('fr', Locale::fromAcceptLanguage('fr-CA,fr;q=0.9', self::SUPPORTED));
        $this->assertSame('en', Locale::fromAcceptLanguage('en-GB', self::SUPPORTED));
        $this->assertSame('fr', Locale::fromAcceptLanguage('FR_be', self::SUPPORTED));
    }

    public function testAcceptLanguageWithNothingSupportedIsNull(): void
    {
        $this->assertNull(Locale::fromAcceptLanguage('de', self::SUPPORTED));
        $this->assertNull(Locale::fromAcceptLanguage('de-DE,de;q=0.9,*;q=0.5', self::SUPPORTED));
        $this->assertNull(Locale::fromAcceptLanguage('', self::SUPPORTED));
    }

    public function testAcceptLanguageHonoursQualityValues(): void
    {
        // German first, then French above English.
        $this->assertSame('fr', Locale::fromAcceptLanguage('de;q=1, en;q=0.5, fr;q=0.8', self::SUPPORTED));
        // q=0 means "not acceptable".
        $this->assertSame('en', Locale::fromAcceptLanguage('fr;q=0, en;q=0.3', self::SUPPORTED));
        // Ties keep header order.
        $this->assertSame('en', Locale::fromAcceptLanguage('en;q=0.7, fr;q=0.7', self::SUPPORTED));
    }
}
