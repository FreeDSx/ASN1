<?php

declare(strict_types=1);

/**
 * This file is part of the FreeDSx ASN1 package.
 *
 * (c) Chad Sikorra <Chad.Sikorra@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\FreeDSx\Asn1\Type;

use FreeDSx\Asn1\Exception\InvalidArgumentException;
use FreeDSx\Asn1\Type\AbstractType;
use FreeDSx\Asn1\Type\IncompleteType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IncompleteTypeTest extends TestCase
{
    private IncompleteType $subject;

    protected function setUp(): void
    {
        $this->subject = new IncompleteType('foo');
    }

    public function test_it_should_have_no_tag_number_by_default(): void
    {
        self::assertNull($this->subject->getTagNumber());
    }

    public function test_it_should_be_constructed_with_a_tag_number_class_and_whether_its_constructed(): void
    {
        $subject = new IncompleteType(
            'foo',
            1,
            AbstractType::TAG_CLASS_APPLICATION,
            true,
        );

        self::assertSame(
            'foo',
            $subject->getValue(),
        );
        self::assertSame(
            AbstractType::TAG_CLASS_APPLICATION,
            $subject->getTagClass(),
        );
        self::assertSame(
            1,
            $subject->getTagNumber(),
        );
        self::assertTrue($subject->getIsConstructed());
    }

    public function test_the_length_of_a_value_given_whole_is_its_size(): void
    {
        self::assertSame(
            3,
            $this->subject->getLength(),
        );
    }

    public function test_a_type_within_a_buffer_has_only_its_part_of_the_buffer_as_its_value(): void
    {
        $subject = IncompleteType::within(
            'xxfooyy',
            2,
            3,
        );

        self::assertSame(
            [3, 'foo'],
            [$subject->getLength(), $subject->getValue()],
        );
    }

    public function test_reading_a_type_within_a_buffer_leaves_it_holding_only_its_own_value(): void
    {
        $subject = IncompleteType::within(
            'xxfooyy',
            2,
            3,
        );

        $subject->getValue();

        self::assertSame(
            ['foo', 0],
            [$subject->getBuffer(), $subject->getOffset()],
        );
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function partOutsideTheBufferProvider(): iterable
    {
        yield 'a negative offset' => [-1, 3];
        yield 'a negative length' => [2, -1];
        yield 'a part running past the end' => [5, 3];
    }

    #[DataProvider('partOutsideTheBufferProvider')]
    public function test_a_type_said_to_lie_outside_its_buffer_is_refused(
        int $offset,
        int $length,
    ): void {
        $this->expectException(InvalidArgumentException::class);

        IncompleteType::within(
            'xxfooyy',
            $offset,
            $length,
        );
    }
}
