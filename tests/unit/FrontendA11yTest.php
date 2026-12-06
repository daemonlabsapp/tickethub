<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Accessibility and translation contracts of the shared view helpers and the
 * browser-script string catalogue (app/Language/<locale>/Js.php).
 *
 * @internal
 */
final class FrontendA11yTest extends CIUnitTestCase
{
    private string $locale;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['tickethub', 'i18n']);
        $this->locale = service('language')->getLocale();
    }

    protected function tearDown(): void
    {
        service('language')->setLocale($this->locale);
        parent::tearDown();
    }

    public function testPriorityDotCarriesTheLevelAsTextNotJustColour(): void
    {
        service('language')->setLocale('en');
        $html = th_priority_dot('High');
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString('<span class="sr-only">High priority</span>', $html);
        $this->assertStringContainsString('title="' . esc('High priority', 'attr') . '"', $html);

        service('language')->setLocale('fr');
        $this->assertStringContainsString('<span class="sr-only">Priorité : Haute</span>', th_priority_dot('High'));
    }

    public function testPriorityDotEscapesAnUnknownValue(): void
    {
        $html = th_priority_dot('<b>x</b>');
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('&lt;b&gt;', $html);
    }

    public function testPriorityTagDotIsDecorative(): void
    {
        $this->assertMatchesRegularExpression('/<i [^>]*aria-hidden="true"/', th_priority_tag('Urgent'));
    }

    public function testTableHelpersEmitTableRoles(): void
    {
        service('language')->setLocale('en');
        $head = th_table_head([['Name', 'flex-1'], ['', 'w-[96px]']]);
        $this->assertStringStartsWith('<div role="row"', $head);
        $this->assertSame(2, substr_count($head, 'role="columnheader"'));
        $this->assertStringContainsString('<span class="sr-only">Actions</span>', $head);

        $table = th_table($head, '<div role="row"><span role="cell">a</span></div>', 'Agents & groups');
        $this->assertStringStartsWith('<div role="table" aria-label="' . esc('Agents & groups', 'attr') . '">', $table);
        $this->assertStringContainsString('<div role="rowgroup"><div role="row">', $table);
    }

    public function testTableShowsTheEmptyStateOnlyWithoutRows(): void
    {
        $this->assertStringEndsWith('<p>none</p>', th_table('', '', '', '<p>none</p>'));
        $this->assertStringNotContainsString('<p>none</p>', th_table('', '<div role="row"></div>', '', '<p>none</p>'));
    }

    public function testToggleAndSelectFollowTheLocale(): void
    {
        service('language')->setLocale('fr');
        $this->assertStringContainsString('data-confirm-label="' . esc('Désactiver', 'attr') . '"', th_toggle(true, '/x', 'Actif', 'Sûr ?'));
        $this->assertStringContainsString('>9 (indisponible)</option>', th_select('group_id', '9', [['1', 'Un']]));

        service('language')->setLocale('en');
        $this->assertStringContainsString('data-confirm-label="Deactivate"', th_toggle(true, '/x', 'Active', 'Sure?'));
    }

    public function testSkipLinkTargetsMainAndIsTranslated(): void
    {
        service('language')->setLocale('fr');
        $html = th_skip_link();
        $this->assertStringStartsWith('<a href="#view" class="sr-only focus:not-sr-only', $html);
        $this->assertStringNotContainsString('Nav.skipToContent', $html);
    }

    public function testJsCatalogueHasEveryGroupInBothLocales(): void
    {
        $groups = array_keys(require APPPATH . 'Language/en/Js.php');

        foreach (['en', 'fr'] as $locale) {
            service('language')->setLocale($locale);
            $i18n = th_js_i18n();

            foreach ($groups as $group) {
                $this->assertIsArray($i18n[$group] ?? null, "{$locale}: Js.{$group}");
            }
            $this->assertSame(['system', 'light', 'dark', 'toggle'], array_keys($i18n['theme']));
        }
    }

    public function testEveryKeyTheScriptsAskForExists(): void
    {
        $en = require APPPATH . 'Language/en/Js.php';
        $fr = require APPPATH . 'Language/fr/Js.php';

        foreach (['app.js', 'editor.js'] as $file) {
            $src = (string) file_get_contents(FCPATH . 'assets/js/' . $file);
            preg_match_all("/(?<![\\w.])(t|tn)\\('([A-Za-z]+(?:\\.[A-Za-z]+)*)'/", $src, $m, PREG_SET_ORDER);
            $this->assertNotEmpty($m, $file);

            foreach ($m as [, $fn, $key]) {
                if ($key === 'group.key') { // the usage example in a comment
                    continue;
                }
                $leaves = $fn === 'tn' ? [$key . '.one', $key . '.other'] : [$key];

                foreach ($leaves as $leaf) {
                    $this->assertIsString(dot_array_search($leaf, $en), "{$file}: en Js.{$leaf}");
                    $this->assertIsString(dot_array_search($leaf, $fr), "{$file}: fr Js.{$leaf}");
                }
            }
        }
    }
}
