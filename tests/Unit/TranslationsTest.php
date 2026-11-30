<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;

/**
 * Hält Code und Sprachdateien im Gleichklang: Jeder Text hat eine Übersetzung,
 * keine Übersetzung ist verwaist, Platzhalter stimmen überein.
 *
 * Die Schlüssel sind die Texte im Code (überwiegend deutsch). en.json übersetzt
 * die deutschen, de.json die englischen Schlüssel.
 */
class TranslationsTest extends TestCase
{
    /**
     * Von FreeScout selbst übersetzt (resources/lang/de.json) oder in beiden
     * Sprachen gleich — bewusst ohne Eintrag in den Modul-Dateien, damit das
     * Modul keine Übersetzung von FreeScout überschreibt.
     */
    private const NEUTRAL = [
        'Address', 'Chat', 'Email', 'Fax', 'Save', 'Search', 'Status',
        'Ameise', 'Audio', 'Information', 'Live', 'Online', 'SMS', 'Tags', 'Test', 'Text', 'Token',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function lang(string $locale): array
    {
        $data = json_decode(file_get_contents(self::root() . '/Resources/lang/' . $locale . '.json'), true);
        self::assertIsArray($data, $locale . '.json ist kein gültiges JSON-Objekt');

        return $data;
    }

    /**
     * @return array<string, string> Text => Fundstelle
     */
    private static function phpKeys(): array
    {
        $keys = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if (substr($path, -4) !== '.php' || strpos($path, self::root() . '/tests/') === 0) {
                continue;
            }
            preg_match_all('/__\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', file_get_contents($path), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $text = $match[1] === "'" ? str_replace("\\'", "'", $match[2]) : $match[2];
                $keys[$text] = substr($path, strlen(self::root()) + 1);
            }
        }

        return $keys;
    }

    private static function jsKeys(): array
    {
        $keys = [];
        foreach (glob(self::root() . '/Public/js/*.js') as $file) {
            if (basename($file) === 'awesomplete.js') {
                continue;
            }
            preg_match_all("/ameiseT\\('((?:\\\\.|[^'])*)'\\)/", file_get_contents($file), $matches);
            foreach ($matches[1] as $text) {
                $keys[$text] = basename($file);
            }
        }
        unset($keys['text']);

        return $keys;
    }

    private static function jsPartialKeys(): array
    {
        $source = file_get_contents(self::root() . '/Resources/views/partials/lang_js.blade.php');
        preg_match('/\$ameiseJsTexts = \[(.*?)\];/s', $source, $block);
        preg_match_all("/'((?:\\\\.|[^'])*)'/", $block[1], $matches);

        return $matches[1];
    }

    public function testEveryTextInCodeIsTranslated(): void
    {
        $translated = self::lang('en') + self::lang('de');
        $missing = [];
        foreach (self::phpKeys() + self::jsKeys() as $text => $where) {
            if (!isset($translated[$text]) && !in_array($text, self::NEUTRAL, true)) {
                $missing[] = $text . '  (' . $where . ')';
            }
        }

        $this->assertSame([], $missing, 'Ohne Übersetzung');
    }

    public function testNoStaleTranslations(): void
    {
        $used = self::phpKeys() + self::jsKeys();
        $stale = array_values(array_diff(array_keys(self::lang('en') + self::lang('de')), array_keys($used)));

        $this->assertSame([], $stale, 'Übersetzung ohne Verwendung');
    }

    public function testScriptTextsAreHandedToTheBrowser(): void
    {
        $this->assertSame([], array_values(array_diff(array_keys(self::jsKeys()), self::jsPartialKeys())), 'fehlen in partials/lang_js');
        $this->assertSame([], array_values(array_diff(self::jsPartialKeys(), array_keys(self::jsKeys()))), 'in partials/lang_js, aber nicht mehr im Skript');
    }

    public function testPlaceholdersMatch(): void
    {
        foreach (['en', 'de'] as $locale) {
            foreach (self::lang($locale) as $key => $value) {
                preg_match_all('/:[a-z_]+/', $key, $expected);
                preg_match_all('/:[a-z_]+/', $value, $actual);
                sort($expected[0]);
                sort($actual[0]);
                $this->assertSame($expected[0], $actual[0], $locale . ': ' . $key);
            }
        }
    }

    public function testModuleDoesNotOverrideFreeScoutTranslations(): void
    {
        $overlap = array_intersect(self::NEUTRAL, array_keys(self::lang('en') + self::lang('de')));

        $this->assertSame([], array_values($overlap));
    }
}
