<?php

use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The Admin area reads its strings from app/Language/<locale>/Admin.php.
 * LanguageTest already keeps en and fr in step; this test checks the other side:
 * every literal 'Admin.…' key the Admin views and controllers use exists as a
 * string in both locales (a missing key renders as the raw key), every dynamic
 * prefix ('Admin.rules.event.' . $value) names a group, and every string with an
 * ICU argument compiles.
 *
 * @internal
 */
final class AdminLanguageTest extends CIUnitTestCase
{
    /**
     * @return list<string>
     */
    private function sources(): array
    {
        return array_merge(
            [APPPATH . 'Views/agent/admin.php', APPPATH . 'Controllers/AdminController.php', APPPATH . 'Libraries/AdminTabs.php'],
            glob(APPPATH . 'Views/agent/admin/*.php') ?: [],
            glob(APPPATH . 'Controllers/Admin/*.php') ?: [],
        );
    }

    /**
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>} [key => files], [prefix => files]
     */
    private function usedKeys(): array
    {
        $keys = $prefixes = [];

        foreach ($this->sources() as $file) {
            preg_match_all("/'Admin\\.([A-Za-z0-9_.]+)'/", (string) file_get_contents($file), $m);

            foreach ($m[1] as $k) {
                if (str_ends_with($k, '.')) {
                    $prefixes[rtrim($k, '.')][] = basename($file);
                } else {
                    $keys[$k][] = basename($file);
                }
            }
        }

        return [$keys, $prefixes];
    }

    private function lookup(array $lines, string $dotted): mixed
    {
        foreach (explode('.', $dotted) as $part) {
            if (! is_array($lines) || ! array_key_exists($part, $lines)) {
                return null;
            }
            $lines = $lines[$part];
        }

        return $lines;
    }

    /**
     * @return array<string, string>
     */
    private function flatten(array $lines, string $prefix = ''): array
    {
        $out = [];

        foreach ($lines as $k => $v) {
            $key = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            $out += is_array($v) ? $this->flatten($v, $key) : [$key => (string) $v];
        }

        return $out;
    }

    #[DataProvider('localeProvider')]
    public function testEveryLiteralKeyExists(string $locale): void
    {
        $lines  = require APPPATH . "Language/{$locale}/Admin.php";
        [$keys] = $this->usedKeys();
        $this->assertGreaterThan(100, count($keys), 'The Admin views should be using Admin.* keys');

        $missing = [];

        foreach ($keys as $key => $files) {
            if (! is_string($this->lookup($lines, $key))) {
                $missing[] = "Admin.{$key} (" . implode(', ', array_unique($files)) . ')';
            }
        }
        $this->assertSame([], $missing, "{$locale}/Admin.php lacks keys used in code");
    }

    #[DataProvider('localeProvider')]
    public function testEveryDynamicPrefixIsAGroup(string $locale): void
    {
        $lines        = require APPPATH . "Language/{$locale}/Admin.php";
        [, $prefixes] = $this->usedKeys();

        foreach ($prefixes as $prefix => $files) {
            $group = $this->lookup($lines, $prefix);
            $this->assertIsArray($group, "Admin.{$prefix}.* is built at runtime in " . implode(', ', array_unique($files)) . " but is not a group in {$locale}/Admin.php");
            $this->assertNotEmpty($group);
        }
    }

    #[DataProvider('localeProvider')]
    public function testMessagesWithArgumentsCompile(string $locale): void
    {
        if (! class_exists(MessageFormatter::class)) {
            $this->markTestSkipped('intl is not loaded');
        }

        foreach ($this->flatten(require APPPATH . "Language/{$locale}/Admin.php") as $key => $value) {
            if (! preg_match('/\{\s*[A-Za-z0-9_]+\s*[,}]/', $value)) {
                continue;
            }
            $fmt = MessageFormatter::create($locale, $value);
            $this->assertNotNull($fmt, "{$locale}/Admin.php: '{$key}' is not a valid ICU message: " . intl_get_error_message());
        }
    }

    public static function localeProvider(): iterable
    {
        yield 'en' => ['en'];

        yield 'fr' => ['fr'];
    }

    public function testFrenchUsesNoBreakSpacesBeforeHighPunctuation(): void
    {
        foreach ($this->flatten(require APPPATH . 'Language/fr/Admin.php') as $key => $value) {
            $this->assertDoesNotMatchRegularExpression('/ [;?!»]| :(?!\/\/)|« /u', $value, "fr/Admin.php: '{$key}' needs a no-break space (U+00A0) around French punctuation");
        }
    }
}
