<?php
/**
 * This file is part of the FreeDSx ASN1 package.
 *
 * (c) Chad Sikorra <Chad.Sikorra@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace spec\FreeDSx\Asn1\Encoder;

use FreeDSx\Asn1\Encoder\BerEncoder;
use FreeDSx\Asn1\Exception\EncoderException;
use FreeDSx\Asn1\Exception\PartialPduException;
use FreeDSx\Asn1\Exception\PduDepthException;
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
use FreeDSx\Asn1\Type\RealType;
use FreeDSx\Asn1\Type\RelativeOidType;
use FreeDSx\Asn1\Type\SequenceType;
use FreeDSx\Asn1\Type\TeletexStringType;
use FreeDSx\Asn1\Type\UniversalStringType;
use FreeDSx\Asn1\Type\UtcTimeType;
use FreeDSx\Asn1\Type\Utf8StringType;
use FreeDSx\Asn1\Type\VideotexStringType;
use FreeDSx\Asn1\Type\VisibleStringType;
use PhpSpec\Exception\Example\FailureException;
use PhpSpec\Exception\Example\SkippingException;
use PhpSpec\ObjectBehavior;

class BerEncoderSpec extends ObjectBehavior
{
    public function it_is_initializable()
    {
        $this->shouldHaveType(BerEncoder::class);
    }

    public function it_should_implement_the_encoder_interface()
    {
        $this->shouldImplement('FreeDSx\Asn1\Encoder\EncoderInterface');
    }

    public function it_should_set_options()
    {
        $this->setOptions(['bitstring_padding' => '1', 'max_depth' => 16]);
        $this->getOptions()->shouldBeEqualTo([
            'bitstring_padding' => '1',
            'max_depth' => 16,
        ]);
    }

    public function it_should_get_options()
    {
        $this->getOptions()->shouldBeEqualTo([
            'bitstring_padding' => '0',
            'max_depth' => 128,
        ]);
    }

    public function it_should_decode_long_definite_length_when_the_length_is_the_exact_size_of_the_payload()
    {
        $tagAndLength = hex2bin('3084000000350201');
        $value = hex2bin('1e63840000002c040864633d6c6f63616c0a01000a0100020100020100010100870b6f626a656374636c617373308400000000');
        $length = strlen($tagAndLength . $value);

        $this->decode($tagAndLength . $value)->shouldBeAnInstanceOf(SequenceType::class);
        $this->getLastPosition()->shouldBeEqualTo($length);
    }

    public function it_should_decode_long_definite_length()
    {
        $chars = str_pad('0', 131071, '0');

        $this->decode(hex2bin('048301ffff') . $chars)->shouldBeLike(new OctetStringType($chars));
    }

    public function it_should_encode_long_definite_length()
    {
        $chars = str_pad('', 131071, '0');

        $this->encode(new OctetStringType($chars))->shouldBeEqualTo(hex2bin('048301ffff') . $chars);
    }

    public function it_should_not_allow_long_definite_length_greater_than_or_equal_to_127()
    {
        $this->shouldThrow(EncoderException::class)->duringDecode(hex2bin('04ff'));
    }

    public function it_should_decode_a_boolean_true_type()
    {
        $this->decode(hex2bin('0101FF'))->shouldBeLike(new BooleanType(true));
        $this->decode(hex2bin('0101F3'))->shouldBeLike(new BooleanType(true));
    }

    public function it_should_decode_a_boolean_false_type()
    {
        $this->decode(hex2bin('010100'))->shouldBeLike(new BooleanType(false));
    }

    public function it_should_encode_a_boolean_type()
    {
        $this->encode(new BooleanType(true))->shouldBeEqualTo(hex2bin('0101FF'));
        $this->encode(new BooleanType(false))->shouldBeEqualTo(hex2bin('010100'));
    }

    public function it_should_decode_a_null_type()
    {
        $this->decode(hex2bin('0500'))->shouldBeLike(new NullType());
    }

    public function it_should_encode_a_null_type()
    {
        $this->encode(new NullType())->shouldBeEqualTo(hex2bin('0500'));
    }

    public function it_should_decode_a_zero_integer_type()
    {
        $this->decode(hex2bin('020100'))->shouldBeLike(new IntegerType(0));
    }

    public function it_should_encode_a_zero_integer_type()
    {
        $this->encode(new IntegerType(0))->shouldBeEqualTo(hex2bin('020100'));
    }

    public function it_should_decode_a_big_int_positive_integer_type()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->decode(hex2bin('020900ffffffffffffffff'))->shouldBeLike(new IntegerType('18446744073709551615'));
    }

    public function it_should_decode_a_positive_integer_type()
    {
        $this->decode(hex2bin('02087FFFFFFFFFFFFFFF'))->shouldBeLike(new IntegerType(9223372036854775807));
        $this->decode(hex2bin('02050100000000'))->shouldBeLike(new IntegerType(4294967296));
        $this->decode(hex2bin('020500FFFFFFFF'))->shouldBeLike(new IntegerType(4294967295));
        $this->decode(hex2bin('02050080000000'))->shouldBeLike(new IntegerType(2147483648));
        $this->decode(hex2bin('02047FFFFFFF'))->shouldBeLike(new IntegerType(2147483647));
        $this->decode(hex2bin('020269BA'))->shouldBeLike(new IntegerType(27066));
        $this->decode(hex2bin('02020100'))->shouldBeLike(new IntegerType(256));
        $this->decode(hex2bin('020200FF'))->shouldBeLike(new IntegerType(255));
        $this->decode(hex2bin('02017F'))->shouldBeLike(new IntegerType(127));
        $this->decode(hex2bin('02020080'))->shouldBeLike(new IntegerType(128));
    }

    public function it_should_encode_a_big_int_positive_integer_type()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new IntegerType('18446744073709551615'))->shouldBeEqualTo(hex2bin('020900ffffffffffffffff'));
    }

    public function it_should_encode_a_positive_integer_type()
    {
        $this->encode(new IntegerType('9223372036854775807'))->shouldBeEqualTo(hex2bin('02087FFFFFFFFFFFFFFF'));
        $this->encode(new IntegerType('4294967296'))->shouldBeEqualTo(hex2bin('02050100000000'));
        $this->encode(new IntegerType('4294967295'))->shouldBeEqualTo(hex2bin('020500FFFFFFFF'));
        $this->encode(new IntegerType('2147483648'))->shouldBeEqualTo(hex2bin('02050080000000'));
        $this->encode(new IntegerType('2147483647'))->shouldBeEqualTo(hex2bin('02047FFFFFFF'));
        $this->encode(new IntegerType(27066))->shouldBeEqualTo(hex2bin('020269BA'));
        $this->encode(new IntegerType(256))->shouldBeEqualTo(hex2bin('02020100'));
        $this->encode(new IntegerType(255))->shouldBeEqualTo(hex2bin('020200FF'));
        $this->encode(new IntegerType(127))->shouldBeEqualTo(hex2bin('02017F'));
        $this->encode(new IntegerType(128))->shouldBeEqualTo(hex2bin('02020080'));
    }

    public function it_should_decode_a_big_int_negative_integer_type()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->decode(hex2bin('0209ff0000000000000001'))->shouldBeLike(new IntegerType('-18446744073709551615'));
    }

    public function it_should_decode_a_negative_integer_type()
    {
        $this->decode(hex2bin('02088000000000000001'))->shouldBeLike(new IntegerType('-9223372036854775807'));
        $this->decode(hex2bin('0205FF00000000'))->shouldBeLike(new IntegerType(-4294967296));
        $this->decode(hex2bin('0205FF00000001'))->shouldBeLike(new IntegerType(-4294967295));
        $this->decode(hex2bin('020480000000'))->shouldBeLike(new IntegerType(-2147483648));
        $this->decode(hex2bin('020480000001'))->shouldBeLike(new IntegerType(-2147483647));
        $this->decode(hex2bin('02028000'))->shouldBeLike(new IntegerType(-32768));
        $this->decode(hex2bin('02029646'))->shouldBeLike(new IntegerType(-27066));
        $this->decode(hex2bin('020181'))->shouldBeLike(new IntegerType(-127));
        $this->decode(hex2bin('020180'))->shouldBeLike(new IntegerType(-128));
        $this->decode(hex2bin('0202FF7F'))->shouldBeLike(new IntegerType(-129));
        $this->decode(hex2bin('0201FF'))->shouldBeLike(new IntegerType(-1));
    }

    public function it_should_encode_a_big_int_negative_integer_type()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new IntegerType('-18446744073709551615'))->shouldBeEqualTo(hex2bin('0209ff0000000000000001'));
    }

    public function it_should_encode_a_negative_integer_type()
    {
        $this->encode(new IntegerType('-9223372036854775807'))->shouldBeEqualTo(hex2bin('02088000000000000001'));
        $this->encode(new IntegerType('-4294967296'))->shouldBeEqualTo(hex2bin('0205FF00000000'));
        $this->encode(new IntegerType('-4294967295'))->shouldBeEqualTo(hex2bin('0205FF00000001'));
        $this->encode(new IntegerType('-2147483648'))->shouldBeEqualTo(hex2bin('020480000000'));
        $this->encode(new IntegerType('-2147483647'))->shouldBeEqualTo(hex2bin('020480000001'));
        $this->encode(new IntegerType(-27066))->shouldBeEqualTo(hex2bin('02029646'));
        $this->encode(new IntegerType(-127))->shouldBeEqualTo(hex2bin('020181'));
        $this->encode(new IntegerType(-128))->shouldBeEqualTo(hex2bin('020180'));
        $this->encode(new IntegerType(-129))->shouldBeEqualTo(hex2bin('0202FF7F'));
        $this->encode(new IntegerType(-1))->shouldBeEqualTo(hex2bin('0201FF'));
    }

    public function it_should_encode_a_real_type_special_cases()
    {
        $this->encode(new RealType(INF))->shouldBeEqualTo(hex2bin('090140'));
        $this->encode(new RealType(-INF))->shouldBeEqualTo(hex2bin('090141'));
        $this->encode(new RealType(0))->shouldBeEqualTo(hex2bin('0900'));
    }

    public function it_should_decode_a_real_type_special_cases()
    {
        $this->decode(hex2bin('090140'))->shouldBeLike(new RealType(INF));
        $this->decode(hex2bin('090141'))->shouldBeLike(new RealType(-INF));
        $this->decode(hex2bin('0900'))->shouldBeLike(new RealType(0));
    }

    public function it_should_decode_an_octet_string_type()
    {
        $this->decode(hex2bin('0416312e332e362e312e342e312e313436362e3230303337'))->shouldBeLike(new OctetStringType('1.3.6.1.4.1.1466.20037'));
    }

    public function it_should_encode_an_octet_string()
    {
        $this->encode(new OctetStringType('1.3.6.1.4.1.1466.20037'))->shouldBeEqualTo(hex2bin('0416312e332e362e312e342e312e313436362e3230303337'));
    }

    public function it_should_decode_an_enumerated_type()
    {
        $this->decode(hex2bin('0A0101'))->shouldBeLike(new EnumeratedType(1));
    }

    public function it_should_encode_an_enumerated_type()
    {
        $this->encode(new EnumeratedType(1))->shouldBeEqualTo(hex2bin('0A0101'));
    }

    public function it_should_decode_a_sequence_type()
    {
        $this->decode(hex2bin('30090201010201020101ff'))->shouldBeLike(new SequenceType(
            new IntegerType(1),
            new IntegerType(2),
            new BooleanType(true)
        ));
    }

    public function it_should_encode_a_sequence_type()
    {
        $this->encode(new SequenceType(
            new IntegerType(1),
            new IntegerType(2),
            new BooleanType(true)
        ))->shouldBeEqualTo(hex2bin('30090201010201020101ff'));
    }

    public function it_should_encode_a_bit_string()
    {
        $this->encode(new BitStringType('011011100101110111'))->shouldBeEqualTo(hex2bin('0304066e5dc0'));
        $this->encode(new BitStringType('11111111'))->shouldBeEqualTo(hex2bin('030200ff'));
        $this->encode(new BitStringType('0'))->shouldBeEqualTo(hex2bin('03020700'));
        $this->encode(new BitStringType('0000'))->shouldBeEqualTo(hex2bin('03020400'));
        $this->encode(new BitStringType(''))->shouldBeEqualTo(hex2bin('030100'));
    }

    public function it_should_encode_a_bit_string_to_a_min_length_if_specified()
    {
        $this->encode(BitStringType::fromInteger(1, 32))->shouldBeEqualTo(hex2bin('03050001000000'));
    }

    public function it_should_not_allow_an_invalid_amount_of_unused_bits_in_a_bit_string_when_decoding()
    {
        $this->shouldThrow(new EncoderException('The unused bits in a bit string must be between 0 and 7, got: 8'))->during('decode', [hex2bin('03020801')]);
    }

    public function it_should_decode_a_bit_string()
    {
        $this->decode(hex2bin('0304066e5dc0'))->shouldBeLike(new BitStringType('011011100101110111'));
        $this->decode(hex2bin('030200ff'))->shouldBeLike(new BitStringType('11111111'));
        $this->decode(hex2bin('03020700'))->shouldBeLike(new BitStringType('0'));
        $this->decode(hex2bin('03020400'))->shouldBeLike(new BitStringType('0000'));
        $this->decode(hex2bin('030100'))->shouldBeLike(new BitStringType(''));
    }

    public function it_should_decode_an_oid_with_a_bigint()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->decode(hex2bin('060e2a864881ffffffffffffffff7f01'))->shouldBeLike(new OidType('1.2.840.18446744073709551615.1'));
    }

    public function it_should_decode_an_oid_with_a_bigint_in_the_second_component()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->decode(hex2bin('060A8280808080808080804F'))->shouldBeLike(new OidType('2.18446744073709551615'));
    }

    public function it_should_decode_an_oid()
    {
        $this->decode(hex2bin('060100'))->shouldBeLike(new OidType('0.0'));
        $this->decode(hex2bin('06012A'))->shouldBeLike(new OidType('1.2'));
        $this->decode(hex2bin('0602824F'))->shouldBeLike(new OidType('2.255'));
        $this->decode(hex2bin('0603883703'))->shouldBeLike(new OidType('2.999.3'));
        $this->decode(hex2bin('06092b0601040182371514'))->shouldBeLike(new OidType('1.3.6.1.4.1.311.21.20'));
        $this->decode(hex2bin('06062a864886f70d'))->shouldBeLike(new OidType('1.2.840.113549'));
        $this->decode(hex2bin('06022a7f'))->shouldBeLike(new OidType('1.2.127'));
        $this->decode(hex2bin('06032a8100'))->shouldBeLike(new OidType('1.2.128'));
        $this->decode(hex2bin('06032ac000'))->shouldBeLike(new OidType('1.2.8192'));
        $this->decode(hex2bin('06032aff7f'))->shouldBeLike(new OidType('1.2.16383'));
        $this->decode(hex2bin('06052a81808000'))->shouldBeLike(new OidType('1.2.2097152'));
        $this->decode(hex2bin('06052affffff7f'))->shouldBeLike(new OidType('1.2.268435455'));
    }

    public function it_should_encode_an_oid_with_a_bigint()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new OidType('1.2.840.18446744073709551615.1'))->shouldBeEqualTo(hex2bin('060e2a864881ffffffffffffffff7f01'));
    }

    public function it_should_encode_an_oid_with_a_bigint_in_the_second_component()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new OidType('2.18446744073709551615'))->shouldBeEqualTo(hex2bin('060A8280808080808080804F'));
    }

    public function it_should_encode_an_oid()
    {
        $this->encode(new OidType('0.0'))->shouldBeEqualTo(hex2bin('060100'));
        $this->encode(new OidType('1.2'))->shouldBeEqualTo(hex2bin('06012A'));
        $this->encode(new OidType('2.255'))->shouldBeEqualTo(hex2bin('0602824F'));
        $this->encode(new OidType('2.999.3'))->shouldBeEqualTo(hex2bin('0603883703'));
        $this->encode(new OidType('1.3.6.1.4.1.311.21.20'))->shouldBeEqualTo(hex2bin('06092b0601040182371514'));
        $this->encode(new OidType('1.2.840.113549'))->shouldBeEqualTo(hex2bin('06062a864886f70d'));
        $this->encode(new OidType('1.2.127'))->shouldBeEqualTo(hex2bin('06022a7f'));
        $this->encode(new OidType('1.2.128'))->shouldBeEqualTo(hex2bin('06032a8100'));
        $this->encode(new OidType('1.2.8192'))->shouldBeEqualTo(hex2bin('06032ac000'));
        $this->encode(new OidType('1.2.16383'))->shouldBeEqualTo(hex2bin('06032aff7f'));
        $this->encode(new OidType('1.2.2097152'))->shouldBeEqualTo(hex2bin('06052a81808000'));
        $this->encode(new OidType('1.2.268435455'))->shouldBeEqualTo(hex2bin('06052affffff7f'));
    }

    public function it_should_handle_a_near_max_int_on_64bit()
    {
        if (PHP_INT_SIZE !== 8) {
            throw new SkippingException('This spec is only valid for 64 bit architecture.');
        }
        $this->encode(new OidType('2.9223372036854775727'))->shouldBeEqualTo(hex2bin('0609FFFFFFFFFFFFFFFF7F'));
    }

    public function it_should_handle_a_max_int_on_64bit()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new OidType('2.9223372036854775728'))->shouldBeEqualTo(hex2bin('060A81808080808080808000'));
    }

    public function it_should_encode_an_oid_with_a_second_component_just_past_the_max_int()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new OidType('2.9223372036854775808'))->shouldBeEqualTo(hex2bin('060A81808080808080808050'));
    }

    public function it_should_not_accept_an_oid_with_a_first_identifier_greater_than_2()
    {
        $this->shouldThrow(EncoderException::class)->during('encode', [new OidType('3.1')]);
    }

    public function it_should_encode_a_generalized_time_string_non_utc_with_a_differential()
    {
        $datetime = new \DateTime('20180318', new \DateTimeZone('America/Chicago'));
        $this->encode(new GeneralizedTimeType($datetime, GeneralizedTimeType::FORMAT_SECONDS, GeneralizedTimeType::TZ_DIFF))->shouldBeEqualTo(hex2bin('1813') . '20180318000000-0500');
    }

    public function it_should_encode_a_generalized_time_string_utc_with_an_ending_Z()
    {
        $datetime = new \DateTime('20180318', new \DateTimeZone('UTC'));
        $this->encode(new GeneralizedTimeType($datetime, GeneralizedTimeType::FORMAT_SECONDS, GeneralizedTimeType::TZ_UTC))->shouldBeEqualTo(hex2bin('180f') . '20180318000000Z');
    }

    public function it_should_encode_a_generalized_time_string_as_local_time_if_specified()
    {
        $time = new GeneralizedTimeType(
            new \DateTime('20180318', new \DateTimeZone(date_default_timezone_get())),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_LOCAL
        );
        $this->encode($time)->shouldBeEqualTo(hex2bin('180e') . '20180318000000');
    }

    public function it_should_encode_a_generalized_time_with_fractional_seconds_if_they_exist()
    {
        $this->encode(new GeneralizedTimeType(new \DateTime('2018-03-18T10:02:01.012300Z')))->shouldBeEqualTo(hex2bin('1814') . '20180318100201.0123Z');
    }

    public function it_should_not_encode_a_generalized_time_with_fractional_seconds_if_specified()
    {
        $datetime = new GeneralizedTimeType(new \DateTime('2018-03-18T10:02:01.0123Z'), GeneralizedTimeType::FORMAT_SECONDS);
        $this->encode($datetime)->shouldBeEqualTo(hex2bin('180f') . '20180318100201Z');
    }

    public function it_should_encode_a_generalized_time_string_to_hours()
    {
        $this->encode(new GeneralizedTimeType(
            new \DateTime('2018-03-18 01:00', new \DateTimeZone(date_default_timezone_get())),
            GeneralizedTimeType::FORMAT_HOURS,
            GeneralizedTimeType::TZ_LOCAL
        ))->shouldBeEqualTo(hex2bin('180a') . '2018031801');
    }

    public function it_should_encode_a_generalized_time_string_to_minutes()
    {
        $this->encode(new GeneralizedTimeType(
            new \DateTime('2018-03-18 01:22', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_MINUTES,
            GeneralizedTimeType::TZ_UTC
        ))->shouldBeEqualTo(hex2bin('180d') . '201803180122Z');
    }

    public function it_should_throw_an_exception_if_the_hour_is_equal_to_24_when_decoding()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('180b') . '2018031824Z']);
    }

    public function it_should_decode_a_generalized_time_string_with_hours_in_UTC()
    {
        $this->decode(hex2bin('180b') . '2018031801Z')->shouldBeLike(new GeneralizedTimeType(
            new \DateTime('2018-03-18 01:00', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_HOURS,
            GeneralizedTimeType::TZ_UTC
        ));
    }

    public function it_should_decode_a_generalized_time_string_in_local_time_form()
    {
        $this->decode(hex2bin('180a') . '2018031801')->shouldBeLike(new GeneralizedTimeType(
            new \DateTime('2018-03-18 01:00', new \DateTimeZone(date_default_timezone_get())),
            GeneralizedTimeType::FORMAT_HOURS,
            GeneralizedTimeType::TZ_LOCAL
        ));
    }

    public function it_should_decode_a_generalized_time_string_with_minutes()
    {
        $this->decode(hex2bin('180d') . '201803180122Z')->shouldBeLike(new GeneralizedTimeType(
            new \DateTime('2018-03-18 01:22', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_MINUTES,
            GeneralizedTimeType::TZ_UTC
        ));
    }

    public function it_should_decode_a_generalized_time_string_with_seconds()
    {
        $this->decode(hex2bin('180f') . '20180318012241Z')->shouldBeLike(new GeneralizedTimeType(
            new \DateTime('2018-03-18 01:22:41', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_UTC
        ));
    }

    public function it_should_decode_a_generalized_time_string_with_fractions_of_a_second()
    {
        $this->decode(hex2bin('1811') . '19851106210627.3Z')->shouldBeLike(new GeneralizedTimeType(
            new \DateTime('1985-11-06 21:06:27.3', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_FRACTIONS,
            GeneralizedTimeType::TZ_UTC
        ));
    }

    public function it_should_decode_a_generalized_time_string_with_a_time_differential()
    {
        $this->decode(hex2bin('1815') . '19851106210627.3-0500')->shouldBeLike(new GeneralizedTimeType(
            new \DateTime('1985-11-06 21:06:27.3', new \DateTimeZone('-0500')),
            GeneralizedTimeType::FORMAT_FRACTIONS,
            GeneralizedTimeType::TZ_DIFF
        ));
    }

    public function it_should_decode_a_UTC_time_with_seconds()
    {
        $this->decode(hex2bin('170d') . '180318012241Z')->shouldBeLike(new UtcTimeType(
            new \DateTime('18-03-18 01:22:41', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_UTC
        ));
    }

    public function it_should_decode_a_UTC_time_without_seconds()
    {
        $this->decode(hex2bin('170b') . '1803180122Z')->shouldBeLike(new UtcTimeType(
            new \DateTime('18-03-18 01:22', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_MINUTES,
            GeneralizedTimeType::TZ_UTC
        ));
    }

    public function it_should_decode_a_UTC_time_with_a_differential_timezone()
    {
        $this->decode(hex2bin('1711') . '181106210627-0500')->shouldBeLike(new UtcTimeType(
            new \DateTime('18-11-06 21:06:27', new \DateTimeZone('-0500')),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_DIFF
        ));
    }

    public function it_should_not_accept_decoding_UTC_time_with_no_timezone_modifier()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [(hex2bin('170c') . '181106210627')]);
    }

    public function it_should_not_accept_decoding_UTC_time_with_24_hour_midnight()
    {
        $this->shouldThrow(new EncoderException('Midnight must only be specified by 00, but got 24.'))->during('decode', [(hex2bin('170d') . '181106240627Z')]);
    }

    public function it_should_encode_a_UTC_time_with_seconds()
    {
        $this->encode(new UtcTimeType(
            new \DateTime('18-03-18 01:22:41', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_UTC
        ))->shouldBeEqualTo(hex2bin('170d') . '180318012241Z');
    }

    public function it_should_encode_a_UTC_time_without_seconds()
    {
        $this->encode(new UtcTimeType(
            new \DateTime('18-03-18 01:22', new \DateTimeZone('UTC')),
            GeneralizedTimeType::FORMAT_MINUTES,
            GeneralizedTimeType::TZ_UTC
        ))->shouldBeEqualTo(hex2bin('170b') . '1803180122Z');
    }

    public function it_should_encode_a_UTC_time_with_a_differential_timezone()
    {
        $this->encode(new UtcTimeType(
            new \DateTime('18-11-06 21:06:27', new \DateTimeZone('-0500')),
            GeneralizedTimeType::FORMAT_SECONDS,
            GeneralizedTimeType::TZ_DIFF
        ))->shouldBeEqualTo(hex2bin('1711') . '181106210627-0500');
    }

    public function it_should_encode_a_bmp_string()
    {
        $this->encode(new BmpStringType('foo'))->shouldBeEqualTo(hex2bin('1e03') . 'foo');
    }

    public function it_should_decode_a_bmp_string()
    {
        $this->decode(hex2bin('1e03') . 'foo')->shouldBeLike(new BmpStringType('foo'));
    }

    public function it_should_encode_a_character_string()
    {
        $this->encode(new CharacterStringType('foo'))->shouldBeEqualTo(hex2bin('1d03') . 'foo');
    }

    public function it_should_decode_a_character_string()
    {
        $this->decode(hex2bin('1d03') . 'foo')->shouldBeLike(new CharacterStringType('foo'));
    }

    public function it_should_encode_a_general_string()
    {
        $this->encode(new GeneralStringType('foo'))->shouldBeLike(hex2bin('1b03') . 'foo');
    }

    public function it_should_decode_a_general_string()
    {
        $this->decode(hex2bin('1b03') . 'foo')->shouldBeLike(new GeneralStringType('foo'));
    }

    public function it_should_encode_a_graphic_string()
    {
        $this->encode(new GraphicStringType('foo'))->shouldBeLike(hex2bin('1903') . 'foo');
    }

    public function it_should_decode_a_graphic_string()
    {
        $this->decode(hex2bin('1903') . 'foo')->shouldBeLike(new GraphicStringType('foo'));
    }

    public function it_should_encode_an_ia5_string()
    {
        $this->encode(new IA5StringType('foo'))->shouldBeLike(hex2bin('1603') . 'foo');
    }

    public function it_should_decode_an_ia5_string()
    {
        $this->decode(hex2bin('1603') . 'foo')->shouldBeLike(new IA5StringType('foo'));
    }

    public function it_should_encode_a_numeric_string()
    {
        $this->encode(new NumericStringType('123'))->shouldBeLike(hex2bin('1203') . '123');
    }

    public function it_should_decode_a_numeric_string()
    {
        $this->decode(hex2bin('1203') . '123')->shouldBeLike(new NumericStringType('123'));
    }

    public function it_should_encode_a_printable_string()
    {
        $this->encode(new PrintableStringType('foo'))->shouldBeLike(hex2bin('1303') . 'foo');
    }

    public function it_should_decode_a_printable_string()
    {
        $this->decode(hex2bin('1303') . 'foo')->shouldBeLike(new PrintableStringType('foo'));
    }

    public function it_should_encode_a_teletex_string()
    {
        $this->encode(new TeletexStringType('foo'))->shouldBeLike(hex2bin('1403') . 'foo');
    }

    public function it_should_decode_a_teletex_string()
    {
        $this->decode(hex2bin('1403') . 'foo')->shouldBeLike(new TeletexStringType('foo'));
    }

    public function it_should_encode_a_universal_string()
    {
        $this->encode(new UniversalStringType('foo'))->shouldBeLike(hex2bin('1c03') . 'foo');
    }

    public function it_should_decode_a_universal_string()
    {
        $this->decode(hex2bin('1c03') . 'foo')->shouldBeLike(new UniversalStringType('foo'));
    }

    public function it_should_encode_a_utf8_string()
    {
        $this->encode(new Utf8StringType('foo'))->shouldBeLike(hex2bin('0c03') . 'foo');
    }

    public function it_should_decode_a_utf8_string()
    {
        $this->decode(hex2bin('0c03') . 'foo')->shouldBeLike(new Utf8StringType('foo'));
    }

    public function it_should_encode_a_videotex_string()
    {
        $this->encode(new VideotexStringType('foo'))->shouldBeLike(hex2bin('1503') . 'foo');
    }

    public function it_should_decode_a_videotex_string()
    {
        $this->decode(hex2bin('1503') . 'foo')->shouldBeLike(new VideotexStringType('foo'));
    }

    public function it_should_encode_a_visible_string()
    {
        $this->encode(new VisibleStringType('foo'))->shouldBeLike(hex2bin('1a03') . 'foo');
    }

    public function it_should_decode_a_visible_string()
    {
        $this->decode(hex2bin('1a03') . 'foo')->shouldBeLike(new VisibleStringType('foo'));
    }

    public function it_should_throw_an_encoder_exception_on_decoding_an_invalid_oid()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0600')]);
    }

    public function it_should_throw_an_encoder_exception_on_encoding_an_invalid_oid()
    {
        $this->shouldThrow(EncoderException::class)->during('encode', [new OidType('1')]);
    }

    public function it_should_encode_a_relative_oid()
    {
        $this->encode(new RelativeOidType('6.1.4.1.311.21.20'))->shouldBeEqualTo(hex2bin('0d080601040182371514'));
        $this->encode(new RelativeOidType('268435455'))->shouldBeEqualTo(hex2bin('0d04ffffff7f'));
    }

    public function it_should_encode_a_relative_oid_with_a_bigint_value()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->encode(new RelativeOidType('18446744073709551615'))->shouldBeEqualTo(hex2bin('0d0a81ffffffffffffffff7f'));
    }

    public function it_should_decode_a_relative_oid()
    {
        $this->decode(hex2bin('0d080601040182371514'))->shouldBeLike(new RelativeOidType('6.1.4.1.311.21.20'));
        $this->decode(hex2bin('0d04ffffff7f'))->shouldBeLike(new RelativeOidType('268435455'));
    }

    public function it_should_decode_a_relative_oid_with_a_bigint_value()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->decode(hex2bin('0d0a81ffffffffffffffff7f'))->shouldBeLike(new RelativeOidType('18446744073709551615'));
    }

    public function it_should_decode_an_unknown_type()
    {
        $incompleteType = new IncompleteType(hex2bin('01'), 7, AbstractType::TAG_CLASS_PRIVATE, false);

        $this->decode(hex2bin('c70101'))->shouldBeLike($incompleteType);
    }

    public function it_should_throw_an_error_when_decoding_incorrect_length()
    {
        $this->shouldThrow(new EncoderException('The expected byte length was 2, but received 1.'))->duringDecode(hex2bin('010201'));
    }

    public function it_should_throw_an_error_if_indefinite_length_encoding_is_used()
    {
        $this->shouldThrow(new EncoderException('Indefinite length encoding is not currently supported.'))->duringDecode(hex2bin('0180010000'));
    }

    public function it_should_return_null_for_the_last_ending_position_if_there_is_none_yet()
    {
        $this->getLastPosition()->shouldBeNull();
    }

    public function it_should_not_change_the_last_position_when_completing_a_type()
    {
        $this->decode(hex2bin('0101FF00'));
        $this->complete((new IncompleteType(hex2bin('FF')))->setTagNumber(5), AbstractType::TAG_TYPE_BOOLEAN);

        $this->getLastPosition()->shouldBeEqualTo(3);
    }

    public function it_should_get_the_last_ending_position()
    {
        $this->decode(hex2bin('0101FF00'))->shouldBeLike(new BooleanType(true));
        $this->getLastPosition()->shouldBeEqualTo(3);
    }

    public function it_should_throw_a_partial_PDU_exception_with_only_a_byte_of_data()
    {
        $this->shouldThrow(PartialPduException::class)->duringDecode(hex2bin('30'));
    }

    public function it_should_throw_a_partial_PDU_exception_without_enough_data_to_decode_length()
    {
        $this->shouldThrow(new PartialPduException('Not enough data to decode the length.'))->duringDecode(hex2bin('048301ff'));
        $this->shouldNotThrow(PartialPduException::class)->during('decode', [hex2bin('30840000003702010264840000002e0426434e3d436861642c434e3d55736572732c44433d6c646170746f6f6c732c44433d6c6f63616c308400000000')]);
    }

    public function it_should_detect_a_context_specific_tag_type_correctly()
    {
        $this->decode(hex2bin('800001'))->getTagClass()->shouldBeEqualTo(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC);
    }

    public function it_should_detect_an_application_tag_correctly()
    {
        $this->decode(hex2bin('6000'))->getTagClass()->shouldBeEqualTo(AbstractType::TAG_CLASS_APPLICATION);
    }

    public function it_should_detect_a_private_tag_correctly()
    {
        $this->decode(hex2bin('c00001'))->getTagClass()->shouldBeEqualTo(AbstractType::TAG_CLASS_PRIVATE);
    }

    public function it_should_detect_a_universal_tag_correctly()
    {
        $this->decode(hex2bin('010101'))->getTagClass()->shouldBeEqualTo(AbstractType::TAG_CLASS_UNIVERSAL);
    }

    public function it_should_complete_an_incomplete_type()
    {
        $this->complete((new IncompleteType(hex2bin('FF')))->setTagNumber(5), AbstractType::TAG_TYPE_BOOLEAN)
            ->shouldBeLike((new BooleanType(true))->setTagNumber(5));
    }

    public function it_should_decode_a_high_tag_number_properly()
    {
        $this->decode(hex2bin('5f1f0101'))->shouldBeLike(
            new IncompleteType(hex2bin('01'), 31, AbstractType::TAG_CLASS_APPLICATION, false)
        );
        $this->decode(hex2bin('5f81000101'))->shouldBeLike(
            new IncompleteType(hex2bin('01'), 128, AbstractType::TAG_CLASS_APPLICATION, false)
        );
    }

    public function it_should_handle_decoding_a_high_big_int_tag_number()
    {
        $this->decode(hex2bin('5f81ffffffffffffffff7f0101'))->shouldBeLike(
            new IncompleteType(hex2bin('01'), '18446744073709551615', AbstractType::TAG_CLASS_APPLICATION, false)
        );
    }

    public function it_should_handle_encoding_a_high_big_int_tag_number()
    {
        $this->encode((new OctetStringType("\x01"))->setTagNumber('18446744073709551615'))->shouldBeEqualTo(hex2bin('1f81ffffffffffffffff7f0101'));
    }

    public function it_should_throw_a_partial_pdu_exception_on_a_root_type_with_no_high_tag_ending()
    {
        $this->shouldThrow(PartialPduException::class)->during('decode', [hex2bin('5f8180')]);
    }

    public function it_should_not_treat_a_complete_root_high_tag_as_partial_when_gmp_is_needed_but_not_loaded()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must not be loaded for this spec.');
        }
        $exception = new EncoderException(sprintf(
            'An integer higher than PHP_INT_MAX int (%s) was encountered and the GMP extension is not loaded.',
            PHP_INT_MAX
        ));
        $this->shouldThrow($exception)->during('decode', [hex2bin('5fffffffffffffffffff7f0100')]);
    }

    public function it_should_throw_an_encoder_exception_on_a_non_root_type_with_no_high_tag_ending()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('30035f8180')]);
    }

    public function it_should_encode_a_high_tag_number_properly()
    {
        $this->encode((new BooleanType(true))->setTagNumber(128))->shouldBeEqualTo(hex2bin('1f810001ff'));
    }

    public function it_should_throw_an_exception_on_zero_length_boolean()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0100')]);
    }

    public function it_should_throw_an_exception_on_zero_length_integer()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0200')]);
    }

    public function it_should_throw_an_exception_on_zero_length_enumerated()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0a00')]);
    }

    public function it_should_throw_an_exception_on_zero_length_oid()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0600')]);
    }

    public function it_should_throw_an_exception_on_zero_length_relative_oid()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0d00')]);
    }

    public function it_should_throw_an_exception_on_zero_length_generalized_time()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('1800')]);
    }

    public function it_should_throw_an_exception_on_zero_length_utc_time()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('1700')]);
    }

    public function it_should_throw_an_exception_if_a_bool_with_more_than_one_byte_of_length_is_encountered()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0102ffff')]);
    }

    public function it_should_throw_an_exception_if_a_null_with_one_or_more_bytes_of_length_is_encountered()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('050101')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_boolean()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('210101')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_integer()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('220101')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_enumerated()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('2a0101')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_oid()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('38022a7f')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_relative_oid()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('2d022a7f')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_real()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('290101')]);
    }

    public function it_should_throw_an_exception_on_a_constructed_null()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('2500')]);
    }

    public function it_should_throw_an_exception_on_a_primitive_sequence()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('10030101ff')]);
    }

    public function it_should_throw_an_exception_on_a_primitive_set()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('11030101ff')]);
    }

    public function it_should_throw_an_exception_if_the_integer_to_encode_is_a_big_int_and_gmp_is_not_available()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('Only valid when GMP is not loaded.');
        }
        $this->shouldThrow(EncoderException::class)->during('encode', [new IntegerType('18446744073709551615')]);
    }

    public function it_should_throw_an_exception_if_the_integer_to_decode_is_a_big_int_and_gmp_is_not_available()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('Only valid when GMP is not loaded.');
        }
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('020900ffffffffffffffff')]);
    }

    public function it_should_throw_an_exception_if_the_relative_oid_to_encode_has_a_big_int_and_gmp_is_not_available()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('Only valid when GMP is not loaded.');
        }
        $this->shouldThrow(EncoderException::class)->during('encode', [new RelativeOidType('18446744073709551615')]);
    }

    public function it_should_throw_an_exception_if_the_relative_oid_to_decode_has_a_big_int_and_gmp_is_not_available()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('Only valid when GMP is not loaded.');
        }
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0d0a81ffffffffffffffff7f')]);
    }

    public function it_should_throw_an_exception_if_the_oid_to_encode_has_a_big_int_and_gmp_is_not_available()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('Only valid when GMP is not loaded.');
        }
        $this->shouldThrow(EncoderException::class)->during('encode', [new OidType('1.2.840.18446744073709551615.1')]);
    }

    public function it_should_throw_an_exception_if_the_oid_to_decode_has_a_big_int_and_gmp_is_not_available()
    {
        if (extension_loaded('gmp')) {
            throw new SkippingException('Only valid when GMP is not loaded.');
        }
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('060e2a864881ffffffffffffffff7f01')]);
    }

    public function it_should_throw_an_error_when_encoding_the_tag_number_if_it_is_not_numeric()
    {
        $this->shouldThrow(EncoderException::class)->during('encode', [(new IntegerType(1))->setTagNumber('foo')]);
    }

    public function it_should_throw_an_error_when_encoding_an_integer_tag_if_it_is_not_numeric()
    {
        $this->shouldThrow(EncoderException::class)->during('encode', [(new IntegerType(1))->setTagNumber('foo')]);
    }

    public function it_should_throw_an_error_when_encoding_an_enumerated_type_if_it_is_not_numeric()
    {
        $this->shouldThrow(EncoderException::class)->during('encode', [(new IntegerType(1))->setTagNumber('foo')]);
    }

    public function it_should_decode_a_large_subidentifier_in_linear_time()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $startedAt = microtime(true);

        # The number is 2^(7 * 524288) - 1.
        $this->decode("\x0d\x83\x08\x00\x00" . str_repeat("\xff", 524287) . "\x7f")
            ->getValue()
            ->shouldBeEqualTo(gmp_strval(gmp_sub(gmp_pow(2, 7 * 524288), 1)));

        if ((microtime(true) - $startedAt) > 3) {
            throw new FailureException('A large subidentifier took too long to decode.');
        }
    }

    public function it_should_keep_the_high_bits_of_a_subidentifier_past_64_bits()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->decode(hex2bin('0d0ab8be939794abac879a1c'))->getValue()->shouldBeEqualTo('520987202797233622300');
    }

    public function it_should_decode_an_oid_with_a_first_subidentifier_just_past_the_max_int()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        # The first subidentifier is 2^63.
        $this->decode(hex2bin('060a81808080808080808000'))->getValue()->shouldBeEqualTo('2.9223372036854775728');
    }

    public function it_should_ignore_an_invalid_max_depth()
    {
        $this->setOptions(['max_depth' => 0]);
        $this->getOptions()->shouldHaveKeyWithValue('max_depth', 128);
    }

    public function it_should_decode_up_to_the_max_depth()
    {
        $this->setOptions(['max_depth' => 3]);

        $this->decode(hex2bin('300430023000'))->shouldBeAnInstanceOf(SequenceType::class);
        $this->shouldThrow(PduDepthException::class)->during('decode', [hex2bin('3006300430023000')]);
    }

    public function it_should_decode_after_the_max_depth_was_exceeded()
    {
        $this->setOptions(['max_depth' => 1]);

        $this->shouldThrow(PduDepthException::class)->during('decode', [hex2bin('30023000')]);
        $this->decode(hex2bin('3000'))->shouldBeAnInstanceOf(SequenceType::class);
    }

    public function it_should_not_count_siblings_towards_the_max_depth()
    {
        $this->setOptions(['max_depth' => 2]);

        $this->decode(hex2bin('3006300030003000'))->getChildren()->shouldHaveCount(3);
    }

    public function it_should_refuse_deep_nesting_by_default()
    {
        # Xdebug 2 has a nesting limit of its own, which is reached first.
        ini_set('xdebug.max_nesting_level', '512');

        $bytes = '';
        for ($i = 0; $i < 129; $i++) {
            $length = strlen($bytes);
            $bytes = "\x30" . ($length < 128 ? chr($length) : "\x82" . pack('n', $length)) . $bytes;
        }

        $this->shouldThrow(PduDepthException::class)->during('decode', [$bytes]);
    }

    public function it_should_throw_an_encoder_exception_on_a_length_larger_than_the_max_int()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('0488ffffffffffffffff')]);
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('300a0488ffffffffffffffff')]);
    }

    public function it_should_decode_a_length_with_leading_zeros()
    {
        $this->decode(hex2bin('048a00000000000000000001') . 'a')->getValue()->shouldBeEqualTo('a');
    }

    public function it_should_throw_an_encoder_exception_on_a_child_that_runs_past_its_parent()
    {
        # The length, the length octets, and the high tag number of the child.
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('3006300204034142') . 'C']);
        $this->shouldThrow(new EncoderException('Not enough data to decode the length of the element.'))
            ->during('decode', [hex2bin('300730030482000100')]);
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('300630025f810100')]);
    }

    public function it_should_throw_an_encoder_exception_on_a_child_without_a_length()
    {
        $this->shouldThrow(new EncoderException('Not enough data to decode the length of the element.'))
            ->during('decode', [hex2bin('300104')]);
        $this->shouldThrow(new EncoderException('Not enough data to decode the length of the element.'))
            ->during('decode', [hex2bin('300401010004')]);
    }

    public function it_should_throw_a_partial_pdu_exception_on_a_root_high_tag_without_a_length()
    {
        $this->shouldThrow(new PartialPduException('Not enough data to decode the length.'))
            ->during('decode', [hex2bin('5f8101')]);
    }

    public function it_should_not_decode_past_the_root_type()
    {
        $this->decode(hex2bin('30053003020101020102'))->getChildren()->shouldHaveCount(1);
        $this->getLastPosition()->shouldBeEqualTo(7);
    }

    public function it_should_throw_an_encoder_exception_on_an_oid_with_no_ending_byte()
    {
        $exception = new EncoderException('The encoded OID is malformed. Its last subidentifier has no ending byte.');

        # Decoding would otherwise continue into the null that follows.
        $this->shouldThrow($exception)->during('decode', [hex2bin('300706022a81010500')]);
        $this->shouldThrow($exception)->during('decode', [hex2bin('30070d022a81010500')]);
        $this->shouldThrow($exception)->during('decode', [hex2bin('3006060181020105')]);
    }

    public function it_should_throw_an_encoder_exception_on_a_bit_string_with_no_unused_bits_octet()
    {
        $this->shouldThrow(new EncoderException('The encoded bit string is malformed. It has no unused bits octet.'))
            ->during('decode', [hex2bin('30050300000500')]);
    }

    public function it_should_throw_an_encoder_exception_on_an_empty_bit_string_with_unused_bits()
    {
        $this->shouldThrow(EncoderException::class)->during('decode', [hex2bin('030101')]);
        $this->decode(hex2bin('030100'))->getValue()->shouldBeEqualTo('');
    }

    public function it_should_throw_an_encoder_exception_on_a_tag_number_not_in_its_shortest_encoding()
    {
        $this->shouldThrow(new EncoderException('The tag number cannot begin with a zero octet.'))
            ->during('decode', [hex2bin('5f80810100')]);
        $this->shouldThrow(new EncoderException('A tag number below 31 must be encoded in a single octet.'))
            ->during('decode', [hex2bin('5f1e00')]);
        $this->decode(hex2bin('5f1f00'))->getTagNumber()->shouldBeEqualTo(31);
    }

    public function it_should_limit_the_length_of_a_tag_number()
    {
        $exception = new EncoderException('The tag number is longer than the maximum allowed 64 octets.');

        $this->shouldThrow($exception)->during('decode', ["\x5f" . str_repeat("\x81", 64)]);
        $this->shouldThrow($exception)->during('decode', ["\x30\x43\x5f" . str_repeat("\x81", 64) . "\x01\x00"]);
    }

    public function it_should_decode_a_tag_number_of_the_max_length()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $this->shouldThrow(PartialPduException::class)->during('decode', ["\x5f" . str_repeat("\xff", 63)]);
        $this->decode("\x5f" . str_repeat("\xff", 63) . "\x7f\x00")
            ->getTagNumber()
            ->shouldBeEqualTo(gmp_strval(gmp_sub(gmp_pow(2, 448), 1)));
    }

    public function it_should_encode_a_large_subidentifier_in_linear_time()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        $type = new RelativeOidType(gmp_strval(gmp_sub(gmp_pow(2, 7 * 262144), 1)));
        $startedAt = microtime(true);

        $this->encode($type)->shouldBeEqualTo("\x0d\x83\x04\x00\x00" . str_repeat("\xff", 262143) . "\x7f");

        if ((microtime(true) - $startedAt) > 3) {
            throw new FailureException('A large subidentifier took too long to encode.');
        }
    }

    public function it_should_encode_a_subidentifier_with_its_low_bits_clear()
    {
        if (!extension_loaded('gmp')) {
            throw new SkippingException('The GMP extension must be loaded for bigint specs.');
        }
        # The number is 2^70.
        $this->encode(new RelativeOidType('1180591620717411303424'))
            ->shouldBeEqualTo(hex2bin('0d0b8180808080808080808000'));
    }

    public function it_should_complete_a_large_type_in_place_within_the_buffer_it_was_found_in()
    {
        $tagged = (new SequenceType(new BooleanType(true), new OctetStringType(str_repeat('a', 2000))))
            ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
            ->setTagNumber(0);
        $encoder = $this->getWrappedObject();
        $bytes = $encoder->encode(new SequenceType($tagged, new OctetStringType('z')));

        $found = $this->decode($bytes)->getChild(0);
        $found->shouldBeAnInstanceOf(IncompleteType::class);
        $found->getOffset()->shouldBeEqualTo(8);
        $found->getLength()->shouldBeEqualTo(2007);

        $this->complete($encoder->decode($bytes)->getChild(0), AbstractType::TAG_TYPE_SEQUENCE)
            ->shouldBeLike($tagged);
    }

    public function it_should_only_share_the_buffer_of_an_incomplete_type_that_is_long_enough()
    {
        $short = $this->decode("\x81\x82\x03\xff" . str_repeat('a', 1023));
        $short->getOffset()->shouldBeEqualTo(0);
        $short->getValue()->shouldBeEqualTo(str_repeat('a', 1023));

        $long = $this->decode("\x81\x82\x04\x00" . str_repeat('a', 1024));
        $long->getOffset()->shouldBeEqualTo(4);
        $long->getValue()->shouldBeEqualTo(str_repeat('a', 1024));
    }

    public function it_should_not_keep_a_large_buffer_for_each_incomplete_type_decoded_from_it()
    {
        $encoder = $this->getWrappedObject();
        $buffer = str_repeat("\x81\x82\x04\x00" . str_repeat('a', 1024), 200);
        $size = strlen($buffer);

        $before = memory_get_usage();
        $types = [];
        while ($buffer !== '') {
            $types[] = $encoder->decode($buffer);
            $buffer = (string) substr($buffer, $encoder->getLastPosition());
        }

        if ((memory_get_usage() - $before) > (4 * $size)) {
            throw new FailureException('The buffer was kept for each type.');
        }
        if (count($types) !== 200) {
            throw new FailureException('The types were not decoded correctly.');
        }
    }

    public function it_should_not_read_past_a_large_incomplete_type_when_its_buffer_carries_on()
    {
        $found = $this->getWrappedObject()->decode(
            hex2bin('30820455a082044c04820449') . str_repeat('a', 1096) . hex2bin('0403616263')
        )->getChild(0);

        $this->shouldThrow(new EncoderException('The expected byte length was 1097, but received 1096.'))
            ->during('complete', [$found, AbstractType::TAG_TYPE_SEQUENCE]);
    }

    public function it_should_not_copy_the_buffer_for_each_nested_incomplete_type()
    {
        $encoder = $this->getWrappedObject();
        $value = str_repeat('a', 1048576);
        $type = new OctetStringType($value);
        for ($i = 0; $i < 20; $i++) {
            $type = (new SequenceType($type))
                ->setTagClass(AbstractType::TAG_CLASS_CONTEXT_SPECIFIC)
                ->setTagNumber(0);
        }
        $bytes = $encoder->encode($type);
        unset($type);

        $before = memory_get_usage();
        $levels = [$encoder->decode($bytes)];
        while (end($levels) instanceof IncompleteType) {
            $levels[] = $encoder->complete(end($levels), AbstractType::TAG_TYPE_SEQUENCE)->getChild(0);
        }

        if ((memory_get_usage() - $before) > (4 * strlen($value))) {
            throw new FailureException('The buffer was copied for the nested types.');
        }
        if (count($levels) !== 21 || end($levels)->getValue() !== $value) {
            throw new FailureException('The nested types were not decoded correctly.');
        }
    }
}
