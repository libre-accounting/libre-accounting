<?php

namespace Tests\Unit;

use Illuminate\Translation\MessageSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class MessageSelectorTest extends TestCase
{
    #[Test]
    public function it_loads_the_override_instead_of_the_framework_class()
    {
        $file = (new ReflectionClass(MessageSelector::class))->getFileName();

        $this->assertStringContainsString('/overrides/Illuminate/Translation/', $file);
    }

    public static function lines(): array
    {
        return [
            'no spaces' => ['{0} none|{1} one|[2,*] many', [0 => 'none', 1 => 'one', 2 => 'many', 21 => 'many']],
            'space before a condition' => ['{0} none | {1} one | [2,*] many', [0 => 'none', 1 => 'one', 5 => 'many']],
            'space inside a range' => ['{0} none|{1} one|[2, *] many', [1 => 'one', 2 => 'many', 21 => 'many']],
            'spaces around every bound' => ['{ 0 } none|[ 1 , 3 ] few|[ 4 , * ] many', [0 => 'none', 3 => 'few', 4 => 'many']],
        ];
    }

    #[Test]
    #[DataProvider('lines')]
    public function it_picks_the_segment_whose_condition_matches(string $line, array $expected)
    {
        $selector = new MessageSelector();

        foreach ($expected as $number => $text) {
            $this->assertSame($text, $selector->choose($line, $number, 'en-GB'), "count $number");
        }
    }

    #[Test]
    public function it_falls_back_to_the_plural_form_without_conditions()
    {
        $selector = new MessageSelector();

        $this->assertSame('apple', $selector->choose('apple|apples', 1, 'en-GB'));
        $this->assertSame('apples', $selector->choose('apple|apples', 2, 'en-GB'));
    }

    #[Test]
    public function it_takes_a_fractional_count_without_deprecations()
    {
        $selector = new MessageSelector();
        $deprecations = [];

        set_error_handler(function (int $level, string $message) use (&$deprecations) {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);

        try {
            // One locale for each plural rule that takes the count modulo 10 or 100.
            foreach (['pl-PL', 'ru-RU', 'lt-LT', 'sl-SI', 'mk-MK', 'mt-MT', 'lv-LV', 'ro-RO', 'ar-SA'] as $locale) {
                $this->assertContains($selector->choose('a|b|c|d|e|f', 1.5, $locale), ['a', 'b', 'c', 'd', 'e', 'f'], $locale);
            }
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    #[Test]
    public function every_numeric_condition_in_the_language_files_can_be_parsed()
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(glob($root . '/resources/lang/*/*.php'), glob($root . '/modules/*/Resources/lang/*/*.php'));
        $malformed = [];

        foreach ($files as $file) {
            $lines = include $file;

            array_walk_recursive($lines, function ($line, $key) use ($file, $root, &$malformed) {
                if (! is_string($line) || ! str_contains($line, '|')) {
                    return;
                }

                foreach (explode('|', $line) as $segment) {
                    // Placeholders such as {bill_number} hold no digit or star, so they are not conditions.
                    if (! preg_match('/^\s*[\{\[]([^\[\]\{\}]*[\p{N}*][^\[\]\{\}]*)[\}\]]/u', $segment, $matches)) {
                        continue;
                    }

                    $condition = preg_replace('/\s+/', '', $matches[1]);

                    if (! preg_match('/^(-?\d+|(-?\d+|\*),(-?\d+|\*))$/', $condition)) {
                        $malformed[] = str_replace($root . '/', '', $file) . " $key: " . trim($matches[0]);
                    }
                }
            });
        }

        $this->assertSame([], $malformed);
    }
}
