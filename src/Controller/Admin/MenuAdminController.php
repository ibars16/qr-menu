<?php

namespace App\Controller\Admin;

use App\Entity\Allergen;
use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\GlobalIngredient;
use App\Entity\Ingredient;
use App\Entity\IngredientAllergen;
use App\Entity\IngredientTranslation;
use App\Entity\MenuSection;
use App\Entity\Product;
use App\Entity\ProductAllergenOverride;
use App\Entity\ProductGlobalIngredient;
use App\Entity\ProductIngredient;
use App\Entity\ProductPriceVariant;
use App\Entity\ProductTranslation;
use App\Enum\AllergenPresence;
use App\Repository\AllergenRepository;
use App\Service\AllergenBackfill\AllergenReviewQueue;
use App\Service\AllergenBackfill\IngredientAllergenBackfill;
use App\Service\CartaReorder;
use App\Service\MenuGraphLoader;
use App\Service\CategoryTranslationService;
use App\Service\DishPhoto\AiPhotoBatch;
use App\Service\OwnerTextTranslationPruner;
use App\Service\MenuImportLanguageNotice;
use App\Service\MenuImportReview;
use App\Service\MenuPreferencesResolver;
use App\Service\ProductAllergenResolver;
use App\Service\ProductEffectiveTags;
use App\Service\ProductTranslationService;
use App\Service\Upload\ClipTranscoder;
use App\Service\Upload\PhotoShrinker;
use App\Service\Upload\ProductImageReplacer;
use App\Service\Upload\UploadProfile;
use App\Service\Upload\UploadValidationError;
use App\Service\Upload\UploadValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin', name: 'admin_')]
#[IsGranted('ROLE_STAFF')]
class MenuAdminController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AllergenRepository $allergenRepository,
        private readonly ProductAllergenResolver $allergenResolver,
        private readonly ProductTranslationService $productTranslationService,
        private readonly CategoryTranslationService $categoryTranslationService,
        private readonly OwnerTextTranslationPruner $ownerTextPruner,
        private readonly UploadValidator $uploadValidator,
        private readonly ClipTranscoder $clipTranscoder,
        private readonly ProductImageReplacer $imageReplacer,
        private readonly string $kernelEnvironment,
    ) {
    }

    private function restaurant(): \App\Entity\Restaurant
    {
        $restaurant = $this->getUser()->getRestaurant();
        if (!$restaurant) {
            throw $this->createAccessDeniedException('No restaurant linked to this user.');
        }
        return $restaurant;
    }

    private function assertOwner(\App\Entity\Restaurant $restaurant): void
    {
        if ($restaurant !== $this->restaurant()) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * Tom Select item values are prefixed so the two independent ingredient
     * sources (and brand-new, not-yet-persisted ingredients) never collide:
     * "r:<id>" a restaurant-private Ingredient, "g:<id>" a GlobalIngredient,
     * "new:<name>" typed by the admin and not yet matched to either.
     *
     * @return array{type: 'restaurant'|'global'|'new'|'unknown', id: ?int, name: ?string}
     */
    private function parseIngredientValue(string $value): array
    {
        if (str_starts_with($value, 'r:')) {
            return ['type' => 'restaurant', 'id' => (int) substr($value, 2), 'name' => null];
        }
        if (str_starts_with($value, 'g:')) {
            return ['type' => 'global', 'id' => (int) substr($value, 2), 'name' => null];
        }
        if (str_starts_with($value, 'new:')) {
            return ['type' => 'new', 'id' => null, 'name' => substr($value, 4)];
        }

        return ['type' => 'unknown', 'id' => null, 'name' => null];
    }

    private function attachIngredient(EntityManagerInterface $em, Product $product, Ingredient $ingredient, int $position): void
    {
        $link = new ProductIngredient();
        $link->setIngredient($ingredient);
        $link->setPosition($position);
        $product->addIngredientLink($link);
        $em->persist($link);
    }

    private function attachGlobalIngredient(EntityManagerInterface $em, Product $product, GlobalIngredient $globalIngredient, int $position): void
    {
        $link = new ProductGlobalIngredient();
        $link->setGlobalIngredient($globalIngredient);
        $link->setPosition($position);
        $product->addGlobalIngredientLink($link);
        $em->persist($link);
    }

    /**
     * Same locale-fallback chain used everywhere else in this controller for
     * reference data: requested locale → restaurant's content language →
     * English (the one language the taxonomy always has) → raw code.
     */
    private function serializeAllergen(Allergen $allergen, string $locale, string $contentLocale): array
    {
        $t = $allergen->getTranslation($locale)
            ?? $allergen->getTranslation($contentLocale)
            ?? $allergen->getTranslation('en');

        return [
            'id'    => $allergen->getId(),
            'code'  => $allergen->getCode(),
            'icon'  => $allergen->getIcon(),
            'color' => $allergen->getColor(),
            'name'  => $t?->getName() ?? $allergen->getCode(),
        ];
    }

    // ── Main view ────────────────────────────────────────────────────────────

    #[Route('/menu', name: 'menu')]
    public function menu(MenuImportLanguageNotice $importLanguageNotice, AiPhotoBatch $aiPhotoBatch, MenuGraphLoader $menuGraphLoader): Response
    {
        $restaurant = $this->restaurant();
        // Every category with every dish and both their names in a fixed
        // number of queries, before the list walks them (MenuGraphLoader).
        $menuGraphLoader->loadCarta($restaurant);
        $languages  = require $this->getParameter('kernel.project_dir') . '/config/languages.php';

        // Fixed-price menus (Category::$menuPrice !== null) live entirely on
        // the separate Menús screen now — see Admin\MenusController. Carta
        // only ever shows/manages normal categories and their dishes.
        $categories = array_values(array_filter(
            $restaurant->getCategories()->toArray(),
            static fn(Category $c) => !$c->isFixedPriceMenu()
        ));
        // Same position (a new one gets count() after a delete): oldest first.
        usort($categories, fn($a, $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);

        $totalProducts = array_sum(array_map(fn(Category $c) => $c->getProducts()->count(), $categories));

        // Carta-wide (this screen's own categories only, same scope as
        // $totalProducts above — fixed-price Menús live on a separate
        // screen/entity collection, see Admin\MenusController). Scoped to
        // the active restaurant by construction: $categories already comes
        // from $restaurant->getCategories(), never from a separate query,
        // so there is no WHERE clause here that could leak another tenant's
        // dishes into the count.
        $missingPhotoCount = array_sum(array_map(
            static fn(Category $c) => count(array_filter(
                $c->getProducts()->toArray(),
                static fn(Product $p) => !$p->getImage()
            )),
            $categories
        ));

        // Same scope and same shape as $missingPhotoCount. "Active but not on
        // the public menu" is exactly the per-row notice's own condition
        // (admin/_product_menu_notice.html.twig) — one Product::menuHiddenReason()
        // decides both, so the banner's N always equals the rows carrying a notice.
        $notOnMenuCount = array_sum(array_map(
            static fn(Category $c) => count(array_filter(
                $c->getProducts()->toArray(),
                static fn(Product $p) => $p->isActive() && $p->menuHiddenReason() !== null
            )),
            $categories
        ));

        return $this->render('admin/menu.html.twig', [
            'restaurant'         => $restaurant,
            'categories'         => $categories,
            'languages'          => $languages,
            'locale'             => $restaurant->getDefaultLanguage(),
            'allergens'          => $this->allergenRepository->findAllOrdered(),
            'totalProducts'      => $totalProducts,
            'missingPhotoCount'  => $missingPhotoCount,
            'notOnMenuCount'     => $notOnMenuCount,
            // "Esta carta parece estar en {idioma}…": one per import (MenuImportLanguageNotice).
            // Both start the AI ("Traducir al…", photos): owner-only, so not shown to staff.
            'importLanguageNotices' => !$this->isGranted('ROLE_OWNER') ? [] : array_map(static fn (array $n) => [
                'batch'     => $n['batch'],
                'remaining' => $n['remaining'],
                'productIds' => $n['productIds'],
                'language'  => LanguageChangeController::languageName($n['batch']->getDetectedLanguage(), $restaurant->getAdminLocale()),
                'main'      => LanguageChangeController::languageName($restaurant->getDefaultLanguage(), $restaurant->getAdminLocale()),
            ], $importLanguageNotice->noticesFor($restaurant)),
            // "Fotos con IA a medias": imports whose AI photos were started and left.
            'aiPhotoNotices' => $this->isGranted('ROLE_OWNER') ? $aiPhotoBatch->noticesFor($restaurant) : [],
        ]);
    }

    // ── Categories ───────────────────────────────────────────────────────────

    #[Route('/categories/create', name: 'category_create', methods: ['POST'])]
    public function createCategory(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $restaurant = $this->restaurant();
        $data       = json_decode($request->getContent(), true);
        $name       = trim($data['name'] ?? '');

        if (!$name) {
            return $this->json(['error' => $this->translator->trans('error.category_name_required', domain: 'admin_menu')], 400);
        }

        $category = new Category();
        $category->setRestaurant($restaurant);
        $category->setPosition($restaurant->getCategories()->count());
        $category->setActive(true);

        $translation = new CategoryTranslation();
        $translation->setCategory($category);
        $translation->setLocale($restaurant->getDefaultLanguage());
        $translation->setName($name);

        $em->persist($category);
        $em->persist($translation);
        $restaurant->bumpMenuContentVersion();
        $em->flush();

        return $this->json(['id' => $category->getId(), 'name' => $name]);
    }

    #[Route('/categories/{id}/edit', name: 'category_edit', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function editCategory(Category $category, Request $request, EntityManagerInterface $em, MenuImportReview $importReview): JsonResponse
    {
        $this->assertOwner($category->getRestaurant());

        $data = json_decode($request->getContent(), true);
        $name = trim($data['name'] ?? '');

        if (!$name) {
            return $this->json(['error' => $this->translator->trans('error.category_name_required', domain: 'admin_menu')], 400);
        }

        $locale      = $category->getRestaurant()->getDefaultLanguage();
        $translation = $category->getTranslation($locale);
        $nameChanged = !$translation || $translation->getName() !== $name;

        if (!$translation) {
            $translation = new CategoryTranslation();
            $translation->setCategory($category);
            $translation->setLocale($locale);
            $em->persist($translation);
        }

        // Only a real rename makes the name the owner's and redoes its AI
        // translations; saving the same name (only the type changed, say)
        // leaves it as it was — an AI name stays 'ai' — like a dish's text.
        if ($nameChanged) {
            $translation->setName($name);
            $translation->setSource(CategoryTranslation::SOURCE_HUMAN);
            $this->categoryTranslationService->invalidateStale($category, $locale);
        }

        $importReview->confirm($category);
        $category->getRestaurant()->bumpMenuContentVersion();
        $em->flush();
        $importReview->closeFinished($category->getRestaurant());

        return $this->json(['id' => $category->getId(), 'name' => $name]);
    }

    #[Route('/categories/{id}/toggle', name: 'category_toggle', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function toggleCategory(Category $category, EntityManagerInterface $em, MenuImportReview $importReview): JsonResponse
    {
        $this->assertOwner($category->getRestaurant());
        $category->setActive(!$category->isActive());
        if ($category->isActive()) {
            $importReview->confirm($category);
        }
        $category->getRestaurant()->bumpMenuContentVersion();
        $em->flush();
        $importReview->closeFinished($category->getRestaurant());
        return $this->json(['active' => $category->isActive()]);
    }

    #[IsGranted('ROLE_OWNER')]
    #[Route('/categories/{id}/delete', name: 'category_delete', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function deleteCategory(Category $category, EntityManagerInterface $em, MenuImportReview $importReview): JsonResponse
    {
        $this->assertOwner($category->getRestaurant());
        $restaurant = $category->getRestaurant();
        $restaurant->bumpMenuContentVersion();
        $em->remove($category);
        $em->flush();
        $this->ownerTextPruner->prune($restaurant);
        $importReview->closeFinished($restaurant);
        return $this->json(['ok' => true]);
    }

    // ── Products ─────────────────────────────────────────────────────────────

    #[Route('/products/{id}', name: 'product_get', requirements: ['id' => '\d{1,9}'], methods: ['GET'])]
    public function getProduct(Product $product, Request $request): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());

        $translations = [];
        foreach ($product->getTranslations() as $t) {
            $translations[$t->getLocale()] = [
                'name'        => $t->getName(),
                'description' => $t->getDescription(),
                'source'      => $t->getSource(),
            ];
        }

        $tags = [];
        foreach ($product->getTags() as $tag) {
            $tags[] = $tag->getId();
        }

        // Show already-attached ingredients (from both the restaurant's own
        // list and the Global Ingredient Library) in the current Admin Panel
        // language, same as the autocomplete — falling back the same way the
        // public menu does (Product::ingredientDisplayTranslation(): the
        // restaurant's own content language, then English, then any name it
        // has), then the raw code.
        //
        // Merged by position rather than two source-grouped loops: the two
        // sources are stored as separate join entities (see
        // Product::$ingredientLinks / $globalIngredientLinks), but a single
        // dish's ingredients can legitimately span both, and the printed
        // menu order must be respected across the combined list, not just
        // within each source — this is exactly the bug that was traced and
        // fixed (see ProductIngredient's class docblock).
        $adminLocale   = $request->getLocale();
        $contentLocale = $product->getCategory()->getRestaurant()->getDefaultLanguage();

        $ingredientEntries = [];
        foreach ($product->getIngredientLinks() as $link) {
            $ing = $link->getIngredient();
            $t = Product::ingredientDisplayTranslation($ing, $adminLocale, $contentLocale);

            // Its own allergen tags too — lets the product panel offer an
            // inline editor for this private ingredient without a second
            // request (see the ingredients/allergens endpoints for when one
            // gets added to the selection afterwards instead).
            $ingAllergens = [];
            foreach ($ing->getAllergenLinks() as $al) {
                $ingAllergens[] = ['allergenId' => $al->getAllergen()->getId(), 'presence' => $al->getPresence()->value];
            }

            $ingredientEntries[] = [
                'position'    => $link->getPosition(),
                'value'       => 'r:' . $ing->getId(),
                'name'        => $t?->getName() ?? $ing->getCode(),
                'source'      => 'restaurant',
                'allergens'   => $ingAllergens,
                'aiSuggested' => $link->isAiSuggested(),
            ];
        }
        foreach ($product->getGlobalIngredientLinks() as $link) {
            $gIng = $link->getGlobalIngredient();
            $t = Product::ingredientDisplayTranslation($gIng, $adminLocale, $contentLocale);
            $ingredientEntries[] = [
                'position'    => $link->getPosition(),
                'value'       => 'g:' . $gIng->getId(),
                'name'        => $t?->getName() ?? $gIng->getCode(),
                'source'      => 'global',
                'aiSuggested' => $link->isAiSuggested(),
            ];
        }
        usort($ingredientEntries, static fn (array $a, array $b) => $a['position'] <=> $b['position']);
        $ingredientsList = array_map(static function (array $entry): array {
            unset($entry['position']);
            return $entry;
        }, $ingredientEntries);

        // Allergens — computed from the ingredients above, with any
        // product-specific exception layered on top. Kept as two separate
        // lists in the response (rather than one merged one) so the admin
        // UI can show "from your ingredients" and "exceptions you set"
        // as clearly distinct — see ProductAllergenResolver.
        $allergensComputed = [];
        $allergenOverrides = [];
        foreach ($this->allergenResolver->resolveForProduct($product) as $entry) {
            $row = $this->serializeAllergen($entry['allergen'], $adminLocale, $contentLocale);
            $row['presence'] = $entry['presence']->value;
            if ($entry['source'] === 'override') {
                $row['note'] = $entry['note'];
                $allergenOverrides[] = $row;
            } else {
                $allergensComputed[] = $row;
            }
        }

        return $this->json([
            'id'                => $product->getId(),
            'categoryId'        => $product->getCategory()->getId(),
            'image'             => $product->getImage(),
            'videoClip'         => $product->getVideoClip(),
            // null = the owner's own photo: "Mejorar con IA" is offered (Product::hasOwnerPhoto()).
            'imageSource'       => $product->getImageSource(),
            // A "Mejorar con IA" photo whose original is kept: "Volver a la original".
            'canRevert'         => $this->imageReplacer->originalPath($product) !== null,
            // Which retouch that was, for "Otra": a vertical/square original
            // can only have been widened ("Ajustar a horizontal con IA" — the
            // editor offers nothing else for one), any other was enhanced.
            'retouch'           => $this->retouchKind($this->imageReplacer->originalPath($product)),
            'videoFocusX'       => $product->getVideoFocusX(),
            'videoFocusY'       => $product->getVideoFocusY(),
            'videoZoom'         => $product->getVideoZoom(),
            'basePrice'         => $product->getBasePrice(),
            'supplementPrice'   => $product->getSupplementPrice(),
            'basePriceLabel'    => $product->getBasePriceLabel(),
            'priceVariants'     => array_map(
                static fn (ProductPriceVariant $v) => ['id' => $v->getId(), 'label' => $v->getLabel(), 'price' => $v->getPrice()],
                $product->getPriceVariants()->toArray()
            ),
            'calories'          => $product->getCalories(),
            'fat'               => $product->getFat(),
            'protein'           => $product->getProtein(),
            'carbohydrates'     => $product->getCarbohydrates(),
            'sugars'            => $product->getSugars(),
            'nutritionVisible'  => $product->isNutritionVisible(),
            'spicyLevel'        => $product->getSpicyLevel(),
            'active'            => $product->isActive(),
            'translations'      => $translations,
            'tags'              => $tags,
            'ingredientsList'   => $ingredientsList,
            'allergensComputed' => $allergensComputed,
            'allergenOverrides' => $allergenOverrides,
        ]);
    }

    /**
     * Live recompute of "Según tus ingredientes" while the product editor is
     * still open and unsaved — the same {value, name} shape the ingredient
     * selector already sends to saveProduct(), so the JS side needs no new
     * parsing. Deliberately does NOT read product_ingredient/
     * product_global_ingredient (those only reflect the last *saved* state):
     * it resolves straight from the ingredient ids the client currently has
     * selected, via ProductAllergenResolver::resolveForIngredients() — same
     * union algorithm the public menu's resolveForProducts() uses
     * (buildEntries() is shared between them), just fed a different way.
     *
     * $id is optional, exactly like saveProduct() — a brand-new,
     * not-yet-saved product has none yet. When given, only used to layer
     * that product's already-saved overrides on top of the live computed
     * set (see resolveForIngredients()); it is never treated as "this is
     * what the product's ingredients are now" the way saveProduct() treats
     * it.
     *
     * Returns only the computed-source entries (the same split
     * getProduct() already makes) — an overridden allergen must keep
     * showing here as suppressed, never re-appear with a different
     * presence, so Casos especiales stays the only place that shows it.
     */
    #[Route('/products/compute-allergens', name: 'product_compute_allergens', methods: ['POST'])]
    public function computeAllergens(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $restaurant = $this->restaurant();
        $data       = json_decode($request->getContent(), true);
        $productId  = $data['id'] ?? null;

        if ($productId !== null) {
            $product = $em->getRepository(Product::class)->find($productId);
            if (!$product || $product->getCategory()->getRestaurant() !== $restaurant) {
                return $this->json(['error' => $this->translator->trans('error.product_not_found', domain: 'admin_menu')], 404);
            }
        }

        // Tenant scoping: a restaurant-ingredient id the client sends must
        // actually belong to this restaurant, the same silent-skip pattern
        // batchIngredientAllergens() already uses — this is the one thing
        // resolveForIngredients() does NOT verify itself (it trusts its
        // caller, same as resolveForProducts() trusts its product ids), so
        // it has to happen here. Global ingredient ids need no such check —
        // the library is shared/readable by every restaurant already.
        $restaurantIds = [];
        $globalIds     = [];
        foreach ($data['ingredients'] ?? [] as $ingData) {
            $parsed = $this->parseIngredientValue(trim($ingData['value'] ?? ''));
            if ($parsed['type'] === 'restaurant') {
                $restaurantIds[] = $parsed['id'];
            } elseif ($parsed['type'] === 'global') {
                $globalIds[] = $parsed['id'];
            }
            // 'new' (not yet persisted) and 'unknown' contribute nothing —
            // correctly: an ingredient with no row can't have any known
            // allergen yet, and hiding that would be dishonest, not helpful.
        }

        $ownedRestaurantIds = [];
        if (!empty($restaurantIds)) {
            foreach ($em->getRepository(Ingredient::class)->findBy(['id' => $restaurantIds]) as $ingredient) {
                if ($ingredient->getRestaurant() === $restaurant) {
                    $ownedRestaurantIds[] = $ingredient->getId();
                }
            }
        }

        $adminLocale   = $request->getLocale();
        $contentLocale = $restaurant->getDefaultLanguage();

        $allergensComputed = [];
        foreach ($this->allergenResolver->resolveForIngredients($ownedRestaurantIds, $globalIds, $productId) as $entry) {
            if ($entry['source'] !== 'computed') {
                continue;
            }
            $row = $this->serializeAllergen($entry['allergen'], $adminLocale, $contentLocale);
            $row['presence'] = $entry['presence']->value;
            $allergensComputed[] = $row;
        }

        return $this->json(['allergensComputed' => $allergensComputed]);
    }

    /**
     * Lets the admin hand-correct one AI-generated translation (e.g. a
     * mistranslated dish name) without touching any other locale. Setting
     * source=human here is what protects this row from
     * ProductTranslationService::invalidateStale() the next time the
     * default-locale name/description changes — see that method's docblock.
     */
    #[Route('/products/{id}/translations/{locale}', name: 'product_translation_save', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function saveProductTranslation(Product $product, string $locale, Request $request, EntityManagerInterface $em, MenuPreferencesResolver $menuPreferences): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());

        // Only the 20 menu languages (config/languages.php): nothing stored for any other code.
        if (!$menuPreferences->isLanguageSupported($locale)) {
            return $this->json(['error' => 'unsupported_language'], 400);
        }

        $data = json_decode($request->getContent(), true);
        $name = trim($data['name'] ?? '');

        if (!$name) {
            return $this->json(['error' => $this->translator->trans('error.translation_name_required', domain: 'admin_menu')], 400);
        }

        $translation = $product->getTranslation($locale);
        if (!$translation) {
            $translation = new ProductTranslation();
            $translation->setLocale($locale);
            $translation->setProduct($product);
            $product->addTranslation($translation);
            $em->persist($translation);
        }

        $description = trim($data['description'] ?? '');
        $description = $description !== '' ? $description : null;

        // Saved as it was: an AI text doesn't become the owner's.
        if ($translation->getId() === null || $translation->getName() !== $name || $translation->getDescription() !== $description) {
            $translation->setName($name);
            $translation->setDescription($description);
            $translation->setSource(ProductTranslation::SOURCE_HUMAN);
            $product->getCategory()->getRestaurant()->bumpMenuContentVersion();
            $em->flush();
        }

        return $this->json([
            'locale'      => $locale,
            'name'        => $translation->getName(),
            'description' => $translation->getDescription(),
            'source'      => $translation->getSource(),
        ]);
    }

    /**
     * Separate from saveProduct() on purpose: that route takes a JSON body,
     * and a file needs multipart/form-data, so the dish editor calls this
     * only after saveProduct() has returned the product's id (a brand-new
     * dish doesn't have one yet to upload against).
     */
    #[Route('/products/{id}/image', name: 'product_image_upload', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function uploadProductImage(Product $product, Request $request, EntityManagerInterface $em, PhotoShrinker $photoShrinker): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());

        $file = $request->files->get('image');
        if (!$file) {
            // A request whose total body exceeds post_max_size makes PHP
            // drop $_FILES (and $_POST) entirely — there's no UploadedFile
            // object here to read getError() from, so Content-Length vs.
            // the ini limit is the only signal left to tell "no file was
            // picked" apart from "a file was picked but too big".
            $contentLength = $request->headers->get('Content-Length');
            if ($contentLength !== null && (int) $contentLength > UploadedFile::getMaxFilesize()) {
                return $this->json(['error' => $this->translator->trans('error.image_too_large', domain: 'admin_menu')], 400);
            }

            return $this->json(['error' => $this->translator->trans('error.image_invalid', domain: 'admin_menu')], 400);
        }

        $result = $this->uploadValidator->validate($file, UploadProfile::DishImage);
        if (!$result->isValid) {
            return $this->json(['error' => $this->translator->trans($this->productImageErrorKey($result->error), domain: 'admin_menu')], 400);
        }

        $newFilename = $result->safeFilename;

        try {
            $file->move($this->imageReplacer->productsDir(), $newFilename);
        } catch (FileException) {
            return $this->json(['error' => $this->translator->trans('error.image_upload_failed', domain: 'admin_menu')], 500);
        }
        // A light, upright JPEG of at most DISH_MAX_SIDE px — or the original
        // untouched whenever that can't be done safely (PhotoShrinker).
        $newFilename = $photoShrinker->shrink($this->imageReplacer->productsDir(), $newFilename, PhotoShrinker::DISH_MAX_SIDE);

        // Old photo deleted, any clip dropped (a chosen photo always wins —
        // see ProductImageReplacer), imageSource back to null: the owner's own.
        $this->imageReplacer->replace($product, $newFilename);
        $em->flush();

        return $this->json(['image' => $newFilename, 'videoClip' => $product->getVideoClip(), 'imageSource' => null]);
    }

    /**
     * The editor's "Eliminar foto": the dish is left with no photo and no
     * clip, files deleted (ProductImageReplacer::remove()). Immediate, like
     * an AI photo — not held until Guardar.
     */
    #[Route('/products/{id}/image/delete', name: 'product_image_delete', methods: ['POST'], requirements: ['id' => '\d{1,9}'])]
    public function deleteProductImage(Product $product, EntityManagerInterface $em): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());

        $this->imageReplacer->remove($product);
        $em->flush();

        return $this->json(['image' => null, 'videoClip' => null]);
    }

    /**
     * Same shape as uploadProductImage() above (separate multipart route,
     * called after saveProduct() has an id), writing to Product::$videoClip
     * instead of $image — a distinct, optional field, not a replacement for
     * the photo (see Product.php's docblock on $videoClip).
     *
     * Every clip is re-encoded (1280px at most, no audio, faststart); one
     * over the stored caps (UploadValidator::clipMaxDurationSeconds() /
     * clipMaxStoredSizeBytes()) is also trimmed to its first N seconds here
     * rather than rejected ("trimmed" = it was cut). Its poster
     * (Product::$image) is extracted from the stored clip server-side — all
     * with FFmpeg (ClipTranscoder). A clip that needed no cut but can't be
     * re-encoded is kept as uploaded. Otherwise all-or-nothing: if the cut
     * or the poster fails, every new file is deleted and the product keeps
     * its previous clip AND photo untouched.
     */
    #[Route('/products/{id}/clip', name: 'product_clip_upload', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function uploadProductClip(Product $product, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());

        $file = $request->files->get('clip');
        if (!$file) {
            $contentLength = $request->headers->get('Content-Length');
            if ($contentLength !== null && (int) $contentLength > UploadedFile::getMaxFilesize()) {
                return $this->json(['error' => $this->translator->trans('error.clip_too_large', domain: 'admin_menu')], 400);
            }

            return $this->json(['error' => $this->translator->trans('error.clip_invalid', domain: 'admin_menu')], 400);
        }

        $result = $this->uploadValidator->validate($file, UploadProfile::DishClip);
        if (!$result->isValid) {
            return $this->json(['error' => $this->translator->trans($this->productClipErrorKey($result->error), domain: 'admin_menu')], 400);
        }

        $uploadDir = $this->getParameter('app.uploads_dir') . '/products';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $processingFailed = fn () => $this->json(['error' => $this->translator->trans('error.clip_upload_failed', domain: 'admin_menu')], 500);

        $newFilename = $result->safeFilename;
        try {
            $file->move($uploadDir, $newFilename);
        } catch (FileException) {
            return $processingFailed();
        }
        $newPath = $uploadDir . '/' . $newFilename;

        $trimmed = $result->durationSeconds > UploadValidator::clipMaxDurationSeconds()
            || filesize($newPath) > UploadValidator::clipMaxStoredSizeBytes();
        $encodedFilename = bin2hex(random_bytes(16)) . '.mp4';
        $encodedPath = $uploadDir . '/' . $encodedFilename;
        $ok = $this->clipTranscoder->transcode($newPath, $encodedPath, $trimmed ? UploadValidator::clipMaxDurationSeconds() : null)
            && filesize($encodedPath) <= UploadValidator::clipMaxStoredSizeBytes();
        if (!$ok && is_file($encodedPath)) {
            unlink($encodedPath);
        }
        if ($ok) {
            unlink($newPath);
            $newFilename = $encodedFilename;
            $newPath = $encodedPath;
        } elseif ($trimmed) {
            unlink($newPath);

            return $processingFailed();
        }
        // else: it needed no cut, so the clip as uploaded is kept.

        $posterFilename = bin2hex(random_bytes(16)) . '.jpg';
        if (!$this->clipTranscoder->extractPoster($newPath, $uploadDir . '/' . $posterFilename)) {
            unlink($newPath);

            return $processingFailed();
        }

        // An enhanced photo's kept original goes with it ("Volver a la original" no longer applies).
        $this->imageReplacer->discardOriginal($product);
        foreach ([$product->getVideoClip(), $product->getImage()] as $old) {
            if ($old && is_file($uploadDir . '/' . $old)) {
                unlink($uploadDir . '/' . $old);
            }
        }

        $product->setVideoClip($newFilename);
        $product->setImage($posterFilename);
        // The clip's own poster, not an AI photo any more.
        $product->setImageSource(null);
        // Null dimensions just mean the carta falls back to plain cover.
        $product->setVideoDimensions(...($this->clipTranscoder->probeDimensions($newPath) ?? [null, null]));
        $product->getCategory()->getRestaurant()->bumpMenuContentVersion();
        $em->flush();

        return $this->json(['videoClip' => $newFilename, 'image' => $posterFilename, 'trimmed' => $trimmed]);
    }

    /** 'extend' / 'enhance' for a kept original (see 'retouch' in the dish's JSON), null without one. */
    private function retouchKind(?string $original): ?string
    {
        if ($original === null) {
            return null;
        }
        $size = PhotoShrinker::displayedSize($original);

        return $size !== null && $size[1] >= $size[0] ? 'extend' : 'enhance';
    }

    /**
     * calories predates the nutrition-fields migration (?int, whole kcal).
     * This only adds format validation in front of its existing setter —
     * its persistence just below (`$data['calories'] ?: null`, which
     * collapses a literal 0 to null) is a known, pre-existing, harmless
     * quirk (0 kcal isn't a real dish value) and is deliberately left
     * untouched here, out of scope for this task. Before this method
     * existed, a non-numeric value (e.g. a direct API call sending "abc",
     * unreachable through the form's own <input type="number">) reached
     * Product::setCalories(?int) directly and threw an uncaught TypeError
     * — a 500, not a clean error. Empty/null always passes ("not entered").
     */
    private function isValidCaloriesInput(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            return false;
        }

        return is_numeric($value) && (int) $value == $value && (int) $value >= 0;
    }

    /**
     * fat/protein/carbohydrates/sugars — decimal(5,1), grams, all
     * independently nullable. Empty/null always passes ("not entered",
     * persisted as null — never 0, see saveProduct()'s own handling right
     * below). The 4-digit-before-the-point cap already bounds the value at
     * 9999.9, matching the column's own precision/scale, so no separate
     * range check is needed. Mirrored client-side in
     * _product_js.html.twig's NUTRITION_GRAMS_PATTERN — keep both in sync
     * if this ever changes.
     */
    private function isValidNutritionGramsInput(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            return false;
        }

        return preg_match('/^\d{1,4}(\.\d)?$/', (string) $value) === 1;
    }

    private function productImageErrorKey(UploadValidationError $error): string
    {
        return match ($error) {
            UploadValidationError::UnsupportedType => 'error.image_unsupported_type',
            UploadValidationError::TooLarge => 'error.image_too_large',
            UploadValidationError::DimensionsTooSmall => 'error.image_dimensions_too_small',
            UploadValidationError::DimensionsTooLarge => 'error.image_dimensions_too_large',
            // DurationTooLong is unreachable for an image profile (only
            // UploadProfile::DishClip ever produces it) — grouped with the
            // generic case defensively rather than left unhandled.
            UploadValidationError::InvalidFile, UploadValidationError::Rejected, UploadValidationError::DurationTooLong => 'error.image_invalid',
        };
    }

    private function productClipErrorKey(UploadValidationError $error): string
    {
        return match ($error) {
            UploadValidationError::UnsupportedType => 'error.clip_unsupported_type',
            UploadValidationError::TooLarge => 'error.clip_too_large',
            UploadValidationError::DurationTooLong => 'error.clip_duration_too_long',
            // Dimensions* are unreachable for the clip profile (checkDimensions
            // is off for dish_clip) — grouped with the generic case
            // defensively rather than left unhandled.
            UploadValidationError::InvalidFile, UploadValidationError::Rejected,
            UploadValidationError::DimensionsTooSmall, UploadValidationError::DimensionsTooLarge => 'error.clip_invalid',
        };
    }

    #[Route('/products/save', name: 'product_save', methods: ['POST'])]
    public function saveProduct(Request $request, EntityManagerInterface $em, MenuImportReview $importReview, MenuPreferencesResolver $menuPreferences): JsonResponse
    {
        $restaurant = $this->restaurant();
        $data       = json_decode($request->getContent(), true);
        $productId  = $data['id'] ?? null;

        // Get or create product
        if ($productId) {
            $product = $em->getRepository(Product::class)->find($productId);
            if (!$product || $product->getCategory()->getRestaurant() !== $restaurant) {
                return $this->json(['error' => $this->translator->trans('error.product_not_found', domain: 'admin_menu')], 404);
            }
            // Allow moving the product to a different category
            if (!empty($data['categoryId']) && $data['categoryId'] != $product->getCategory()->getId()) {
                $newCat = $em->getRepository(Category::class)->find($data['categoryId']);
                if ($newCat && $newCat->getRestaurant() === $restaurant) {
                    $product->setCategory($newCat);
                }
            }
        } else {
            $category = $em->getRepository(Category::class)->find($data['categoryId'] ?? 0);
            if (!$category || $category->getRestaurant() !== $restaurant) {
                return $this->json(['error' => $this->translator->trans('error.category_not_found', domain: 'admin_menu')], 404);
            }
            $product = new Product();
            $product->setCategory($category);
            $product->setActive(true);
            // Persisted immediately, not just before the final flush: the
            // ingredients/allergen-overrides blocks below each flush() early
            // (to sequence their own deletes before re-inserts — see their
            // comments), and Product's OneToMany relations only cascade
            // persist outward from an already-managed Product. Without this,
            // that first intermediate flush() throws
            // ORMInvalidArgumentException on a brand-new product's
            // translations/ingredients/overrides ("not configured to
            // cascade persist").
            $em->persist($product);

            // Menu-category dishes always belong to a section (see
            // MenuSection's class docblock) — "+ Añadir plato" inside the
            // Menús edit screen always preassigns one. Position is then
            // scoped to that section's own dishes, not the whole category
            // (see MenuSection::getProductsSorted()); a normal category has
            // no menuSectionId and keeps the old category-wide count.
            $menuSectionId = $data['menuSectionId'] ?? null;
            if ($menuSectionId) {
                $section = $em->getRepository(MenuSection::class)->find($menuSectionId);
                if ($section && $section->getCategory() === $category) {
                    $product->setMenuSection($section);
                    $product->setPosition($section->getProducts()->count());
                }
            }
            if (!$product->getMenuSection()) {
                $product->setPosition($category->getProducts()->count());
            }
        }

        // Name and price are validated up front — before any scalar setter
        // or the first flush() (the ingredients block further down) — same
        // "clean 400, nothing ever written" rule the nutrition/price-variants
        // checks below already follow. Product::$basePrice is a non-nullable,
        // no-default typed int: for a brand-new Product (already persist()ed
        // above, never flushed), reaching flush() without ever calling
        // setBasePrice() throws an uncaught Error (uninitialized typed
        // property) — a raw API call omitting/blanking the field, bypassing
        // the admin JS's own validateProduct(), would otherwise 500 instead
        // of getting a clean rejection. Deliberately no ">0" rule here: a
        // normal dish priced at 0 is still guarded elsewhere (see
        // Product::isSafeToDisplay()/menuHiddenReason()) and the admin JS
        // already rejects <=0 on its own — this only closes the "missing
        // price entirely" gap, per the product decision to leave that
        // client-side threshold alone.
        $defaultLocale = $restaurant->getDefaultLanguage();
        $nameInput     = trim((string) ($data['translations'][$defaultLocale]['name'] ?? ''));
        if ($nameInput === '') {
            return $this->json(['error' => $this->translator->trans('field_error.name_required', domain: 'admin_menu')], 400);
        }
        $rawBasePrice = $data['basePrice'] ?? null;
        if ($rawBasePrice === null || $rawBasePrice === '' || !is_numeric($rawBasePrice)) {
            return $this->json(['error' => $this->translator->trans('field_error.price_required', domain: 'admin_menu')], 400);
        }

        // Scalar fields
        if (isset($data['basePrice'])) {
            $product->setBasePrice((int) round((float)$data['basePrice'] * 100));
        }
        if (array_key_exists('supplementPrice', $data)) {
            $product->setSupplementPrice($data['supplementPrice'] !== null && $data['supplementPrice'] !== ''
                ? (int) round((float) $data['supplementPrice'] * 100)
                : null);
        }
        if (array_key_exists('basePriceLabel', $data)) {
            $product->setBasePriceLabel($data['basePriceLabel'] !== null && trim((string) $data['basePriceLabel']) !== ''
                ? trim((string) $data['basePriceLabel'])
                : null);
        }
        // Nutrition fields validated up front, before any setter runs and
        // before this method's first flush() (the ingredients block further
        // down) — an invalid value here returns a clean 400 with nothing
        // ever written to the database, new product included (persist()
        // above only registers it with the UnitOfWork; nothing is actually
        // INSERTed until flush()).
        if (array_key_exists('calories', $data) && !$this->isValidCaloriesInput($data['calories'])) {
            return $this->json(['error' => $this->translator->trans('error.nutrition_value_invalid', domain: 'admin_menu')], 400);
        }
        foreach (['fat', 'protein', 'carbohydrates', 'sugars'] as $nutritionField) {
            if (array_key_exists($nutritionField, $data) && !$this->isValidNutritionGramsInput($data[$nutritionField])) {
                return $this->json(['error' => $this->translator->trans('error.nutrition_value_invalid', domain: 'admin_menu')], 400);
            }
        }

        // Price variants — same "validate up front, before any setter or
        // the first flush()" rule as nutrition above. A dish is "in
        // multiprice mode" the moment either signal is present (mirrors
        // Product::hasPriceVariants()); once it is, the base row's own
        // label counts as this list's first price (see
        // togglePriceVariants() in _product_js.html.twig), so it — and
        // every priceVariants row — must carry a label AND a numeric
        // price, with at least 2 prices total (base + ≥1 variant). The
        // admin JS (validateProduct()/removePriceVariantRow()) already
        // enforces all of this before ever calling this route; this is
        // only the guard against a raw API call bypassing it — never
        // silently drop an incomplete row here the way the "full replace"
        // block further down does for a row missing from a valid request.
        $rawBaseLabel = trim((string) ($data['basePriceLabel'] ?? ''));
        $rawVariants  = is_array($data['priceVariants'] ?? null) ? $data['priceVariants'] : [];
        if ($rawBaseLabel !== '' || count($rawVariants) > 0) {
            $priceVariantsError = $this->json(['error' => $this->translator->trans('error.price_variants_invalid', domain: 'admin_menu')], 400);
            if ($rawBaseLabel === '') {
                return $priceVariantsError;
            }
            $validVariantCount = 0;
            foreach ($rawVariants as $variantData) {
                $vLabel = trim((string) ($variantData['label'] ?? ''));
                $vPrice = $variantData['price'] ?? null;
                if ($vLabel === '' || !is_numeric($vPrice)) {
                    return $priceVariantsError;
                }
                $validVariantCount++;
            }
            if ($validVariantCount < 1) {
                return $priceVariantsError;
            }
        }

        if (array_key_exists('calories',   $data)) $product->setCalories($data['calories'] ?: null);
        if (array_key_exists('fat',           $data)) $product->setFat($data['fat'] !== null && $data['fat'] !== '' ? (string) $data['fat'] : null);
        if (array_key_exists('protein',       $data)) $product->setProtein($data['protein'] !== null && $data['protein'] !== '' ? (string) $data['protein'] : null);
        if (array_key_exists('carbohydrates', $data)) $product->setCarbohydrates($data['carbohydrates'] !== null && $data['carbohydrates'] !== '' ? (string) $data['carbohydrates'] : null);
        if (array_key_exists('sugars',        $data)) $product->setSugars($data['sugars'] !== null && $data['sugars'] !== '' ? (string) $data['sugars'] : null);
        if (array_key_exists('nutritionVisible', $data)) $product->setNutritionVisible((bool) $data['nutritionVisible']);
        if (array_key_exists('spicyLevel', $data)) $product->setSpicyLevel($data['spicyLevel'] ?: null);
        // Clip framing (object-position %, see Product::$videoFocusX) — sent
        // with the main save, before any clip upload, so a freshly-picked
        // clip lands already framed. Clamped in the setter.
        if (is_array($data['videoFocus'] ?? null)) {
            $fx = $data['videoFocus']['x'] ?? null;
            $fy = $data['videoFocus']['y'] ?? null;
            $product->setVideoFocus(is_numeric($fx) ? (int) round((float) $fx) : null, is_numeric($fy) ? (int) round((float) $fy) : null);
            // Zoom is no longer sent (clips always fill their box) — only
            // touch the stored value if a client still sends one.
            if (array_key_exists('zoom', $data['videoFocus'])) {
                $fz = $data['videoFocus']['zoom'];
                $product->setVideoZoom(is_numeric($fz) ? (int) round((float) $fz) : null);
            }

            // Clip dimensions (Product::getVideoAspectRatio()) — clips
            // uploaded before they were recorded get them read here, the
            // first time their framing is saved.
            $clip = $product->getVideoClip();
            if ($clip && $product->getVideoAspectRatio() === null) {
                $clipPath = $this->getParameter('app.uploads_dir') . '/products/' . $clip;
                if (is_file($clipPath)) {
                    $product->setVideoDimensions(...($this->clipTranscoder->probeDimensions($clipPath) ?? [null, null]));
                }
            }
        }
        // No `active` here on purpose: an edit keeps the dish's visibility
        // (a new one is created visible above). Only toggleProduct() changes
        // it — the editor used to send active:true on every save, putting a
        // hidden dish back on the menu, and an editor tab still on that old
        // JS keeps sending it until reloaded.

        // Translations — the admin form only ever submits the restaurant's
        // default language (see LOCALE in _admin_js_utils.html.twig), so any
        // entry here is always admin-entered source text, never an AI fill.
        // A change to it invalidates every AI-generated translation of this
        // product (see ProductTranslationService::invalidateStale) so they
        // regenerate from the new text instead of staying stale forever.
        // ($defaultLocale itself was already resolved above, for the
        // up-front name/price validation.)
        $sourceChanged = false;

        foreach ($data['translations'] ?? [] as $locale => $trans) {
            // Only the 20 menu languages (config/languages.php); any other code is ignored.
            $locale = (string) $locale;
            if (!$menuPreferences->isLanguageSupported($locale)) {
                continue;
            }
            $translation = $product->getTranslation($locale);
            $newName        = $trans['name'] ?? '';
            $newDescription = $trans['description'] ?? null;

            if (!$translation) {
                $translation = new ProductTranslation();
                $translation->setLocale($locale);
                $translation->setProduct($product);
                $product->addTranslation($translation);
                $em->persist($translation);
                $sourceChanged = $sourceChanged || $locale === $defaultLocale;
            } elseif ($translation->getName() === $newName && $translation->getDescription() === $newDescription) {
                // Text not changed (only the price, say): it stays as it was —
                // an AI text doesn't become the owner's, nothing is redone.
                continue;
            } elseif ($locale === $defaultLocale) {
                $sourceChanged = true;
            }

            $translation->setName($newName);
            $translation->setDescription($newDescription);
            $translation->setSource(ProductTranslation::SOURCE_HUMAN);
        }

        if ($sourceChanged) {
            $this->productTranslationService->invalidateStale($product, $defaultLocale);
        }

        // Tags. The three "contains-…" system tags are ignored both ways —
        // never added from the payload, an already-saved one never removed:
        // they come from the allergens (ProductEffectiveTags), which is what
        // the editor's locked pills show.
        if (isset($data['tags'])) {
            foreach ($product->getTags() as $tag) {
                if (!ProductEffectiveTags::isAllergenTag($tag)) {
                    $product->removeTag($tag);
                }
            }
            foreach ($data['tags'] as $tagId) {
                $tag = $em->getRepository(\App\Entity\ProductTag::class)->find($tagId);
                if ($tag && $tag->getRestaurant() === $restaurant && !ProductEffectiveTags::isAllergenTag($tag)) {
                    $product->addTag($tag);
                }
            }
        }

        // Ingredients — from the restaurant's own list, the Global
        // Ingredient Library, or newly typed (see parseIngredientValue()).
        // The order the admin left them in the form IS the position saved —
        // editing an imported product must never destroy the order it was
        // extracted in, and reordering the picker is how an admin corrects
        // or sets that order by hand.
        if (isset($data['ingredients'])) {
            foreach ($product->getIngredientLinks()->toArray() as $link) {
                $product->removeIngredientLink($link);
                $em->remove($link);
            }
            foreach ($product->getGlobalIngredientLinks()->toArray() as $link) {
                $product->removeGlobalIngredientLink($link);
                $em->remove($link);
            }
            // Flush the removals before adding anything back: Doctrine's
            // UnitOfWork always executes insertions before deletions within
            // a single flush, regardless of code order, so a re-save that
            // keeps the same ingredient (same product_id + ingredient_id)
            // just reordered would otherwise try to INSERT its new link row
            // before the DELETE of the old one runs, violating
            // unique_product_ingredient / unique_product_global_ingredient.
            $em->flush();

            // A typed name is the restaurant's content, written in the menu's
            // language — never the admin UI's (same as MenuImportAssembler).
            $contentLocale        = $restaurant->getDefaultLanguage();
            $ingredientRepo       = $em->getRepository(Ingredient::class);
            $globalIngredientRepo = $em->getRepository(GlobalIngredient::class);
            $position             = 0;

            foreach ($data['ingredients'] as $ingData) {
                $parsed = $this->parseIngredientValue(trim($ingData['value'] ?? ''));

                if ($parsed['type'] === 'restaurant') {
                    $ingredient = $ingredientRepo->find($parsed['id']);
                    if ($ingredient && $ingredient->getRestaurant() === $restaurant) {
                        $this->attachIngredient($em, $product, $ingredient, $position++);
                    }
                    continue;
                }

                if ($parsed['type'] === 'global') {
                    $globalIngredient = $globalIngredientRepo->find($parsed['id']);
                    if ($globalIngredient) {
                        $this->attachGlobalIngredient($em, $product, $globalIngredient, $position++);
                    }
                    continue;
                }

                if ($parsed['type'] === 'new') {
                    $name = trim($parsed['name'] ?? '');
                    if (!$name) continue;

                    // 1) The same ingredient concept may already exist for
                    //    this restaurant under another locale — reuse it
                    //    rather than creating a duplicate.
                    $ingredient = $ingredientRepo->findExistingByNameAnyLocale($restaurant, $name);
                    if ($ingredient) {
                        if (!$ingredient->getTranslation($contentLocale)) {
                            $ingT = new IngredientTranslation();
                            $ingT->setIngredient($ingredient);
                            $ingT->setLocale($contentLocale);
                            $ingT->setName($name);
                            $ingredient->addTranslation($ingT);
                            $em->persist($ingT);
                        }
                        $this->attachIngredient($em, $product, $ingredient, $position++);
                        continue;
                    }

                    // 2) Never create a restaurant-private duplicate of
                    //    something the Global Ingredient Library already
                    //    has — associate that instead, but only on an exact,
                    //    unambiguous match in the menu's language (its
                    //    allergens come with it, unconfirmed — see
                    //    findUnambiguousByName()). Restaurants can only ever
                    //    read the global library, never write to it.
                    $globalIngredient = $globalIngredientRepo->findUnambiguousByName($name, $contentLocale);
                    if ($globalIngredient) {
                        $this->attachGlobalIngredient($em, $product, $globalIngredient, $position++);
                        continue;
                    }

                    // 3) Genuinely new — create as a restaurant-private ingredient.
                    $ingredient = new Ingredient();
                    $ingredient->setCode(strtolower(str_replace(' ', '-', $name)));
                    $ingredient->setRestaurant($restaurant);
                    $em->persist($ingredient);

                    $ingT = new IngredientTranslation();
                    $ingT->setIngredient($ingredient);
                    $ingT->setLocale($contentLocale);
                    $ingT->setName($name);
                    $ingredient->addTranslation($ingT);
                    $em->persist($ingT);

                    $this->attachIngredient($em, $product, $ingredient, $position++);
                }
            }
        }

        // Price variants — free-text label + absolute price rows beyond
        // $basePrice (e.g. "Tapa"/"Media ración"/"Ración"). Same
        // remove-all-then-recreate diffing as allergen overrides below:
        // there's nothing here an id needs to stay stable across (no other
        // row references a ProductPriceVariant), so a full replace on every
        // save is simplest. Capped at 3 rows server-side too — the admin JS
        // already enforces this, but a client-side cap alone is never
        // trusted for a hard product limit.
        if (isset($data['priceVariants'])) {
            foreach ($product->getPriceVariants()->toArray() as $existing) {
                $product->removePriceVariant($existing);
                $em->remove($existing);
            }

            $position = 0;
            foreach (array_slice($data['priceVariants'], 0, 3) as $variantData) {
                $label = trim((string) ($variantData['label'] ?? ''));
                $price = $variantData['price'] ?? null;
                if ($label === '' || !is_numeric($price)) {
                    continue;
                }

                $variant = new ProductPriceVariant();
                $variant->setLabel($label);
                $variant->setPrice((int) round((float) $price * 100));
                $variant->setPosition($position++);
                $product->addPriceVariant($variant);
                $em->persist($variant);
            }
        }

        // Allergen overrides — the rare, deliberate exceptions to the
        // computed list (correction, or kitchen-level cross-contamination
        // that no ingredient could ever capture). FREE_FROM must always
        // carry a reason: suppressing a computed allergen is the one action
        // here with real downside if done carelessly.
        if (isset($data['allergenOverrides'])) {
            foreach ($product->getAllergenOverrides()->toArray() as $existing) {
                $product->removeAllergenOverride($existing);
                $em->remove($existing);
            }
            // Flush the removals before adding anything back — same
            // Doctrine insertions-before-deletions ordering issue as the
            // ingredient links above: a re-save that keeps the same
            // (product_id, allergen_id) pair would otherwise INSERT the new
            // override row before the DELETE of the old one runs, violating
            // unique_product_allergen_override.
            $em->flush();

            foreach ($data['allergenOverrides'] as $ovData) {
                $allergen = $em->getRepository(Allergen::class)->find($ovData['allergenId'] ?? 0);
                $presence = AllergenPresence::tryFrom($ovData['presence'] ?? '');
                if (!$allergen || !$presence) {
                    continue;
                }

                $note = trim($ovData['note'] ?? '');
                if ($presence === AllergenPresence::FREE_FROM && $note === '') {
                    return $this->json(['error' => $this->translator->trans('error.allergen_free_from_note_required', domain: 'admin_menu')], 400);
                }

                $override = new ProductAllergenOverride();
                $override->setAllergen($allergen);
                $override->setPresence($presence);
                $override->setNote($note !== '' ? $note : null);
                $override->setSetBy($this->getUser());
                $product->addAllergenOverride($override);
                $em->persist($override);
            }
        }

        $em->persist($product);
        $importReview->confirm($product);
        $restaurant->bumpMenuContentVersion();
        $em->flush();
        // A rewritten price label or variant, or an ingredient taken off,
        // leaves its translations unused.
        $this->ownerTextPruner->prune($restaurant);
        $importReview->closeFinished($restaurant);

        $locale      = $restaurant->getDefaultLanguage();
        $translation = $product->getTranslation($locale);

        return $this->json([
            'id'    => $product->getId(),
            'name'  => $translation?->getName() ?? '',
            'price' => $product->getBasePrice() / 100,
        ]);
    }

    #[Route('/products/{id}/toggle', name: 'product_toggle', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function toggleProduct(Product $product, EntityManagerInterface $em, MenuImportReview $importReview): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());
        $product->setActive(!$product->isActive());
        if ($product->isActive()) {
            $importReview->confirm($product);
        }
        $product->getCategory()->getRestaurant()->bumpMenuContentVersion();
        $em->flush();
        $importReview->closeFinished($product->getCategory()->getRestaurant());
        return $this->json(['active' => $product->isActive()]);
    }

    #[Route('/products/{id}/delete', name: 'product_delete', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function deleteProduct(Product $product, EntityManagerInterface $em, MenuImportReview $importReview): JsonResponse
    {
        $this->assertOwner($product->getCategory()->getRestaurant());
        $restaurant = $product->getCategory()->getRestaurant();
        $restaurant->bumpMenuContentVersion();
        $em->remove($product);
        $em->flush();
        $this->ownerTextPruner->prune($restaurant);
        $importReview->closeFinished($restaurant);
        return $this->json(['ok' => true]);
    }

    /** Deletes every dish in every ordinary category — the categories themselves stay, unlike CategoriesController::deleteAll(). Fixed-price menus (and their dishes) are untouched. */
    #[Route('/products/delete-all', name: 'products_delete_all', methods: ['POST'])]
    public function deleteAllProducts(EntityManagerInterface $em): JsonResponse
    {
        // Dev-only tool — 404 (not 403) outside dev so the route doesn't
        // even hint at its existence in production.
        if ('dev' !== $this->kernelEnvironment) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted('ROLE_OWNER');

        $restaurant = $this->restaurant();

        foreach ($restaurant->getCategories() as $category) {
            if ($category->isFixedPriceMenu()) {
                continue;
            }
            foreach ($category->getProducts() as $product) {
                $em->remove($product);
            }
        }
        $restaurant->bumpMenuContentVersion();
        $em->flush();
        $this->ownerTextPruner->prune($restaurant);

        return $this->json(['ok' => true]);
    }

    // ── Ingredients search (for autocomplete) ────────────────────────────────

    #[Route('/ingredients/search', name: 'ingredients_search', methods: ['GET'])]
    public function searchIngredients(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $restaurant = $this->restaurant();
        $query      = trim($request->query->get('q', ''));
        $locale     = $request->getLocale();
        $limit      = 20;

        if (mb_strlen($query) < 2) {
            return $this->json([]);
        }

        // The restaurant's own ingredients are searched in the Admin Panel
        // language and the menu language (where typed and imported names are
        // written); the Global Ingredient Library also in en and es. Both
        // show each match in the panel language when it has a name there.
        //
        // The restaurant's own ingredients are searched first; the Global
        // Ingredient Library only fills whatever's left of the result cap,
        // so a restaurant's own ingredients always take priority.
        $restaurantMatches = $em->getRepository(Ingredient::class)->searchByLocales(
            $restaurant,
            [$locale, $restaurant->getDefaultLanguage()],
            $locale,
            $query,
            $limit,
        );

        $results = array_map(
            static fn (array $r) => ['value' => 'r:' . $r['id'], 'name' => $r['name'], 'source' => 'restaurant'],
            $restaurantMatches
        );

        $remaining = $limit - count($results);
        if ($remaining > 0) {
            $globalMatches = $em->getRepository(GlobalIngredient::class)->searchByLocales(
                [$locale, $restaurant->getDefaultLanguage(), 'en', 'es'],
                $locale,
                $query,
                $remaining,
            );
            foreach ($globalMatches as $r) {
                $results[] = ['value' => 'g:' . $r['id'], 'name' => $r['name'], 'source' => 'global'];
            }
        }

        return $this->json($results);
    }

    // ── Ingredient allergens (restaurant-private ingredients only — the
    //    Global Library is app-managed and never editable here) ────────────────

    #[Route('/ingredients/allergens', name: 'ingredients_allergens_batch', methods: ['GET'])]
    public function batchIngredientAllergens(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $restaurant = $this->restaurant();
        $ids        = array_filter(array_map('intval', explode(',', $request->query->get('ids', ''))));

        $result = [];
        foreach ($ids as $id) {
            $ingredient = $em->getRepository(Ingredient::class)->find($id);
            if (!$ingredient || $ingredient->getRestaurant() !== $restaurant) {
                continue;
            }
            $result[$id] = array_map(
                static fn (IngredientAllergen $link) => ['allergenId' => $link->getAllergen()->getId(), 'presence' => $link->getPresence()->value],
                $ingredient->getAllergenLinks()->toArray()
            );
        }

        return $this->json($result);
    }

    #[Route('/ingredients/{id}/allergens', name: 'ingredients_allergens_save', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function saveIngredientAllergens(Ingredient $ingredient, Request $request, EntityManagerInterface $em, AllergenReviewQueue $reviewQueue): JsonResponse
    {
        $this->assertOwner($ingredient->getRestaurant());

        $data = json_decode($request->getContent(), true);

        foreach ($ingredient->getAllergenLinks()->toArray() as $existing) {
            $ingredient->removeAllergenLink($existing);
            $em->remove($existing);
        }

        foreach ($data['allergens'] ?? [] as $row) {
            $allergen = $this->allergenRepository->find($row['allergenId'] ?? 0);
            // FREE_FROM only ever belongs on a product-level override — an
            // ingredient carries an allergen or it doesn't, there is no
            // "explicitly free from" state to record at this level.
            $presence = AllergenPresence::tryFrom($row['presence'] ?? '');
            if (!$allergen || !in_array($presence, [AllergenPresence::CONTAINS, AllergenPresence::MAY_CONTAIN], true)) {
                continue;
            }

            $link = new IngredientAllergen();
            $link->setAllergen($allergen);
            $link->setPresence($presence);
            $link->setSource(IngredientAllergen::SOURCE_HUMAN);
            $ingredient->addAllergenLink($link);
            $em->persist($link);
        }
        // Saving the editor is the owner checking the whole list — also
        // when it's empty ("reviewed, carries none").
        $ingredient->markAllergensReviewed(IngredientAllergen::SOURCE_HUMAN);
        // …which also settles whatever the allergen backfill left pending for it.
        $saved = [];
        foreach ($ingredient->getAllergenLinks() as $link) {
            $saved[$link->getAllergen()->getCode()] = $link->getPresence()->value;
        }
        $reviewQueue->resolveByHuman(IngredientAllergenBackfill::KIND_PRIVATE, $ingredient->getId(), $saved);

        // Doesn't touch Product at all, but changes every product using
        // this ingredient's *computed* allergens (see ProductAllergenResolver) —
        // still needs a bump.
        $ingredient->getRestaurant()->bumpMenuContentVersion();
        $em->flush();

        return $this->json(['ok' => true]);
    }

    // ── Reorder ───────────────────────────────────────────────────────────────

    // Both take the WHOLE list (see CartaReorder): the Carta's "Ordenar"
    // mode sends every normal category, or every dish of one category
    // (hidden and pending ones too), and a stale/mixed/foreign list is
    // refused without writing anything. Ordering never marks anything as
    // reviewed, so no MenuImportReview here.

    #[Route('/reorder/categories', name: 'reorder_categories', methods: ['POST'])]
    public function reorderCategories(Request $request, EntityManagerInterface $em, CartaReorder $reorder): JsonResponse
    {
        $restaurant = $this->restaurant();
        $payload    = json_decode($request->getContent(), true);

        if (!$reorder->reorderCategories($restaurant, is_array($payload) ? ($payload['ids'] ?? null) : null)) {
            return $this->json(['error' => $this->translator->trans('error.reorder_stale', domain: 'admin_menu')], 400);
        }
        $restaurant->bumpMenuContentVersion();
        $em->flush();
        return $this->json(['ok' => true]);
    }

    #[Route('/reorder/products', name: 'reorder_products', methods: ['POST'])]
    public function reorderProducts(Request $request, EntityManagerInterface $em, CartaReorder $reorder): JsonResponse
    {
        $restaurant = $this->restaurant();
        $payload    = json_decode($request->getContent(), true);
        $categoryId = is_array($payload) ? ($payload['categoryId'] ?? null) : null;
        $category   = is_int($categoryId) ? $em->getRepository(Category::class)->find($categoryId) : null;

        if (!$reorder->reorderProducts($restaurant, $category, is_array($payload) ? ($payload['ids'] ?? null) : null)) {
            return $this->json(['error' => $this->translator->trans('error.reorder_stale', domain: 'admin_menu')], 400);
        }
        $restaurant->bumpMenuContentVersion();
        $em->flush();
        return $this->json(['ok' => true]);
    }
}
