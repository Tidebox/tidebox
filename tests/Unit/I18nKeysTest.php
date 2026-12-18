<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every string exists in English and in Italian. The same rules are checked
 * by `npm run i18n:check` (scripts/i18n-check.mjs), which also covers the
 * keys used in the client code; this test keeps the parity inside phpunit.
 */
class I18nKeysTest extends TestCase
{
    private const LOCALES = ['en', 'it'];

    private const CLIENT_LOCALES_DIR = 'resources/js/i18n/locales';

    public function test_client_namespace_files_exist_for_every_locale(): void
    {
        $namespaces = $this->namespaces(self::CLIENT_LOCALES_DIR, 'json');

        $this->assertNotEmpty($namespaces['en'], 'No client namespace files found.');
        $this->assertSame($namespaces['en'], $namespaces['it'], 'The en and it client namespace files differ.');
    }

    public function test_client_key_sets_match_and_no_value_is_empty(): void
    {
        foreach ($this->namespaces(self::CLIENT_LOCALES_DIR, 'json')['en'] as $namespace) {
            $keys = [];

            foreach (self::LOCALES as $locale) {
                $file = self::CLIENT_LOCALES_DIR."/{$locale}/{$namespace}.json";
                $tree = json_decode(file_get_contents($this->path($file)), true, flags: JSON_THROW_ON_ERROR);

                $this->assertIsArray($tree, "{$file} must contain an object.");

                $keys[$locale] = $this->flatten($tree, $file);

                foreach (array_keys($keys[$locale]) as $key) {
                    foreach (explode("\0", $key) as $segment) {
                        $this->assertStringNotContainsString('.', $segment, "{$file}: a key must not contain a dot.");
                    }
                }
            }

            $this->assertSameKeys($keys, self::CLIENT_LOCALES_DIR."/%s/{$namespace}.json");
        }
    }

    public function test_server_lang_files_exist_for_every_locale(): void
    {
        $namespaces = $this->namespaces('lang', 'php');

        $this->assertNotEmpty($namespaces['en'], 'No lang/en files found.');
        $this->assertSame($namespaces['en'], $namespaces['it'], 'The lang/en and lang/it files differ.');
    }

    public function test_server_key_sets_match_and_no_value_is_empty(): void
    {
        foreach ($this->namespaces('lang', 'php')['en'] as $namespace) {
            $keys = [];

            foreach (self::LOCALES as $locale) {
                $file = "lang/{$locale}/{$namespace}.php";
                $tree = require $this->path($file);

                $this->assertIsArray($tree, "{$file} must return an array.");

                $keys[$locale] = $this->flatten($tree, $file);
            }

            $this->assertSameKeys($keys, "lang/%s/{$namespace}.php");
        }
    }

    public function test_every_baseline_sentence_has_a_translation(): void
    {
        $baseline = $this->baseline();

        $this->assertNotEmpty($baseline);

        foreach ($baseline as $sentence => $translation) {
            $this->assertIsString($translation, "lang/it.json: [{$sentence}] must be a string.");
            $this->assertNotSame('', trim($translation), "lang/it.json: [{$sentence}] is empty.");
        }
    }

