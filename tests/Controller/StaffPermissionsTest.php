<?php

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\Restaurant;
use App\Entity\User;
use App\Tests\Support\AiPhotoTestFixtures;
use App\Tests\Support\FakeDishImageGenerator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * What staff (ROLE_STAFF, not the owner) may not do: delete a category
 * (one or all — its dishes go with it), all fixed-price menus or all tags,
 * and anything that uses the AI (menu import, AI photos). Refused by the
 * server (403) and the buttons not shown. Everything else stays theirs:
 * deleting a single dish, editing. The AI is always FakeDishImageGenerator.
 */
final class StaffPermissionsTest extends WebTestCase
{
    use AiPhotoTestFixtures;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->setUpAiPhoto();
    }

    protected function tearDown(): void
    {
        $this->tearDownAiPhoto();
        parent::tearDown();
    }

    private function staff(Restaurant $restaurant): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('staff-perm-test-' . uniqid() . '@example.test');
        $user->setPassword($hasher->hashPassword($user, 'irrelevant-password-1'));
        $user->setRoles([User::ROLE_STAFF]);
        $user->setRestaurant($restaurant);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function post(string $url, array $body = []): int
    {
        $this->client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));

        return $this->client->getResponse()->getStatusCode();
    }

    private function categoryExists(int $id): bool
    {
        return (bool) $this->em->getConnection()->fetchOne('SELECT 1 FROM category WHERE id = ?', [$id]);
    }

    private function fixedPriceMenu(Restaurant $restaurant): Category
    {
        $restaurant->setSetMenusEnabled(true);
        $menu = $this->category($restaurant);
        $menu->setMenuPrice(1500);
        $this->em->flush();

        return $menu;
    }

    // ── 10: deleting categories, menus, tags ─────────────────────────────────

    public function testStaffCannotDeleteACategory(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $category = $this->category($restaurant);
        $this->dish($category, 'Tortilla');
        $this->client->loginUser($this->staff($restaurant));

        self::assertSame(403, $this->post('/admin/categories/' . $category->getId() . '/delete'));
        self::assertTrue($this->categoryExists($category->getId()));
    }

    public function testStaffCannotDeleteAllCategoriesMenusOrTags(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $category = $this->category($restaurant);
        $menu = $this->fixedPriceMenu($restaurant);
        $this->client->loginUser($this->staff($restaurant));

        self::assertSame(403, $this->post('/admin/categories/delete-all'));
        self::assertSame(403, $this->post('/admin/menus/delete-all'));
        self::assertSame(403, $this->post('/admin/tags/delete-all'));
        self::assertTrue($this->categoryExists($category->getId()));
        self::assertTrue($this->categoryExists($menu->getId()));
    }

    public function testStaffCanStillDeleteASingleDish(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $category = $this->category($restaurant);
        $dish = $this->dish($category, 'Gazpacho');
        $dishId = $dish->getId();
        $this->client->loginUser($this->staff($restaurant));

        self::assertSame(200, $this->post('/admin/products/' . $dishId . '/delete'));
        self::assertFalse((bool) $this->em->getConnection()->fetchOne('SELECT 1 FROM product WHERE id = ?', [$dishId]));
    }

    public function testOwnerCanStillDeleteACategoryAndAllMenus(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $category = $this->category($restaurant);
        $other = $this->category($restaurant);
        $menu = $this->fixedPriceMenu($restaurant);
        [$categoryId, $otherId, $menuId] = [$category->getId(), $other->getId(), $menu->getId()];
        $this->client->loginUser($this->owner($restaurant));
        $this->em->clear();

        self::assertSame(200, $this->post('/admin/categories/' . $categoryId . '/delete'));
        self::assertSame(200, $this->post('/admin/menus/delete-all'));
        self::assertFalse($this->categoryExists($categoryId));
        self::assertFalse($this->categoryExists($menuId));
        self::assertTrue($this->categoryExists($otherId));
    }

    public function testStaffSeesNoDeleteButtonsForCategoriesOrMenus(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $this->dish($this->category($restaurant), 'Croquetas');
        $this->fixedPriceMenu($restaurant);
        $this->client->loginUser($this->staff($restaurant));
        $this->em->clear(); // the restaurant's categories re-read, with the ones just added

        $this->client->request('GET', '/admin/menu');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('onclick="deleteCategory(', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/menus');
        self::assertResponseIsSuccessful();
        $html = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('onclick="deleteMenu(', $html);
        self::assertStringNotContainsString('onclick="deleteAllMenus()"', $html);
    }

    public function testOwnerSeesTheDeleteButtons(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $this->dish($this->category($restaurant), 'Croquetas');
        $this->fixedPriceMenu($restaurant);
        $this->client->loginUser($this->owner($restaurant));
        $this->em->clear(); // the restaurant's categories re-read, with the ones just added

        $this->client->request('GET', '/admin/menu');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('onclick="deleteCategory(', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/menus');
        $html = $this->client->getResponse()->getContent();
        self::assertStringContainsString('onclick="deleteMenu(', $html);
        self::assertStringContainsString('onclick="deleteAllMenus()"', $html);
    }

    // ── 11: the AI is the owner's only ───────────────────────────────────────

    public function testStaffCannotUseTheMenuImport(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $batch = $this->importBatch($restaurant);
        $this->client->loginUser($this->staff($restaurant));

        $this->client->request('GET', '/admin/menu/import');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/menu/import/upload');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/menu/import/' . $batch->getId() . '/complete');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(403, $this->post('/admin/menu/import/' . $batch->getId() . '/language/translate'));
    }

    public function testStaffCannotUseAiPhotos(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $category = $this->category($restaurant);
        $batch = $this->importBatch($restaurant);
        $dish = $this->dish($category, 'Paella', batch: $batch);
        $this->client->loginUser($this->staff($restaurant));

        self::assertSame(403, $this->post('/admin/products/ai-photo/generate', ['name' => 'Paella']));
        self::assertSame(403, $this->post('/admin/products/' . $dish->getId() . '/ai-photo/enhance'));
        self::assertSame(403, $this->post('/admin/products/' . $dish->getId() . '/ai-photo/extend'));
        self::assertSame(403, $this->post('/admin/products/' . $dish->getId() . '/image/ai', ['token' => 'x']));
        self::assertSame(403, $this->post('/admin/menu/import/' . $batch->getId() . '/photos/step'));
        self::assertSame([], FakeDishImageGenerator::$prompts, 'nothing reached the AI');
        self::assertSame(0, $this->aiPhotoCount($restaurant));
    }

    public function testStaffSeesNoAiButtons(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $this->dish($this->category($restaurant), 'Paella');
        $this->client->loginUser($this->staff($restaurant));
        $this->em->clear(); // the restaurant's categories re-read, with the ones just added

        $crawler = $this->client->request('GET', '/admin/menu');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('onclick="UI.openAiImport()"', $this->client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('.ai-photo-btn'), 'no "Generar / Mejorar con IA" in the dish editor');
    }

    public function testOwnerSeesTheAiButtons(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $this->dish($this->category($restaurant), 'Paella');
        $this->client->loginUser($this->owner($restaurant));
        $this->em->clear(); // the restaurant's categories re-read, with the ones just added

        $crawler = $this->client->request('GET', '/admin/menu');
        self::assertStringContainsString('onclick="UI.openAiImport()"', $this->client->getResponse()->getContent());
        self::assertGreaterThan(0, $crawler->filter('.ai-photo-btn')->count());
    }

    public function testStaffEmptyCartaOffersOnlyACategory(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $this->client->loginUser($this->staff($restaurant));
        $this->em->clear(); // the restaurant's categories re-read, with the ones just added

        $this->client->request('GET', '/admin/menu');
        self::assertResponseIsSuccessful();
        $html = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('onclick="UI.openAiImport()"', $html);
        self::assertStringContainsString('Crea tu primera categoría (Entrantes, Pizzas, Postres…) y después añade tus platos.', $html);
        self::assertStringNotContainsString('con IA.', $html);
        self::assertStringContainsString('onclick="UI.openNewCategory()"', $html);
    }
}
