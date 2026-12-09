<?php

namespace App\Tests\Service;

use App\Service\CustomerNeeds;
use App\Service\NeedsClearing;
use PHPUnit\Framework\TestCase;

/**
 * CustomerNeeds: merge() only ever adds; without() is the one way a
 * restriction goes (the customer clearly said they can have it after all,
 * NeedsClearing).
 */
final class CustomerNeedsTest extends TestCase
{
    public function testMergeNeverRemovesAnything(): void
    {
        $needs = (new CustomerNeeds(['gluten'], ['vegan'], true, true))->merge(new CustomerNeeds());

        self::assertEquals(new CustomerNeeds(['gluten'], ['vegan'], true, true), $needs);
    }

    public function testWithoutRemovesOnlyThoseAllergens(): void
    {
        $needs = (new CustomerNeeds(['gluten', 'milk'], [], true))->without(new NeedsClearing(['gluten']));

        self::assertEquals(new CustomerNeeds(['milk'], [], true), $needs, 'milk stays, and so does the allergy');
    }

    public function testTheAllergyGoesOnlyWhenNothingIsLeftToAvoid(): void
    {
        self::assertEquals(new CustomerNeeds(), (new CustomerNeeds(['gluten'], [], true))->without(new NeedsClearing(['gluten'])));
        self::assertEquals(
            new CustomerNeeds([], [], true, true),
            (new CustomerNeeds(['gluten'], [], true, true))->without(new NeedsClearing(['gluten'])),
            'still something the codes can\'t express: the allergy stays'
        );
    }

    public function testNoAllergiesAtAllClearsEveryAllergenAndOtherButKeepsTheDiets(): void
    {
        $needs = (new CustomerNeeds(['gluten', 'nuts'], ['vegan'], true, true))->without(new NeedsClearing([], true));

        self::assertEquals(new CustomerNeeds([], ['vegan']), $needs);
    }

    public function testAnAllergenNotAvoidedChangesNothing(): void
    {
        $needs = new CustomerNeeds(['milk'], [], true);

        self::assertEquals($needs, $needs->without(new NeedsClearing(['gluten'])));
    }

    public function testNothingToClearGivesTheSameNeeds(): void
    {
        $needs = new CustomerNeeds(['gluten'], ['halal'], true);

        self::assertSame($needs, $needs->without(NeedsClearing::none()));
    }
}
