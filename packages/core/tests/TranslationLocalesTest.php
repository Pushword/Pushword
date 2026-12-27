<?php

declare(strict_types=1);

namespace Pushword\Core\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Every locale a package ships carries the English keys, no more, no less: a key added
 * in English only shows its raw name to the sites running that locale.
 */
final class TranslationLocalesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function translationFiles(): iterable
    {
        $packages = \dirname(__DIR__, 2);
        $englishFiles = new Finder()->files()->in($packages.'/*/src')->path('#^(Resources/)?translations/[^/]+\.en\.yaml$#');
        foreach ($englishFiles as $english) {
            $domain = $english->getBasename('.en.yaml');
            $otherLocales = new Finder()->files()->in($english->getPath())->depth(0)
                ->name($domain.'.*.yaml')->notName($english->getFilename());
            foreach ($otherLocales as $file) {
                yield substr($file->getPathname(), \strlen($packages) + 1) => [$english->getPathname(), $file->getPathname()];
            }
        }
    }

    #[DataProvider('translationFiles')]
    public function testLocaleHasTheEnglishKeys(string $english, string $file): void
    {
        $expected = $this->keys(Yaml::parseFile($english));
        $actual = $this->keys(Yaml::parseFile($file));

        self::assertSame([], array_values(array_diff($expected, $actual)), 'Missing keys');
        self::assertSame([], array_values(array_diff($actual, $expected)), 'Keys English does not have');
    }

    /**
     * A constraint names its message by a key: without a text, that key is what the
     * editor or the visitor reads.
     */
    #[DataProvider('validatorLocales')]
    public function testEveryViolationHasAText(string $locale): void
    {
        $packages = \dirname(__DIR__, 2);
        $texts = [];
        foreach (new Finder()->files()->in($packages.'/*/src')->path('#^(Resources/)?translations/validators\.'.$locale.'\.yaml$#') as $file) {
            $texts = [...$texts, ...$this->keys(Yaml::parseFile($file->getPathname()))];
        }

        $used = [];
        foreach (new Finder()->files()->in($packages.'/*/src')->name('*.php') as $file) {
            preg_match_all("/(?:buildViolation\\(\\s*|(?<!success)[mM]essage(?::| =) )'([a-z]\\w*(?:\\.\\w+)+|[a-z]+[A-Z]\\w*)'/", $file->getContents(), $matches);
            $used = [...$used, ...$matches[1]];
        }

        self::assertNotSame([], $used);
        self::assertSame([], array_values(array_diff(array_unique($used), $texts)));
    }

    /** @return iterable<string, array{string}> */
    public static function validatorLocales(): iterable
    {
        yield 'en' => ['en'];
        yield 'fr' => ['fr'];
    }

    /** @return string[] */
    private function keys(mixed $messages, string $prefix = ''): array
    {
        $keys = [];
        foreach (\is_array($messages) ? $messages : [] as $key => $value) {
            if (\is_array($value)) {
                $keys = [...$keys, ...$this->keys($value, $prefix.$key.'.')];

                continue;
            }

            $keys[] = $prefix.$key;
        }

        return $keys;
    }
}
