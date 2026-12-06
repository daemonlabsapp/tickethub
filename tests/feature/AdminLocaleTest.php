<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FeatureTestCase;

/**
 * The Admin area renders in French when the session's locale is fr: built-in
 * tabs, plug-in tabs and the side-nav are translated, the page title follows,
 * and no raw language key ("Admin.mail.title") leaks into the HTML.
 *
 * @internal
 */
final class AdminLocaleTest extends FeatureTestCase
{
    private const ADMIN_ID = 1; // Maya Ortiz, Administrator

    protected function tearDown(): void
    {
        service('language')->setLocale('en');
        parent::tearDown();
    }

    /**
     * @param list<string> $french
     * @param list<string> $english
     */
    #[DataProvider('provideTabRendersInFrench')]
    public function testTabRendersInFrench(string $tab, array $french, array $english): void
    {
        $result = $this->withSession($this->sessionFor(self::ADMIN_ID) + ['locale' => 'fr'])->get('app/admin/' . $tab);

        $result->assertOK();
        $html = $result->response()->getBody();
        $this->assertStringContainsString('<html lang="fr"', $html);
        $this->assertStringContainsString('<title>Administration', $html);

        foreach ($french as $s) {
            $this->assertStringContainsString($s, $html, "French text missing on the {$tab} tab");
        }

        foreach ($english as $s) {
            $this->assertStringNotContainsString($s, $html, "English text left on the {$tab} tab");
        }
        $this->assertDoesNotMatchRegularExpression('/\bAdmin\.[a-z][A-Za-z0-9_]*\.[A-Za-z0-9_.]+/', $html, "A raw Admin.* language key leaked on the {$tab} tab");
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2: list<string>}> tab, French strings, English strings
     */
    public static function provideTabRendersInFrench(): iterable
    {
        yield 'agents (built-in)' => ['agents', ['Agents et rôles', 'Inviter un agent', 'Personnes et accès', 'Plateforme et sécurité'], ['Invite agent', 'People &amp; access']];

        yield 'routing (built-in)' => ['routing', ['Règles de routage', 'Équipe par défaut'], ['Routing rules', 'Fallback team']];

        yield 'rules (built-in)' => ['rules', ['Journal des automatisations', 'Nouvelle règle'], ['Automation log', 'New rule']];

        yield 'mail (built-in)' => ['mail', ['Courriel sortant', 'Boîte aux lettres IMAP', 'Relever le courrier'], ['Outgoing email', 'Fetch mail']];

        yield 'integrations' => ['integrations', ['Jetons d’API', 'Créer le jeton'], ['API tokens', 'Create token']];

        yield 'orgs (plug-in)' => ['orgs', ['Organisations'], ['>Organizations<']];

        yield 'identity (plug-in)' => ['identity', ['Identité et 2FA', 'Authentification à deux facteurs'], ['Two-factor authentication', 'Require single sign-on']];

        yield 'categories (plug-in)' => ['categories', ['Catégories'], ['>Categories<']];
    }

    public function testEnglishIsStillTheDefault(): void
    {
        $result = $this->withSession($this->sessionFor(self::ADMIN_ID) + ['locale' => 'en'])->get('app/admin/mail');

        $result->assertOK();
        $html = $result->response()->getBody();
        $this->assertStringContainsString('Outgoing email', $html);
        $this->assertStringContainsString('<title>Admin', $html);
        $this->assertDoesNotMatchRegularExpression('/\bAdmin\.[a-z][A-Za-z0-9_]*\.[A-Za-z0-9_.]+/', $html);
    }
}
