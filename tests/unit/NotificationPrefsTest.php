<?php

use App\Libraries\NotificationPrefs;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The In-app column of Account → Notifications: which bell items each
 * preference hides (pure helpers, no database).
 *
 * @internal
 */
final class NotificationPrefsTest extends CIUnitTestCase
{
    private function prefs(array $inApp): array
    {
        $rows = [];

        foreach ($inApp as $trigger => $on) {
            $rows[$trigger] = ['email' => 1, 'in_app' => $on ? 1 : 0];
        }

        return $rows;
    }

    public function testNoPreferencesShowsEverything(): void
    {
        foreach (array_keys(NotificationPrefs::BELL_ITEMS) as $type) {
            $this->assertTrue(NotificationPrefs::inAppAllowed($type, []), $type);
        }
        $this->assertSame([], NotificationPrefs::mutedKinds([]));
    }

    public function testStoredKindsFollowTheirInAppTick(): void
    {
        $prefs = $this->prefs(['reply' => false, 'assigned' => true, 'escalated' => true, 'approval' => false]);

        $this->assertFalse(NotificationPrefs::inAppAllowed('reply', $prefs));
        $this->assertTrue(NotificationPrefs::inAppAllowed('assigned', $prefs));
        $this->assertFalse(NotificationPrefs::inAppAllowed('approval', $prefs));
        $this->assertSame(['reply', 'approval'], NotificationPrefs::mutedKinds($prefs));
    }

    public function testComputedItemsMapToTheirTrigger(): void
    {
        $prefs = $this->prefs(['approval' => false]);

        $this->assertFalse(NotificationPrefs::inAppAllowed('change_approval', $prefs));

        // No in-app preference covers these: always shown.
        foreach (['sla_breach', 'follow_up', 'announcement', 'task', 'unknown-kind'] as $type) {
            $this->assertTrue(NotificationPrefs::inAppAllowed($type, $this->prefs(array_fill_keys(array_keys(NotificationPrefs::IN_APP), false))), $type);
        }
    }

    public function testEmailOnlyTriggersNeverHideAnything(): void
    {
        // Saving the form stores in_app = 0 for email triggers (no box is drawn).
        $prefs = $this->prefs(['80% of SLA' => false, 'Ticket escalated' => false, 'Public reply sent' => false]);

        $this->assertTrue(NotificationPrefs::inAppAllowed('sla_breach', $prefs));
        $this->assertTrue(NotificationPrefs::inAppAllowed('escalated', $prefs));
        $this->assertTrue(NotificationPrefs::inAppAllowed('reply', $prefs));
        $this->assertSame([], NotificationPrefs::mutedKinds($prefs));
    }

    public function testFilterInAppKeepsOrderAndReindexes(): void
    {
        $rows = [
            ['id' => 1, 'kind' => 'reply'],
            ['id' => 2, 'kind' => 'assigned'],
            ['id' => 3, 'kind' => 'task'],
            ['id' => 4, 'kind' => 'reply'],
        ];
        $kept = NotificationPrefs::filterInApp($rows, $this->prefs(['reply' => false]));

        $this->assertSame([2, 3], array_column($kept, 'id'));
        $this->assertSame([0, 1], array_keys($kept));
    }
}
