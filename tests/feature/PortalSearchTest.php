<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * The portal search box is a real GET form: app.js fetches the results as a
 * fragment, and without JavaScript the same URL renders a whole page.
 *
 * Fixtures (TicketHubSeeder): Jordan id 7 Requester.
 *
 * @internal
 */
final class PortalSearchTest extends FeatureTestCase
{
    public function testTheLiveSearchGetsAFragment(): void
    {
        $result = $this->withSession($this->sessionFor(7))
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('portal/search?q=password');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringNotContainsString('<main', $body);
    }

    public function testTheFormWithoutJavaScriptGetsAWholePageWithTheQueryKept(): void
    {
        $result = $this->withSession($this->sessionFor(7))->get('portal/search?q=Pass+word');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('<html', $body);
        $this->assertStringContainsString('<main', $body);
        $this->assertStringContainsString('value="' . esc('Pass word', 'attr') . '"', $body, 'the box shows what was typed, as typed');
    }

    public function testAnEmptySearchWithoutJavaScriptGoesBackToThePortal(): void
    {
        $this->withSession($this->sessionFor(7))->get('portal/search?q=')->assertRedirectTo(site_url('portal'));
    }
}
