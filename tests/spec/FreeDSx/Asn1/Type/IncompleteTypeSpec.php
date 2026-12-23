<?php
/**
 * This file is part of the FreeDSx ASN1 package.
 *
 * (c) Chad Sikorra <Chad.Sikorra@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace spec\FreeDSx\Asn1\Type;

use FreeDSx\Asn1\Exception\InvalidArgumentException;
use FreeDSx\Asn1\Type\AbstractType;
use FreeDSx\Asn1\Type\IncompleteType;
use PhpSpec\ObjectBehavior;

class IncompleteTypeSpec extends ObjectBehavior
{
    public function let()
    {
        $this->beConstructedWith('foo');
    }

    public function it_is_initializable()
    {
        $this->shouldHaveType(IncompleteType::class);
    }

    public function it_should_have_no_tag_number_by_default()
    {
        $this->getTagNumber()->shouldBeEqualTo(null);
    }

    public function it_should_be_constructed_with_a_tag_number_class_and_whether_its_constructed()
    {
        $this->beConstructedWith('foo', 1, AbstractType::TAG_CLASS_APPLICATION, true);
        $this->getValue()->shouldBeEqualTo('foo');
        $this->getTagClass()->shouldBeEqualTo(AbstractType::TAG_CLASS_APPLICATION);
        $this->getTagNumber()->shouldBeEqualTo(1);
        $this->getIsConstructed()->shouldBeEqualTo(true);
    }

    public function it_should_get_the_length_of_the_value()
    {
        $this->getLength()->shouldBeEqualTo(3);
    }

    public function it_should_only_have_its_part_of_a_buffer_as_its_value()
    {
        $this->beConstructedThrough('within', ['xxfooyy', 2, 3, 1, AbstractType::TAG_CLASS_APPLICATION, true]);

        $this->getLength()->shouldBeEqualTo(3);
        $this->getValue()->shouldBeEqualTo('foo');
        $this->getTagNumber()->shouldBeEqualTo(1);
        $this->getTagClass()->shouldBeEqualTo(AbstractType::TAG_CLASS_APPLICATION);
        $this->getIsConstructed()->shouldBeEqualTo(true);
    }

    public function it_should_only_hold_its_own_value_after_it_is_read_from_a_buffer()
    {
        $this->beConstructedThrough('within', ['xxfooyy', 2, 3]);
        $this->getBuffer()->shouldBeEqualTo('xxfooyy');
        $this->getOffset()->shouldBeEqualTo(2);

        $this->getValue();

        $this->getBuffer()->shouldBeEqualTo('foo');
        $this->getOffset()->shouldBeEqualTo(0);
        $this->getLength()->shouldBeEqualTo(3);
    }

    public function it_should_not_allow_a_part_outside_of_the_buffer()
    {
        $this->shouldThrow(InvalidArgumentException::class)->during('within', ['xxfooyy', -1, 3]);
        $this->shouldThrow(InvalidArgumentException::class)->during('within', ['xxfooyy', 2, -1]);
        $this->shouldThrow(InvalidArgumentException::class)->during('within', ['xxfooyy', 5, 3]);
    }
}
