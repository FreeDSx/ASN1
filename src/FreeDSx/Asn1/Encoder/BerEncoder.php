<?php

/**
 * This file is part of the FreeDSx ASN1 package.
 *
 * (c) Chad Sikorra <Chad.Sikorra@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FreeDSx\Asn1\Encoder;

use DateTime;
use DateTimeZone;
use FreeDSx\Asn1\Exception\EncoderException;
use FreeDSx\Asn1\Exception\InvalidArgumentException;
use FreeDSx\Asn1\Exception\PartialPduException;
use FreeDSx\Asn1\Exception\PduDepthException;
use FreeDSx\Asn1\Exception\PduElementsException;
use FreeDSx\Asn1\Exception\PduLengthException;
use FreeDSx\Asn1\Exception\PduTagNumberException;
use FreeDSx\Asn1\Type\AbstractTimeType;
use FreeDSx\Asn1\Type\AbstractType;
use FreeDSx\Asn1\Type as EncodedType;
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
use FreeDSx\Asn1\Type\SequenceOfType;
use FreeDSx\Asn1\Type\SequenceType;
use FreeDSx\Asn1\Type\SetOfType;
use FreeDSx\Asn1\Type\SetType;
use FreeDSx\Asn1\Type\TeletexStringType;
use FreeDSx\Asn1\Type\UniversalStringType;
use FreeDSx\Asn1\Type\UtcTimeType;
use FreeDSx\Asn1\Type\Utf8StringType;
use FreeDSx\Asn1\Type\VideotexStringType;
use FreeDSx\Asn1\Type\VisibleStringType;
use Throwable;

use function bin2hex;
use function bindec;
use function chr;
use function count;
use function decbin;
use function dechex;
use function explode;
use function extension_loaded;
use function floor;
use function gmp_abs;
use function gmp_add;
use function gmp_export;
use function gmp_import;
use function gmp_init;
use function gmp_neg;
use function gmp_strval;
use function gmp_sub;
use function hex2bin;
use function hexdec;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function ord;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_pad;
use function strlen;
use function strpos;
use function substr;

/**
 * Basic Encoding Rules (BER) encoder.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class BerEncoder implements EncoderInterface
{
    use BerEncodingTrait;

    /**
     * Used to represent a bool false binary string.
     */
    protected const BOOL_FALSE = "\x00";

    /**
     * Used to represent a bool true binary string.
     */
    protected const BOOL_TRUE = "\xff";

    /**
     * Per-cache entry cap for OID memoization.
     */
    private const OID_CACHE_MAX = 1024;

    /**
     * An encoded OID longer than this is not cached, as the cache would hold on to whatever a peer sends.
     */
    private const OID_CACHE_MAX_LENGTH = 64;

    /**
     * Incomplete parts this long or longer share their buffer when they are at least half of it.
     */
    private const SHARED_PART_LENGTH = 1024;

    /**
     * Why a root PDU is partial when its high tag number has not reached its last octet.
     */
    private const TAG_NUMBER_NOT_ENDED
        = 'Not enough data to decode the high tag number. No ending byte encountered for the VLQ bytes.';

    /**
     * @var array<int, array<int, int>> Tag class => (tag number => universal tag type).
     */
    protected array $tagMap = [
        AbstractType::TAG_CLASS_APPLICATION => [],
        AbstractType::TAG_CLASS_CONTEXT_SPECIFIC => [],
        AbstractType::TAG_CLASS_PRIVATE => [],
    ];

    /**
     * @var array<int, array<int, int>> Tag class => (tag number => universal tag type).
     */
    protected array $tmpTagMap = [];

    protected bool $isGmpAvailable;

    /**
     * Whether each decoded type is passed to the validation hook (for encoding rules stricter than BER).
     */
    protected bool $validatesDecodedTypes = false;

    /**
     * @var int
     */
    protected $pos;

    /**
     * @var int|null
     */
    protected $lastPos;

    /**
     * @var int
     */
    protected $maxLen;

    /**
     * @var string|null
     */
    protected $binary;

    /**
     * @var array<string, string> Dotted OID value => encoded bytes.
     */
    private static array $oidEncodeCache = [];

    /**
     * @var array<string, string> Encoded bytes => dotted OID value.
     */
    private static array $oidDecodeCache = [];

    /**
     * @var array<string, string> Dotted relative OID value => encoded bytes.
     */
    private static array $relativeOidEncodeCache = [];

    /**
     * @var array<string, string> Encoded bytes => dotted relative OID value.
     */
    private static array $relativeOidDecodeCache = [];

    /**
     * The nesting level of the constructed type currently being decoded.
     */
    private int $depth = 0;

    /**
     * The elements the current decode may still hold, counted down across every level of constructed types.
     */
    private int $elementBudget = PHP_INT_MAX;

    /**
     * The element budget the current decode started with.
     */
    private int $elementStart = PHP_INT_MAX;

    /**
     * The elements the last successful decode or complete held.
     */
    private int $lastElementCount = 0;

    public function __construct(protected EncoderOptions $options = new EncoderOptions())
    {
        $this->isGmpAvailable = extension_loaded('gmp');
    }

    /**
     * {@inheritdoc}
     *
     * @return AbstractType<mixed>
     *
     * @throws EncoderException
     * @throws InvalidArgumentException
     */
    public function decode(
        string $binary,
        array $tagMap = [],
    ): AbstractType {
        $this->startEncoding($binary, $tagMap);

        // this try catch is inline for performance reasons.
        try {
            if ($this->maxLen === 0) {
                throw new InvalidArgumentException('The data to decode cannot be empty.');
            } elseif ($this->maxLen === 1) {
                throw new PartialPduException('Received only 1 byte of data.');
            }
            $type = $this->decodeRoot();
        } catch (Throwable $e) {
            $this->releaseInput();

            throw $e;
        }
        $this->stopEncoding();

        return $type;
    }

    /**
     * {@inheritdoc}
     *
     * @return AbstractType<mixed>
     */
    public function complete(
        IncompleteType $type,
        int $tagType,
        array $tagMap = [],
    ): AbstractType {
        $lastPos = $this->lastPos;
        $this->startEncoding(
            $type->getBuffer(),
            $tagMap,
        );
        // Decoded in place, bounded to the part.
        $this->pos = $type->getOffset();
        $this->maxLen = $this->pos + $type->getLength();

        // this try catch is inline for performance reasons.
        try {
            $newType = $this->decodeContent(
                $tagType,
                $type->getTagNumber(),
                $type->getTagClass(),
                $type->getIsConstructed(),
                $type->getLength(),
            );
            if ($this->validatesDecodedTypes) {
                $this->validateDecodedType($newType);
            }
        } catch (Throwable $e) {
            $this->releaseInput();

            throw $e;
        }
        $this->stopEncoding();
        $this->lastPos = $lastPos;

        return $newType;
    }

    /**
     * {@inheritdoc}
     *
     * @param AbstractType<mixed> $type
     */
    public function encode(AbstractType $type): string
    {
        # A raw type is already fully encoded (tag, length, and content); emit it verbatim.
        if ($type::class === RawType::class) {
            return $type->getValue();
        }

        # match($type::class) compiles to JMP_TABLE — O(1), so this is strictly for performance.
        $tagNumber = $type->getTagNumber();
        $isConstructed = $type->getIsConstructed();

        $bytes = match ($type::class) {
            OctetStringType::class,
            Utf8StringType::class,
            IA5StringType::class,
            PrintableStringType::class,
            NumericStringType::class,
            GeneralStringType::class,
            GraphicStringType::class,
            VisibleStringType::class,
            BmpStringType::class,
            UniversalStringType::class,
            TeletexStringType::class,
            VideotexStringType::class,
            CharacterStringType::class => $type->getValue(),

            SequenceType::class,
            SequenceOfType::class => $this->encodeConstructedType($type->getChildren()),

            IntegerType::class,
            EnumeratedType::class => $this->encodeInteger($type),

            SetOfType::class => $this->encodeSetOf($type),
            SetType::class => $this->encodeSet($type),

            BooleanType::class => $type->getValue() ? self::BOOL_TRUE : self::BOOL_FALSE,
            NullType::class => '',
            OidType::class => $this->encodeOid($type),
            BitStringType::class => $this->encodeBitString($type),
            RelativeOidType::class => $this->encodeRelativeOid($type),
            GeneralizedTimeType::class => $this->encodeGeneralizedTime($type),
            UtcTimeType::class => $this->encodeUtcTime($type),
            RealType::class => $this->encodeReal($type),

            default => throw new EncoderException(sprintf(
                'The type "%s" is not currently supported.',
                $type::class,
            )),
        };

        $length = strlen($bytes);
        $lengthBytes = ($length < 128) ? chr($length) : $this->encodeLongDefiniteLength($length);

        # The first byte of a tag always contains the class (bits 8 and 7) and whether it is constructed (bit 6).
        $tag = $type->getTagClass() | ($isConstructed ? AbstractType::CONSTRUCTED_TYPE : 0);

        # Most things have an int tag < 31.
        # This lets us skip numeric int validation in the vast majority of cases.
        if (is_int($tagNumber) && $tagNumber < 31) {
            return chr($tag | $tagNumber) . $lengthBytes . $bytes;
        }

        $this->validateNumericInt($tagNumber);
        # High tag (>=31): set the first 5 bits to 0x1f, then VLQ-encode the tag number.
        if ($tagNumber >= 31) {
            return chr($tag | 0x1f) . $this->intToVlqBytes($tagNumber) . $lengthBytes . $bytes;
        }

        return chr($tag | (int) $tagNumber) . $lengthBytes . $bytes;
    }

    /**
     * Map universal types to specific tag class values when decoding.
     *
     * @param array<int, int> $map Tag number => universal tag type.
     *
     * @return $this
     */
    public function setTagMap(
        int $class,
        array $map,
    ): self {
        if (isset($this->tagMap[$class])) {
            $this->tagMap[$class] = $map;
        }

        return $this;
    }

    /**
     * Get the options for the encoder.
     */
    public function getOptions(): EncoderOptions
    {
        return $this->options;
    }

    /**
     * Set the options for the encoder.
     *
     * @return $this
     */
    public function setOptions(EncoderOptions $options): self
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @return int|null
     */
    public function getLastPosition(): ?int
    {
        return $this->lastPos;
    }

    /**
     * The elements held within the type the last successful decode or complete produced, not counting that type.
     */
    public function getLastElementCount(): int
    {
        return $this->lastElementCount;
    }

    /**
     * @param array<int, array<int, int>> $tagMap Tag class => (tag number => universal tag type).
     */
    protected function startEncoding(
        string $binary,
        array $tagMap,
    ): void {
        $this->tmpTagMap = $tagMap + $this->tagMap;
        $this->binary = $binary;
        $this->lastPos = null;
        $this->pos = 0;
        $this->depth = 0;
        $this->elementBudget = $this->options->maxElements === 0
            ? PHP_INT_MAX
            : $this->options->maxElements;
        $this->elementStart = $this->elementBudget;
        $this->lastElementCount = 0;
        $this->maxLen = strlen($this->binary);
    }

    protected function stopEncoding(): void
    {
        $this->tmpTagMap = [];
        $this->binary = null;
        $this->maxLen = 0;
        $this->lastPos = $this->pos;
        $this->pos = 0;
        $this->lastElementCount = $this->elementStart - $this->elementBudget;
    }

    /**
     * Decodes the root element, where running out of data means the PDU is only partially received.
     *
     * @return AbstractType<mixed>
     *
     * @throws EncoderException
     */
    protected function decodeRoot(): AbstractType
    {
        $tag = ord($this->binary[$this->pos++]);
        $class = $tag & 0xc0;
        $isConstructed = (bool) ($tag & AbstractType::CONSTRUCTED_TYPE);
        $tagNumber = $tag & ~0xe0;

        # Less than or equal to 30 is a low tag number represented in a single byte.
        # A high tag number is determined using VLQ (like the OID identifier encoding) of the subsequent bytes.
        if ($tagNumber > 30) {
            $tagNumber = $this->decodeHighTagNumber($this->maxLen);
            # The high tag number can use up every byte received so far, leaving none for the length.
            if ($this->pos >= $this->maxLen) {
                throw new PartialPduException('Not enough data to decode the length.');
            }
        }

        $length = ord($this->binary[$this->pos++]);
        if ($length > 127) {
            $count = $length & 0x7f;
            $length = $this->decodeLongDefiniteLength(
                (string) $this->binary,
                $this->pos,
                $this->maxLen,
                $count,
            );
            $this->pos += $count;
        }

        # Reject an oversized root PDU on its declared length alone, before its body is buffered or decoded.
        if ($this->options->maxLength > 0 && $length > $this->options->maxLength) {
            throw new PduLengthException(sprintf(
                'The PDU length %d exceeds the maximum allowed length of %d.',
                $length,
                $this->options->maxLength,
            ));
        }

        if (($this->maxLen - $this->pos) < $length) {
            throw new PartialPduException(
                sprintf(
                    'The expected byte length was %s, but received %s.',
                    $length,
                    ($this->maxLen - $this->pos),
                ),
                pduLength: $this->pos + $length,
            );
        }

        $tagType = ($class === AbstractType::TAG_CLASS_UNIVERSAL)
            ? $tagNumber
            : ($this->tmpTagMap[$class][$tagNumber] ?? null);
        if ($tagType === null) {
            // A small part is cheaper to copy than to share, and would otherwise keep a much larger buffer in memory.
            $type = ($length < self::SHARED_PART_LENGTH || $length < (strlen((string) $this->binary) >> 1))
                ? new IncompleteType(
                    substr(
                        (string) $this->binary,
                        $this->pos,
                        $length,
                    ),
                    $tagNumber,
                    $class,
                    $isConstructed,
                )
                : IncompleteType::within(
                    (string) $this->binary,
                    $this->pos,
                    $length,
                    $tagNumber,
                    $class,
                    $isConstructed,
                );
            $this->pos += $length;
        } else {
            $type = $this->decodeContent(
                $tagType,
                $tagNumber,
                $class,
                $isConstructed,
                $length,
            );
        }
        if ($this->validatesDecodedTypes) {
            $this->validateDecodedType($type);
        }

        return $type;
    }

    /**
     * Decodes the content at the current position as the given universal tag type.
     *
     * @return AbstractType<mixed>
     *
     * @throws EncoderException
     */
    protected function decodeContent(
        int|string $tagType,
        int|string|null $tagNumber,
        int $class,
        bool $isConstructed,
        int $length,
    ): AbstractType {
        switch ($tagType) {
            case AbstractType::TAG_TYPE_BOOLEAN:
                if ($length !== 1 || $isConstructed) {
                    throw new EncoderException('The encoded boolean type is malformed.');
                }
                $type = EncodedType\BooleanType::withTag($tagNumber, $class, $this->decodeBoolean());
                break;
            case AbstractType::TAG_TYPE_NULL:
                if ($length !== 0 || $isConstructed) {
                    throw new EncoderException('The encoded null type is malformed.');
                }
                $type = EncodedType\NullType::withTag($tagNumber, $class);
                break;
            case AbstractType::TAG_TYPE_INTEGER:
                if ($isConstructed) {
                    throw new EncoderException('The encoded integer type is malformed.');
                }
                $type = EncodedType\IntegerType::withTag($tagNumber, $class, $this->decodeInteger($length));
                break;
            case AbstractType::TAG_TYPE_ENUMERATED:
                if ($isConstructed) {
                    throw new EncoderException('The encoded enumerated type is malformed.');
                }
                $type = EncodedType\EnumeratedType::withTag($tagNumber, $class, $this->decodeInteger($length));
                break;
            case AbstractType::TAG_TYPE_REAL:
                if ($isConstructed) {
                    throw new EncoderException('The encoded real type is malformed.');
                }
                $type = RealType::withTag($tagNumber, $class, $this->decodeReal($length));
                break;
            case AbstractType::TAG_TYPE_BIT_STRING:
                $type = EncodedType\BitStringType::withTag($tagNumber, $class, $isConstructed, $this->decodeBitString($length));
                break;
            case AbstractType::TAG_TYPE_OID:
                if ($isConstructed) {
                    throw new EncoderException('The encoded OID type is malformed.');
                }
                $type = OidType::withTag($tagNumber, $class, $this->decodeOid($length));
                break;
            case AbstractType::TAG_TYPE_RELATIVE_OID:
                if ($isConstructed) {
                    throw new EncoderException('The encoded relative OID type is malformed.');
                }
                $type = RelativeOidType::withTag($tagNumber, $class, $this->decodeRelativeOid($length));
                break;
            case AbstractType::TAG_TYPE_GENERALIZED_TIME:
                $type = EncodedType\GeneralizedTimeType::withTag($tagNumber, $class, $isConstructed, ...$this->decodeGeneralizedTime($length));
                break;
            case AbstractType::TAG_TYPE_UTC_TIME:
                $type = EncodedType\UtcTimeType::withTag($tagNumber, $class, $isConstructed, ...$this->decodeUtcTime($length));
                break;
            case AbstractType::TAG_TYPE_OCTET_STRING:
                $type = EncodedType\OctetStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_GENERAL_STRING:
                $type = EncodedType\GeneralStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_VISIBLE_STRING:
                $type = EncodedType\VisibleStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_BMP_STRING:
                $type = EncodedType\BmpStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_CHARACTER_STRING:
                $type = EncodedType\CharacterStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_UNIVERSAL_STRING:
                $type = EncodedType\UniversalStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_GRAPHIC_STRING:
                $type = EncodedType\GraphicStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_VIDEOTEX_STRING:
                $type = EncodedType\VideotexStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_TELETEX_STRING:
                $type = EncodedType\TeletexStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_PRINTABLE_STRING:
                $type = EncodedType\PrintableStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_NUMERIC_STRING:
                $type = EncodedType\NumericStringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_IA5_STRING:
                $type = EncodedType\IA5StringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_UTF8_STRING:
                $type = EncodedType\Utf8StringType::withTag($tagNumber, $class, $isConstructed, substr($this->binary, $this->pos, $length));
                $this->pos += $length;
                break;
            case AbstractType::TAG_TYPE_SEQUENCE:
                if (!$isConstructed) {
                    throw new EncoderException('The encoded sequence type is malformed.');
                }
                $type = EncodedType\SequenceType::withTag($tagNumber, $class, $this->decodeConstructedType($length));
                break;
            case AbstractType::TAG_TYPE_SET:
                if (!$isConstructed) {
                    throw new EncoderException('The encoded set type is malformed.');
                }
                $type = EncodedType\SetType::withTag($tagNumber, $class, $this->decodeConstructedType($length));
                break;
            default:
                throw new EncoderException(sprintf('Unable to decode value to a type for tag %s.', $tagType));
        }

        return $type;
    }

    /**
     * Given what should be VLQ bytes represent an int, get the int and the length of bytes.
     *
     * @return string|int
     * @throws EncoderException
     */
    protected function getVlqBytesToInt()
    {
        $value = 0;
        $binary = (string) $this->binary;
        $startedAt = $this->pos;
        $maxLen = $this->maxLen;

        for ($pos = $startedAt; $pos < $maxLen; $pos++) {
            # A number that would pass PHP_INT_MAX when shifted needs GMP.
            if ($value > (PHP_INT_MAX >> 7)) {
                $this->throwIfBigIntGmpNeeded(true);

                return $this->getBigVlqBytesToInt($startedAt);
            }
            $byte = ord($binary[$pos]);
            $value = ($value << 7) | ($byte & 0x7f);
            # We have reached the last byte if the MSB is not set.
            if (($byte & 0x80) === 0) {
                $this->pos = $pos + 1;

                return $value;
            }
        }

        $this->pos = $pos;

        throw new EncoderException('Expected an ending byte to decode a VLQ, but none was found.');
    }

    /**
     * Get the bytes that represent variable length quantity.
     *
     * @param string|int $int
     * @return string
     * @throws EncoderException
     */
    protected function intToVlqBytes($int)
    {
        if (is_float($int + 0)) {
            $this->throwIfBigIntGmpNeeded(true);

            return $this->bigIntToVlqBytes($int);
        }

        $bytes = chr(0x7f & $int);
        $int >>= 7;

        while ($int > 0) {
            $bytes = chr((0x7f & $int) | 0x80) . $bytes;
            $int >>= 7;
        }

        return $bytes;
    }

    /**
     * @param string|integer $integer
     * @throws EncoderException
     */
    protected function validateNumericInt($integer): void
    {
        if (is_int($integer)) {
            return;
        }
        if (is_string($integer) && is_numeric($integer) && strpos($integer, '.') === false) {
            return;
        }

        throw new EncoderException(sprintf(
            'The value to encode for "%s" must be numeric.',
            $integer,
        ));
    }

    /**
     * @param int $num
     * @return string
     * @throws EncoderException
     */

    /**
     * @param BitStringType $type
     * @return string
     */
    protected function encodeBitString(BitStringType $type)
    {
        $data = $type->getValue();
        $length = strlen($data);
        $unused = 0;
        if ($length % 8) {
            $unused = 8 - ($length % 8);
            $data = str_pad(
                $data,
                $length + $unused,
                $this->options->bitstringPadding,
            );
            $length = strlen($data);
        }

        $bytes = chr($unused);
        for ($i = 0; $i < $length / 8; $i++) {
            $bytes .= chr(bindec(substr($data, $i * 8, 8)));
        }

        return $bytes;
    }

    /**
     * @param RelativeOidType $type
     * @return string
     * @throws EncoderException
     */
    protected function encodeRelativeOid(RelativeOidType $type)
    {
        $value = $type->getValue();
        if (isset(self::$relativeOidEncodeCache[$value])) {
            return self::$relativeOidEncodeCache[$value];
        }
        $bytes = $this->doEncodeRelativeOid($value);
        if (strlen($bytes) > self::OID_CACHE_MAX_LENGTH) {
            return $bytes;
        }
        if (count(self::$relativeOidEncodeCache) >= self::OID_CACHE_MAX) {
            unset(self::$relativeOidEncodeCache[array_key_first(self::$relativeOidEncodeCache)]);
        }

        return self::$relativeOidEncodeCache[$value] = $bytes;
    }

    /**
     * @param OidType $type
     * @return string
     * @throws EncoderException
     */
    protected function encodeOid(OidType $type)
    {
        $value = $type->getValue();
        if (isset(self::$oidEncodeCache[$value])) {
            return self::$oidEncodeCache[$value];
        }
        $bytes = $this->doEncodeOid($value);
        if (strlen($bytes) > self::OID_CACHE_MAX_LENGTH) {
            return $bytes;
        }
        if (count(self::$oidEncodeCache) >= self::OID_CACHE_MAX) {
            unset(self::$oidEncodeCache[array_key_first(self::$oidEncodeCache)]);
        }

        return self::$oidEncodeCache[$value] = $bytes;
    }

    /**
     * @param GeneralizedTimeType $type
     * @return string
     * @throws EncoderException
     */
    protected function encodeGeneralizedTime(GeneralizedTimeType $type)
    {
        return $this->encodeTime($type, 'YmdH');
    }

    /**
     * @param UtcTimeType $type
     * @return string
     * @throws EncoderException
     */
    protected function encodeUtcTime(UtcTimeType $type)
    {
        return $this->encodeTime($type, 'ymdH');
    }

    /**
     * @param AbstractTimeType $type
     * @param string $format
     * @return string
     * @throws EncoderException
     */
    protected function encodeTime(AbstractTimeType $type, string $format)
    {
        if ($type->getDateTimeFormat() === GeneralizedTimeType::FORMAT_SECONDS || $type->getDateTimeFormat() === GeneralizedTimeType::FORMAT_FRACTIONS) {
            $format .= 'is';
        } elseif ($type->getDateTimeFormat() === GeneralizedTimeType::FORMAT_MINUTES) {
            $format .= 'i';
        }

        # Is it possible to construct a datetime object in this way? Seems better to be safe with this check.
        if ($type->getValue()->format('H') === '24') {
            throw new EncoderException('Midnight must only be specified by 00, not 24.');
        }

        return $this->formatDateTime(
            DateTime::createFromInterface($type->getValue()),
            $type->getDateTimeFormat(),
            $type->getTimeZoneFormat(),
            $format,
        );
    }

    protected function formatDateTime(DateTime $dateTime, string $dateTimeFormat, string $tzFormat, string $format): string
    {
        if ($tzFormat === GeneralizedTimeType::TZ_LOCAL) {
            $dateTime->setTimezone(new DateTimeZone(date_default_timezone_get()));
        } elseif ($tzFormat === GeneralizedTimeType::TZ_UTC) {
            $dateTime->setTimezone(new DateTimeZone('UTC'));
        }
        $value = $dateTime->format($format);

        # Fractions need special formatting, so we cannot directly include them in the format above.
        $ms = '';
        if ($dateTimeFormat === GeneralizedTimeType::FORMAT_FRACTIONS) {
            $ms = (string) rtrim($dateTime->format('u'), '0');
        }

        $tz = '';
        if ($tzFormat === GeneralizedTimeType::TZ_UTC) {
            $tz = 'Z';
        } elseif ($tzFormat === GeneralizedTimeType::TZ_DIFF) {
            $tz = $dateTime->format('O');
        }

        return $value . ($ms !== '' ? '.' . $ms : '') . $tz;
    }

    /**
     * @param IntegerType|EnumeratedType $type
     * @return string
     * @throws EncoderException
     */
    protected function encodeInteger(AbstractType $type): string
    {
        $int = $type->getValue();
        $this->validateNumericInt($int);
        $isBigInt = $type->isBigInt();
        $isNegative = ($int < 0);
        $this->throwIfBigIntGmpNeeded($isBigInt);
        if ($isNegative) {
            $int = $isBigInt ? gmp_abs($type->getValue()) : ($int * -1);
        }

        # Subtract one for Two's Complement...
        if ($isNegative) {
            $int = $isBigInt ? gmp_sub($int, '1') : $int - 1;
        }

        if ($isBigInt) {
            $bytes = gmp_export($int);
        } else {
            # dechex can produce uneven hex while hex2bin requires it to be even
            $hex = dechex($int);
            $bytes = hex2bin((strlen($hex) % 2) === 0 ? $hex : '0' . $hex);
        }

        # Two's Complement, invert the bits...
        if ($isNegative) {
            $len = strlen($bytes);
            for ($i = 0; $i < $len; $i++) {
                /** @var string $bytes */
                $bytes[$i] = ~$bytes[$i];
            }
        }

        # MSB == Most Significant Bit. The one used for the sign.
        $msbSet = (bool) (ord($bytes[0]) & 0x80);
        if (!$isNegative && $msbSet) {
            $bytes = self::BOOL_FALSE . $bytes;
        } elseif ($isNegative && !$msbSet) {
            $bytes = self::BOOL_TRUE . $bytes;
        }

        return $bytes;
    }

    /**
     * @param RealType $type
     * @return string
     * @throws EncoderException
     */
    protected function encodeReal(RealType $type)
    {
        $real = $type->getValue();

        # If the value is zero, the contents are omitted
        if ($real === ((float) 0)) {
            return '';
        }
        # If this is infinity, then a single octet of 0x40 is used.
        if ($real === INF) {
            return "\x40";
        }
        # If this is negative infinity, then a single octet of 0x41 is used.
        if ($real === -INF) {
            return "\x41";
        }

        // @todo Real type encoding/decoding is rather complex. Need to implement this yet.
        throw new EncoderException('Real type encoding of this value not yet implemented.');
    }

    /**
     * @param int $length
     *
     * @return array{0: DateTime, 1: string, 2: string}
     *
     * @throws EncoderException
     */
    protected function decodeGeneralizedTime($length): array
    {
        return $this->decodeTime('YmdH', GeneralizedTimeType::TIME_REGEX, GeneralizedTimeType::REGEX_MAP, $length);
    }

    /**
     * @param int $length
     *
     * @return array{0: DateTime, 1: string, 2: string}
     *
     * @throws EncoderException
     */
    protected function decodeUtcTime($length): array
    {
        return $this->decodeTime('ymdH', UtcTimeType::TIME_REGEX, UtcTimeType::REGEX_MAP, $length);
    }

    /**
     * @param array<string, int> $matchMap
     * @param int $length
     *
     * @return array{0: DateTime, 1: string, 2: string}
     *
     * @throws EncoderException
     */
    protected function decodeTime(string $format, string $regex, array $matchMap, $length): array
    {
        $bytes = substr($this->binary, $this->pos, $length);
        $this->pos += $length;
        if (!preg_match($regex, $bytes, $matches)) {
            throw new EncoderException('The datetime format is invalid and cannot be decoded.');
        }
        if ($matches[$matchMap['hours']] === '24') {
            throw new EncoderException('Midnight must only be specified by 00, but got 24.');
        }
        $tzFormat = AbstractTimeType::TZ_LOCAL;
        $dtFormat = AbstractTimeType::FORMAT_HOURS;

        # Minutes
        if (isset($matches[$matchMap['minutes']]) && $matches[$matchMap['minutes']] !== '') {
            $dtFormat = AbstractTimeType::FORMAT_MINUTES;
            $format .= 'i';
        }
        # Seconds
        if (isset($matches[$matchMap['seconds']]) && $matches[$matchMap['seconds']] !== '') {
            $dtFormat = AbstractTimeType::FORMAT_SECONDS;
            $format .= 's';
        }
        # Fractions of a second
        if (isset($matchMap['fractions']) && isset($matches[$matchMap['fractions']]) && $matches[$matchMap['fractions']] !== '') {
            $dtFormat = AbstractTimeType::FORMAT_FRACTIONS;
            $format .= '.u';
        }
        # Timezone
        if (isset($matches[$matchMap['timezone']]) && $matches[$matchMap['timezone']] !== '') {
            $tzFormat = $matches[$matchMap['timezone']] === 'Z' ? AbstractTimeType::TZ_UTC : AbstractTimeType::TZ_DIFF;
            $format .= 'T';
        }
        $this->validateDateFormat($matches, $matchMap);

        $dateTime = DateTime::createFromFormat($format, $bytes);
        if ($dateTime === false) {
            throw new EncoderException('Unable to decode time to a DateTime object.');
        }
        $bytes = null;

        return [$dateTime, $dtFormat, $tzFormat];
    }

    /**
     * Some encodings have specific restrictions. Allow them to override and validate this.
     *
     * @param array<int, string> $matches
     * @param array<string, int> $matchMap
     */
    protected function validateDateFormat(array $matches, array $matchMap): void {}

    /**
     * @param int $length
     * @return string
     * @throws EncoderException
     */
    protected function decodeOid($length): string
    {
        if ($length === 0) {
            throw new EncoderException('Zero length not permitted for an OID type.');
        }

        $bytes = substr(
            (string) $this->binary,
            $this->pos,
            $length,
        );
        if (isset(self::$oidDecodeCache[$bytes])) {
            $this->pos += $length;

            return self::$oidDecodeCache[$bytes];
        }
        # An OID must end on a byte with bit 8 clear (X.690 8.19.2), which every cached one already does.
        if ((ord($bytes[-1]) & 0x80) !== 0) {
            throw new EncoderException('The encoded OID is malformed. Its last subidentifier has no ending byte.');
        }

        # We need to get the first part here, as it's used to determine the first 2 components.
        $startedAt = $this->pos;
        $firstPart = $this->getVlqBytesToInt();

        if ($firstPart < 80) {
            $oid = floor($firstPart / 40) . '.' . ($firstPart % 40);
        } else {
            # Only a value past PHP_INT_MAX is a string. Comparing the two as numbers would lose precision.
            $isBigInt = is_string($firstPart);
            $this->throwIfBigIntGmpNeeded($isBigInt);
            # In this case, the first identifier is always 2.
            # But there is no limit on the value of the second identifier.
            $oid = '2.' . ($isBigInt ? gmp_strval(gmp_sub($firstPart, '80')) : (int) $firstPart - 80);
        }

        # We could potentially have nothing left to decode at this point.
        $oidLength = $length - ($this->pos - $startedAt);
        $subIdentifiers = ($oidLength === 0) ? '' : '.' . $this->decodeRelativeOidValue($oidLength);

        if ($length > self::OID_CACHE_MAX_LENGTH) {
            return $oid . $subIdentifiers;
        }
        if (count(self::$oidDecodeCache) >= self::OID_CACHE_MAX) {
            unset(self::$oidDecodeCache[array_key_first(self::$oidDecodeCache)]);
        }

        return self::$oidDecodeCache[$bytes] = $oid . $subIdentifiers;
    }

    /**
     * @param int $length
     * @return string
     * @throws EncoderException
     */
    protected function decodeRelativeOid($length): string
    {
        if ($length === 0) {
            throw new EncoderException('Zero length not permitted for an OID type.');
        }

        $bytes = substr(
            (string) $this->binary,
            $this->pos,
            $length,
        );
        if (isset(self::$relativeOidDecodeCache[$bytes])) {
            $this->pos += $length;

            return self::$relativeOidDecodeCache[$bytes];
        }
        # A relative OID must end on a byte with bit 8 clear (X.690 8.20.2), which every cached one already does.
        if ((ord($bytes[-1]) & 0x80) !== 0) {
            throw new EncoderException(
                'The encoded relative OID is malformed. Its last subidentifier has no ending byte.',
            );
        }
        if ($length > self::OID_CACHE_MAX_LENGTH) {
            return $this->decodeRelativeOidValue($length);
        }
        if (count(self::$relativeOidDecodeCache) >= self::OID_CACHE_MAX) {
            unset(self::$relativeOidDecodeCache[array_key_first(self::$relativeOidDecodeCache)]);
        }

        return self::$relativeOidDecodeCache[$bytes] = $this->decodeRelativeOidValue($length);
    }

    /**
     * @return bool
     */
    protected function decodeBoolean(): bool
    {
        return ($this->binary[$this->pos++] !== self::BOOL_FALSE);
    }

    /**
     * @param int $length
     * @return string
     * @throws EncoderException
     */
    protected function decodeBitString($length): string
    {
        # X.690 8.6.2 always starts the contents with the octet counting the unused bits.
        if ($length < 1) {
            throw new EncoderException('The encoded bit string is malformed. It has no unused bits octet.');
        }
        # The first byte represents the number of unused bits at the end.
        $unused = ord($this->binary[$this->pos++]);

        if ($unused > 7) {
            throw new EncoderException(sprintf(
                'The unused bits in a bit string must be between 0 and 7, got: %s',
                $unused,
            ));
        }
        # X.690 8.6.2.3: an empty bit string is the unused bits octet alone, set to zero.
        if ($unused > 0 && $length === 1) {
            throw new EncoderException(sprintf(
                'If the bit string is empty the unused bits must be set to 0. However, it is set to %s.',
                $unused,
            ));
        }
        $length--;

        return $this->binaryToBitString($length, $unused);
    }

    /**
     * @param int $length
     * @param int $unused
     * @return string
     */
    protected function binaryToBitString(int $length, int $unused): string
    {
        $bitstring = '';
        $endAt = $this->pos + $length;

        for ($this->pos; $this->pos < $endAt; $this->pos++) {
            $octet = sprintf("%08d", decbin(ord($this->binary[$this->pos])));
            if ($this->pos === ($endAt - 1) && $unused) {
                $bitstring .= substr($octet, 0, ($unused * -1));
            } else {
                $bitstring .= $octet;
            }
        }

        return $bitstring;
    }

    /**
     * @param int $length
     * @return string|int number
     * @throws EncoderException
     */
    protected function decodeInteger($length)
    {
        if ($length === 0) {
            throw new EncoderException('Zero length not permitted for an integer type.');
        }
        if ($length > PHP_INT_SIZE) {
            return $this->decodeLongInteger($length);
        }

        $int = $this->readNativeInteger(
            (string) $this->binary,
            $this->pos,
            $length,
        );
        $this->pos += $length;

        return $int;
    }

    /**
     * @param bool $isBigInt
     * @throws EncoderException
     */
    protected function throwIfBigIntGmpNeeded(bool $isBigInt): void
    {
        if ($isBigInt && !$this->isGmpAvailable) {
            throw new EncoderException(sprintf(
                'An integer higher than PHP_INT_MAX int (%s) was encountered and the GMP extension is not loaded.',
                PHP_INT_MAX,
            ));
        }
    }

    /**
     * @param int $length
     * @return float
     * @throws EncoderException
     */
    protected function decodeReal($length): float
    {
        if ($length === 0) {
            return 0;
        }

        $ident = ord($this->binary[$this->pos++]);
        if ($ident === 0x40) {
            return INF;
        }
        if ($ident === 0x41) {
            return -INF;
        }

        // @todo Real type encoding/decoding is rather complex. Need to implement this yet.
        throw new EncoderException('The real type encoding encountered is not yet implemented.');
    }

    /**
     * Encoding subsets may require specific ordering on set types. Allow this to be overridden.
     *
     * @throws EncoderException
     */
    protected function encodeSet(SetType $set): string
    {
        return $this->encodeConstructedType($set->getChildren());
    }

    /**
     * Encoding subsets may require specific ordering on set of types. Allow this to be overridden.
     *
     * @throws EncoderException
     */
    protected function encodeSetOf(SetOfType $set): string
    {
        return $this->encodeConstructedType($set->getChildren());
    }

    /**
     * @param array<int, AbstractType<mixed>> $types
     *
     * @throws EncoderException
     */
    protected function encodeConstructedType(array $types): string
    {
        $bytes = '';

        foreach ($types as $type) {
            $bytes .= $this->encode($type);
        }

        return $bytes;
    }

    /**
     * Decodes the children of a constructed type, each of which must fit within the parent's length.
     *
     * @return list<AbstractType<mixed>>
     *
     * @throws EncoderException
     */
    protected function decodeConstructedType(int $length): array
    {
        if (++$this->depth > $this->options->maxDepth) {
            throw new PduDepthException(sprintf(
                'The constructed type nesting depth exceeds the maximum allowed depth of %d.',
                $this->options->maxDepth,
            ));
        }

        $binary = (string) $this->binary;
        $tagMap = $this->tmpTagMap;
        $validate = $this->validatesDecodedTypes;
        # Counted in a local for speed and handed to each nested decode through the property.
        $budget = $this->elementBudget;
        $pos = $this->pos;
        $endAt = $pos + $length;
        $children = [];

        # The most common types are decoded inline, as a method call per element is measurably slower on lots of data.
        while ($pos < $endAt) {
            # Counted before the element is built, so a PDU of many small elements is refused before it fills memory.
            if (--$budget < 0) {
                throw new PduElementsException(sprintf(
                    'The PDU holds more than the maximum allowed %d elements.',
                    $this->options->maxElements,
                ));
            }
            $tag = ord($binary[$pos++]);
            $class = $tag & 0xc0;
            $isConstructed = ($tag & AbstractType::CONSTRUCTED_TYPE) !== 0;
            $tagNumber = $tag & 0x1f;

            if ($tagNumber === 0x1f) {
                $this->pos = $pos;
                # A tag running out within a parent that has fully arrived is malformed rather than partial.
                try {
                    $tagNumber = $this->decodeHighTagNumber($endAt);
                } catch (PartialPduException $e) {
                    throw new EncoderException(
                        'Not enough data to decode the tag number of the element.',
                        previous: $e,
                    );
                }
                $pos = $this->pos;
            }
            if ($pos >= $endAt) {
                throw new EncoderException('Not enough data to decode the length of the element.');
            }

            $length = ord($binary[$pos++]);
            if ($length > 127) {
                $count = $length & 0x7f;
                # Length octets running past a parent that has fully arrived are malformed rather than partial.
                try {
                    $length = $this->decodeLongDefiniteLength(
                        $binary,
                        $pos,
                        $endAt,
                        $count,
                    );
                } catch (PartialPduException $e) {
                    throw new EncoderException(
                        'Not enough data to decode the length of the element.',
                        previous: $e,
                    );
                }
                $pos += $count;
            }
            if ($length > $endAt - $pos) {
                throw new EncoderException(sprintf(
                    'The expected byte length was %s, but received %s.',
                    $length,
                    $endAt - $pos,
                ));
            }

            $tagType = ($class === AbstractType::TAG_CLASS_UNIVERSAL)
                ? $tagNumber
                : ($tagMap[$class][$tagNumber] ?? null);

            # Checked before the switch, as its loose comparison would match a null case to tag 0.
            if ($tagType === null) {
                $type = ($length < self::SHARED_PART_LENGTH || $length < (strlen($binary) >> 1))
                    ? new IncompleteType(
                        substr(
                            $binary,
                            $pos,
                            $length,
                        ),
                        $tagNumber,
                        $class,
                        $isConstructed,
                    )
                    : IncompleteType::within(
                        $binary,
                        $pos,
                        $length,
                        $tagNumber,
                        $class,
                        $isConstructed,
                    );
            } else {
                $this->pos = $pos;
                switch ($tagType) {
                    case AbstractType::TAG_TYPE_OCTET_STRING:
                        $type = OctetStringType::withTag(
                            $tagNumber,
                            $class,
                            $isConstructed,
                            substr($binary, $pos, $length),
                        );
                        break;
                    case AbstractType::TAG_TYPE_SEQUENCE:
                        if (!$isConstructed) {
                            throw new EncoderException('The encoded sequence type is malformed.');
                        }
                        $this->elementBudget = $budget;
                        $type = SequenceType::withTag(
                            $tagNumber,
                            $class,
                            $this->decodeConstructedType($length),
                        );
                        $budget = $this->elementBudget;
                        break;
                    case AbstractType::TAG_TYPE_SET:
                        if (!$isConstructed) {
                            throw new EncoderException('The encoded set type is malformed.');
                        }
                        $this->elementBudget = $budget;
                        $type = SetType::withTag(
                            $tagNumber,
                            $class,
                            $this->decodeConstructedType($length),
                        );
                        $budget = $this->elementBudget;
                        break;
                    case AbstractType::TAG_TYPE_INTEGER:
                        if ($isConstructed) {
                            throw new EncoderException('The encoded integer type is malformed.');
                        }
                        $type = IntegerType::withTag(
                            $tagNumber,
                            $class,
                            ($length > 0 && $length <= PHP_INT_SIZE)
                                ? $this->readNativeInteger(
                                    $binary,
                                    $pos,
                                    $length,
                                )
                                : $this->decodeInteger($length),
                        );
                        break;
                    case AbstractType::TAG_TYPE_ENUMERATED:
                        if ($isConstructed) {
                            throw new EncoderException('The encoded enumerated type is malformed.');
                        }
                        $type = EnumeratedType::withTag(
                            $tagNumber,
                            $class,
                            ($length > 0 && $length <= PHP_INT_SIZE)
                                ? $this->readNativeInteger(
                                    $binary,
                                    $pos,
                                    $length,
                                )
                                : $this->decodeInteger($length),
                        );
                        break;
                    case AbstractType::TAG_TYPE_BOOLEAN:
                        if ($length !== 1 || $isConstructed) {
                            throw new EncoderException('The encoded boolean type is malformed.');
                        }
                        $type = BooleanType::withTag(
                            $tagNumber,
                            $class,
                            $this->decodeBoolean(),
                        );
                        break;
                    case AbstractType::TAG_TYPE_NULL:
                        if ($length !== 0 || $isConstructed) {
                            throw new EncoderException('The encoded null type is malformed.');
                        }
                        $type = NullType::withTag(
                            $tagNumber,
                            $class,
                        );
                        break;
                    default:
                        $this->elementBudget = $budget;
                        $type = $this->decodeContent(
                            $tagType,
                            $tagNumber,
                            $class,
                            $isConstructed,
                            $length,
                        );
                        $budget = $this->elementBudget;
                }
            }
            if ($validate) {
                $this->validateDecodedType($type);
            }

            $children[] = $type;
            # The element's declared length is authoritative, regardless of how much a content decoder read.
            $pos += $length;
        }
        $this->elementBudget = $budget;
        $this->pos = $pos;
        --$this->depth;

        return $children;
    }

    /**
     * Validates a decoded type, for encoding rules with restrictions beyond BER.
     *
     * @param AbstractType<mixed> $type
     *
     * @throws EncoderException
     */
    protected function validateDecodedType(AbstractType $type): void {}

    /**
     * Regroups the 7 bits of each VLQ byte into octets for a single import. Shifting the number a byte at a time instead
     * takes quadratic time.
     *
     * @throws EncoderException
     */
    private function getBigVlqBytesToInt(int $startedAt): string
    {
        $binary = (string) $this->binary;
        $maxLen = $this->maxLen;

        for ($endAt = $startedAt; $endAt < $maxLen; $endAt++) {
            if ((ord($binary[$endAt]) & 0x80) === 0) {
                break;
            }
        }
        $this->pos = $endAt;
        if ($endAt === $maxLen) {
            throw new EncoderException('Expected an ending byte to decode a VLQ, but none was found.');
        }
        $this->pos++;

        # Zero bits are assumed in front of the first byte, so that the last one ends on an octet boundary.
        $bits = ($this->pos - $startedAt) % 8;
        $pending = 0;
        $octets = '';
        for ($i = $startedAt; $i < $this->pos; $i++) {
            $pending = ($pending << 7) | (ord($binary[$i]) & 0x7f);
            $bits += 7;
            if ($bits >= 8) {
                $bits -= 8;
                $octets .= chr($pending >> $bits);
                $pending &= (1 << $bits) - 1;
            }
        }

        return gmp_strval(gmp_import($octets));
    }

    /**
     * Regroups the octets of a single export into the 7 bits of each VLQ byte. Shifting the number a byte at a time
     * instead takes quadratic time.
     */
    private function bigIntToVlqBytes(string|int $int): string
    {
        $octets = gmp_export(gmp_init($int));
        $length = strlen($octets);

        # Zero bits are assumed in front of the first octet, so that the last one ends on a 7 bit boundary.
        $bits = (7 - ($length % 7)) % 7;
        $pending = 0;
        $bytes = '';
        for ($i = 0; $i < $length; $i++) {
            $pending = ($pending << 8) | ord($octets[$i]);
            $bits += 8;
            while ($bits >= 7) {
                $bits -= 7;
                $bytes .= chr(($pending >> $bits) | 0x80);
                $pending &= (1 << $bits) - 1;
            }
        }
        $bytes = ltrim($bytes, "\x80");
        # The last byte has the MSB clear.
        $last = strlen($bytes) - 1;
        $bytes[$last] = chr(ord($bytes[$last]) & 0x7f);

        return $bytes;
    }

    /**
     * A failed decode must not keep the caller's buffer.
     */
    private function releaseInput(): void
    {
        $this->tmpTagMap = [];
        $this->binary = null;
    }

    /**
     * Decodes a tag number in the high-tag-number form, held to its shortest encoding as X.690 8.1.2 requires.
     *
     * @throws PartialPduException when the octets end before the tag number does.
     * @throws PduTagNumberException when the tag number is larger than the maximum allowed.
     * @throws EncoderException when it is not in its shortest encoding, or passes PHP_INT_MAX without GMP.
     */
    private function decodeHighTagNumber(int $endAt): string|int
    {
        if ($this->pos < $endAt && ord((string) $this->binary[$this->pos]) === 0x80) {
            throw new EncoderException('The tag number cannot begin with a zero octet.');
        }

        $maxTagNumber = $this->options->maxTagNumber;
        $tagNumber = $maxTagNumber === 0 && $this->isGmpAvailable
            ? $this->decodeUnboundedTagNumber($endAt)
            : $this->decodeBoundedTagNumber(
                $endAt,
                $maxTagNumber === 0 ? PHP_INT_MAX : $maxTagNumber,
            );
        if (is_int($tagNumber) && $tagNumber < 31) {
            throw new EncoderException('A tag number below 31 must be encoded in a single octet.');
        }

        return $tagNumber;
    }

    /**
     * Builds the tag number an octet at a time, refusing it as soon as it can only end above the maximum.
     *
     * @throws PartialPduException
     * @throws PduTagNumberException
     * @throws EncoderException
     */
    private function decodeBoundedTagNumber(
        int $endAt,
        int $maxTagNumber,
    ): int {
        $binary = (string) $this->binary;
        $tagNumber = 0;

        for ($pos = $this->pos; $pos < $endAt; $pos++) {
            $octet = ord($binary[$pos]);
            # Shifting never passes PHP_INT_MAX for a number at most the maximum shifted down.
            $tagNumber = ($tagNumber << 7) | ($octet & 0x7f);
            $isLastOctet = ($octet & 0x80) === 0;
            # Any further octet multiplies it by at least 128.
            if ($tagNumber > ($isLastOctet ? $maxTagNumber : $maxTagNumber >> 7)) {
                $this->refuseTagNumber($maxTagNumber);
            }
            if ($isLastOctet) {
                $this->pos = $pos + 1;

                return $tagNumber;
            }
        }

        throw new PartialPduException(self::TAG_NUMBER_NOT_ENDED);
    }

    /**
     * Decodes a tag number of any size up to the max length, using GMP past PHP_INT_MAX.
     *
     * @throws PartialPduException
     * @throws PduLengthException when the tag alone is longer than the max length.
     * @throws EncoderException
     */
    private function decodeUnboundedTagNumber(int $endAt): string|int
    {
        $binary = (string) $this->binary;
        $maxLength = $this->options->maxLength;

        for ($pos = $this->pos; $pos < $endAt; $pos++) {
            if ($maxLength > 0 && $pos - $this->pos >= $maxLength) {
                throw new PduLengthException(sprintf(
                    'The PDU tag alone exceeds the maximum allowed length of %d.',
                    $maxLength,
                ));
            }
            if ((ord($binary[$pos]) & 0x80) === 0) {
                return $this->getVlqBytesToInt();
            }
        }

        throw new PartialPduException(self::TAG_NUMBER_NOT_ENDED);
    }

    /**
     * Refuses a tag number past the maximum, or past PHP_INT_MAX when there is no maximum and GMP is not loaded.
     *
     * @throws PduTagNumberException
     * @throws EncoderException
     */
    private function refuseTagNumber(int $maxTagNumber): never
    {
        if ($this->options->maxTagNumber === 0) {
            $this->throwIfBigIntGmpNeeded(true);
        }

        throw new PduTagNumberException(sprintf(
            'The tag number exceeds the maximum allowed tag number of %d.',
            $maxTagNumber,
        ));
    }

    /**
     * @throws EncoderException
     */
    private function doEncodeRelativeOid(string $value): string
    {
        $oids = explode('.', $value);

        $bytes = '';
        foreach ($oids as $oid) {
            $bytes .= $this->intToVlqBytes($oid);
        }

        return $bytes;
    }

    /**
     * @throws EncoderException
     */
    private function doEncodeOid(string $value): string
    {
        /** @var int[] $oids */
        $oids = explode('.', $value);
        $length = count($oids);
        if ($length < 2) {
            throw new EncoderException(sprintf(
                'To encode the OID it must have at least 2 components: %s',
                $value,
            ));
        }
        if ($oids[0] > 2) {
            throw new EncoderException(sprintf(
                'The value of the first OID component cannot be greater than 2. Received:  %s',
                $oids[0],
            ));
        }

        # The first and second components of the OID are represented using the formula: (X * 40) + Y
        $firstAndSecond = ($oids[0] * 40) + $oids[1];
        # The sum only becomes a float when it is past PHP_INT_MAX.
        if (is_float($firstAndSecond)) {
            $this->throwIfBigIntGmpNeeded(true);
            $firstAndSecond = gmp_strval(gmp_add((string) ($oids[0] * 40), $oids[1]));
        }
        $bytes = $this->intToVlqBytes($firstAndSecond);

        for ($i = 2; $i < $length; $i++) {
            $bytes .= $this->intToVlqBytes($oids[$i]);
        }

        return $bytes;
    }

    /**
     * @throws EncoderException
     */
    private function decodeRelativeOidValue(int $length): string
    {
        $oid = '';
        $endAt = $this->pos + $length;

        while ($this->pos < $endAt) {
            $oid .= ($oid === '' ? '' : '.') . $this->getVlqBytesToInt();
        }

        return $oid;
    }

    /**
     * Decodes an integer longer than a native int, which requires GMP when the value does not fit.
     *
     * @return string|int
     * @throws EncoderException
     */
    private function decodeLongInteger(int $length)
    {
        $bytes = substr($this->binary, $this->pos, $length);
        $this->pos += $length;

        $isNegative = (ord($bytes[0]) & 0x80);
        # Need to reverse Two's Complement. Invert the bits...
        if ($isNegative) {
            for ($i = 0; $i < $length; $i++) {
                $bytes[$i] = ~$bytes[$i];
            }
        }
        $significant = ltrim($bytes, "\x00");
        $isBigInt = strlen($significant) > PHP_INT_SIZE
            || (strlen($significant) === PHP_INT_SIZE && (ord($significant[0]) & 0x80));
        $this->throwIfBigIntGmpNeeded($isBigInt);
        $int = $isBigInt ? gmp_import($bytes) : hexdec(bin2hex($bytes));
        $bytes = null;

        # Complete Two's Complement by adding 1 and turning it negative...
        if ($isNegative) {
            $int = $isBigInt ? gmp_neg(gmp_add($int, '1')) : ($int + 1) * -1;
        }

        return $isBigInt ? gmp_strval($int) : $int;
    }
}
