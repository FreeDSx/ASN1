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

use FreeDSx\Asn1\Exception\EncoderException;
use FreeDSx\Asn1\Type\AbstractTimeType;
use FreeDSx\Asn1\Type\SetOfType;

use function count;
use function end;
use function ord;
use function preg_match;
use function reset;
use function str_pad;
use function strcmp;
use function strlen;
use function substr;
use function usort;

/**
 * Common restrictions on CER and DER encoding.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
trait CerDerTrait
{
    /**
     * @throws EncoderException
     */
    protected function binaryToBitString(int $length, int $unused): string
    {
        if ($unused && $length && ord($this->binary[$this->pos + ($length - 1)]) !== 0 && ((8 - $length) << ord($this->binary[$this->pos + ($length - 1)])) !== 0) {
            throw new EncoderException(sprintf(
                'The last %s unused bits of the bit string must be 0, but they are not.',
                $unused,
            ));
        }

        return parent::binaryToBitString($length, $unused);
    }

    /**
     * @throws EncoderException
     */
    protected function decodeBoolean(): bool
    {
        if (!($this->binary[$this->pos] === self::BOOL_FALSE || $this->binary[$this->pos] === self::BOOL_TRUE)) {
            throw new EncoderException(sprintf('The encoded boolean must be 0 or 255, received "%s".', ord($this->binary[$this->pos])));
        }

        return parent::decodeBoolean();
    }

    /**
     * {@inheritdoc}
     *
     * @throws EncoderException
     */
    protected function decodeInteger($length)
    {
        # A native int is checked when it is read, as the children of a constructed type are read directly.
        if ($length > PHP_INT_SIZE) {
            $this->validateShortestInteger((string) $this->binary, $this->pos, $length);
        }

        return parent::decodeInteger($length);
    }

    /**
     * {@inheritdoc}
     *
     * @throws EncoderException
     */
    protected function readNativeInteger(
        string $bytes,
        int $pos,
        int $length,
    ): int {
        $this->validateShortestInteger($bytes, $pos, $length);

        return parent::readNativeInteger($bytes, $pos, $length);
    }

    /**
     * {@inheritdoc}
     *
     * @throws EncoderException
     */
    protected function decodeOid($length): string
    {
        $this->validateShortestSubIdentifiers($length);

        return parent::decodeOid($length);
    }

    /**
     * {@inheritdoc}
     *
     * @throws EncoderException
     */
    protected function decodeRelativeOid($length): string
    {
        $this->validateShortestSubIdentifiers($length);

        return parent::decodeRelativeOid($length);
    }

    /**
     * {@inheritdoc}
     * @throws EncoderException
     */
    protected function encodeTime(
        AbstractTimeType $type,
        string $format,
    ): string {
        $this->validateTimeType($type);

        return parent::encodeTime($type, $format);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, string> $matches
     * @param array<string, int> $matchMap
     *
     * @throws EncoderException
     */
    protected function validateDateFormat(
        array $matches,
        array $matchMap,
    ): void {
        if (isset($matchMap['fractions']) && isset($matches[$matchMap['fractions']]) && $matches[$matchMap['fractions']] !== '') {
            if ($matches[$matchMap['fractions']][-1] === '0') {
                throw new EncoderException('Trailing zeros must be omitted from Generalized Time types, but it is not.');
            }
        }
    }

    /**
     * @throws EncoderException
     */
    protected function validateTimeType(AbstractTimeType $type): void
    {
        if ($type->getTimeZoneFormat() !== AbstractTimeType::TZ_UTC) {
            throw new EncoderException(sprintf(
                'Time must end in a Z, but it does not. It is set to "%s".',
                $type->getTimeZoneFormat(),
            ));
        }
        $dtFormat = $type->getDateTimeFormat();
        if (!($dtFormat === AbstractTimeType::FORMAT_SECONDS || $dtFormat === AbstractTimeType::FORMAT_FRACTIONS)) {
            throw new EncoderException(sprintf(
                'Time must be specified to the seconds, but it is specified to "%s".',
                $dtFormat,
            ));
        }
    }

    /**
     * X.690 Section 11.6
     *
     * The encodings of the component values of a set-of value shall appear in ascending order, the encodings being
     * compared as octet strings with the shorter components being padded at their trailing end with 0-octets.
     *
     *   NOTE – The padding octets are for comparison purposes only and do not appear in the encodings.
     *
     * ---------
     *
     * It's very hard to find examples, but it's not clear to me from the wording if I have this correct. The example I
     * did find in "ASN.1 Complete" (John Larmouth) contains seemingly several encoding errors:
     *
     *    - Length is not encoded correctly for the SET OF element.
     *    - The integer 10 is encoded incorrectly.
     *    - The sort is in descending order of the encoded value (in opposition to X.690 11.6), though in ascending
     *      order of the literal integer values.
     *
     * So I'm hesitant to trust that. Perhaps there's an example elsewhere to be used? Tests around this are hard to
     * come by in ASN.1 libraries for some reason.
     *
     * @todo Is this assumed ordering correct? Confirmation needed. This could probably be simplified too.
     */
    protected function encodeSetOf(SetOfType $setOf): string
    {
        if (count($setOf->getChildren()) === 0) {
            return '';
        }
        /** @var list<array{original: string, length: int}> $children */
        $children = [];

        # Encode each child and record the length, we need it later
        foreach ($setOf as $type) {
            $child = ['original' => $this->encode($type)];
            $child['length'] = strlen($child['original']);
            $children[] = $child;
        }

        # Sort the encoded types by length first to determine the padding needed.
        usort($children, function ($a, $b) {
            return $a['length'] < $b['length'] ? -1 : 1;
        });

        # Get the last child (ie. the longest), and put the array back to normal.
        /** @var array{original: string, length: int} $child */
        $child = end($children);
        $padding = $child['length'];
        reset($children);

        # Sort by padding the items and comparing them.
        usort($children, function ($a, $b) use ($padding) {
            return strcmp(
                str_pad($a['original'], $padding, "\x00"),
                str_pad($b['original'], $padding, "\x00"),
            );
        });

        # Reconstruct the byte string from the order obtained.
        $bytes = '';
        foreach ($children as $child) {
            $bytes .= $child['original'];
        }

        return $bytes;
    }

    /**
     * X.690 Section 8.3.2. The first nine bits of an integer cannot all be the same.
     *
     * @throws EncoderException
     */
    private function validateShortestInteger(
        string $bytes,
        int $pos,
        int $length,
    ): void {
        if ($length < 2) {
            return;
        }
        $first = ord($bytes[$pos]);
        $isNextNegative = ord($bytes[$pos + 1]) > 127;

        if (($first === 0x00 && !$isNextNegative) || ($first === 0xff && $isNextNegative)) {
            throw new EncoderException('The integer must be encoded in the fewest possible octets, but it is not.');
        }
    }

    /**
     * X.690 Sections 8.19.2 and 8.20.2. The first octet of a subidentifier cannot be 0x80, which only adds padding.
     *
     * @throws EncoderException
     */
    private function validateShortestSubIdentifiers(int $length): void
    {
        $bytes = substr((string) $this->binary, $this->pos, $length);

        if (preg_match('/(?:^|[\x00-\x7f])\x80/D', $bytes) === 1) {
            throw new EncoderException('An OID subidentifier must be encoded in the fewest possible octets, but it is not.');
        }
    }
}
