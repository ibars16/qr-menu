<?php

namespace App\Controller\Admin;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Service\CartaReorder;
use App\Service\CategoryTranslationService;
use App\Service\MenuImportReview;
use App\Service\MenuPreferencesResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin', name: 'admin_')]
#[IsGranted('ROLE_STAFF')]
class CategoriesController extends AbstractController
{
    private function restaurant(): \App\Entity\Restaurant
    {
        $r = $this->getUser()->getRestaurant();
        if (!$r) throw $this->createAccessDeniedException();
        return $r;
    }

    #[Route('/categories', name: 'categories')]
    public function index(): Response
    {
        // Screen hidden from the admin (2026-09-28, owner decision): no nav
        // link and 404 by URL. Only this page — the POST endpoints below stay
        // live because the Carta screen and the dish editor still use them.
        // The rest of this method is kept as-is so re-enabling is one line.
        throw $this->createNotFoundException();

        $restaurant = $this->restaurant();
        $languages  = require $this->getParameter('kernel.project_dir') . '/config/languages.php';

        // Fixed-price menus live entirely on the separate Menús screen now —
        // see Admin\MenusController. This legacy category-list screen never
        // had any menu-specific UI, but without this filter a menu category
        // would still show up here by name, and its position could get
        // tangled with normal categories' via this screen's own reorder.
        $categories = array_values(array_filter(
            $restaurant->getCategories()->toArray(),
            static fn(Category $c) => !$c->isFixedPriceMenu()
        ));
        // Same position (a new one gets count() after a delete): oldest first.
        usort($categories, fn($a, $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);

        return $this->render('admin/categories.html.twig', [
            'restaurant' => $restaurant,
            'categories' => $categories,
            'languages'  => $languages,
            'locale'     => $restaurant->getDefaultLanguage(),
        ]);
    }

    /**
     * The owner's names for a category, language by language. Only the 20
     * menu languages (config/languages.php); any other code is ignored.
     * Same rule as a dish's: a name the owner really changed becomes theirs
     * ('human'); one saved as it was stays as it was (an AI name stays
     * 'ai'). A changed main-language name redoes its AI translations, as
     * renaming it on the Carta does (MenuAdminController::editCategory()).
     */
    #[Route('/categories/{id}/translations/save', name: 'category_translations_save', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function saveTranslations(
        Category $category,
        Request $request,
        EntityManagerInterface $em,
        MenuPreferencesResolver $menuPreferences,
        CategoryTranslationService $categoryTranslationService,
        TranslatorInterface $translator,
    ): JsonResponse {
        if ($category->getRestaurant() !== $this->restaurant()) {
            return $this->json(['error' => $translator->trans('json_error.forbidden', [], 'admin_base')], 403);
        }

        $data          = json_decode($request->getContent(), true);
        $defaultLocale = $category->getRestaurant()->getDefaultLanguage();
        $changed       = false;
        $sourceChanged = false;

        foreach ($data['translations'] ?? [] as $locale => $name) {
            $locale = (string) $locale;
            $name   = trim((string) $name);
            if ($name === '' || !$menuPreferences->isLanguageSupported($locale)) {
                continue;
            }

            $translation = $category->getTranslation($locale);
            if ($translation !== null && $translation->getName() === $name) {
                continue;
            }
            if ($translation === null) {
                $translation = new CategoryTranslation();
                $translation->setCategory($category);
                $translation->setLocale($locale);
                $category->addTranslation($translation);
                $em->persist($translation);
            }
            $translation->setName($name);
            $translation->setSource(CategoryTranslation::SOURCE_HUMAN);
            $changed = true;
            $sourceChanged = $sourceChanged || $locale === $defaultLocale;
        }

        if ($sourceChanged) {
            $categoryTranslationService->invalidateStale($category, $defaultLocale);
        }
        if ($changed) {
            $category->getRestaurant()->bumpMenuContentVersion();
            $em->flush();
        }

        return $this->json(['ok' => true]);
    }

    /** Deletes every ordinary (non-fixed-price) category — cascades to their Products, translations, etc. Fixed-price menus are untouched; see MenusController for their own delete-all. */
    #[IsGranted('ROLE_OWNER')]
    #[Route('/categories/delete-all', name: 'categories_delete_all', methods: ['POST'])]
    public function deleteAll(EntityManagerInterface $em, MenuImportReview $importReview): JsonResponse
    {
        $restaurant = $this->restaurant();

        foreach ($restaurant->getCategories() as $category) {
            if (!$category->isFixedPriceMenu()) {
                $em->remove($category);
            }
        }
        $restaurant->bumpMenuContentVersion();
        $em->flush();
        $importReview->closeFinished($restaurant);

        return $this->json(['ok' => true]);
    }

    // Same whole-list rule as the Carta's own reorder (see CartaReorder).
    #[Route('/categories/reorder', name: 'categories_reorder', methods: ['POST'])]
    public function reorder(Request $request, EntityManagerInterface $em, CartaReorder $reorder, TranslatorInterface $translator): JsonResponse
    {
        $restaurant = $this->restaurant();
        $payload    = json_decode($request->getContent(), true);

        if (!$reorder->reorderCategories($restaurant, is_array($payload) ? ($payload['ids'] ?? null) : null)) {
            return $this->json(['error' => $translator->trans('error.reorder_stale', domain: 'admin_menu')], 400);
        }
        $restaurant->bumpMenuContentVersion();
        $em->flush();
        return $this->json(['ok' => true]);
    }
}
