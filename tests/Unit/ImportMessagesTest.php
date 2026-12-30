<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ImportMessagesTest extends TestCase
{
    public function testEveryLanguageShouldSayWhatIsWrongWithTheFile()
    {
        $placeholders = [
            'import_column' => [':message', ':column', ':line'],
            'import_rows'   => [':sheet', ':rows', ':limit'],
        ];

        $files = glob(__DIR__ . '/../../resources/lang/*/messages.php');

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $errors = (require $file)['error'];

            foreach ($placeholders as $key => $names) {
                foreach ($names as $name) {
                    $this->assertStringContainsString($name, $errors[$key], $file);
                }
            }
        }
    }
}
