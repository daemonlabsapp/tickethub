<?php

use App\Libraries\Categories;
use App\Libraries\TicketValues;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Admin-managed ticket categories: the pure pieces (default fallback,
 * validation against a given list, name rules, reordering, and rewriting
 * automation conditions on rename).
 *
 * @internal
 */
final class CategoriesTest extends CIUnitTestCase
{
    private const FIELDS = ['priority', 'type', 'category', 'source'];

    protected function setUp(): void
    {
        parent::setUp();
        helper('tickethub');
    }

    private function lists(array $categories): array
    {
        return ['priority' => array_keys(TH_PRIORITY), 'type' => TicketValues::TYPES, 'category' => $categories, 'source' => TH_SOURCES];
    }

    public function testConfiguredDefaultIsKeptWhileActive(): void
    {
        $this->assertSame('Software', TicketValues::pickDefault('Software', ['Network', 'Software']));
    }

    public function testDefaultFallsBackToFirstActiveWhenInactiveOrGone(): void
    {
        $this->assertSame('Network', TicketValues::pickDefault('Software', ['Network', 'Hardware']));
        $this->assertSame('Network', TicketValues::pickDefault('', ['Network']));
        $this->assertSame('Network', TicketValues::pickDefault('software', ['Network', 'Software']), 'exact match only: the value is written to tickets');
        $this->assertSame('Software', TicketValues::pickDefault('Anything', []), 'nothing active: the built-in default');
    }

    public function testOmittedCategoryGetsTheGivenDefault(): void
    {
        [$values, $bad] = TicketValues::resolveWith([], self::FIELDS, $this->lists(['Network']), ['category' => 'Network'] + TicketValues::DEFAULTS);

        $this->assertNull($bad);
        $this->assertSame('Network', $values['category']);
        $this->assertSame('Medium', $values['priority']);
    }

    public function testOnlyListedCategoriesAreAccepted(): void
    {
        $lists = $this->lists(['Network', 'Telephony']);

        $this->assertNull(TicketValues::resolveWith(['category' => 'Telephony'], self::FIELDS, $lists, TicketValues::DEFAULTS)[1]);
        // A deactivated category is simply not on the active list.
        $this->assertSame('category', TicketValues::resolveWith(['category' => 'Software'], self::FIELDS, $lists, TicketValues::DEFAULTS)[1]);
        $this->assertSame('category', TicketValues::resolveWith(['category' => 'network'], self::FIELDS, $lists, TicketValues::DEFAULTS)[1], 'case matters');
    }

    public function testNamesWithoutTheTableFallBackToTheBuiltInList(): void
    {
        // Unit tests have no migrated database: th_categories() must still work.
        Categories::flush();
        $names = th_categories();
        Categories::flush();

        $this->assertNotEmpty($names);
        $this->assertContainsOnly('string', $names);
    }

    public function testCleanName(): void
    {
        $this->assertSame('Telephony', Categories::cleanName('  Telephony '));
        $this->assertSame('Audio & video', Categories::cleanName("Audio \t &  video"));
        $this->assertSame('Réseau (Montréal)', Categories::cleanName('Réseau (Montréal)'));
        $this->assertSame('CI/CD', Categories::cleanName('CI/CD'));
        $this->assertNull(Categories::cleanName(''));
        $this->assertNull(Categories::cleanName('   '));
        $this->assertNull(Categories::cleanName('<b>x</b>'));
        $this->assertNull(Categories::cleanName('Bob\'s "stuff"'));
        $this->assertNull(Categories::cleanName('-leading dash'));
        $this->assertNull(Categories::cleanName(str_repeat('a', Categories::MAX_LENGTH + 1)));
        $this->assertSame(str_repeat('a', Categories::MAX_LENGTH), Categories::cleanName(str_repeat('a', Categories::MAX_LENGTH)));
    }

    public function testMoved(): void
    {
        $this->assertSame([2, 1, 3], Categories::moved([1, 2, 3], 2, 'up'));
        $this->assertSame([1, 3, 2], Categories::moved([1, 2, 3], 2, 'down'));
        $this->assertSame([1, 2, 3], Categories::moved([1, 2, 3], 1, 'up'), 'top stays');
        $this->assertSame([1, 2, 3], Categories::moved([1, 2, 3], 3, 'down'), 'bottom stays');
        $this->assertSame([1, 2, 3], Categories::moved([1, 2, 3], 9, 'up'), 'unknown id');
    }

    public function testRenameRewritesEqualsConditions(): void
    {
        $json = json_encode([
            ['field' => 'category', 'op' => 'equals', 'value' => 'software'],
            ['field' => 'category', 'op' => 'not_equals', 'value' => 'Software'],
            ['field' => 'subject', 'op' => 'equals', 'value' => 'Software'],
            ['field' => 'category', 'op' => 'equals', 'value' => 'Network'],
        ]);

        [$new, $review] = Categories::renameInConditions($json, 'Software', 'Applications');

        $this->assertFalse($review);
        $this->assertSame([
            ['field' => 'category', 'op' => 'equals', 'value' => 'Applications'],
            ['field' => 'category', 'op' => 'not_equals', 'value' => 'Applications'],
            ['field' => 'subject', 'op' => 'equals', 'value' => 'Software'],
            ['field' => 'category', 'op' => 'equals', 'value' => 'Network'],
        ], json_decode($new, true));
    }

    public function testRenameFlagsPatternConditionsThatChangeMeaning(): void
    {
        $contains = json_encode([['field' => 'category', 'op' => 'contains', 'value' => 'soft']]);
        $this->assertSame([null, true], Categories::renameInConditions($contains, 'Software', 'Applications'));
        $this->assertSame([null, false], Categories::renameInConditions($contains, 'Software', 'Software tools'), 'still matches: nothing to check');

        $other = json_encode([['field' => 'subject', 'op' => 'contains', 'value' => 'soft']]);
        $this->assertSame([null, false], Categories::renameInConditions($other, 'Software', 'Applications'));
        $this->assertSame([null, false], Categories::renameInConditions('not json', 'Software', 'Applications'));
    }
}
