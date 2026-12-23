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

namespace Tests\Unit\FreeDSx\Asn1\Encoder;

use DateTime;
use DateTimeZone;
use FreeDSx\Asn1\Encoder\BerEncoder;
use FreeDSx\Asn1\Encoder\EncoderOptions;
use FreeDSx\Asn1\Exception\EncoderException;
use FreeDSx\Asn1\Exception\InvalidArgumentException;
use FreeDSx\Asn1\Exception\PartialPduException;
use FreeDSx\Asn1\Exception\PduDepthException;
use FreeDSx\Asn1\Exception\PduElementsException;
use FreeDSx\Asn1\Exception\PduLengthException;
use FreeDSx\Asn1\Exception\PduTagNumberException;
use FreeDSx\Asn1\Type\AbstractType;
use FreeDSx\Asn1\Type\BitStringType;
use FreeDSx\Asn1\Type\BmpStringType;
use FreeDSx\Asn1\Type\BooleanType;
use FreeDSx\Asn1\Type\CharacterStringType;
use FreeDSx\Asn1\Type\EnumeratedType;
use FreeDSx\Asn1\Type\GeneralizedTimeType;
use FreeDSx\Asn1\Type\GeneralStringType;
use FreeDSx\Asn1\Type\GraphicStringType;
use FreeDSx\Asn1\Type\IA5StringType;
use FreeDSx\Asn1\Type\IncompleteType;
use FreeDSx\Asn1\Type\IntegerType;
use FreeDSx\Asn1\Type\NullType;
use FreeDSx\Asn1\Type\NumericStringType;
use FreeDSx\Asn1\Type\OctetStringType;
use FreeDSx\Asn1\Type\OidType;
use FreeDSx\Asn1\Type\PrintableStringType;
use FreeDSx\Asn1\Type\RawType;
use FreeDSx\Asn1\Type\RealType;
use FreeDSx\Asn1\Type\RelativeOidType;
use FreeDSx\Asn1\Type\SequenceType;
use FreeDSx\Asn1\Type\SetType;
use FreeDSx\Asn1\Type\TeletexStringType;
use FreeDSx\Asn1\Type\UniversalStringType;
use FreeDSx\Asn1\Type\UtcTimeType;
use FreeDSx\Asn1\Type\Utf8StringType;
use FreeDSx\Asn1\Type\VideotexStringType;
use FreeDSx\Asn1\Type\VisibleStringType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BerEncoderTest extends TestCase
{
    private BerEncoder $subject;

    protected function setUp(): void
    {
        $this->subject = new BerEncoder();
    }

    public function test_it_should_set_options(): void
    {
        $options = new EncoderOptions(bitstringPadding: '1');

        $this->subject->setOptions($options);

        self::assertSame(
            $options,
            $this->subject->getOptions(),
        );
    }

    public function test_it_should_get_options(): void
    {
        self::assertSame(
            '0',
            $this->subject->getOptions()->bitstringPadding,
        );
        self::assertSame(
            16,
            $this->subject->getOptions()->maxDepth,
        );
        self::assertSame(
            0,
            $this->subject->getOptions()->maxElements,
        );
    }

    public function test_it_should_accept_options_via_the_constructor(): void
    {
        $subject = new BerEncoder(new EncoderOptions(bitstringPadding: '1'));

        self::assertSame(
            '1',
            $subject->getOptions()->bitstringPadding,
        );
    }

    public function test_it_should_reject_a_root_pdu_whose_declared_length_exceeds_the_max_length(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxLength: 100));

        $this->expectException(PduLengthException::class);

        $subject->decode(hex2bin('3084000000c8'));
    }

    public function test_it_should_decode_a_root_pdu_within_the_max_length(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxLength: 1000));
        $encoded = $subject->encode(new OctetStringType('foo'));

        self::assertEquals(
            new OctetStringType('foo'),
            $subject->decode($encoded),
        );
    }

    public function test_it_should_treat_an_oversized_declared_length_as_partial_when_no_max_length_is_set(): void
    {
        $this->expectException(PartialPduException::class);

        $this->subject->decode(hex2bin('3084000000c8'));
    }

    public function test_it_should_treat_a_high_tag_number_without_a_length_as_partial(): void
    {
        $this->expectException(PartialPduException::class);
        $this->expectExceptionMessage('Not enough data to decode the length.');

        $this->subject->decode(hex2bin('1f8101'));
    }

    public function test_it_should_reject_constructed_types_nested_beyond_the_max_depth(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 2));

        $this->expectException(PduDepthException::class);
        $this->expectExceptionMessage('The constructed type nesting depth exceeds the maximum allowed depth of 2.');

        $subject->decode(hex2bin('300430023000'));
    }

    public function test_it_should_decode_constructed_types_nested_to_the_max_depth(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 3));

        self::assertEquals(
            new SequenceType(new SequenceType(new SequenceType())),
            $subject->decode(hex2bin('300430023000')),
        );
    }

    public function test_it_should_count_sets_towards_the_max_depth(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 2));

        $this->expectException(PduDepthException::class);

        $subject->decode(hex2bin('310431023100'));
    }

    public function test_it_should_count_tag_mapped_constructed_types_towards_the_max_depth(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 2));

        $this->expectException(PduDepthException::class);

        $subject->decode(
            hex2bin('600460026000'),
            [AbstractType::TAG_CLASS_APPLICATION => [0 => AbstractType::TAG_TYPE_SEQUENCE]],
        );
    }

    public function test_it_should_enforce_the_max_depth_when_completing_an_incomplete_type(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 2));

        $this->expectException(PduDepthException::class);

        $subject->complete(
            new IncompleteType(
                hex2bin('30023000'),
                0,
                AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
                true,
            ),
            AbstractType::TAG_TYPE_SEQUENCE,
        );
    }

    public function test_it_should_reset_the_depth_after_a_rejected_decode(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 2));
        try {
            $subject->decode(hex2bin('300430023000'));
            self::fail('Expected the decode to exceed the max depth.');
        } catch (PduDepthException) {
        }

        self::assertEquals(
            new SequenceType(new SequenceType()),
            $subject->decode(hex2bin('30023000')),
        );
    }

    /**
     * @return iterable<string, array{EncoderOptions, ?int}>
     */
    public static function failedDecodeProvider(): iterable
    {
        yield 'a partial PDU' => [
            new EncoderOptions(),
            6,
        ];
        yield 'a PDU past the max length' => [
            new EncoderOptions(maxLength: 8),
            null,
        ];
        yield 'a PDU past the max elements' => [
            new EncoderOptions(maxElements: 2),
            null,
        ];
    }

    #[DataProvider('failedDecodeProvider')]
    public function test_a_failed_decode_does_not_keep_the_callers_buffer(
        EncoderOptions $options,
        ?int $length,
    ): void {
        $subject = new BerEncoder($options);
        $buffer = substr(
            $subject->encode(new SequenceType(
                new OctetStringType('foo'),
                new OctetStringType('bar'),
                new OctetStringType('baz'),
            )),
            0,
            $length,
        );
        $before = self::zvalOf($buffer);

        try {
            $subject->decode($buffer);
            self::fail('The decode should have failed.');
        } catch (EncoderException) {
        }

        self::assertSame(
            [false, $before],
            [str_contains($before, 'interned'), self::zvalOf($buffer)],
        );
    }

    public function test_a_failed_complete_does_not_keep_the_value_it_was_given(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxDepth: 2));
        $value = (string) hex2bin('30023000');
        $before = self::zvalOf($value);

        try {
            $subject->complete(
                new IncompleteType(
                    $value,
                    0,
                    AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
                    true,
                ),
                AbstractType::TAG_TYPE_SEQUENCE,
            );
            self::fail('The complete should have failed.');
        } catch (PduDepthException) {
        }

        self::assertSame(
            [false, $before],
            [str_contains($before, 'interned'), self::zvalOf($value)],
        );
    }

    public function test_it_should_reject_nesting_beyond_the_default_max_depth(): void
    {
        $type = new SequenceType();
        for ($i = 1; $i < 17; $i++) {
            $type = new SequenceType($type);
        }

        $this->expectException(PduDepthException::class);

        $this->subject->decode($this->subject->encode($type));
    }

    public function test_it_should_reject_a_pdu_holding_more_elements_than_the_max_elements(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 2));

        $this->expectException(PduElementsException::class);
        $this->expectExceptionMessage('The PDU holds more than the maximum allowed 2 elements.');

        $subject->decode(hex2bin('3006050005000500'));
    }

    public function test_it_should_decode_a_pdu_holding_exactly_the_max_elements(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 3));

        self::assertEquals(
            new SequenceType(
                new NullType(),
                new NullType(),
                new NullType(),
            ),
            $subject->decode(hex2bin('3006050005000500')),
        );
    }

    public function test_it_should_count_elements_across_every_nesting_level(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 2));

        $this->expectException(PduElementsException::class);

        $subject->decode(hex2bin('3006300205000500'));
    }

    public function test_it_should_enforce_the_max_elements_when_completing_an_incomplete_type(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 2));

        $this->expectException(PduElementsException::class);

        $subject->complete(
            new IncompleteType(
                hex2bin('050005000500'),
                0,
                AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
                true,
            ),
            AbstractType::TAG_TYPE_SEQUENCE,
        );
    }

    public function test_it_should_count_the_elements_of_each_decode_afresh(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 2));
        $subject->decode(hex2bin('300405000500'));

        self::assertEquals(
            new SequenceType(
                new NullType(),
                new NullType(),
            ),
            $subject->decode(hex2bin('300405000500')),
        );
    }

    public function test_it_should_reset_the_element_count_after_a_rejected_decode(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 2));
        try {
            $subject->decode(hex2bin('3006050005000500'));
            self::fail('Expected the decode to exceed the max elements.');
        } catch (PduElementsException) {
        }

        self::assertEquals(
            new SequenceType(
                new NullType(),
                new NullType(),
            ),
            $subject->decode(hex2bin('300405000500')),
        );
    }

    public function test_it_should_report_the_elements_the_last_decode_held(): void
    {
        $this->subject->decode(hex2bin('3006050005000500'));

        self::assertSame(
            3,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_the_elements_of_every_nesting_level(): void
    {
        $this->subject->decode(hex2bin('3006300205000500'));

        self::assertSame(
            3,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_an_incomplete_type_as_one_element(): void
    {
        $this->subject->decode(hex2bin('3006a00405000500'));

        self::assertSame(
            1,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_no_elements_for_a_primitive_root(): void
    {
        $this->subject->decode(hex2bin('0500'));

        self::assertSame(
            0,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_the_elements_a_completed_type_held(): void
    {
        $this->subject->complete(
            new IncompleteType(
                hex2bin('050005000500'),
                0,
                AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
                true,
            ),
            AbstractType::TAG_TYPE_SEQUENCE,
        );

        self::assertSame(
            3,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_no_elements_for_a_completed_primitive(): void
    {
        $this->subject->complete(
            new IncompleteType(
                'foo',
                0,
                AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
            ),
            AbstractType::TAG_TYPE_OCTET_STRING,
        );

        self::assertSame(
            0,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_the_elements_held_under_a_max_elements(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 3));
        $subject->decode(hex2bin('3006050005000500'));

        self::assertSame(
            3,
            $subject->getLastElementCount(),
        );
    }

    public function test_it_should_report_no_elements_after_a_rejected_decode(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxElements: 2));
        $subject->decode(hex2bin('300405000500'));
        try {
            $subject->decode(hex2bin('3006050005000500'));
            self::fail('Expected the decode to exceed the max elements.');
        } catch (PduElementsException) {
        }

        self::assertSame(
            0,
            $subject->getLastElementCount(),
        );
    }

    public function test_it_should_keep_the_element_count_when_encoding(): void
    {
        $this->subject->decode(hex2bin('3006050005000500'));
        $this->subject->encode(new SequenceType(new NullType()));

        self::assertSame(
            3,
            $this->subject->getLastElementCount(),
        );
    }

    public function test_it_should_decode_long_definite_length_when_the_length_is_the_exact_size_of_the_payload(): void
    {
        $tagAndLength = hex2bin('3084000000350201');
        $value = hex2bin('1e63840000002c040864633d6c6f63616c0a01000a0100020100020100010100870b6f626a656374636c617373308400000000');
        $length = strlen($tagAndLength . $value);

        self::assertInstanceOf(SequenceType::class, $this->subject->decode($tagAndLength . $value));
        self::assertSame(
            $length,
            $this->subject->getLastPosition(),
        );
    }

    public function test_it_should_decode_long_definite_length(): void
    {
        $chars = str_pad('0', 131071, '0');

        self::assertEquals(
            new OctetStringType($chars),
            $this->subject->decode(hex2bin('048301ffff') . $chars),
        );
    }

    public function test_it_should_encode_long_definite_length(): void
    {
        $chars = str_pad('', 131071, '0');

        self::assertSame(
            hex2bin('048301ffff') . $chars,
            $this->subject->encode(new OctetStringType($chars)),
        );
    }

    #[DataProvider('lengthHeaderProvider')]
    public function test_it_should_encode_the_length_across_length_boundaries(
        int $length,
        string $header,
    ): void {
        $value = str_repeat('a', $length);

        self::assertSame(
            hex2bin($header) . $value,
            $this->subject->encode(new OctetStringType($value)),
        );
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function lengthHeaderProvider(): array
    {
        return [
            '0 (empty)' => [
                0,
                '0400',
            ],
            '127 (short form max)' => [
                127,
                '047f',
            ],
            '128 (long form min)' => [
                128,
                '048180',
            ],
            '255 (one length octet max)' => [
                255,
                '0481ff',
            ],
            '256 (two length octets)' => [
                256,
                '04820100',
            ],
            '65535 (two length octets max)' => [
                65535,
                '0482ffff',
            ],
            '65536 (three length octets)' => [
                65536,
                '0483010000',
            ],
        ];
    }

    public function test_it_should_encode_nested_long_definite_lengths(): void
    {
        $value = str_repeat('a', 200);

        self::assertSame(
            hex2bin('3081cb' . '0481c8') . $value,
            $this->subject->encode(new SequenceType(new OctetStringType($value))),
        );
    }

    public function test_it_should_encode_a_high_tag_number_with_a_long_definite_length(): void
    {
        $value = str_repeat('a', 200);

        self::assertSame(
            hex2bin('1f8100' . '81c8') . $value,
            $this->subject->encode((new OctetStringType($value))->setTagNumber(128)),
        );
    }

    public function test_it_should_not_allow_long_definite_length_greater_than_or_equal_to_127(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('04ff'));
    }

    public function test_it_should_throw_when_encoding_an_unsupported_type(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessageMatches('/is not currently supported/');

        $this->subject->encode(new IncompleteType("\x00"));
    }

    public function test_it_should_return_consistent_results_when_encoding_and_decoding_the_same_oid_twice(): void
    {
        $oid = '1.3.6.1.4.1.311.21.20';
        $first = $this->subject->encode(new OidType($oid));
        $second = $this->subject->encode(new OidType($oid));

        self::assertSame($first, $second);

        $firstDecoded = $this->subject->decode($first);
        $secondDecoded = $this->subject->decode($first);

        self::assertSame($oid, $firstDecoded->getValue());
        self::assertSame($oid, $secondDecoded->getValue());
    }

    public function test_it_should_return_consistent_results_when_encoding_and_decoding_the_same_relative_oid_twice(): void
    {
        $oid = '8571.3.2';
        $first = $this->subject->encode(new RelativeOidType($oid));
        $second = $this->subject->encode(new RelativeOidType($oid));

        self::assertSame($first, $second);

        $firstDecoded = $this->subject->decode($first);
        $secondDecoded = $this->subject->decode($first);

        self::assertSame($oid, $firstDecoded->getValue());
        self::assertSame($oid, $secondDecoded->getValue());
    }

    public function test_it_should_decode_a_boolean_true_type(): void
    {
        self::assertEquals(
            new BooleanType(true),
            $this->subject->decode(hex2bin('0101FF')),
        );
        self::assertEquals(
            new BooleanType(true),
            $this->subject->decode(hex2bin('0101F3')),
        );
    }

    public function test_it_should_decode_a_boolean_false_type(): void
    {
        self::assertEquals(
            new BooleanType(false),
            $this->subject->decode(hex2bin('010100')),
        );
    }

    public function test_it_should_encode_a_boolean_type(): void
    {
        self::assertSame(
            hex2bin('0101FF'),
            $this->subject->encode(new BooleanType(true)),
        );
        self::assertSame(
            hex2bin('010100'),
            $this->subject->encode(new BooleanType(false)),
        );
    }

    public function test_it_should_decode_a_null_type(): void
    {
        self::assertEquals(
            new NullType(),
            $this->subject->decode(hex2bin('0500')),
        );
    }

    public function test_it_should_encode_a_null_type(): void
    {
        self::assertSame(
            hex2bin('0500'),
            $this->subject->encode(new NullType()),
        );
    }

    public function test_it_should_decode_a_zero_integer_type(): void
    {
        self::assertEquals(
            new IntegerType(0),
            $this->subject->decode(hex2bin('020100')),
        );
    }

    public function test_it_should_encode_a_zero_integer_type(): void
    {
        self::assertSame(
            hex2bin('020100'),
            $this->subject->encode(new IntegerType(0)),
        );
    }

    public function test_it_should_decode_a_big_int_positive_integer_type(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new IntegerType('18446744073709551615'),
            $this->subject->decode(hex2bin('020900ffffffffffffffff')),
        );
    }

    public function test_it_should_decode_a_positive_integer_type(): void
    {
        self::assertEquals(
            new IntegerType(9223372036854775807),
            $this->subject->decode(hex2bin('02087FFFFFFFFFFFFFFF')),
        );
        self::assertEquals(
            new IntegerType(4294967296),
            $this->subject->decode(hex2bin('02050100000000')),
        );
        self::assertEquals(
            new IntegerType(4294967295),
            $this->subject->decode(hex2bin('020500FFFFFFFF')),
        );
        self::assertEquals(
            new IntegerType(2147483648),
            $this->subject->decode(hex2bin('02050080000000')),
        );
        self::assertEquals(
            new IntegerType(2147483647),
            $this->subject->decode(hex2bin('02047FFFFFFF')),
        );
        self::assertEquals(
            new IntegerType(27066),
            $this->subject->decode(hex2bin('020269BA')),
        );
        self::assertEquals(
            new IntegerType(256),
            $this->subject->decode(hex2bin('02020100')),
        );
        self::assertEquals(
            new IntegerType(255),
            $this->subject->decode(hex2bin('020200FF')),
        );
        self::assertEquals(
            new IntegerType(127),
            $this->subject->decode(hex2bin('02017F')),
        );
        self::assertEquals(
            new IntegerType(128),
            $this->subject->decode(hex2bin('02020080')),
        );
    }

    public function test_it_should_encode_a_big_int_positive_integer_type(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('020900ffffffffffffffff'),
            $this->subject->encode(new IntegerType('18446744073709551615')),
        );
    }

    public function test_it_should_encode_a_positive_integer_type(): void
    {
        self::assertSame(
            hex2bin('02087FFFFFFFFFFFFFFF'),
            $this->subject->encode(new IntegerType('9223372036854775807')),
        );
        self::assertSame(
            hex2bin('02050100000000'),
            $this->subject->encode(new IntegerType('4294967296')),
        );
        self::assertSame(
            hex2bin('020500FFFFFFFF'),
            $this->subject->encode(new IntegerType('4294967295')),
        );
        self::assertSame(
            hex2bin('02050080000000'),
            $this->subject->encode(new IntegerType('2147483648')),
        );
        self::assertSame(
            hex2bin('02047FFFFFFF'),
            $this->subject->encode(new IntegerType('2147483647')),
        );
        self::assertSame(
            hex2bin('020269BA'),
            $this->subject->encode(new IntegerType(27066)),
        );
        self::assertSame(
            hex2bin('02020100'),
            $this->subject->encode(new IntegerType(256)),
        );
        self::assertSame(
            hex2bin('020200FF'),
            $this->subject->encode(new IntegerType(255)),
        );
        self::assertSame(
            hex2bin('02017F'),
            $this->subject->encode(new IntegerType(127)),
        );
        self::assertSame(
            hex2bin('02020080'),
            $this->subject->encode(new IntegerType(128)),
        );
    }

    public function test_it_should_decode_a_big_int_negative_integer_type(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new IntegerType('-18446744073709551615'),
            $this->subject->decode(hex2bin('0209ff0000000000000001')),
        );
    }

    public function test_it_should_decode_a_negative_integer_type(): void
    {
        self::assertEquals(
            new IntegerType('-9223372036854775807'),
            $this->subject->decode(hex2bin('02088000000000000001')),
        );
        self::assertEquals(
            new IntegerType(-4294967296),
            $this->subject->decode(hex2bin('0205FF00000000')),
        );
        self::assertEquals(
            new IntegerType(-4294967295),
            $this->subject->decode(hex2bin('0205FF00000001')),
        );
        self::assertEquals(
            new IntegerType(-2147483648),
            $this->subject->decode(hex2bin('020480000000')),
        );
        self::assertEquals(
            new IntegerType(-2147483647),
            $this->subject->decode(hex2bin('020480000001')),
        );
        self::assertEquals(
            new IntegerType(-32768),
            $this->subject->decode(hex2bin('02028000')),
        );
        self::assertEquals(
            new IntegerType(-27066),
            $this->subject->decode(hex2bin('02029646')),
        );
        self::assertEquals(
            new IntegerType(-127),
            $this->subject->decode(hex2bin('020181')),
        );
        self::assertEquals(
            new IntegerType(-128),
            $this->subject->decode(hex2bin('020180')),
        );
        self::assertEquals(
            new IntegerType(-129),
            $this->subject->decode(hex2bin('0202FF7F')),
        );
        self::assertEquals(
            new IntegerType(-1),
            $this->subject->decode(hex2bin('0201FF')),
        );
    }

    public function test_it_should_decode_the_minimum_native_integer_as_an_int(): void
    {
        self::assertSame(
            PHP_INT_MIN,
            $this->subject->decode(hex2bin('02088000000000000000'))->getValue(),
        );
    }

    public function test_it_should_decode_a_non_minimal_integer_longer_than_a_native_int(): void
    {
        self::assertSame(
            PHP_INT_MAX,
            $this->subject->decode(hex2bin('0209007FFFFFFFFFFFFFFF'))->getValue(),
        );
    }

    public function test_it_should_encode_the_minimum_native_integer(): void
    {
        foreach ([PHP_INT_MIN, (string) PHP_INT_MIN] as $value) {
            self::assertSame(
                hex2bin('02088000000000000000'),
                $this->subject->encode(new IntegerType($value)),
            );
        }
    }

    public function test_it_should_decode_the_minimum_native_integer_as_an_int_when_it_has_leading_sign_octets(): void
    {
        self::assertSame(
            PHP_INT_MIN,
            $this->subject->decode(hex2bin('0209ff8000000000000000'))->getValue(),
        );
    }

    public function test_it_should_encode_a_big_int_negative_integer_type(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('0209ff0000000000000001'),
            $this->subject->encode(new IntegerType('-18446744073709551615')),
        );
    }

    public function test_it_should_encode_a_negative_integer_type(): void
    {
        self::assertSame(
            hex2bin('02088000000000000001'),
            $this->subject->encode(new IntegerType('-9223372036854775807')),
        );
        self::assertSame(
            hex2bin('0205FF00000000'),
            $this->subject->encode(new IntegerType('-4294967296')),
        );
        self::assertSame(
            hex2bin('0205FF00000001'),
            $this->subject->encode(new IntegerType('-4294967295')),
        );
        self::assertSame(
            hex2bin('020480000000'),
            $this->subject->encode(new IntegerType('-2147483648')),
        );
        self::assertSame(
            hex2bin('020480000001'),
            $this->subject->encode(new IntegerType('-2147483647')),
        );
        self::assertSame(
            hex2bin('02029646'),
            $this->subject->encode(new IntegerType(-27066)),
        );
        self::assertSame(
            hex2bin('020181'),
            $this->subject->encode(new IntegerType(-127)),
        );
        self::assertSame(
            hex2bin('020180'),
            $this->subject->encode(new IntegerType(-128)),
        );
        self::assertSame(
            hex2bin('0202FF7F'),
            $this->subject->encode(new IntegerType(-129)),
        );
        self::assertSame(
            hex2bin('0201FF'),
            $this->subject->encode(new IntegerType(-1)),
        );
    }

    public function test_it_should_encode_a_real_type_special_cases(): void
    {
        self::assertSame(
            hex2bin('090140'),
            $this->subject->encode(new RealType(INF)),
        );
        self::assertSame(
            hex2bin('090141'),
            $this->subject->encode(new RealType(-INF)),
        );
        self::assertSame(
            hex2bin('0900'),
            $this->subject->encode(new RealType(0)),
        );
    }

    public function test_it_should_decode_a_real_type_special_cases(): void
    {
        self::assertEquals(
            new RealType(INF),
            $this->subject->decode(hex2bin('090140')),
        );
        self::assertEquals(
            new RealType(-INF),
            $this->subject->decode(hex2bin('090141')),
        );
        self::assertEquals(
            new RealType(0),
            $this->subject->decode(hex2bin('0900')),
        );
    }

    public function test_it_should_decode_an_octet_string_type(): void
    {
        self::assertEquals(
            new OctetStringType('1.3.6.1.4.1.1466.20037'),
            $this->subject->decode(hex2bin('0416312e332e362e312e342e312e313436362e3230303337')),
        );
    }

    public function test_it_should_encode_an_octet_string(): void
    {
        self::assertSame(
            hex2bin('0416312e332e362e312e342e312e313436362e3230303337'),
            $this->subject->encode(new OctetStringType('1.3.6.1.4.1.1466.20037')),
        );
    }

    public function test_it_should_decode_an_enumerated_type(): void
    {
        self::assertEquals(
            new EnumeratedType(1),
            $this->subject->decode(hex2bin('0A0101')),
        );
    }

    public function test_it_should_encode_an_enumerated_type(): void
    {
        self::assertSame(
            hex2bin('0A0101'),
            $this->subject->encode(new EnumeratedType(1)),
        );
    }

    public function test_it_should_decode_a_sequence_type(): void
    {
        self::assertEquals(
            new SequenceType(
                new IntegerType(1),
                new IntegerType(2),
                new BooleanType(true),
            ),
            $this->subject->decode(hex2bin('30090201010201020101ff')),
        );
    }

    public function test_it_should_encode_a_sequence_type(): void
    {
        self::assertSame(
            hex2bin('30090201010201020101ff'),
            $this->subject->encode(new SequenceType(
                new IntegerType(1),
                new IntegerType(2),
                new BooleanType(true),
            )),
        );
    }

    public function test_it_should_encode_a_bit_string(): void
    {
        self::assertSame(
            hex2bin('0304066e5dc0'),
            $this->subject->encode(new BitStringType('011011100101110111')),
        );
        self::assertSame(
            hex2bin('030200ff'),
            $this->subject->encode(new BitStringType('11111111')),
        );
        self::assertSame(
            hex2bin('03020700'),
            $this->subject->encode(new BitStringType('0')),
        );
        self::assertSame(
            hex2bin('03020400'),
            $this->subject->encode(new BitStringType('0000')),
        );
        self::assertSame(
            hex2bin('030100'),
            $this->subject->encode(new BitStringType('')),
        );
    }

    public function test_it_should_encode_a_bit_string_to_a_min_length_if_specified(): void
    {
        self::assertSame(
            hex2bin('03050001000000'),
            $this->subject->encode(BitStringType::fromInteger(1, 32)),
        );
    }

    public function test_it_should_not_allow_an_invalid_amount_of_unused_bits_in_a_bit_string_when_decoding(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The unused bits in a bit string must be between 0 and 7, got: 8');

        $this->subject->decode(hex2bin('03020801'));
    }

    public function test_it_should_decode_a_bit_string(): void
    {
        self::assertEquals(
            new BitStringType('011011100101110111'),
            $this->subject->decode(hex2bin('0304066e5dc0')),
        );
        self::assertEquals(
            new BitStringType('11111111'),
            $this->subject->decode(hex2bin('030200ff')),
        );
        self::assertEquals(
            new BitStringType('0'),
            $this->subject->decode(hex2bin('03020700')),
        );
        self::assertEquals(
            new BitStringType('0000'),
            $this->subject->decode(hex2bin('03020400')),
        );
        self::assertEquals(
            new BitStringType(''),
            $this->subject->decode(hex2bin('030100')),
        );
    }

    #[DataProvider('bitStringsWithoutUnusedBitsOctet')]
    public function test_it_should_not_allow_a_bit_string_without_its_unused_bits_octet(string $hex): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The encoded bit string is malformed. It has no unused bits octet.');

        $this->subject->decode(hex2bin($hex));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bitStringsWithoutUnusedBitsOctet(): array
    {
        return [
            'at the end of the data' => ['0300'],
            'followed by another element' => ['300403000400'],
        ];
    }

    public function test_it_should_not_allow_unused_bits_in_an_empty_bit_string(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage(
            'If the bit string is empty the unused bits must be set to 0. However, it is set to 5.',
        );

        $this->subject->decode(hex2bin('030105'));
    }

    public function test_it_should_decode_an_oid_with_a_bigint(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new OidType('1.2.840.18446744073709551615.1'),
            $this->subject->decode(hex2bin('060e2a864881ffffffffffffffff7f01')),
        );
    }

    public function test_it_should_decode_an_oid_with_a_bigint_in_the_second_component(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new OidType('2.18446744073709551615'),
            $this->subject->decode(hex2bin('060A8280808080808080804F')),
        );
    }

    public function test_it_should_decode_an_oid_component_larger_than_a_native_int_to_its_full_value(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new OidType('1.3.6.1.4.1.18446744073709551744'),
            $this->subject->decode((string) hex2bin('060f2b0601040182808080808080808100')),
        );
    }

    public function test_it_should_decode_a_second_oid_component_larger_than_a_native_int_to_its_full_value(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new OidType('2.18446744073709551744'),
            $this->subject->decode((string) hex2bin('060a82808080808080808150')),
        );
    }

    public function test_it_should_decode_an_oid_with_a_first_subidentifier_just_past_the_max_int(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        # The first subidentifier is 2^63.
        self::assertSame(
            '2.9223372036854775728',
            $this->subject->decode(hex2bin('060a81808080808080808000'))->getValue(),
        );
    }

    public function test_it_should_decode_an_oid(): void
    {
        self::assertEquals(
            new OidType('0.0'),
            $this->subject->decode(hex2bin('060100')),
        );
        self::assertEquals(
            new OidType('1.2'),
            $this->subject->decode(hex2bin('06012A')),
        );
        self::assertEquals(
            new OidType('2.255'),
            $this->subject->decode(hex2bin('0602824F')),
        );
        self::assertEquals(
            new OidType('2.999.3'),
            $this->subject->decode(hex2bin('0603883703')),
        );
        self::assertEquals(
            new OidType('1.3.6.1.4.1.311.21.20'),
            $this->subject->decode(hex2bin('06092b0601040182371514')),
        );
        self::assertEquals(
            new OidType('1.2.840.113549'),
            $this->subject->decode(hex2bin('06062a864886f70d')),
        );
        self::assertEquals(
            new OidType('1.2.127'),
            $this->subject->decode(hex2bin('06022a7f')),
        );
        self::assertEquals(
            new OidType('1.2.128'),
            $this->subject->decode(hex2bin('06032a8100')),
        );
        self::assertEquals(
            new OidType('1.2.8192'),
            $this->subject->decode(hex2bin('06032ac000')),
        );
        self::assertEquals(
            new OidType('1.2.16383'),
            $this->subject->decode(hex2bin('06032aff7f')),
        );
        self::assertEquals(
            new OidType('1.2.2097152'),
            $this->subject->decode(hex2bin('06052a81808000')),
        );
        self::assertEquals(
            new OidType('1.2.268435455'),
            $this->subject->decode(hex2bin('06052affffff7f')),
        );
    }

    public function test_it_should_encode_an_oid_with_a_bigint(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('060e2a864881ffffffffffffffff7f01'),
            $this->subject->encode(new OidType('1.2.840.18446744073709551615.1')),
        );
    }

    public function test_it_should_encode_an_oid_with_a_bigint_in_the_second_component(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('060A8280808080808080804F'),
            $this->subject->encode(new OidType('2.18446744073709551615')),
        );
    }

    public function test_it_should_encode_an_oid(): void
    {
        self::assertSame(
            hex2bin('060100'),
            $this->subject->encode(new OidType('0.0')),
        );
        self::assertSame(
            hex2bin('06012A'),
            $this->subject->encode(new OidType('1.2')),
        );
        self::assertSame(
            hex2bin('0602824F'),
            $this->subject->encode(new OidType('2.255')),
        );
        self::assertSame(
            hex2bin('0603883703'),
            $this->subject->encode(new OidType('2.999.3')),
        );
        self::assertSame(
            hex2bin('06092b0601040182371514'),
            $this->subject->encode(new OidType('1.3.6.1.4.1.311.21.20')),
        );
        self::assertSame(
            hex2bin('06062a864886f70d'),
            $this->subject->encode(new OidType('1.2.840.113549')),
        );
        self::assertSame(
            hex2bin('06022a7f'),
            $this->subject->encode(new OidType('1.2.127')),
        );
        self::assertSame(
            hex2bin('06032a8100'),
            $this->subject->encode(new OidType('1.2.128')),
        );
        self::assertSame(
            hex2bin('06032ac000'),
            $this->subject->encode(new OidType('1.2.8192')),
        );
        self::assertSame(
            hex2bin('06032aff7f'),
            $this->subject->encode(new OidType('1.2.16383')),
        );
        self::assertSame(
            hex2bin('06052a81808000'),
            $this->subject->encode(new OidType('1.2.2097152')),
        );
        self::assertSame(
            hex2bin('06052affffff7f'),
            $this->subject->encode(new OidType('1.2.268435455')),
        );
    }

    public function test_it_should_handle_a_near_max_int_on_64bit(): void
    {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped('This test is only valid for 64 bit architecture.');
        }

        self::assertSame(
            hex2bin('0609FFFFFFFFFFFFFFFF7F'),
            $this->subject->encode(new OidType('2.9223372036854775727')),
        );
    }

    public function test_it_should_handle_a_max_int_on_64bit(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('060A81808080808080808000'),
            $this->subject->encode(new OidType('2.9223372036854775728')),
        );
    }

    public function test_it_should_encode_an_oid_with_a_second_component_just_past_the_max_int(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('060A81808080808080808050'),
            $this->subject->encode(new OidType('2.9223372036854775808')),
        );
    }

    public function test_it_should_not_accept_an_oid_with_a_first_identifier_greater_than_2(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->encode(new OidType('3.1'));
    }

    public function test_it_should_encode_a_generalized_time_string_non_utc_with_a_differential(): void
    {
        $datetime = new DateTime('20180318', new DateTimeZone('America/Chicago'));

        self::assertSame(
            hex2bin('1813') . '20180318000000-0500',
            $this->subject->encode(new GeneralizedTimeType(
                $datetime,
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_DIFF,
            )),
        );
    }

    public function test_it_should_encode_a_generalized_time_string_utc_with_an_ending_z(): void
    {
        $datetime = new DateTime('20180318', new DateTimeZone('UTC'));

        self::assertSame(
            hex2bin('180f') . '20180318000000Z',
            $this->subject->encode(new GeneralizedTimeType(
                $datetime,
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_UTC,
            )),
        );
    }

    public function test_it_should_encode_a_generalized_time_string_as_local_time_if_specified(): void
    {
        $time = new GeneralizedTimeType(
            new DateTime('20180318', new DateTimeZone(date_default_timezone_get())),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_LOCAL,
        );

        self::assertSame(
            hex2bin('180e') . '20180318000000',
            $this->subject->encode($time),
        );
    }

    public function test_it_should_encode_a_generalized_time_with_fractional_seconds_if_they_exist(): void
    {
        self::assertSame(
            hex2bin('1814') . '20180318100201.0123Z',
            $this->subject->encode(new GeneralizedTimeType(new DateTime('2018-03-18T10:02:01.012300Z'))),
        );
    }

    public function test_it_should_not_encode_a_generalized_time_with_fractional_seconds_if_specified(): void
    {
        $datetime = new GeneralizedTimeType(
            new DateTime('2018-03-18T10:02:01.0123Z'),
            GeneralizedTimeType::FORMAT_SECONDS,
        );

        self::assertSame(
            hex2bin('180f') . '20180318100201Z',
            $this->subject->encode($datetime),
        );
    }

    public function test_it_should_encode_a_generalized_time_string_to_hours(): void
    {
        self::assertSame(
            hex2bin('180a') . '2018031801',
            $this->subject->encode(new GeneralizedTimeType(
                new DateTime('2018-03-18 01:00', new DateTimeZone(date_default_timezone_get())),
                GeneralizedTimeType::FORMAT_HOURS,
                GeneralizedTimeType::TZ_LOCAL,
            )),
        );
    }

    public function test_it_should_encode_a_generalized_time_string_to_minutes(): void
    {
        self::assertSame(
            hex2bin('180d') . '201803180122Z',
            $this->subject->encode(new GeneralizedTimeType(
                new DateTime('2018-03-18 01:22', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_MINUTES,
                GeneralizedTimeType::TZ_UTC,
            )),
        );
    }

    public function test_it_should_throw_an_exception_if_the_hour_is_equal_to_24_when_decoding(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('180b') . '2018031824Z');
    }

    public function test_it_should_decode_a_generalized_time_string_with_hours_in_utc(): void
    {
        self::assertEquals(
            new GeneralizedTimeType(
                new DateTime('2018-03-18 01:00', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_HOURS,
                GeneralizedTimeType::TZ_UTC,
            ),
            $this->subject->decode(hex2bin('180b') . '2018031801Z'),
        );
    }

    public function test_it_should_decode_a_generalized_time_string_in_local_time_form(): void
    {
        self::assertEquals(
            new GeneralizedTimeType(
                new DateTime('2018-03-18 01:00', new DateTimeZone(date_default_timezone_get())),
                GeneralizedTimeType::FORMAT_HOURS,
                GeneralizedTimeType::TZ_LOCAL,
            ),
            $this->subject->decode(hex2bin('180a') . '2018031801'),
        );
    }

    public function test_it_should_decode_a_generalized_time_string_with_minutes(): void
    {
        self::assertEquals(
            new GeneralizedTimeType(
                new DateTime('2018-03-18 01:22', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_MINUTES,
                GeneralizedTimeType::TZ_UTC,
            ),
            $this->subject->decode(hex2bin('180d') . '201803180122Z'),
        );
    }

    public function test_it_should_decode_a_generalized_time_string_with_seconds(): void
    {
        self::assertEquals(
            new GeneralizedTimeType(
                new DateTime('2018-03-18 01:22:41', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_UTC,
            ),
            $this->subject->decode(hex2bin('180f') . '20180318012241Z'),
        );
    }

    public function test_it_should_decode_a_generalized_time_string_with_fractions_of_a_second(): void
    {
        self::assertEquals(
            new GeneralizedTimeType(
                new DateTime('1985-11-06 21:06:27.3', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_FRACTIONS,
                GeneralizedTimeType::TZ_UTC,
            ),
            $this->subject->decode(hex2bin('1811') . '19851106210627.3Z'),
        );
    }

    public function test_it_should_decode_a_generalized_time_string_with_a_time_differential(): void
    {
        self::assertEquals(
            new GeneralizedTimeType(
                new DateTime('1985-11-06 21:06:27.3', new DateTimeZone('-0500')),
                GeneralizedTimeType::FORMAT_FRACTIONS,
                GeneralizedTimeType::TZ_DIFF,
            ),
            $this->subject->decode(hex2bin('1815') . '19851106210627.3-0500'),
        );
    }

    public function test_it_should_decode_a_utc_time_with_seconds(): void
    {
        self::assertEquals(
            new UtcTimeType(
                new DateTime('18-03-18 01:22:41', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_UTC,
            ),
            $this->subject->decode(hex2bin('170d') . '180318012241Z'),
        );
    }

    public function test_it_should_decode_a_utc_time_without_seconds(): void
    {
        self::assertEquals(
            new UtcTimeType(
                new DateTime('18-03-18 01:22', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_MINUTES,
                GeneralizedTimeType::TZ_UTC,
            ),
            $this->subject->decode(hex2bin('170b') . '1803180122Z'),
        );
    }

    public function test_it_should_decode_a_utc_time_with_a_differential_timezone(): void
    {
        self::assertEquals(
            new UtcTimeType(
                new DateTime('18-11-06 21:06:27', new DateTimeZone('-0500')),
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_DIFF,
            ),
            $this->subject->decode(hex2bin('1711') . '181106210627-0500'),
        );
    }

    public function test_it_should_not_accept_decoding_utc_time_with_no_timezone_modifier(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('170c') . '181106210627');
    }

    public function test_it_should_not_accept_decoding_utc_time_with_24_hour_midnight(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Midnight must only be specified by 00, but got 24.');

        $this->subject->decode(hex2bin('170d') . '181106240627Z');
    }

    public function test_it_should_encode_a_utc_time_with_seconds(): void
    {
        self::assertSame(
            hex2bin('170d') . '180318012241Z',
            $this->subject->encode(new UtcTimeType(
                new DateTime('18-03-18 01:22:41', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_UTC,
            )),
        );
    }

    public function test_it_should_encode_a_utc_time_without_seconds(): void
    {
        self::assertSame(
            hex2bin('170b') . '1803180122Z',
            $this->subject->encode(new UtcTimeType(
                new DateTime('18-03-18 01:22', new DateTimeZone('UTC')),
                GeneralizedTimeType::FORMAT_MINUTES,
                GeneralizedTimeType::TZ_UTC,
            )),
        );
    }

    public function test_it_should_encode_a_utc_time_with_a_differential_timezone(): void
    {
        self::assertSame(
            hex2bin('1711') . '181106210627-0500',
            $this->subject->encode(new UtcTimeType(
                new DateTime('18-11-06 21:06:27', new DateTimeZone('-0500')),
                GeneralizedTimeType::FORMAT_SECONDS,
                GeneralizedTimeType::TZ_DIFF,
            )),
        );
    }

    public function test_it_should_encode_a_bmp_string(): void
    {
        self::assertSame(
            hex2bin('1e03') . 'foo',
            $this->subject->encode(new BmpStringType('foo')),
        );
    }

    public function test_it_should_decode_a_bmp_string(): void
    {
        self::assertEquals(
            new BmpStringType('foo'),
            $this->subject->decode(hex2bin('1e03') . 'foo'),
        );
    }

    public function test_it_should_encode_a_character_string(): void
    {
        self::assertSame(
            hex2bin('1d03') . 'foo',
            $this->subject->encode(new CharacterStringType('foo')),
        );
    }

    public function test_it_should_decode_a_character_string(): void
    {
        self::assertEquals(
            new CharacterStringType('foo'),
            $this->subject->decode(hex2bin('1d03') . 'foo'),
        );
    }

    public function test_it_should_encode_a_general_string(): void
    {
        self::assertEquals(
            hex2bin('1b03') . 'foo',
            $this->subject->encode(new GeneralStringType('foo')),
        );
    }

    public function test_it_should_decode_a_general_string(): void
    {
        self::assertEquals(
            new GeneralStringType('foo'),
            $this->subject->decode(hex2bin('1b03') . 'foo'),
        );
    }

    public function test_it_should_encode_a_graphic_string(): void
    {
        self::assertEquals(
            hex2bin('1903') . 'foo',
            $this->subject->encode(new GraphicStringType('foo')),
        );
    }

    public function test_it_should_decode_a_graphic_string(): void
    {
        self::assertEquals(
            new GraphicStringType('foo'),
            $this->subject->decode(hex2bin('1903') . 'foo'),
        );
    }

    public function test_it_should_encode_an_ia5_string(): void
    {
        self::assertEquals(
            hex2bin('1603') . 'foo',
            $this->subject->encode(new IA5StringType('foo')),
        );
    }

    public function test_it_should_decode_an_ia5_string(): void
    {
        self::assertEquals(
            new IA5StringType('foo'),
            $this->subject->decode(hex2bin('1603') . 'foo'),
        );
    }

    public function test_it_should_encode_a_numeric_string(): void
    {
        self::assertEquals(
            hex2bin('1203') . '123',
            $this->subject->encode(new NumericStringType('123')),
        );
    }

    public function test_it_should_decode_a_numeric_string(): void
    {
        self::assertEquals(
            new NumericStringType('123'),
            $this->subject->decode(hex2bin('1203') . '123'),
        );
    }

    public function test_it_should_encode_a_printable_string(): void
    {
        self::assertEquals(
            hex2bin('1303') . 'foo',
            $this->subject->encode(new PrintableStringType('foo')),
        );
    }

    public function test_it_should_decode_a_printable_string(): void
    {
        self::assertEquals(
            new PrintableStringType('foo'),
            $this->subject->decode(hex2bin('1303') . 'foo'),
        );
    }

    public function test_it_should_encode_a_teletex_string(): void
    {
        self::assertEquals(
            hex2bin('1403') . 'foo',
            $this->subject->encode(new TeletexStringType('foo')),
        );
    }

    public function test_it_should_decode_a_teletex_string(): void
    {
        self::assertEquals(
            new TeletexStringType('foo'),
            $this->subject->decode(hex2bin('1403') . 'foo'),
        );
    }

    public function test_it_should_encode_a_universal_string(): void
    {
        self::assertEquals(
            hex2bin('1c03') . 'foo',
            $this->subject->encode(new UniversalStringType('foo')),
        );
    }

    public function test_it_should_decode_a_universal_string(): void
    {
        self::assertEquals(
            new UniversalStringType('foo'),
            $this->subject->decode(hex2bin('1c03') . 'foo'),
        );
    }

    public function test_it_should_encode_a_utf8_string(): void
    {
        self::assertEquals(
            hex2bin('0c03') . 'foo',
            $this->subject->encode(new Utf8StringType('foo')),
        );
    }

    public function test_it_should_decode_a_utf8_string(): void
    {
        self::assertEquals(
            new Utf8StringType('foo'),
            $this->subject->decode(hex2bin('0c03') . 'foo'),
        );
    }

    public function test_it_should_encode_a_videotex_string(): void
    {
        self::assertEquals(
            hex2bin('1503') . 'foo',
            $this->subject->encode(new VideotexStringType('foo')),
        );
    }

    public function test_it_should_decode_a_videotex_string(): void
    {
        self::assertEquals(
            new VideotexStringType('foo'),
            $this->subject->decode(hex2bin('1503') . 'foo'),
        );
    }

    public function test_it_should_encode_a_visible_string(): void
    {
        self::assertEquals(
            hex2bin('1a03') . 'foo',
            $this->subject->encode(new VisibleStringType('foo')),
        );
    }

    public function test_it_should_decode_a_visible_string(): void
    {
        self::assertEquals(
            new VisibleStringType('foo'),
            $this->subject->decode(hex2bin('1a03') . 'foo'),
        );
    }

    public function test_it_should_throw_an_encoder_exception_on_decoding_an_invalid_oid(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0600'));
    }

    public function test_it_should_throw_an_encoder_exception_on_encoding_an_invalid_oid(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->encode(new OidType('1'));
    }

    public function test_it_should_decode_a_large_subidentifier_in_linear_time(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }
        $content = str_repeat("\xff", 524287) . "\x7f";

        foreach (["\x06", "\x0d"] as $tag) {
            $startedAt = hrtime(true);
            $value = $this->subject->decode($tag . "\x83\x08\x00\x00" . $content)->getValue();

            # Shifting the number for each byte takes several seconds.
            self::assertLessThan(2, (hrtime(true) - $startedAt) / 1e9);
            # The number is 2^(7 * 524288) - 1, where an OID has the first component of 2 (as 80) taken off.
            self::assertSame(
                $tag === "\x06"
                    ? '2.' . gmp_strval(gmp_sub(gmp_pow(2, 7 * 524288), 81))
                    : gmp_strval(gmp_sub(gmp_pow(2, 7 * 524288), 1)),
                $value,
            );
        }
    }

    public function test_it_should_not_keep_long_oids_in_the_decode_cache(): void
    {
        $this->subject->decode(hex2bin('06022a03'));
        $before = memory_get_usage();

        for ($i = 0; $i < 100; $i++) {
            foreach (["\x06", "\x0d"] as $tag) {
                $this->subject->decode($tag . "\x82\x40\x00" . str_repeat("\x01", 16383) . chr($i));
            }
        }

        self::assertLessThan(500_000, memory_get_usage() - $before);
    }

    public function test_it_should_encode_a_large_subidentifier_in_linear_time(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }
        $type = new RelativeOidType(gmp_strval(gmp_sub(gmp_pow(2, 7 * 262144), 1)));

        $startedAt = hrtime(true);
        $bytes = $this->subject->encode($type);

        # Shifting the number for each byte takes several seconds.
        self::assertLessThan(2, (hrtime(true) - $startedAt) / 1e9);
        self::assertSame(
            "\x0d\x83\x04\x00\x00" . str_repeat("\xff", 262143) . "\x7f",
            $bytes,
        );
    }

    public function test_it_should_encode_a_subidentifier_with_its_low_bits_clear(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        # The number is 2^70.
        self::assertSame(
            hex2bin('0d0b8180808080808080808000'),
            $this->subject->encode(new RelativeOidType('1180591620717411303424')),
        );
    }

    public function test_it_should_not_keep_long_oids_in_the_encode_cache(): void
    {
        $this->subject->encode(new OidType('1.2.3'));
        $before = memory_get_usage();

        for ($i = 0; $i < 100; $i++) {
            $value = "1.2.$i" . str_repeat('.1', 16384);
            $this->subject->encode(new OidType($value));
            $this->subject->encode(new RelativeOidType($value));
        }
        unset($value);

        self::assertLessThan(500_000, memory_get_usage() - $before);
    }

    public function test_it_should_encode_a_relative_oid(): void
    {
        self::assertSame(
            hex2bin('0d080601040182371514'),
            $this->subject->encode(new RelativeOidType('6.1.4.1.311.21.20')),
        );
        self::assertSame(
            hex2bin('0d04ffffff7f'),
            $this->subject->encode(new RelativeOidType('268435455')),
        );
    }

    public function test_it_should_encode_a_relative_oid_with_a_bigint_value(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertSame(
            hex2bin('0d0a81ffffffffffffffff7f'),
            $this->subject->encode(new RelativeOidType('18446744073709551615')),
        );
    }

    public function test_it_should_decode_a_relative_oid(): void
    {
        self::assertEquals(
            new RelativeOidType('6.1.4.1.311.21.20'),
            $this->subject->decode(hex2bin('0d080601040182371514')),
        );
        self::assertEquals(
            new RelativeOidType('268435455'),
            $this->subject->decode(hex2bin('0d04ffffff7f')),
        );
    }

    #[DataProvider('oidsEndingInsideASubidentifier')]
    public function test_it_should_not_allow_an_oid_whose_last_subidentifier_has_no_ending_byte(
        string $hex,
        string $message,
    ): void {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage($message);

        $this->subject->decode(hex2bin($hex));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function oidsEndingInsideASubidentifier(): array
    {
        $oid = 'The encoded OID is malformed. Its last subidentifier has no ending byte.';
        $relativeOid = 'The encoded relative OID is malformed. Its last subidentifier has no ending byte.';

        return [
            'an oid followed by more data' => ['06018104', $oid],
            'an oid followed by another element' => ['30050601810400', $oid],
            'an oid ending inside a later subidentifier' => ['3006060229810400', $oid],
            'a relative oid followed by more data' => ['0d018104', $relativeOid],
            'a relative oid followed by another element' => ['30050d01810400', $relativeOid],
        ];
    }

    public function test_it_should_decode_a_relative_oid_with_a_bigint_value(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new RelativeOidType('18446744073709551615'),
            $this->subject->decode(hex2bin('0d0a81ffffffffffffffff7f')),
        );
    }

    public function test_it_should_decode_a_relative_oid_value_larger_than_a_native_int_to_its_full_value(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        self::assertEquals(
            new RelativeOidType('18446744073709551744'),
            $this->subject->decode((string) hex2bin('0d0a82808080808080808100')),
        );
    }

    public function test_it_should_decode_an_unknown_type(): void
    {
        $incompleteType = new IncompleteType(
            hex2bin('01'),
            7,
            AbstractType::TAG_CLASS_PRIVATE,
            false,
        );

        self::assertEquals(
            $incompleteType,
            $this->subject->decode(hex2bin('c70101')),
        );
    }

    public function test_it_should_throw_an_error_when_decoding_incorrect_length(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The expected byte length was 2, but received 1.');

        $this->subject->decode(hex2bin('010201'));
    }

    public function test_it_should_throw_an_error_if_indefinite_length_encoding_is_used(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Indefinite length encoding is not currently supported.');

        $this->subject->decode(hex2bin('0180010000'));
    }

    public function test_it_should_return_null_for_the_last_ending_position_if_there_is_none_yet(): void
    {
        self::assertNull($this->subject->getLastPosition());
    }

    public function test_it_should_not_change_the_last_position_when_completing_a_type(): void
    {
        $this->subject->decode(hex2bin('0101FF00'));
        $this->subject->complete(
            (new IncompleteType(hex2bin('FF')))->setTagNumber(5),
            AbstractType::TAG_TYPE_BOOLEAN,
        );

        self::assertSame(
            3,
            $this->subject->getLastPosition(),
        );
    }

    public function test_it_should_get_the_last_ending_position(): void
    {
        self::assertEquals(
            new BooleanType(true),
            $this->subject->decode(hex2bin('0101FF00')),
        );
        self::assertSame(
            3,
            $this->subject->getLastPosition(),
        );
    }

    public function test_it_should_throw_an_invalid_argument_exception_without_any_data(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->subject->decode('');
    }

    public function test_it_should_throw_a_partial_pdu_exception_with_only_a_byte_of_data(): void
    {
        $this->expectException(PartialPduException::class);

        $this->subject->decode(hex2bin('30'));
    }

    public function test_it_should_throw_a_partial_pdu_exception_without_enough_data_to_decode_length(): void
    {
        $this->expectException(PartialPduException::class);
        $this->expectExceptionMessage('Not enough data to decode the length.');

        $this->subject->decode(hex2bin('048301ff'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function partialPduProvider(): iterable
    {
        yield 'short form length' => ['30050401', 7];
        yield 'long form length' => ['3084000000c8', 206];
    }

    #[DataProvider('partialPduProvider')]
    public function test_a_partial_pdu_reports_the_bytes_of_the_whole_pdu(
        string $hex,
        int $pduLength,
    ): void {
        try {
            $this->subject->decode((string) hex2bin($hex));
            self::fail('The PDU should have been partial.');
        } catch (PartialPduException $e) {
            self::assertSame(
                $pduLength,
                $e->getPduLength(),
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function partialLengthProvider(): iterable
    {
        yield 'only the tag' => ['30'];
        yield 'part of a long form length' => ['048301ff'];
        yield 'a high tag number without a length' => ['1f8101'];
    }

    #[DataProvider('partialLengthProvider')]
    public function test_a_partial_pdu_whose_length_has_not_arrived_reports_no_length(string $hex): void
    {
        try {
            $this->subject->decode((string) hex2bin($hex));
            self::fail('The PDU should have been partial.');
        } catch (PartialPduException $e) {
            self::assertNull($e->getPduLength());
        }
    }

    public function test_it_should_not_throw_a_partial_pdu_exception_when_data_is_complete(): void
    {
        $result = $this->subject->decode(
            hex2bin('30840000003702010264840000002e0426434e3d436861642c434e3d55736572732c44433d6c646170746f6f6c732c44433d6c6f63616c308400000000'),
        );

        self::assertInstanceOf(SequenceType::class, $result);
    }

    public function test_it_should_detect_a_context_specific_tag_type_correctly(): void
    {
        self::assertSame(
            AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
            $this->subject->decode(hex2bin('800001'))->getTagClass(),
        );
    }

    public function test_it_should_detect_an_application_tag_correctly(): void
    {
        self::assertSame(
            AbstractType::TAG_CLASS_APPLICATION,
            $this->subject->decode(hex2bin('6000'))->getTagClass(),
        );
    }

    public function test_it_should_detect_a_private_tag_correctly(): void
    {
        self::assertSame(
            AbstractType::TAG_CLASS_PRIVATE,
            $this->subject->decode(hex2bin('c00001'))->getTagClass(),
        );
    }

    public function test_it_should_detect_a_universal_tag_correctly(): void
    {
        self::assertSame(
            AbstractType::TAG_CLASS_UNIVERSAL,
            $this->subject->decode(hex2bin('010101'))->getTagClass(),
        );
    }

    public function test_it_should_complete_an_incomplete_type(): void
    {
        self::assertEquals(
            (new BooleanType(true))->setTagNumber(5),
            $this->subject->complete(
                (new IncompleteType(hex2bin('FF')))->setTagNumber(5),
                AbstractType::TAG_TYPE_BOOLEAN,
            ),
        );
    }

    public function test_it_should_complete_a_large_type_in_place_within_the_buffer_it_was_found_in(): void
    {
        $tagged = (new SequenceType(
            new BooleanType(true),
            new OctetStringType(str_repeat(
                'a',
                2000,
            )),
        ))
            ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
            ->setTagNumber(0);
        $found = $this->subject->decode($this->subject->encode(new SequenceType(
            $tagged,
            new OctetStringType('z'),
        )))->getChild(0);
        self::assertInstanceOf(
            IncompleteType::class,
            $found,
        );

        self::assertSame(
            [8, 2007],
            [$found->getOffset(), $found->getLength()],
        );
        self::assertEquals(
            $tagged,
            $this->subject->complete(
                $found,
                AbstractType::TAG_TYPE_SEQUENCE,
            ),
        );
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function sharedPartLengthProvider(): iterable
    {
        yield 'a part one byte short of being shared' => [1023, 0];
        yield 'a part long enough to be shared' => [1024, 4];
    }

    #[DataProvider('sharedPartLengthProvider')]
    public function test_it_should_share_a_part_found_at_the_root_only_once_it_is_long_enough(
        int $length,
        int $offset,
    ): void {
        $found = $this->subject->decode($this->subject->encode(
            (new OctetStringType(str_repeat(
                'a',
                $length,
            )))
                ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
                ->setTagNumber(1),
        ));
        self::assertInstanceOf(
            IncompleteType::class,
            $found,
        );

        self::assertSame(
            [$offset, $length],
            [$found->getOffset(), $found->getLength()],
        );
    }

    public function test_types_decoded_from_a_large_buffer_do_not_each_keep_it(): void
    {
        $buffer = str_repeat(
            "\x81\x82\x04\x00" . str_repeat(
                'a',
                1024,
            ),
            200,
        );
        $size = strlen($buffer);

        $before = memory_get_usage();
        $types = [];
        while ($buffer !== '') {
            $types[] = $this->subject->decode($buffer);
            $buffer = substr(
                $buffer,
                (int) $this->subject->getLastPosition(),
            );
        }

        self::assertLessThan(
            4 * $size,
            memory_get_usage() - $before,
        );
        self::assertCount(
            200,
            $types,
        );
    }

    public function test_a_child_of_a_large_sequence_does_not_keep_its_buffer(): void
    {
        $child = (new OctetStringType(str_repeat(
            'a',
            1024,
        )))
            ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
            ->setTagNumber(1);
        $found = $this->subject->decode($this->subject->encode(new SequenceType(
            $child,
            new OctetStringType(str_repeat(
                'b',
                4096,
            )),
        )))->getChild(0);
        self::assertInstanceOf(
            IncompleteType::class,
            $found,
        );

        self::assertSame(
            str_repeat(
                'a',
                1024,
            ),
            $found->getBuffer(),
        );
    }

    public function test_it_should_refuse_a_child_running_past_a_large_type_while_its_buffer_carries_on(): void
    {
        $found = $this->subject->decode(
            hex2bin('30820455' . 'a082044c' . '04820449') . str_repeat(
                'a',
                1096,
            ) . hex2bin('0403616263'),
        )->getChild(0);
        self::assertInstanceOf(
            IncompleteType::class,
            $found,
        );

        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The expected byte length was 1097, but received 1096.');

        $this->subject->complete(
            $found,
            AbstractType::TAG_TYPE_SEQUENCE,
        );
    }

    public function test_completing_nested_types_found_within_one_buffer_does_not_copy_it_at_each_level(): void
    {
        $value = str_repeat(
            'a',
            1_048_576,
        );
        $type = new OctetStringType($value);
        for ($i = 0; $i < 29; $i++) {
            $type = (new SequenceType($type))
                ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
                ->setTagNumber(0);
        }
        $bytes = $this->subject->encode($type);
        unset($type);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $levels = [$this->subject->decode($bytes)];
        while (($level = end($levels)) instanceof IncompleteType) {
            $levels[] = $this->subject->complete(
                $level,
                AbstractType::TAG_TYPE_SEQUENCE,
            )->getChild(0);
        }

        self::assertLessThan(
            4 * strlen($value),
            memory_get_peak_usage() - $before,
        );
        self::assertSame(
            $value,
            end($levels)?->getValue(),
        );
    }

    public function test_it_should_decode_a_high_tag_number_properly(): void
    {
        self::assertEquals(
            new IncompleteType(hex2bin('01'), 31, AbstractType::TAG_CLASS_APPLICATION, false),
            $this->subject->decode(hex2bin('5f1f0101')),
        );
        self::assertEquals(
            new IncompleteType(hex2bin('01'), 128, AbstractType::TAG_CLASS_APPLICATION, false),
            $this->subject->decode(hex2bin('5f81000101')),
        );
    }

    public function test_it_should_handle_decoding_a_high_big_int_tag_number_without_a_max_tag_number(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 0));

        self::assertEquals(
            new IncompleteType(
                hex2bin('01'),
                '18446744073709551615',
                AbstractType::TAG_CLASS_APPLICATION,
                false,
            ),
            $subject->decode(hex2bin('5f81ffffffffffffffff7f0101')),
        );
    }

    public function test_it_should_decode_a_tag_number_larger_than_a_native_int_to_its_full_value(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('The GMP extension must be loaded for bigint tests.');
        }

        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 0));

        self::assertEquals(
            new IncompleteType(
                '',
                '18446744073709551744',
                AbstractType::TAG_CLASS_APPLICATION,
                false,
            ),
            $subject->decode((string) hex2bin('5f8280808080808080810000')),
        );
    }

    public function test_it_should_decode_a_tag_number_up_to_php_int_max_by_default(): void
    {
        self::assertEquals(
            new IncompleteType(
                hex2bin('01'),
                PHP_INT_MAX,
                AbstractType::TAG_CLASS_APPLICATION,
                false,
            ),
            $this->subject->decode((string) hex2bin('5fffffffffffffffff7f0101')),
        );
    }

    public function test_it_should_refuse_a_tag_number_past_php_int_max_by_default(): void
    {
        $this->expectException(PduTagNumberException::class);

        $this->subject->decode((string) hex2bin('5f81808080808080808000' . '0101'));
    }

    public function test_it_should_handle_encoding_a_high_big_int_tag_number(): void
    {
        self::assertSame(
            hex2bin('1f81ffffffffffffffff7f0101'),
            $this->subject->encode((new OctetStringType("\x01"))->setTagNumber('18446744073709551615')),
        );
    }

    public function test_it_should_throw_a_partial_pdu_exception_on_a_root_type_with_no_high_tag_ending(): void
    {
        $this->expectException(PartialPduException::class);

        $this->subject->decode(hex2bin('5f8181'));
    }

    public function test_it_should_throw_an_encoder_exception_on_a_non_root_type_with_no_high_tag_ending(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Not enough data to decode the tag number of the element.');

        $this->subject->decode(hex2bin('30035f8181'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tagNumberNotInItsShortestFormProvider(): iterable
    {
        yield 'a root tag beginning with a zero octet' => [
            '5f800101',
            'The tag number cannot begin with a zero octet.',
        ];
        yield 'a root tag still arriving that began with a zero octet' => [
            '5f80',
            'The tag number cannot begin with a zero octet.',
        ];
        yield 'a child tag beginning with a zero octet' => [
            '30045f800100',
            'The tag number cannot begin with a zero octet.',
        ];
        yield 'a root tag below 31 in the high form' => [
            '5f1e0101',
            'A tag number below 31 must be encoded in a single octet.',
        ];
        yield 'a child tag below 31 in the high form' => [
            '30045f1e0101',
            'A tag number below 31 must be encoded in a single octet.',
        ];
    }

    #[DataProvider('tagNumberNotInItsShortestFormProvider')]
    public function test_it_should_refuse_a_tag_number_not_in_its_shortest_form_as_malformed(
        string $hex,
        string $message,
    ): void {
        try {
            $this->subject->decode((string) hex2bin($hex));
            self::fail('The tag number should have been refused.');
        } catch (EncoderException $e) {
            self::assertSame(
                [false, $message],
                [$e instanceof PartialPduException, $e->getMessage()],
            );
        }
    }

    public function test_it_should_decode_a_tag_number_at_the_maximum_allowed(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 200));

        self::assertEquals(
            new IncompleteType(
                hex2bin('01'),
                200,
                AbstractType::TAG_CLASS_APPLICATION,
                false,
            ),
            $subject->decode((string) hex2bin('5f81480101')),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tagNumberPastTheMaximumProvider(): iterable
    {
        yield 'a root tag' => ['5f81490101'];
        yield 'a root tag still arriving' => ['5f818181'];
        yield 'a child tag' => ['30055f81490100'];
    }

    #[DataProvider('tagNumberPastTheMaximumProvider')]
    public function test_it_should_refuse_a_tag_number_past_the_maximum_allowed(string $hex): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 200));

        $this->expectException(PduTagNumberException::class);
        $this->expectExceptionMessage('The tag number exceeds the maximum allowed tag number of 200.');

        $subject->decode((string) hex2bin($hex));
    }

    public function test_a_root_tag_still_arriving_within_the_maximum_allowed_is_partial(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 200));

        $this->expectException(PartialPduException::class);

        $subject->decode((string) hex2bin('5f81'));
    }

    public function test_a_max_tag_number_of_30_refuses_a_high_form_tag_at_its_first_octet(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 30));

        $this->expectException(PduTagNumberException::class);

        $subject->decode((string) hex2bin('5f81'));
    }

    public function test_it_should_refuse_a_child_tag_that_runs_past_its_parent(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Not enough data to decode the tag number of the element.');

        $this->subject->decode((string) hex2bin('3006' . '30025f81' . '0100'));
    }

    public function test_it_should_hold_a_child_tag_of_a_type_completed_later_to_its_shortest_form(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The tag number cannot begin with a zero octet.');

        $this->subject->complete(
            (new IncompleteType((string) hex2bin('5f800101')))->setIsConstructed(true),
            AbstractType::TAG_TYPE_SEQUENCE,
        );
    }

    public function test_it_should_refuse_a_child_length_that_runs_past_its_parent_as_malformed(): void
    {
        try {
            $this->subject->decode((string) hex2bin('3003' . '048201'));
            self::fail('The length should have been refused.');
        } catch (EncoderException $e) {
            self::assertSame(
                [false, 'Not enough data to decode the length of the element.'],
                [$e instanceof PartialPduException, $e->getMessage()],
            );
        }
    }

    public function test_it_should_refuse_a_child_length_running_past_a_type_completed_later_as_malformed(): void
    {
        try {
            $this->subject->complete(
                (new IncompleteType((string) hex2bin('048201')))->setIsConstructed(true),
                AbstractType::TAG_TYPE_SEQUENCE,
            );
            self::fail('The length should have been refused.');
        } catch (EncoderException $e) {
            self::assertSame(
                [false, 'Not enough data to decode the length of the element.'],
                [$e instanceof PartialPduException, $e->getMessage()],
            );
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function childLengthNotSupportedProvider(): iterable
    {
        yield 'a reserved length' => [
            '300204ff',
            'The decoded length cannot be equal to 127 bytes.',
        ];
        yield 'a length in too many octets' => [
            '30020488',
            'A length encoded in 8 octets is not supported.',
        ];
    }

    #[DataProvider('childLengthNotSupportedProvider')]
    public function test_it_should_name_why_a_child_length_is_refused_before_whether_it_fits_its_parent(
        string $hex,
        string $message,
    ): void {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage($message);

        $this->subject->decode((string) hex2bin($hex));
    }

    public function test_it_should_refuse_a_tag_number_that_never_ends_by_default(): void
    {
        $this->expectException(PduTagNumberException::class);

        $this->subject->decode((string) hex2bin('5f' . str_repeat('81', 9)));
    }

    public function test_without_a_max_tag_number_a_root_tag_still_arriving_is_partial(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 0));

        $this->expectException(PartialPduException::class);

        $subject->decode((string) hex2bin('5f8181'));
    }

    public function test_without_a_max_tag_number_a_child_tag_that_never_ends_is_malformed(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 0));

        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Not enough data to decode the tag number of the element.');

        $subject->decode((string) hex2bin('30035f8181'));
    }

    public function test_without_a_max_tag_number_a_root_tag_within_the_max_length_is_partial(): void
    {
        $subject = new BerEncoder(new EncoderOptions(
            maxLength: 100,
            maxTagNumber: 0,
        ));

        $this->expectException(PartialPduException::class);

        $subject->decode((string) hex2bin('5f' . str_repeat('81', 100)));
    }

    public function test_without_a_max_tag_number_a_root_tag_past_the_max_length_is_refused(): void
    {
        $subject = new BerEncoder(new EncoderOptions(
            maxLength: 100,
            maxTagNumber: 0,
        ));

        $this->expectException(PduLengthException::class);
        $this->expectExceptionMessage('The PDU tag alone exceeds the maximum allowed length of 100.');

        $subject->decode((string) hex2bin('5f' . str_repeat('81', 101)));
    }

    public function test_it_should_decode_a_three_octet_tag_number_at_the_maximum_allowed(): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 16_384));

        self::assertSame(
            16_384,
            $subject->decode((string) hex2bin('5f8180000101'))->getTagNumber(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function threeOctetTagNumberPastTheMaximumProvider(): iterable
    {
        yield 'one past the maximum' => ['5f8180010101'];
        yield 'one that can only end past the maximum while still arriving' => ['5fff80'];
    }

    #[DataProvider('threeOctetTagNumberPastTheMaximumProvider')]
    public function test_it_should_refuse_a_three_octet_tag_number_past_the_maximum_allowed(string $hex): void
    {
        $subject = new BerEncoder(new EncoderOptions(maxTagNumber: 16_384));

        $this->expectException(PduTagNumberException::class);

        $subject->decode((string) hex2bin($hex));
    }

    public function test_it_should_throw_when_a_child_overruns_its_parent(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The expected byte length was 5, but received 1.');

        $this->subject->decode(hex2bin('3003' . '0405' . '6162636465'));
    }

    public function test_it_should_throw_when_a_nested_child_overruns_its_parent_but_not_the_root(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('The expected byte length was 3, but received 0.');

        $this->subject->decode(hex2bin('3007' . '3002' . '0403' . '616263'));
    }

    public function test_it_should_throw_when_a_child_has_no_length_byte(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Not enough data to decode the length of the element.');

        $this->subject->decode(hex2bin('3001' . '04'));
    }

    public function test_it_should_throw_if_a_child_uses_indefinite_length_encoding(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('Indefinite length encoding is not currently supported.');

        $this->subject->decode(hex2bin('3002' . '3080'));
    }

    public function test_it_should_decode_mapped_and_unmapped_tags_within_a_sequence(): void
    {
        self::assertEquals(
            new SequenceType(
                (new OctetStringType('a'))
                    ->setTagNumber(1)
                    ->setTagClass(AbstractType::TAG_CLASS_APPLICATION),
                new IncompleteType(
                    'bcd',
                    1,
                    AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
                    false,
                ),
            ),
            $this->subject->decode(
                hex2bin('3008' . '410161' . '8103626364'),
                [AbstractType::TAG_CLASS_APPLICATION => [1 => AbstractType::TAG_TYPE_OCTET_STRING]],
            ),
        );
    }

    public function test_it_should_decode_a_high_tag_number_within_a_sequence(): void
    {
        self::assertEquals(
            new SequenceType(new IncompleteType(
                hex2bin('ff'),
                128,
                AbstractType::TAG_CLASS_CONTEXT_SPECIFIC,
                false,
            )),
            $this->subject->decode(hex2bin('3005' . '9f8100' . '01ff')),
        );
    }

    public function test_it_should_decode_other_types_within_a_sequence(): void
    {
        self::assertEquals(
            new SequenceType(
                new IntegerType(1),
                new BooleanType(true),
                new NullType(),
                new Utf8StringType('a'),
            ),
            $this->subject->decode(hex2bin('300b' . '020101' . '0101ff' . '0500' . '0c0161')),
        );
    }

    public function test_it_should_get_the_last_position_of_the_first_constructed_pdu_in_the_data(): void
    {
        $this->subject->decode(hex2bin('3003020101' . '3003020102'));

        self::assertSame(
            5,
            $this->subject->getLastPosition(),
        );
    }

    public function test_it_should_decode_a_set_within_a_sequence(): void
    {
        self::assertEquals(
            new SequenceType(new SetType(new IntegerType(1))),
            $this->subject->decode(hex2bin('3005' . '3103' . '020101')),
        );
    }

    public function test_it_should_decode_an_enumerated_within_a_sequence(): void
    {
        self::assertEquals(
            new SequenceType(new EnumeratedType(2)),
            $this->subject->decode(hex2bin('3003' . '0a0102')),
        );
    }

    #[DataProvider('malformedChildProvider')]
    public function test_it_should_throw_when_a_child_within_a_sequence_is_malformed(
        string $hex,
        string $message,
    ): void {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage($message);

        $this->subject->decode(hex2bin($hex));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformedChildProvider(): array
    {
        return [
            'primitive sequence' => [
                '3002' . '1000',
                'The encoded sequence type is malformed.',
            ],
            'primitive set' => [
                '3002' . '1100',
                'The encoded set type is malformed.',
            ],
            'constructed integer' => [
                '3002' . '2200',
                'The encoded integer type is malformed.',
            ],
            'constructed enumerated' => [
                '3002' . '2a00',
                'The encoded enumerated type is malformed.',
            ],
            'zero length integer' => [
                '3002' . '0200',
                'Zero length not permitted for an integer type.',
            ],
            'zero length enumerated' => [
                '3002' . '0a00',
                'Zero length not permitted for an integer type.',
            ],
            'boolean longer than one octet' => [
                '3004' . '01020000',
                'The encoded boolean type is malformed.',
            ],
            'null with content' => [
                '3003' . '050100',
                'The encoded null type is malformed.',
            ],
        ];
    }

    public function test_it_should_throw_on_a_length_encoded_in_more_octets_than_a_native_int(): void
    {
        $this->expectException(EncoderException::class);
        $this->expectExceptionMessage('A length encoded in 8 octets is not supported.');

        $this->subject->decode(hex2bin('0488' . '0000000000000001' . '00'));
    }

    public function test_it_should_encode_a_low_tag_number_given_as_a_numeric_string(): void
    {
        self::assertSame(
            hex2bin('850161'),
            $this->subject->encode(
                (new OctetStringType('a'))
                    ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
                    ->setTagNumber('5'),
            ),
        );
    }

    public function test_it_should_encode_a_high_tag_number_properly(): void
    {
        self::assertSame(
            hex2bin('1f810001ff'),
            $this->subject->encode((new BooleanType(true))->setTagNumber(128)),
        );
    }

    public function test_it_should_throw_an_exception_on_zero_length_boolean(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0100'));
    }

    public function test_it_should_throw_an_exception_on_zero_length_integer(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0200'));
    }

    public function test_it_should_throw_an_exception_on_zero_length_enumerated(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0a00'));
    }

    public function test_it_should_throw_an_exception_on_zero_length_oid(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0600'));
    }

    public function test_it_should_throw_an_exception_on_zero_length_relative_oid(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0d00'));
    }

    public function test_it_should_throw_an_exception_on_zero_length_generalized_time(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('1800'));
    }

    public function test_it_should_throw_an_exception_on_zero_length_utc_time(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('1700'));
    }

    public function test_it_should_throw_an_exception_if_a_bool_with_more_than_one_byte_of_length_is_encountered(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0102ffff'));
    }

    public function test_it_should_throw_an_exception_if_a_null_with_one_or_more_bytes_of_length_is_encountered(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('050101'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_boolean(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('210101'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_integer(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('220101'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_enumerated(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('2a0101'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_oid(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('38022a7f'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_relative_oid(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('2d022a7f'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_real(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('290101'));
    }

    public function test_it_should_throw_an_exception_on_a_constructed_null(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('2500'));
    }

    public function test_it_should_throw_an_exception_on_a_primitive_sequence(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('10030101ff'));
    }

    public function test_it_should_throw_an_exception_on_a_primitive_set(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('11030101ff'));
    }

    public function test_it_should_throw_an_exception_if_the_integer_to_encode_is_a_big_int_and_gmp_is_not_available(): void
    {
        if (extension_loaded('gmp')) {
            self::markTestSkipped('Only valid when GMP is not loaded.');
        }

        $this->expectException(EncoderException::class);

        $this->subject->encode(new IntegerType('18446744073709551615'));
    }

    public function test_it_should_throw_an_exception_if_the_integer_to_decode_is_a_big_int_and_gmp_is_not_available(): void
    {
        if (extension_loaded('gmp')) {
            self::markTestSkipped('Only valid when GMP is not loaded.');
        }

        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('020900ffffffffffffffff'));
    }

    public function test_it_should_throw_an_exception_if_the_relative_oid_to_encode_has_a_big_int_and_gmp_is_not_available(): void
    {
        if (extension_loaded('gmp')) {
            self::markTestSkipped('Only valid when GMP is not loaded.');
        }

        $this->expectException(EncoderException::class);

        $this->subject->encode(new RelativeOidType('18446744073709551615'));
    }

    public function test_it_should_throw_an_exception_if_the_relative_oid_to_decode_has_a_big_int_and_gmp_is_not_available(): void
    {
        if (extension_loaded('gmp')) {
            self::markTestSkipped('Only valid when GMP is not loaded.');
        }

        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('0d0a81ffffffffffffffff7f'));
    }

    public function test_it_should_throw_an_exception_if_the_oid_to_encode_has_a_big_int_and_gmp_is_not_available(): void
    {
        if (extension_loaded('gmp')) {
            self::markTestSkipped('Only valid when GMP is not loaded.');
        }

        $this->expectException(EncoderException::class);

        $this->subject->encode(new OidType('1.2.840.18446744073709551615.1'));
    }

    public function test_it_should_throw_an_exception_if_the_oid_to_decode_has_a_big_int_and_gmp_is_not_available(): void
    {
        if (extension_loaded('gmp')) {
            self::markTestSkipped('Only valid when GMP is not loaded.');
        }

        $this->expectException(EncoderException::class);

        $this->subject->decode(hex2bin('060e2a864881ffffffffffffffff7f01'));
    }

    public function test_it_should_throw_an_error_when_encoding_the_tag_number_if_it_is_not_numeric(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->encode((new IntegerType(1))->setTagNumber('foo'));
    }

    public function test_it_should_throw_an_error_when_encoding_an_integer_tag_if_it_is_not_numeric(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->encode((new IntegerType(1))->setTagNumber('foo'));
    }

    public function test_it_should_throw_an_error_when_encoding_an_enumerated_type_if_it_is_not_numeric(): void
    {
        $this->expectException(EncoderException::class);

        $this->subject->encode((new IntegerType(1))->setTagNumber('foo'));
    }

    public function test_it_should_emit_a_raw_type_verbatim(): void
    {
        $preEncoded = $this->subject->encode(new OctetStringType('hello'));

        self::assertSame(
            $preEncoded,
            $this->subject->encode(new RawType($preEncoded)),
        );
    }

    public function test_it_should_encode_a_spliced_raw_type_identically_to_the_equivalent_type(): void
    {
        $octet = new OctetStringType('hello');
        $preEncoded = $this->subject->encode($octet);

        self::assertSame(
            $this->subject->encode(new SequenceType(new IntegerType(7), $octet)),
            $this->subject->encode(new SequenceType(new IntegerType(7), new RawType($preEncoded))),
        );
    }

    /**
     * The engine's view of a string, whose reference count shows whether anything else still holds it.
     */
    private static function zvalOf(string $value): string
    {
        ob_start();
        debug_zval_dump($value);

        return (string) ob_get_clean();
    }
}
