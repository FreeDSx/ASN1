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
use FreeDSx\Asn1\Type\AbstractStringType;
use FreeDSx\Asn1\Type\AbstractTimeType;
use FreeDSx\Asn1\Type\AbstractType;
use FreeDSx\Asn1\Type\BitStringType;
use FreeDSx\Asn1\Type\OctetStringType;
use FreeDSx\Asn1\Type\SetTrait;
use FreeDSx\Asn1\Type\SetType;

/**
 * Distinguished Encoding Rules (DER) encoder.
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class DerEncoder extends BerEncoder
{
    use CerDerTrait;
    use SetTrait;

    protected bool $validatesDecodedTypes = true;

    public function __construct(EncoderOptions $options = new EncoderOptions())
    {
        # DER requires zero padding for bit strings, but the caller's decode limits are kept.
        parent::__construct($options->withBitstringPadding('0'));
    }

    /**
     * @param AbstractType<mixed> $type
     */
    public function encode(AbstractType $type): string
    {
        $this->validate($type);

        return parent::encode($type);
    }

    /**
     * {@inheritdoc}
     *
     * @param AbstractType<mixed> $type
     */
    protected function validateDecodedType(AbstractType $type): void
    {
        parent::validateDecodedType($type);
        $this->validate($type);
    }

    /**
     * {@inheritdoc}
     *
     * @return AbstractType<mixed>
     */
    protected function decodeContent(
        int|string $tagType,
        int|string|null $tagNumber,
        int $class,
        bool $isConstructed,
        int $length,
    ): AbstractType {
        # Refused up front, as the segments of a constructed bit string do not begin with an unused bits octet.
        if ($isConstructed && $tagType === AbstractType::TAG_TYPE_BIT_STRING) {
            throw new EncoderException('The bit string must be primitive. It cannot be constructed.');
        }

        return parent::decodeContent(
            $tagType,
            $tagNumber,
            $class,
            $isConstructed,
            $length,
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function decodeLongDefiniteLength(
        string $bytes,
        int $pos,
        int $end,
        int $count,
    ): int {
        $length = parent::decodeLongDefiniteLength(
            $bytes,
            $pos,
            $end,
            $count,
        );

        # The short form reaches 127, and the long form must not begin with a zero octet (X.690 10.1).
        if ($length < 128 || $bytes[$pos] === "\x00") {
            throw new EncoderException('DER must be encoded using the shortest possible length form, but it is not.');
        }

        return $length;
    }

    /**
     * {@inheritdoc}
     *
     * @throws EncoderException
     */
    protected function encodeSet(SetType $set): string
    {
        return $this->encodeConstructedType($this->canonicalize($set->getChildren()));
    }

    /**
     * @param AbstractType<mixed> $type
     *
     * @throws EncoderException
     */
    protected function validate(AbstractType $type): void
    {
        if ($type instanceof OctetStringType && $type->getIsConstructed()) {
            throw new EncoderException('The octet string must be primitive. It cannot be constructed.');
        }
        if ($type instanceof BitStringType && $type->getIsConstructed()) {
            throw new EncoderException('The bit string must be primitive. It cannot be constructed.');
        }
        if ($type instanceof AbstractStringType && $type->isCharacterRestricted() && $type->getIsConstructed()) {
            throw new EncoderException('Character restricted string types must be primitive.');
        }
        if ($type instanceof AbstractTimeType) {
            $this->validateTimeType($type);
        }
    }
}
