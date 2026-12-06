<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The ticket screens' translated labels and flash messages: the priority tag
 * helper follows the active locale, and the ICU plurals in the toast strings
 * format cleanly in both languages (a broken pattern would print raw braces).
 *
 * @internal
 */
final class TicketsI18nTest extends CIUnitTestCase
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

    public function testPriorityTagPrintsTheLabelOfTheActiveLocale(): void
    {
        service('language')->setLocale('fr');
        $this->assertStringContainsString('>Haute</span>', th_priority_tag('High'));
        $this->assertStringContainsString('>Urgente</span>', th_priority_tag('Urgent'));

        service('language')->setLocale('en');
        $this->assertStringContainsString('>High</span>', th_priority_tag('High'));
    }

    public function testPriorityTagFallsBackToTheEscapedRawValue(): void
    {
        service('language')->setLocale('fr');
        $html = th_priority_tag('<b>Odd</b>');
        $this->assertStringContainsString('&lt;b&gt;Odd&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('Common.priority', $html);
    }

    public function testBulkToastPluralsFormatInBothLocales(): void
    {
        service('language')->setLocale('en');
        $this->assertSame('1 ticket updated', lang('Tickets.toast.bulkUpdated', [1]));
        $this->assertSame('3 tickets moved to Network', lang('Tickets.toast.bulkMoved', ['n' => 3, 'group' => 'Network']));
        $this->assertSame(
            '2 tickets updated — 1 left as it was: still waiting on an approval',
            lang('Tickets.toast.bulkUpdatedHeld', ['n' => 2, 'held' => 1]),
        );
        $this->assertSame(
            'Merged into TH-1. 2 tickets had a different requester, so their messages were added as internal notes.',
            lang('Tickets.toast.bulkMergedCross', ['code' => 'TH-1', 'n' => 2]),
        );

        service('language')->setLocale('fr');
        $this->assertSame('3 tickets supprimés', lang('Tickets.toast.bulkDeleted', [3]));
        $this->assertSame(
            '2 tickets mis à jour — 2 laissés tels quels : ils attendent toujours une approbation',
            lang('Tickets.toast.bulkUpdatedHeld', ['n' => 2, 'held' => 2]),
        );
        $this->assertSame('étiquettes vpn, wifi', lang('Tickets.mergeWhy.tags', ['n' => 2, 'list' => 'vpn, wifi']));
        $this->assertSame('Vue « Mes urgents » enregistrée', lang('Tickets.toast.viewSaved', ['name' => 'Mes urgents']));
    }

    public function testRecoveryCodeToastHandlesZero(): void
    {
        service('language')->setLocale('en');
        $this->assertStringStartsWith('No recovery codes left', lang('Auth.toast.recoveryLow', [0]));
        $this->assertStringStartsWith('Only 1 recovery code left', lang('Auth.toast.recoveryLow', [1]));
    }
}
