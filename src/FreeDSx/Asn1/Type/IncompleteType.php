<?php

/**
 * This file is part of the FreeDSx ASN1 package.
 *
 * (c) Chad Sikorra <Chad.Sikorra@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FreeDSx\Asn1\Type;

use FreeDSx\Asn1\Exception\InvalidArgumentException;

use function strlen;
use function substr;

/**
 * Represents an incomplete ASN1 type where there was not enough information available to decode it. The value contains
 * the complete binary value.
 *
 * @extends AbstractType<string>
 *
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class IncompleteType extends AbstractType
{
    /**
     * One property, since each added property slows every decode.
     *
     * @var array{string, int, int}|null
     */
    private ?array $within = null;

    public function __construct(
        string $value,
        int|string|null $tagNumber = null,
        int $class = AbstractType::TAG_CLASS_UNIVERSAL,
        bool $isConstructed = false,
    ) {
        $this->tagNumber = $tagNumber;
        $this->taggingClass = $class;
        $this->isConstructed = $isConstructed;
        $this->value = $value;
    }

    /**
     * An incomplete type that shares its value's buffer instead of copying it.
     *
     * @throws InvalidArgumentException when the part is outside the buffer.
     */
    public static function within(
        string $buffer,
        int $offset,
        int $length,
        int|string|null $tagNumber = null,
        int $class = AbstractType::TAG_CLASS_UNIVERSAL,
        bool $isConstructed = false,
    ): self {
        if ($offset < 0 || $length < 0 || $offset + $length > strlen($buffer)) {
            throw new InvalidArgumentException('The part does not lie within the buffer.');
        }
        $type = new self(
            '',
            $tagNumber,
            $class,
            $isConstructed,
        );
        $type->within = [
            $buffer,
            $offset,
            $length,
        ];

        return $type;
    }

    public function getValue(): string
    {
        // Copied once, which releases the shared buffer.
        if ($this->within !== null) {
            $this->value = $this->ownBytes();
            $this->within = null;
        }

        return $this->value;
    }

    /**
     * The value's length, without copying it.
     */
    public function getLength(): int
    {
        return $this->within[2] ?? strlen($this->value);
    }

    /**
     * The buffer the value is read from.
     *
     * @internal
     */
    public function getBuffer(): string
    {
        return $this->within[0] ?? $this->value;
    }

    /**
     * Where the value starts in its buffer.
     *
     * @internal
     */
    public function getOffset(): int
    {
        return $this->within[1] ?? 0;
    }

    private function ownBytes(): string
    {
        return $this->within === null
            ? $this->value
            : substr(
                $this->within[0],
                $this->within[1],
                $this->within[2],
            );
    }
}
