<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * Page-level accessibility on real responses: every layout starts with a skip
 * link to its <main id="view">, says which nav item is the current page,
 * has toast live regions, and hands the browser-script strings to TH.i18n.
 *
 * @internal
 */
final class PageLandmarksTest extends FeatureTestCase
{
    private const MAYA   = 1; // Administrator
    private const JORDAN = 7; // Requester

    public function testSignInPageHasASkipLinkAndAMainLandmark(): void
    {
        $result = $this->withHeaders(['Accept-Language' => 'fr'])->get('login');
        $result->assertOK();
        $body = $result->response()->getBody();

        $this->assertMatchesRegularExpression('/<html lang="fr"/', $body);
        $this->assertStringContainsString('<a href="#view" class="sr-only focus:not-sr-only', $body);
        $this->assertStringContainsString('Aller au contenu principal', $body);
        $this->assertMatchesRegularExpression('/<main id="view"[^>]*tabindex="-1"/', $body);
    }

    public function testAgentLayoutLandmarksAndStrings(): void
    {
        $result = $this->withSession($this->sessionFor(self::MAYA))->get('app/dashboard');
        $result->assertOK();
        $body = $result->response()->getBody();

        $this->assertStringContainsString('<a href="#view"', $body);
        $this->assertMatchesRegularExpression('/<main id="view"[^>]*tabindex="-1"/', $body);
        $this->assertMatchesRegularExpression('#href="[^"]*/app/dashboard" aria-current="page"#', $body);
        $this->assertMatchesRegularExpression('/aria-controls="sidebar" aria-expanded="false"/', $body);
        $this->assertStringContainsString('data-toast-polite aria-live="polite"', $body);
        $this->assertStringContainsString('data-toast-alert role="alert"', $body);
        $this->assertStringContainsString('"net":', $body);
        $this->assertStringContainsString('"editor":', $body);
    }

    public function testPortalSearchIsARealFormWithAStatusRegion(): void
    {
        $result = $this->withSession($this->sessionFor(self::JORDAN))->get('portal');
        $result->assertOK();
        $body = $result->response()->getBody();

        $this->assertStringContainsString('<a href="#view"', $body);
        $this->assertMatchesRegularExpression('#<form role="search" method="get" action="[^"]*/portal/search"#', $body);
        $this->assertMatchesRegularExpression('/<input[^>]*name="q"/', $body);
        $this->assertStringContainsString('data-portal-status', $body);
    }
}
