<?php

namespace App\Controller;

use App\Controller\Admin\ThemeController;
use App\Entity\ProductView;
use App\Enum\AllergenPresence;
use App\Repository\ProductRepository;
use App\Repository\ProductViewRepository;
use App\Repository\RestaurantRepository;
use App\Service\AdminLocaleResolver;
use App\Service\AiAccess;
use App\Service\CategoryTranslationService;
use App\Service\CurrencyConverter;
use App\Service\MenuPreferencesResolver;
use App\Service\MenuTranslationWarmer;
use App\Service\OwnerTextTranslationService;
use App\Service\ProductAllergenResolver;
use App\Service\ProductEffectiveTags;
use App\Service\TagTranslationService;
use App\Service\TranslationAiCallMeter;
use App\Service\TranslationAiUsageCounter;
use App\Service\TranslationDeadline;
use App\Service\WarmTranslationCooldown;
use App\Service\WarmTranslationLock;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class MenuController extends AbstractController
{
    private const VIEW_RATE_LIMIT_PER_MINUTE = 60;

    public function __construct(
        private readonly AdminLocaleResolver $adminLocaleResolver,
        private readonly MenuTranslationWarmer $menuTranslationWarmer,
    ) {
    }

    // "Popular" badge (see renderMenu()): only the very top dishes, and only
    // once there's enough real traffic to mean something — a 2-view badge on
    // a brand-new restaurant would just look fake.
    private const POPULAR_BADGE_LIMIT = 3;
    private const POPULAR_BADGE_MIN_VIEWS = 10;

    /**
     * True whenever this request must never read or write the menu-content
     * cache — the restaurant's own team on its live layout/theme preview
     * (?preview_layout= / ?preview_theme=), the one path where "always
     * exactly current" matters more than speed. Anyone else adding those
     * params gets the ordinary cached menu: the params alone never bypass
     * the cache (same team check as the preview itself, renderMenu()).
     */
    private function shouldBypassMenuCache(Request $request, \App\Entity\Restaurant $restaurant): bool
    {
        return ($request->query->has('preview_layout') || $request->query->has('preview_theme'))
            && $this->isOwnTeam($restaurant);
    }

    /** Logged in as one of this restaurant's own users (owner or staff, or someone "como" them). */
    private function isOwnTeam(\App\Entity\Restaurant $restaurant): bool
    {
        $user = $this->getUser();

        return $user instanceof \App\Entity\User && $user->getRestaurant()?->getId() === $restaurant->getId();
    }

    /**
     * Shared prefix for every menu-content cache entry this request might
     * read or write (see ProductRepository::warmMenuCollections(),
     * CategoryRepository/ProductTagRepository::warmTranslations(),
     * ProductAllergenResolver::resolveForProducts()) — each of those
     * appends its own suffix. Folding Restaurant::$menuContentVersion in
     * here is the entire invalidation mechanism: bumping it changes every
     * key built from it, so old entries are simply never read again rather
     * than needing explicit deletion.
     */
    private function menuCacheKeyPrefix(\App\Entity\Restaurant $restaurant, string $locale): string
    {
        return sprintf('menu_v%d_r%d_%s', $restaurant->getMenuContentVersion(), $restaurant->getId(), $locale);
    }

    /**
     * A self sign-up whose owner hasn't confirmed the email yet
     * (Restaurant::isAwaitingEmailConfirmation()): hidden from customers
     * like an expired one, but its own team still sees it ("Ver mi carta").
     */
    private function hiddenUntilEmailConfirmed(\App\Entity\Restaurant $restaurant): bool
    {
        return $restaurant->isAwaitingEmailConfirmation() && !$this->isOwnTeam($restaurant);
    }

    #[Route('/r/{slug}', name: 'menu_show')]
    public function show(
        string $slug,
        RestaurantRepository $restaurantRepo,
        EntityManagerInterface $em,
        Request $request,
        TagTranslationService $tagTranslationService,
        CategoryTranslationService $categoryTranslationService,
        ProductRepository $productRepo,
        ProductViewRepository $productViewRepo,
        MenuPreferencesResolver $menuPreferencesResolver,
        ProductAllergenResolver $allergenResolver,
        TranslatorInterface $translator,
        OwnerTextTranslationService $ownerTextTranslationService,
    ): Response {
        $restaurant = $restaurantRepo->findOneBy(['slug' => $slug]);
        if (!$restaurant) {
            throw $this->createNotFoundException('Restaurante no encontrado.');
        }

        // Expired subscription (Restaurant::isExpired()): a plain page with
        // just the name, and nothing below runs — no translation or AI work.
        if ($restaurant->isExpired() || $this->hiddenUntilEmailConfirmed($restaurant)) {
            return $this->render('menu/unavailable.html.twig', [
                'restaurant' => $restaurant,
                'locale'     => $this->resolveLocale($restaurant, $request, $menuPreferencesResolver),
            ], new Response(status: Response::HTTP_SERVICE_UNAVAILABLE));
        }

        return $this->renderMenu($restaurant, $request, $em, $tagTranslationService, $categoryTranslationService, $productRepo, $productViewRepo, $menuPreferencesResolver, $allergenResolver, $translator, $ownerTextTranslationService);
    }

    // Backwards-compat redirect for QR codes already printed with the old table URL.
    #[Route('/r/{slug}/table/{qrToken}', name: 'menu_show_table')]
    public function showTable(string $slug): Response
    {
        return $this->redirectToRoute('menu_show', ['slug' => $slug], 301);
    }

    /**
     * Called by the loading screen's JS (see menu/loading.html.twig) to do
     * the actual translation work off the main navigation, so a slow/first
     * AI call never blocks the page load — it animates a spinner instead.
     * Synchronous itself (mirrors ProductTranslationService's reasoning:
     * each dish+locale pair is translated once, ever), it just runs from a
     * background fetch instead of from the page request. The ONLY place the
     * public menu translates anything — the menu render never calls the AI.
     *
     * Batch by batch, each stored as soon as it works; no batch starts
     * after TranslationDeadline::WARM_SECONDS, since the loading screen
     * stops waiting at 25 s — the rest is left for the next visit. Short
     * and seen first goes first, so a big menu running out of time still
     * gets them: owner texts (tagline, price labels, set-menu texts),
     * categories, tags, then the dishes, and last the ingredient names
     * (only seen in a dish's detail). Before, the owner texts came after
     * the dishes and a 58-dish menu ran out of time before reaching them.
     *
     * Public and calling the AI, so braked twice: per IP (menu_warm_ip,
     * rate_limiter.yaml: 20 every 10 minutes, then 429 — the loading screen
     * shows the menu anyway) and one visit at a time per restaurant +
     * language (WarmTranslationLock: a second one waits for the first,
     * within the same deadline, and only does what's still missing).
     *
     * And capped like app:translations:complete: its answered AI calls
     * count in the same monthly cap per restaurant (TranslationAiUsageCounter);
     * at the cap, no AI — the screen shows the menu as it is. After a failure
     * (an error, or the AI failing or rate limited) the pair isn't tried
     * again from here for 10 minutes (WarmTranslationCooldown).
     */
    #[Route('/r/{slug}/warm-translations', name: 'menu_warm_translations', methods: ['POST'])]
    public function warmTranslations(
        string $slug,
        Request $request,
        RestaurantRepository $restaurantRepo,
        MenuPreferencesResolver $menuPreferencesResolver,
        ClockInterface $clock,
        WarmTranslationLock $lock,
        #[Autowire(service: 'limiter.menu_warm_ip')] RateLimiterFactoryInterface $ipLimiter,
        AiAccess $aiAccess,
        TranslationAiUsageCounter $usage,
        TranslationAiCallMeter $meter,
        WarmTranslationCooldown $cooldown,
        LoggerInterface $logger,
    ): JsonResponse {
        $deadline = TranslationDeadline::in($clock, TranslationDeadline::WARM_SECONDS);
        if (!$ipLimiter->create($request->getClientIp() ?? '')->consume()->isAccepted()) {
            return $this->json(['error' => 'rate_limited'], 429);
        }

        $restaurant = $restaurantRepo->findOneBy(['slug' => $slug]);
        if (!$restaurant) {
            return $this->json(['ok' => false], 404);
        }
        if (!$aiAccess->allows($restaurant, AiAccess::TRANSLATIONS) || $this->hiddenUntilEmailConfirmed($restaurant)) {
            return $this->json(['ok' => false], 503);
        }

        $locale = $request->query->get('lang', '');
        if (!$menuPreferencesResolver->isLanguageSupported($locale)) {
            return $this->json(['ok' => false], 400);
        }

        $restaurantId = $restaurant->getId();
        // Failed a moment ago: not again from here for a while (the cron still tries).
        if ($cooldown->isActive($restaurantId, $locale)) {
            return $this->json(['ok' => true]);
        }

        // The monthly cap shared with app:translations:complete: only
        // batches that still fit start, and at the cap none at all.
        $month = $usage->currentMonth();
        $meter->reset();
        $deadline = $deadline->withCallBudget(TranslationAiUsageCounter::MONTHLY_CALLS - $usage->used($restaurantId, $month), $meter);
        if ($deadline->isOutOfCalls()) {
            return $this->json(['ok' => true]);
        }

        // Another visit already translating it: wait for it (it stores as
        // it goes), never past the deadline. Out of time → no AI at all.
        if (!$lock->acquire($restaurantId, $locale, $deadline)) {
            return $this->json(['ok' => true]);
        }

        $failed = false;
        try {
            // Owner texts, categories, tags, dishes, ingredient names last.
            $this->menuTranslationWarmer->warm($restaurant, $locale, $deadline);
        } catch (\Throwable $e) {
            $failed = true;
            $logger->warning('Loading screen translation failed; not retried from it for 10 minutes.', [
                'restaurantId' => $restaurantId,
                'locale'       => $locale,
                'exception'    => $e,
            ]);
        } finally {
            $lock->release($restaurantId, $locale);
            $usage->add($restaurantId, $month, $deadline->callsUsed());
        }

        if ($failed || $meter->hasFailed() || $meter->isRateLimitedEverywhere()) {
            $cooldown->start($restaurantId, $locale);
        }

        // Every batch above that stored something bumped the menu content
        // version, so the menu this screen reloads into reads it fresh.

        return $this->json(['ok' => true]);
    }

    /**
     * Fires from the menu's own JS whenever a customer opens a dish's detail
     * (modal) — see menu/_search_js.html.twig's trackDishView(). Fire-and-
     * forget from the client's side, so this never needs to report anything
     * but ok/error.
     */
    #[Route('/r/{slug}/view', name: 'menu_track_view', methods: ['POST'])]
    public function trackView(
        string $slug,
        Request $request,
        RestaurantRepository $restaurantRepo,
        ProductRepository $productRepo,
        EntityManagerInterface $em,
        CacheItemPoolInterface $cache,
    ): JsonResponse {
        $restaurant = $restaurantRepo->findOneBy(['slug' => $slug]);
        if (!$restaurant) {
            return $this->json(['ok' => false], 404);
        }
        if ($restaurant->isExpired() || $this->hiddenUntilEmailConfirmed($restaurant)) {
            return $this->json(['ok' => false], 503);
        }

        if (!$this->allowViewTracking($cache, $restaurant->getId(), $request->getClientIp() ?? '')) {
            return $this->json(['error' => 'rate_limited'], 429);
        }

        $data = json_decode($request->getContent(), true);
        $productId = $data['productId'] ?? null;
        if (!is_int($productId) && !ctype_digit((string) $productId)) {
            return $this->json(['ok' => false], 400);
        }

        $product = $productRepo->find((int) $productId);
        // Client-supplied id: must belong to this restaurant, never trust it
        // blindly, or one restaurant's traffic could write view rows against
        // another restaurant's product.
        if (!$product || $product->getCategory()->getRestaurant() !== $restaurant) {
            return $this->json(['ok' => false], 404);
        }

        $em->persist(new ProductView($restaurant, $product));
        $em->flush();

        return $this->json(['ok' => true]);
    }

    // Same cache-counter idiom as SmartWaiterController::allowRequest, kept
    // as a small per-controller helper (it predates the app's use of
    // symfony/rate-limiter — rate_limiter.yaml, e.g. menu_warm_ip). Views
    // fire far more often per visitor than chat messages, hence the higher
    // ceiling than Smart Waiter's 20/min.
    private function allowViewTracking(CacheItemPoolInterface $cache, int $restaurantId, string $ip): bool
    {
        $safeIp = preg_replace('/[^a-zA-Z0-9]/', '', $ip);
        $item = $cache->getItem(sprintf('product_view_rl_%d_%s', $restaurantId, $safeIp));

        $count = $item->isHit() ? (int) $item->get() : 0;
        if ($count >= self::VIEW_RATE_LIMIT_PER_MINUTE) {
            return false;
        }

        $item->set($count + 1);
        $item->expiresAfter(60);
        $cache->save($item);

        return true;
    }

    /**
     * Language: explicit ?lang= override > saved preference > device
     * language (if supported) > restaurant's own fallback language.
     */
    private function resolveLocale(\App\Entity\Restaurant $restaurant, Request $request, MenuPreferencesResolver $menuPreferencesResolver): string
    {
        $queryLang = $request->query->get('lang');
        if ($menuPreferencesResolver->isLanguageSupported($queryLang)) {
            return $queryLang;
        }

        return $menuPreferencesResolver->readCookie($request)['lang']
            ?? $menuPreferencesResolver->detectLanguage($request, $restaurant->getDefaultLanguage());
    }

    private function renderMenu(
        \App\Entity\Restaurant $restaurant,
        Request $request,
        EntityManagerInterface $em,
        TagTranslationService $tagTranslationService,
        CategoryTranslationService $categoryTranslationService,
        ProductRepository $productRepo,
        ProductViewRepository $productViewRepo,
        MenuPreferencesResolver $menuPreferencesResolver,
        ProductAllergenResolver $allergenResolver,
        TranslatorInterface $translator,
        OwnerTextTranslationService $ownerTextTranslationService,
    ): Response {
        $languages  = $menuPreferencesResolver->getLanguages();
        $currencies = $menuPreferencesResolver->getCurrencies();

        // Each customer's own preference, remembered client-side (cookie) from
        // a previous visit — never the restaurant's own settings.
        $savedPrefs = $menuPreferencesResolver->readCookie($request);

        $queryLang = $request->query->get('lang');
        $locale    = $this->resolveLocale($restaurant, $request, $menuPreferencesResolver);

        // null on the team's own live preview request — every cache read/
        // write below is skipped entirely in that case (see
        // shouldBypassMenuCache()'s own docblock).
        $cacheKeyPrefix = $this->shouldBypassMenuCache($request, $restaurant)
            ? null
            : $this->menuCacheKeyPrefix($restaurant, $locale);

        // Computed early (rather than at its original spot further down)
        // so the loading-screen check below and the main render can both
        // use it without querying twice.
        $activeCategoriesForCheck = $restaurant->getCategories()
            ->filter(fn($c) => $c->isActive())
            ->toArray();

        // If this restaurant has never served $locale before, translating it
        // (see ProductTranslationService) takes a few real seconds — instead
        // of blocking this navigation on that first-ever visit, detour once
        // through a loading screen that fires the same translation off in
        // the background and redirects back here when it's done (?mtw=1
        // marks that this page already took that detour, so a slow/failed
        // attempt can only ever cause one extra hop, never a redirect loop —
        // the retried load below just renders with whatever's stored, the
        // default language standing in for anything still missing).
        // Owner texts sit outside the default-language check: an ingredient
        // with only an English name is translated into the default language
        // too (see OwnerTextTranslationService).
        if ($request->query->get('mtw') !== '1'
            && $this->menuTranslationWarmer->hasAnyMissing($restaurant, $locale, $activeCategoriesForCheck, $cacheKeyPrefix)
        ) {
            $nextParams        = $request->query->all();
            $nextParams['mtw'] = '1';

            // Every public-menu language (config/languages.php) has its
            // "loading" string (translations/menu_public.*.yaml — pinned by
            // PublicMenuLanguageCoverageTest). The English fallback is only
            // a safety net for a language added without it: English rather
            // than an untranslated message id.
            $loadingText = $translator->getCatalogue($locale)->has('loading.title', 'menu_public')
                ? $translator->trans('loading.title', [], 'menu_public', $locale)
                : $translator->trans('loading.title', [], 'menu_public', 'en');

            return $this->render('menu/loading.html.twig', [
                'restaurant'   => $restaurant,
                'locale'       => $locale,
                'loading_text' => $loadingText,
                'nextUrl'      => $request->getPathInfo() . '?' . http_build_query($nextParams),
                'warmUrl'      => $this->generateUrl('menu_warm_translations', ['slug' => $restaurant->getSlug()]) . '?' . http_build_query(['lang' => $locale]),
            ]);
        }

        // Currency: explicit ?currency= override > saved preference > guessed
        // from the device's locale (if supported) > restaurant's own currency.
        $queryCurrency = $request->query->get('currency');
        $currency      = $menuPreferencesResolver->isCurrencySupported($queryCurrency)
            ? $queryCurrency
            : ($savedPrefs['currency'] ?? $menuPreferencesResolver->guessCurrency($request, $restaurant->getCurrency()));
        $currencyDisplay = $menuPreferencesResolver->getCurrencyDisplay($currency);

        // Only prompt when the customer has never chosen before and isn't
        // arriving via a link that already specifies a preference.
        $showPrefsDialog = $savedPrefs === null && $queryLang === null && $queryCurrency === null;

        // Active categories, ordered as: every set (fixed-price) menu first
        // (in their own position band), then every normal category (in its
        // own, independent position band) — the two never share one scale,
        // see Category's class docblock / the Set menus restructure. This
        // rendering query is purely data-driven: it filters on Category/
        // Product's own $active flag only, never on
        // Restaurant::$setMenusEnabled — that flag gates the ADMIN screen
        // (see SetMenusFeatureGate), not what a published menu-category
        // renders publicly. A menu created while the flag was on keeps
        // rendering here even if the flag is later switched off.
        $allActiveCategories = $activeCategoriesForCheck;

        $setMenus = array_values(array_filter($allActiveCategories, fn($c) => $c->isFixedPriceMenu()));
        $normalCategories = array_values(array_filter($allActiveCategories, fn($c) => !$c->isFixedPriceMenu()));
        // Same position (a new one gets count() after a delete): oldest first.
        usort($setMenus, fn($a, $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);
        usort($normalCategories, fn($a, $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);
        $categories = array_merge($setMenus, $normalCategories);

        // Products with converted price
        $currencyConverter = new CurrencyConverter(
            $em->getRepository(\App\Entity\ExchangeRate::class)
        );

        // Bulk-initializes every to-many collection the loop below and the
        // template touch per product (tags, price variants, translations,
        // ingredient links) — one query per collection for the whole menu,
        // instead of Doctrine lazily re-querying per product per collection
        // the first time each is touched (measured: ~130 queries for a
        // 21-dish menu before this, mostly this exact N+1 shape). Must run
        // before the loop below, which is the first thing to touch
        // getPriceVariants() per product. See ProductRepository::warmMenuCollections().
        $productRepo->warmMenuCollections(
            $productRepo->findActiveForRestaurant($restaurant, $cacheKeyPrefix),
            $cacheKeyPrefix
        );

        // Every dish actually shown on this menu, collected alongside the
        // loop below (tags and allergens use it) without a second pass over
        // categories/sections.
        $allProducts = [];

        foreach ($categories as $category) {
            if ($category->isFixedPriceMenu()) {
                $category->setConvertedMenuPrice(
                    $currencyConverter->convert($category->getMenuPrice(), $restaurant->getCurrency(), $currency)
                );
                foreach ($category->getActiveSectionsWithProducts() as $entry) {
                    foreach ($entry['products'] as $product) {
                        if ($product->getSupplementPrice() !== null) {
                            $product->setConvertedSupplementPrice(
                                $currencyConverter->convert($product->getSupplementPrice(), $restaurant->getCurrency(), $currency)
                            );
                        }
                        $allProducts[] = $product;
                    }
                }
                continue;
            }

            foreach ($category->getActiveProductsSorted() as $product) {
                $product->setConvertedPrice(
                    $currencyConverter->convert(
                        $product->getBasePrice(),
                        $restaurant->getCurrency(),
                        $currency
                    )
                );

                if ($product->getSupplementPrice() !== null) {
                    $product->setConvertedSupplementPrice(
                        $currencyConverter->convert($product->getSupplementPrice(), $restaurant->getCurrency(), $currency)
                    );
                }

                $convertedVariantPrices = [];
                foreach ($product->getPriceVariants() as $variant) {
                    $convertedVariantPrices[$variant->getId()] = $currencyConverter->convert(
                        $variant->getPrice(),
                        $restaurant->getCurrency(),
                        $currency
                    );
                }
                $product->setConvertedVariantPrices($convertedVariantPrices);
                $allProducts[] = $product;
            }
        }

        // Dish/category translations: only read here, never translated — the
        // loading screen (warmTranslations()) is the one place that calls
        // the AI. Dishes' translations were already loaded with
        // warmMenuCollections(); a name still missing shows in the default
        // language until the next visit's loading screen translates it.
        $categoryTranslationService->warmForMenu($allActiveCategories, $cacheKeyPrefix);

        // Tags — sorted + resolved names (default-language fallback for missing locales),
        // then pruned to the ones actually carried by a product on this menu — offering a
        // filter chip that can never match anything (e.g. "Halal" when no dish has it) is
        // worse than not offering it. One pass over $allProducts' already-warmed tags
        // collection (see warmMenuCollections() above the category loop) rather than a
        // query per product. Every consumer of $tags below (the filters panel's diet/
        // other chip groups, in this same layout — the only one left, see
        // MenuController's $validLayouts) inherits the pruned set for free; nothing here
        // changes what a chip does once shown, only whether it's offered at all.
        $availableTagIds = [];
        foreach ($allProducts as $product) {
            foreach ($product->getTags() as $tag) {
                $availableTagIds[$tag->getId()] = true;
            }
        }
        $tags = $restaurant->getProductTags()->toArray();
        // Same position (a new one gets count() after a delete): oldest first.
        usort($tags, fn($a, $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);
        $tags = array_values(array_filter($tags, fn($tag) => isset($availableTagIds[$tag->getId()])));
        $tagNames = $tagTranslationService->resolveForMenu($restaurant, $locale, $cacheKeyPrefix);

        // Allergens — computed once for the whole menu (see
        // ProductAllergenResolver), then serialized per product in the
        // customer's current locale for the template to render as chips.
        // Also collects the distinct set of allergens actually present
        // anywhere on the menu (excluding FREE_FROM, which isn't something
        // a customer would ever want to "avoid") to drive the customer
        // allergen filter — a restaurant with no allergen data configured
        // simply gets no filter button at all, rather than an empty one.
        // resolveForProducts($allProducts, ...) rather than
        // resolveForRestaurant($restaurant, ...) — the latter scans every
        // product the restaurant has ever created (inactive/hidden/no
        // longer on the menu included), which used to let an allergen from
        // a dish nobody can currently order show up in "Evitar alérgenos".
        // $allProducts is the exact same available-dish set already built
        // by the category loop above (active + safe-to-display for normal
        // categories, active sections for set menus).
        $resolveAllergenName = static function ($allergen) use ($locale, $restaurant) {
            $t = $allergen->getTranslation($locale)
                ?? $allergen->getTranslation($restaurant->getDefaultLanguage())
                ?? $allergen->getTranslation('en');

            return $t?->getName() ?? $allergen->getCode();
        };

        $productAllergens   = [];
        $menuAllergensByCode = [];
        foreach ($allergenResolver->resolveForProducts($allProducts, $cacheKeyPrefix) as $productId => $entries) {
            $serialized = [];
            foreach ($entries as $entry) {
                $allergen = $entry['allergen'];
                $serialized[] = [
                    'code'     => $allergen->getCode(),
                    'icon'     => $allergen->getIcon(),
                    'name'     => $resolveAllergenName($allergen),
                    'presence' => $entry['presence']->value,
                    'note'     => $entry['note'],
                ];
                if ($entry['presence'] !== AllergenPresence::FREE_FROM) {
                    $menuAllergensByCode[$allergen->getCode()] = $allergen;
                }
            }
            $productAllergens[$productId] = $serialized;
        }

        // The tags each dish shows (detail view, set menus): saved tags with
        // the three "contains-…" system tags taken from these same allergens
        // instead of from what was ticked — see ProductEffectiveTags.
        $restaurantTags = $restaurant->getProductTags()->toArray();
        $productTags = [];
        foreach ($allProducts as $product) {
            $productTags[$product->getId()] = ProductEffectiveTags::compute(
                $product->getTags(),
                array_column($productAllergens[$product->getId()] ?? [], 'presence', 'code'),
                $restaurantTags,
            );
        }

        uasort($menuAllergensByCode, static fn ($a, $b) => $a->getPosition() <=> $b->getPosition());
        $menuAllergens = array_map(
            static fn ($allergen) => [
                'code' => $allergen->getCode(),
                'icon' => $allergen->getIcon(),
                'name' => $resolveAllergenName($allergen),
            ],
            array_values($menuAllergensByCode)
        );

        // Layout + theme (with preview support)
        $validLayouts  = ['standard'];
        $validThemes   = array_keys(ThemeController::THEMES);
        // Same whitelist check as the preview-query guard below, applied to
        // the stored value too — belt and suspenders against any restaurant
        // row still carrying a layout the app no longer renders (e.g. a
        // deleted one, or a future migration that doesn't get run in time).
        $layout        = in_array($restaurant->getLayout(), $validLayouts, true) ? $restaurant->getLayout() : 'standard';
        // Same belt-and-suspenders as $layout above — a theme this app no
        // longer has templates for (e.g. one removed after a restaurant's
        // row was set, like classic-warm and terra) renders as maison rather
        // than 500ing: standard/show.html.twig's vars.html.twig include for
        // the theme has no `ignore missing`, so an unknown value there is a
        // hard error, not a silently-blank page. The row itself is left as is.
        $theme         = in_array($restaurant->getTheme(), $validThemes, true) ? $restaurant->getTheme() : 'maison';
        $isPreview     = false;

        $previewLayout = $request->query->get('preview_layout');
        $previewTheme  = $request->query->get('preview_theme');

        if ($previewLayout || $previewTheme) {
            if ($this->isOwnTeam($restaurant)) {
                if ($previewLayout && in_array($previewLayout, $validLayouts)) {
                    $layout    = $previewLayout;
                    $isPreview = true;
                }
                if ($previewTheme && in_array($previewTheme, $validThemes)) {
                    $theme     = $previewTheme;
                    $isPreview = true;
                }
            }
        }

        // "Popular" badge — the top few most-viewed dishes over the last 30
        // days, but only once each has real traffic behind it (see the two
        // POPULAR_BADGE_* constants); an under-trafficked restaurant simply
        // shows no badges at all rather than a misleading one.
        $popularProductIds = array_values(array_map(
            static fn (array $row) => $row['product']->getId(),
            array_filter(
                $productViewRepo->topProducts($restaurant, new \DateTimeImmutable('-30 days'), self::POPULAR_BADGE_LIMIT),
                static fn (array $row) => $row['views'] >= self::POPULAR_BADGE_MIN_VIEWS
            )
        ));

        // Owner texts (tagline, price labels, set-menu description/sections)
        // and ingredient names: read their stored translations for
        // owner_text() / ingredient_names() — never the AI
        // here, even with ?mtw=1; translating happens only behind the
        // loading screen (warmTranslations()).
        $ownerTextTranslationService->primeForMenu($restaurant, $locale);

        return $this->render('menu/show.html.twig', [
            'restaurant'    => $restaurant,
            'categories'    => $categories,
            'locale'        => $locale,
            'currency'      => $currency,
            'currencyDisplay' => $currencyDisplay,
            'languages'     => $languages,
            'currencies'    => $currencies,
            'tags'          => $tags,
            'tagNames'      => $tagNames,
            'productAllergens' => $productAllergens,
            'productTags'   => $productTags,
            'menuAllergens' => $menuAllergens,
            'popularProductIds' => $popularProductIds,
            'layout'        => $layout,
            'theme'         => $theme,
            'isPreview'     => $isPreview,
            // The preview banner speaks the owner's panel language, not the menu's.
            'previewLocale' => $isPreview ? $this->adminLocaleResolver->resolve($restaurant->getAdminLocale()) : null,
            'previewLayout' => $previewLayout,
            'previewTheme'  => $previewTheme,
            'showPrefsDialog' => $showPrefsDialog,
        ]);
    }
}
