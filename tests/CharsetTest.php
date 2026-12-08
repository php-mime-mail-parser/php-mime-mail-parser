<?php
namespace PhpMimeMailParser;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class CharsetTest extends TestCase
{
    private const WINDOWS_1257_FROM = "Audron\xEB Bakanait\xEB"; // raw windows-1257 bytes

    private static function failingIconv(): \Closure
    {
        // Simulates glibc iconv without gconv modules (AWS Lambda / Bref)
        return static fn (string $string, string $charset): string|false => false;
    }

    public function testWindows1257HeaderIsDecoded()
    {
        $parser = (new Parser())->setPath(__DIR__ . '/mails/windows-1257.eml');

        $this->assertSame('Labas Audronė', $parser->getHeader('subject'));
        $this->assertSame(
            [['display' => 'Audronė Bakanaitė', 'address' => 'audrone@example.com', 'is_group' => false]],
            $parser->getAddresses('from')
        );
        $this->assertStringContainsString('Sveiki, Audronė!', $parser->getMessageBody('text'));
    }

    #[RequiresPhpExtension('intl')]
    public function testFallsBackToIntlWhenIconvFails()
    {
        $charset = new Charset(self::failingIconv());

        $this->assertSame('Audronė Bakanaitė', $charset->decodeCharset(self::WINDOWS_1257_FROM, 'windows-1257'));
    }

    #[RequiresPhpExtension('intl')]
    public function testParserUsesFallbackWhenIconvFails()
    {
        $parser = new Parser(new Charset(self::failingIconv()));
        $parser->setPath(__DIR__ . '/mails/windows-1257.eml');

        $this->assertSame('Audronė Bakanaitė', $parser->getAddresses('from')[0]['display']);
    }

    public function testReturnsValidUtf8WhenNoConverterKnowsTheCharset()
    {
        // iso-8859-12 is in the alias table but known by neither mbstring, iconv nor ICU
        $charset = new Charset(self::failingIconv());

        $decoded = $charset->decodeCharset(self::WINDOWS_1257_FROM, 'iso-8859-12');

        $this->assertTrue(mb_check_encoding($decoded, 'UTF-8'));
        $this->assertStringStartsWith('Audron', $decoded);
    }

    public function testIconvWarningDoesNotEscapeToErrorHandler()
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });

        try {
            // The default converter calls the real iconv(), which refuses this charset
            $decoded = (new Charset())->decodeCharset(self::WINDOWS_1257_FROM, 'iso-8859-12');
        } finally {
            restore_error_handler();
        }

        $this->assertTrue(mb_check_encoding($decoded, 'UTF-8'));
    }

    public function testUnknownCharsetReturnsValidUtf8()
    {
        $decoded = (new Charset())->decodeCharset(self::WINDOWS_1257_FROM, 'x-unknown-charset');

        $this->assertTrue(mb_check_encoding($decoded, 'UTF-8'));
        $this->assertStringStartsWith('Audron', $decoded);
    }

    public function testUnknownCharsetKeepsValidUtf8Untouched()
    {
        $this->assertSame('Audronė', (new Charset())->decodeCharset('Audronė', 'x-unknown-charset'));
    }

    public function testInvalidUtf8IsScrubbed()
    {
        $decoded = (new Charset())->decodeCharset("caf\xE9", 'utf-8');

        $this->assertTrue(mb_check_encoding($decoded, 'UTF-8'));
        $this->assertStringStartsWith('caf', $decoded);
    }

    public function testMbstringEncodingsDoNotUseIconv()
    {
        $charset = new Charset(function () {
            $this->fail('iconv must not be called for a charset supported by mbstring');
        });

        $this->assertSame('café', $charset->decodeCharset("caf\xE9", 'iso-8859-1'));
    }
}
