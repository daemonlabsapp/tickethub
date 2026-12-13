<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * Per-user language preference (users.locale, App\Filters\Locale):
 * ?lang= saves the choice for the signed-in user, the saved choice applies on
 * later requests (ahead of the browser's language), and ?lang=auto clears it.
 *
 * @internal
 */
final class UserLocaleTest extends FeatureTestCase
{
    /**
     * The language menu is a link on our own pages; a link from elsewhere is not saved.
     */
    private const FROM_OUR_PAGE = ['Sec-Fetch-Site' => 'same-origin'];

    private const MAYA   = 1; // Administrator
    private const JORDAN = 7; // Requester

    private function savedLocale(int $userId): ?string
    {
        $row = $this->db->table('users')->select('locale')->where('id', $userId)->get()->getRowArray();

        return $row['locale'] ?? null;
    }

    public function testLangParameterIsSavedForTheSignedInUser(): void
    {
        $this->assertNull($this->savedLocale(self::MAYA));

        $result = $this->withSession($this->sessionFor(self::MAYA))->withHeaders(self::FROM_OUR_PAGE)->get('account/security?lang=fr');

        $result->assertRedirect();
        $this->assertStringNotContainsString('lang=', (string) $result->getRedirectUrl());
        $result->assertSessionHas('locale', 'fr');
        $this->assertSame('fr', $this->savedLocale(self::MAYA));
    }

    public function testRequesterChoiceIsSavedToo(): void
    {
        $this->withSession($this->sessionFor(self::JORDAN))->withHeaders(self::FROM_OUR_PAGE)->get('account/security?lang=fr');

        $this->assertSame('fr', $this->savedLocale(self::JORDAN));
    }

    public function testSavedLocaleAppliesOnTheNextRequestAheadOfTheBrowser(): void
    {
        $this->db->table('users')->where('id', self::MAYA)->update(['locale' => 'fr']);

        // A fresh session (no 'locale' in it) and a browser that asks for English.
        $result = $this->withSession($this->sessionFor(self::MAYA))
            ->withHeaders(['Accept-Language' => 'en-GB,en;q=0.9'])
            ->get('account/security');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('<html lang="fr"', $body);
        $this->assertStringContainsString('Authentification à deux facteurs', $body);
    }

    public function testAutomaticClearsTheSavedLocale(): void
    {
        $this->db->table('users')->where('id', self::MAYA)->update(['locale' => 'fr']);

        $result = $this->withSession($this->sessionFor(self::MAYA) + ['locale' => 'fr'])->withHeaders(self::FROM_OUR_PAGE)->get('account/security?lang=auto');

        $result->assertRedirect();
        $result->assertSessionMissing('locale');
        $this->assertNull($this->savedLocale(self::MAYA));

        // With nothing saved, the browser's language applies again.
        $next = $this->withSession($this->sessionFor(self::MAYA))
            ->withHeaders(['Accept-Language' => 'en'])
            ->get('account/security');
        $next->assertOK();
        $this->assertStringContainsString('Two-factor authentication', $next->response()->getBody());
    }

    public function testSignedOutChoiceTouchesNoAccount(): void
    {
        $result = $this->get('login?lang=fr');

        $result->assertRedirect();
        $result->assertSessionHas('locale', 'fr');
        $this->assertSame(0, $this->db->table('users')->where('locale IS NOT NULL')->countAllResults());
    }
}
