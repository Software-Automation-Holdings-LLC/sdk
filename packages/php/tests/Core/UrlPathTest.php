<?php

declare(strict_types=1);

namespace Isa\Sdk\Tests\Core;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Isa\Sdk\Core\UrlPath;

final class UrlPathTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function singleSegments(): iterable
    {
        yield 'plain id' => ['case_abc', 'case_abc'];
        yield 'space' => ['Mutual of Omaha', 'Mutual%20of%20Omaha'];
        yield 'query' => ['case?x=1', 'case%3Fx%3D1'];
        yield 'fragment' => ['case#frag', 'case%23frag'];
        yield 'encoded dots' => ['%2e%2e', '%252e%252e'];
        yield 'three dots' => ['...', '...'];
    }

    /** @return iterable<string, array{string}> */
    public static function notOneSegment(): iterable
    {
        yield 'empty' => [''];
        yield 'dot' => ['.'];
        yield 'dot dot' => ['..'];
        yield 'extra segment' => ['a/b'];
        yield 'slash' => ['/'];
        yield 'leading slash' => ['/v1/licenses'];
        yield 'parent segment' => ['../licenses'];
        yield 'encoded dots with slash' => ['%2e%2e/v1'];
    }

    #[DataProvider('singleSegments')]
    public function testSegment_SingleSegment_ReturnsEscapedValue(string $value, string $expected): void
    {
        self::assertTrue(UrlPath::isSegment($value));
        self::assertSame($expected, UrlPath::segment($value));
    }

    #[DataProvider('notOneSegment')]
    public function testSegment_ValueThatIsNotOneSegment_Throws(string $value): void
    {
        self::assertFalse(UrlPath::isSegment($value));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a single URL path segment');
        UrlPath::segment($value);
    }
}
