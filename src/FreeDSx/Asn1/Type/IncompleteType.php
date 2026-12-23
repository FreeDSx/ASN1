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
 * @author Chad Sikorra <Chad.Sikorra@gmail.com>
 */
class IncompleteType extends AbstractType
{
    /**
     * The buffer, offset, and length of a value that has not been copied out of its buffer.
     *
     * @var array{string, int, int}|null
     */
    private $within;

    /**
     * @param string $value
     * @param int $tagNumber
     * @param int $class
     * @param bool $isConstructed
     */
    public function __construct($value, $tagNumber = null, int $class = AbstractType::TAG_CLASS_UNIVERSAL, bool $isConstructed = false)
    {
        $this->tagNumber = $tagNumber;
        $this->taggingClass = $class;
        $this->isConstructed = $isConstructed;
        parent::__construct($value);
    }

    /**
     * An incomplete type that shares its value's buffer instead of copying it.
     *
     * @param string $buffer
     * @param int $offset
     * @param int $length
     * @param int|string|null $tagNumber
     * @param int $class
     * @param bool $isConstructed
     * @return self
     * @throws InvalidArgumentException when the part is outside the buffer.
     */
    public static function within(string $buffer, int $offset, int $length, $tagNumber = null, int $class = AbstractType::TAG_CLASS_UNIVERSAL, bool $isConstructed = false): self
    {
        if ($offset < 0 || $length < 0 || $offset + $length > strlen($buffer)) {
            throw new InvalidArgumentException('The part does not lie within the buffer.');
        }
        $type = new self('', $tagNumber, $class, $isConstructed);
        $type->within = [$buffer, $offset, $length];

        return $type;
    }

    /**
     * {@inheritdoc}
     */
    public function getValue()
    {
        # Copied once, which releases the shared buffer.
        if ($this->within !== null) {
            [$buffer, $offset, $length] = $this->within;
            $this->value = substr($buffer, $offset, $length);
            $this->within = null;
        }

        return $this->value;
    }

    /**
     * The value's length, without copying it.
     *
     * @return int
     */
    public function getLength(): int
    {
        return $this->within[2] ?? strlen($this->value);
    }

    /**
     * The buffer the value is read from.
     *
     * @internal
     * @return string
     */
    public function getBuffer(): string
    {
        return $this->within[0] ?? $this->value;
    }

    /**
     * Where the value starts in its buffer.
     *
     * @internal
     * @return int
     */
    public function getOffset(): int
    {
        return $this->within[1] ?? 0;
    }
}
