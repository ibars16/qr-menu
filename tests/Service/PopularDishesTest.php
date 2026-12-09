<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\ProductView;
use App\Entity\Restaurant;
use App\Service\PopularDishes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The public menu's "Popular" badge (PopularDishes): only dishes with
 * PopularDishes::MIN_VIEWS views or more in 30 days, most viewed first, at
 * most LIMIT — and kept in cache.app for an hour, so new views don't move
 * it until the entry expires. The entry is deleted before and after each
 * test (cache.app outlives a test run). Runs against qrmenu_test.
 */
final class PopularDishesTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Restaurant $restaurant;
    private Category $category;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->restaurant = new Restaurant();
        $this->restaurant->setName('Popular Dishes Test');
        $this->restaurant->setSlug('popular-dishes-test-' . uniqid());
        $this->restaurant->setPrimaryColor('#000000');
        $this->restaurant->setCurrency('EUR');
        $this->restaurant->setDefaultLanguage('es');
        $this->em->persist($this->restaurant);

        $this->category = new Category();
        $this->category->setRestaurant($this->restaurant);
        $this->em->persist($this->category);
        $this->em->flush();

        $this->forgetCachedIds();
    }

    protected function tearDown(): void
    {
        $this->forgetCachedIds();

        // product_view.product_id is ON DELETE CASCADE: the views go with the dishes.
        foreach ($this->em->getRepository(Product::class)->findBy(['category' => $this->category]) as $product) {
            $this->em->remove($product);
        }
        $this->em->remove($this->category);
        $this->em->remove($this->restaurant);
        $this->em->flush();

        parent::tearDown();
    }

    public function testOnlyDishesWithEnoughViewsMostViewedFirst(): void
    {
        $busy = $this->dishWithViews(PopularDishes::MIN_VIEWS + 5);
        $justEnough = $this->dishWithViews(PopularDishes::MIN_VIEWS);
        $this->dishWithViews(PopularDishes::MIN_VIEWS - 1);

        self::assertSame([$busy->getId(), $justEnough->getId()], $this->service()->ids($this->restaurant));
    }

    public function testViewsOlderThan30DaysDontCount(): void
    {
        $this->dishWithViews(PopularDishes::MIN_VIEWS, new \DateTimeImmutable('-31 days'));

        self::assertSame([], $this->service()->ids($this->restaurant));
    }

    public function testTheResultIsKeptUntilTheCacheEntryGoes(): void
    {
        $first = $this->dishWithViews(PopularDishes::MIN_VIEWS);
        self::assertSame([$first->getId()], $this->service()->ids($this->restaurant));

        $second = $this->dishWithViews(PopularDishes::MIN_VIEWS + 1);
        self::assertSame([$first->getId()], $this->service()->ids($this->restaurant), 'new views wait for the hourly refresh');

        $this->forgetCachedIds();
        self::assertSame([$second->getId(), $first->getId()], $this->service()->ids($this->restaurant));
    }

    private function service(): PopularDishes
    {
        return self::getContainer()->get(PopularDishes::class);
    }

    private function forgetCachedIds(): void
    {
        self::getContainer()->get('cache.app')->delete(PopularDishes::cacheKey((int) $this->restaurant->getId()));
    }

    private function dishWithViews(int $views, ?\DateTimeImmutable $at = null): Product
    {
        $product = new Product();
        $product->setCategory($this->category);
        $product->setBasePrice(1000);
        $this->em->persist($product);

        for ($i = 0; $i < $views; ++$i) {
            $view = new ProductView($this->restaurant, $product);
            if ($at !== null) {
                (new \ReflectionProperty(ProductView::class, 'createdAt'))->setValue($view, $at);
            }
            $this->em->persist($view);
        }
        $this->em->flush();

        return $product;
    }
}