    /**
     * New server messages go into lang/en/<ns>.php + lang/it/<ns>.php and are
     * used as __('<ns>.key'). Sentence-style keys are only allowed for the
     * strings that already existed when the baseline was written.
     */
    public function test_every_translation_string_under_app_is_known(): void
    {
        $baseline = $this->baseline();
        $found = 0;

        foreach ($this->translationStringsUnderApp() as [$file, $line, $key]) {
            $found++;

            if (str_contains($key, '::')) {
                continue;
            }

            if (preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+$/', $key) === 1) {
                [$namespace, $item] = explode('.', $key, 2);
                $langFile = $this->path("lang/en/{$namespace}.php");

                $this->assertFileExists($langFile, "{$file}:{$line}: __('{$key}') has no lang/en/{$namespace}.php.");
                $this->assertNotNull(
                    data_get(require $langFile, $item),
                    "{$file}:{$line}: __('{$key}') is not defined in lang/en/{$namespace}.php."
                );

                continue;
            }

            $this->assertArrayHasKey(
                $key,
                $baseline,
                "{$file}:{$line}: sentence-style string __('{$key}') is not in the baseline lang/it.json. "
                .'Add a key to lang/en/<ns>.php and lang/it/<ns>.php and use __(\'<ns>.key\').'
            );
        }

        $this->assertGreaterThan(0, $found, 'The scan found no translation strings under app/.');
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 2).'/'.$relative;
    }

    /**
     * @return array<string, list<string>> namespaces per locale, sorted
     */
    private function namespaces(string $dir, string $extension): array
    {
        $namespaces = [];

        foreach (self::LOCALES as $locale) {
            $files = glob($this->path("{$dir}/{$locale}/*.{$extension}")) ?: [];
            $namespaces[$locale] = array_map(fn (string $file) => basename($file, ".{$extension}"), $files);
            sort($namespaces[$locale]);
        }

        return $namespaces;
    }

    /**
     * Flatten a message tree; the path segments are joined with NUL so that
     * keys which contain a dot stay distinguishable.
     *
     * @param  array<array-key, mixed>  $tree
     * @return array<string, string>
     */
    private function flatten(array $tree, string $file, string $prefix = ''): array
    {
        $this->assertNotEmpty($tree, "{$file}: [".$this->readable($prefix).'] is empty.');

        $flat = [];

        foreach ($tree as $key => $value) {
            $path = $prefix.$key;

            if (is_array($value)) {
                $flat += $this->flatten($value, $file, $path."\0");

                continue;
            }

            $this->assertIsString($value, "{$file}: [".$this->readable($path).'] must be a string.');
            $this->assertNotSame('', trim($value), "{$file}: [".$this->readable($path).'] is empty.');

            $flat[$path] = $value;
        }

        return $flat;
    }

    /**
     * @param  array<string, array<string, string>>  $keys  flattened messages per locale
     */
    private function assertSameKeys(array $keys, string $filePattern): void
    {
        foreach (self::LOCALES as $locale) {
            foreach (self::LOCALES as $other) {
                $missing = array_map($this->readable(...), array_keys(array_diff_key($keys[$locale], $keys[$other])));

                $this->assertSame(
                    [],
                    $missing,
                    sprintf($filePattern, $other).' lacks keys that exist in '.sprintf($filePattern, $locale).'.'
                );
            }
        }
    }

    private function literalValue(string $literal): string
    {
        $body = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? preg_replace('/\\\\([\\\\\'])/', '$1', $body)
            : stripcslashes($body);
    }

    private function readable(string $path): string
    {
        return str_replace("\0", '.', rtrim($path, "\0"));
    }

    /**
     * @return array<string, mixed>
     */
    private function baseline(): array
    {
        return json_decode(file_get_contents($this->path('lang/it.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Literal first arguments of __(), trans(), trans_choice(), Lang::get()
     * and Lang::choice() in every PHP file under app/.
     *
     * @return list<array{string, int, string}> file, line, key
     */
    private function translationStringsUnderApp(): array
    {
        $strings = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path('app'), FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $tokens = array_values(array_filter(
                token_get_all(file_get_contents($file->getPathname())),
                fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));

            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_STRING || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }

                $previous = $tokens[$i - 1] ?? null;
                $previousId = is_array($previous) ? $previous[0] : null;
                $isHelper = in_array($token[1], ['__', 'trans', 'trans_choice'], true)
                    && ! in_array($previousId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
                $isFacade = in_array($token[1], ['get', 'choice'], true)
                    && $previousId === T_DOUBLE_COLON
                    && is_array($tokens[$i - 2] ?? null)
                    && in_array($tokens[$i - 2][1], ['Lang', '\\Lang'], true);

                $argument = $tokens[$i + 2] ?? null;
                $after = $tokens[$i + 3] ?? null;

                // Only a single string literal can be checked: a variable or
                // a concatenation is a dynamic key.
                if (($isHelper || $isFacade)
                    && is_array($argument)
                    && $argument[0] === T_CONSTANT_ENCAPSED_STRING
                    && in_array($after, [',', ')'], true)
                ) {
                    $strings[] = [
                        str_replace($this->path(''), '', $file->getPathname()),
                        $argument[2],
                        $this->literalValue($argument[1]),
                    ];
                }
            }
        }

        return $strings;
    }
}
