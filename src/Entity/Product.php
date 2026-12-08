<?php

namespace App\Entity;

use App\Entity\Trait\TimestampableTrait;
use App\Enum\MenuHiddenReason;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class Product
{
    use TimestampableTrait;

    public const IMAGE_SOURCE_AI = 'ai';
    /** The owner's own photo retouched by AI ("Mejorar con IA"). Fits the 10-char column: no migration. */
    public const IMAGE_SOURCE_AI_EDIT = 'ai_edit';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Category::class, inversedBy: 'products')]
    #[ORM\JoinColumn(nullable: false)]
    private Category $category;

    /**
     * Non-null only for products belonging to a fixed-price menu category
     * (Category::$menuPrice !== null) — every such product is required to
     * have one (see MenuSection's docblock: a freshly created menu always
     * gets a default section, and the admin never offers "+ Añadir plato"
     * without a section context). Always null for a normal category's
     * products. $position below is then scoped to siblings within this
     * section, not to the whole category — see MenuSection::getProductsSorted().
     */
    #[ORM\ManyToOne(targetEntity: MenuSection::class, inversedBy: 'products')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?MenuSection $menuSection = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $image = null;

    /**
     * A short (<=6s), silent, looping clip — an optional layer on top of
     * $image, never a replacement for it. $image stays the universal
     * poster/fallback (admin list thumbnail, set-menu thumbnail, and the
     * <video poster> itself) read by everything that already reads it,
     * unchanged; only the live dish-card/detail-sheet render points branch
     * on this being set. See MenuAdminController::uploadProductClip().
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $videoClip = null;

    /**
     * Where $image came from: IMAGE_SOURCE_AI (generated, see
     * App\Service\DishPhoto), IMAGE_SOURCE_AI_EDIT (the owner's photo
     * retouched by AI) or null (the owner's own photo / a clip's poster /
     * no photo — only that one can be retouched). Internal only — never shown on the public menu.
     */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $imageSource = null;

    /**
     * Framing of $videoClip inside the fixed card/detail box, as CSS
     * object-position percentages (0–100, null = centred). The box always
     * crops the clip to fill (object-fit:cover) like a photo; the owner
     * drags the clip in the admin preview to pick which part stays visible.
     */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $videoFocusX = null;

    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $videoFocusY = null;

    /**
     * How far the clip is zoomed inside its box, 0–100: 0 = whole clip
     * visible (contain, gaps filled by a blurred copy), 100 = box fully
     * covered (cover, edges cropped). Null = 100, i.e. how every clip
     * rendered before this field existed. Only applied when the clip's own
     * dimensions below are known — see getVideoAspectRatio().
     */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $videoZoom = null;

    /** Display size of $videoClip (rotation applied), read with ffprobe on upload. */
    #[ORM\Column(nullable: true)]
    private ?int $videoWidth = null;

    #[ORM\Column(nullable: true)]
    private ?int $videoHeight = null;

    /**
     * Price stored in cents to avoid floating point precision issues.
     * Example: 1250 = 12.50 in the restaurant's base currency.
     */
    #[ORM\Column]
    private int $basePrice;

    /**
     * Extra charge on top of a fixed-price menu ("menú del día"), in cents —
     * e.g. "suplemento 1.50€". Null for a normally-priced dish. Kept
     * completely separate from $basePrice: see MenuVisionPromptBuilder for
     * how this gets extracted and why it's never folded into the base price.
     */
    #[ORM\Column(nullable: true)]
    private ?int $supplementPrice = null;

    /**
     * Label for $basePrice, shown only once this product has more than one
     * price — e.g. "Ración" when $priceVariants also has "Tapa"/"Media
     * ración" rows. Null (the default, and the case for the vast majority
     * of products) means this product has a single, unlabeled price:
     * $basePrice renders alone, exactly as it always has. See
     * ProductPriceVariant's class docblock and Product::hasPriceVariants().
     */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $basePriceLabel = null;

    #[ORM\Column(nullable: true)]
    private ?int $calories = null;

    /**
     * Nutritional facts, grams per dish — manually entered by the owner in
     * admin (Fase 2, not yet built as of this migration), rendered only on
     * the maison theme's dish detail (Fase 3, not yet built either). All
     * four are nullable and independent of each other and of $calories: a
     * dish can have any subset filled in, and the vast majority will have
     * none of them set until an owner fills them in — "no data" must never
     * render as a zero or an empty panel slot (see the maison no-photo
     * precedent: absence renders nothing, not a placeholder).
     * Unrelated to $allergenOverrides/$ingredients — those feed the
     * separately computed allergen system (ProductAllergenResolver); these
     * four are plain, uncomputed manual data entry, same category as
     * $calories above.
     *
     * decimal (NUMERIC(5,1)), not float: these are typed-in-by-hand,
     * displayed-verbatim values (nutrition-label style, always one fixed
     * decimal), not arithmetic — decimal avoids float representation
     * artifacts (6.5 rendering as 6.4999...) and Doctrine's decimal type
     * intentionally returns a string, never a float, for exactly that
     * reason. Keep it a string end to end (Fase 3 prints it as-is) rather
     * than casting to float, which would silently reintroduce the problem
     * this type was chosen to avoid. $calories above stays a plain ?int —
     * whole kcal, no decimal, unaffected by this.
     */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $fat = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $protein = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $carbohydrates = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 1, nullable: true)]
    private ?string $sugars = null;

    /**
     * Whether the nutrition facts above render on the public menu at all.
     * Defaults true (and stays true on every pre-existing row via the
     * migration's DEFAULT TRUE) so introducing this flag never silently
     * hides data an owner already filled in and was already showing —
     * it only ever changes anything once an owner explicitly unchecks
     * "Mostrar en la carta pública" in admin. Independent of whether the
     * admin form's own nutrition section is expanded/collapsed — that's
     * only a UI convenience local to the editor (see toggleNutrition() in
     * _product_js.html.twig) with no bearing on what the customer sees.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $nutritionVisible = true;

    /** Spicy level from 0 (not spicy) to 5 (extremely spicy) */
    #[ORM\Column(nullable: true)]
    private ?int $spicyLevel = null;

    // --- Dietary labels ---

    #[ORM\ManyToMany(
        targetEntity: ProductTag::class,
        inversedBy: 'products'
    )]
    #[ORM\JoinTable(name: 'product_tag_assignment')]
    private Collection $tags;

    // --- Visibility & ordering ---

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column]
    private int $position = 0;

    // --- AI menu import provenance ---

    /**
     * Which import created this row, if any — null for anything manually
     * entered, always. ON DELETE SET NULL rather than CASCADE: a product
     * the owner already confirmed (needsReview = false, active = true) must
     * never be deleted just because a "discard the rest of this batch"
     * action removes the batch it happened to come from.
     */
    #[ORM\ManyToOne(targetEntity: MenuImportBatch::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MenuImportBatch $importBatch = null;

    /** True only while this row is AI-extracted and not yet confirmed by the owner. Never true for a manually-created product. */
    #[ORM\Column(options: ['default' => false])]
    private bool $needsReview = false;

    /**
     * Created hidden by an AI import because a dish with the same name was
     * already in its category (in the carta, or earlier in the same upload).
     * The owner sees "Repetido" on Carta until they review it (published,
     * saved from the editor or deleted — MenuImportReview::confirm()).
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $importDuplicate = false;

    /** The model's own confidence for this row while needsReview is true — meaningless once confirmed. */
    #[ORM\Column(nullable: true)]
    private ?float $aiConfidence = null;

    // --- Relations ---

    #[ORM\OneToMany(mappedBy: 'product', targetEntity: ProductTranslation::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $translations;

    /**
     * Ordered links to the restaurant's own private Ingredients — see
     * ProductIngredient's class docblock for why this is a join entity
     * carrying an explicit position rather than a bare ManyToMany (a plain
     * join table has no ordering guarantee at all, and the printed menu
     * order is meaningful). Always read through getIngredients(), which
     * returns the Ingredients themselves in position order.
     */
    #[ORM\OneToMany(mappedBy: 'product', targetEntity: ProductIngredient::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $ingredientLinks;

    /**
     * Ordered links to entries in the shared, application-managed Global
     * Ingredient Library (see GlobalIngredient) — deliberately a separate
     * collection from $ingredientLinks, the restaurant's own private
     * ingredients: the two sources must never be conflated. Always read
     * through getGlobalIngredients(), which returns the GlobalIngredients
     * themselves in position order.
     */
    #[ORM\OneToMany(mappedBy: 'product', targetEntity: ProductGlobalIngredient::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $globalIngredientLinks;

    /**
     * Deliberate, human-set exceptions to this product's computed allergen
     * list — see ProductAllergenOverride. Empty for the large majority of
     * products; the effective allergen set is computed from $ingredients
     * and $globalIngredients by ProductAllergenResolver, with these layered
     * on top.
     */
    #[ORM\OneToMany(mappedBy: 'product', targetEntity: ProductAllergenOverride::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $allergenOverrides;

    /**
     * Additional labeled prices beyond $basePrice — e.g. "Tapa"/"Media
     * ración" alongside $basePrice's own "Ración". Empty for the vast
     * majority of products. See ProductPriceVariant's class docblock for
     * why this is an ordered child entity rather than numbered columns.
     */
    #[ORM\OneToMany(mappedBy: 'product', targetEntity: ProductPriceVariant::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $priceVariants;

    /**
     * Temporary price after currency conversion.
     * NOT mapped to database — calculated at runtime in MenuController.
     */
    private int $convertedPrice = 0;

    /**
     * Converted prices for $priceVariants, keyed by ProductPriceVariant id.
     * NOT mapped to database — calculated at runtime in MenuController,
     * exactly like $convertedPrice above. See getConvertedVariantPrice().
     */
    private array $convertedVariantPrices = [];

    /**
     * Converted $supplementPrice, cents. NOT mapped to database — calculated
     * at runtime in MenuController, exactly like $convertedPrice. Only
     * meaningful when $supplementPrice is set.
     */
    private int $convertedSupplementPrice = 0;

    public function __construct()
    {
        $this->translations           = new ArrayCollection();
        $this->ingredientLinks        = new ArrayCollection();
        $this->globalIngredientLinks  = new ArrayCollection();
        $this->tags                   = new ArrayCollection();
        $this->allergenOverrides      = new ArrayCollection();
        $this->priceVariants          = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCategory(): Category
    {
        return $this->category;
    }

    public function setCategory(Category $category): void
    {
        $this->category = $category;
    }

    public function getMenuSection(): ?MenuSection
    {
        return $this->menuSection;
    }

    public function setMenuSection(?MenuSection $menuSection): void
    {
        $this->menuSection = $menuSection;
    }

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(?string $image): void
    {
        $this->image = $image;
    }

    public function getImageSource(): ?string
    {
        return $this->imageSource;
    }

    public function setImageSource(?string $imageSource): void
    {
        $this->imageSource = $imageSource;
    }

    /** "Mejorar con IA" is offered: a photo the owner uploaded — not AI-made or retouched, not a clip's poster. */
    public function hasOwnerPhoto(): bool
    {
        return $this->image !== null && $this->imageSource === null && $this->videoClip === null;
    }

    public function getVideoClip(): ?string
    {
        return $this->videoClip;
    }

    public function setVideoClip(?string $videoClip): void
    {
        $this->videoClip = $videoClip;
    }

    public function getVideoFocusX(): ?int
    {
        return $this->videoFocusX;
    }

    public function getVideoFocusY(): ?int
    {
        return $this->videoFocusY;
    }

    /** Values are clamped to 0–100; null resets that axis to centred. */
    public function setVideoFocus(?int $x, ?int $y): void
    {
        $this->videoFocusX = $x === null ? null : max(0, min(100, $x));
        $this->videoFocusY = $y === null ? null : max(0, min(100, $y));
    }

    public function getVideoZoom(): ?int
    {
        return $this->videoZoom;
    }

    /** Clamped to 0–100; null resets to full cover. */
    public function setVideoZoom(?int $zoom): void
    {
        $this->videoZoom = $zoom === null ? null : max(0, min(100, $zoom));
    }

    public function setVideoDimensions(?int $width, ?int $height): void
    {
        $this->videoWidth = $width;
        $this->videoHeight = $height;
    }

    /** width / height of the clip, or null when its dimensions aren't known. */
    public function getVideoAspectRatio(): ?float
    {
        if (!$this->videoWidth || !$this->videoHeight) {
            return null;
        }

        return round($this->videoWidth / $this->videoHeight, 4);
    }

    /** CSS object-position value for the clip, e.g. "50% 30%". */
    public function getVideoObjectPosition(): string
    {
        return ($this->videoFocusX ?? 50) . '% ' . ($this->videoFocusY ?? 50) . '%';
    }

    public function getBasePrice(): int
    {
        return $this->basePrice;
    }

    public function setBasePrice(int $basePrice): void
    {
        $this->basePrice = $basePrice;
    }

    /** Returns the base price as a decimal. Example: 1250 → 12.50 */
    public function getBasePriceDecimal(): float
    {
        return $this->basePrice / 100;
    }

    public function getSupplementPrice(): ?int
    {
        return $this->supplementPrice;
    }

    public function setSupplementPrice(?int $supplementPrice): void
    {
        $this->supplementPrice = $supplementPrice;
    }

    /** Returns the supplement price as a decimal, or null if this dish carries none. Example: 150 → 1.50 */
    public function getSupplementPriceDecimal(): ?float
    {
        return $this->supplementPrice !== null ? $this->supplementPrice / 100 : null;
    }

    /** Falls back to the raw supplement if conversion hasn't been applied yet — mirrors getConvertedPrice(). Null when this dish carries no supplement at all. */
    public function getConvertedSupplementPrice(): ?int
    {
        if ($this->supplementPrice === null) {
            return null;
        }

        return $this->convertedSupplementPrice > 0 ? $this->convertedSupplementPrice : $this->supplementPrice;
    }

    public function setConvertedSupplementPrice(int $price): void
    {
        $this->convertedSupplementPrice = $price;
    }

    public function getBasePriceLabel(): ?string
    {
        return $this->basePriceLabel;
    }

    public function setBasePriceLabel(?string $basePriceLabel): void
    {
        $this->basePriceLabel = $basePriceLabel;
    }

    /**
     * Returns the converted price in cents.
     * Falls back to basePrice if conversion has not been applied yet.
     */
    public function getConvertedPrice(): int
    {
        return $this->convertedPrice > 0 ? $this->convertedPrice : $this->basePrice;
    }

    public function setConvertedPrice(int $price): void
    {
        $this->convertedPrice = $price;
    }

    public function getPriceVariants(): Collection
    {
        return $this->priceVariants;
    }

    public function addPriceVariant(ProductPriceVariant $variant): void
    {
        if (!$this->priceVariants->contains($variant)) {
            $this->priceVariants->add($variant);
            $variant->setProduct($this);
        }
    }

    public function removePriceVariant(ProductPriceVariant $variant): void
    {
        $this->priceVariants->removeElement($variant);
    }

    /** True once this product has more than one price to show — see ProductPriceVariant's class docblock. */
    public function hasPriceVariants(): bool
    {
        return $this->basePriceLabel !== null || !$this->priceVariants->isEmpty();
    }

    /** Falls back to the variant's own raw price if conversion hasn't been applied yet — mirrors getConvertedPrice(). */
    public function getConvertedVariantPrice(ProductPriceVariant $variant): int
    {
        return $this->convertedVariantPrices[$variant->getId()] ?? $variant->getPrice();
    }

    /** @param array<int, int> $convertedVariantPrices keyed by ProductPriceVariant id */
    public function setConvertedVariantPrices(array $convertedVariantPrices): void
    {
        $this->convertedVariantPrices = $convertedVariantPrices;
    }

    public function getCalories(): ?int
    {
        return $this->calories;
    }

    public function setCalories(?int $calories): void
    {
        $this->calories = $calories;
    }

    public function getFat(): ?string
    {
        return $this->fat;
    }

    public function setFat(?string $fat): void
    {
        $this->fat = $fat;
    }

    public function getProtein(): ?string
    {
        return $this->protein;
    }

    public function setProtein(?string $protein): void
    {
        $this->protein = $protein;
    }

    public function getCarbohydrates(): ?string
    {
        return $this->carbohydrates;
    }

    public function setCarbohydrates(?string $carbohydrates): void
    {
        $this->carbohydrates = $carbohydrates;
    }

    public function getSugars(): ?string
    {
        return $this->sugars;
    }

    public function setSugars(?string $sugars): void
    {
        $this->sugars = $sugars;
    }

    public function isNutritionVisible(): bool
    {
        return $this->nutritionVisible;
    }

    public function setNutritionVisible(bool $nutritionVisible): void
    {
        $this->nutritionVisible = $nutritionVisible;
    }

    public function getSpicyLevel(): ?int
    {
        return $this->spicyLevel;
    }

    public function setSpicyLevel(?int $spicyLevel): void
    {
        $this->spicyLevel = $spicyLevel;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    /**
     * Safety net against a dish reaching the public menu priced at €0 —
     * almost always a data-entry slip (a blank price field defaulting to
     * 0, a half-finished AI import row) rather than an intentional free
     * item, so it's held back rather than risk a customer seeing, or
     * ordering, a €0.00 dish. One of menuHiddenReason()'s checks — the
     * single rule the public menu, Smart Waiter (which must never offer a
     * dish the menu itself wouldn't show) and the admin notices all use.
     *
     * $menuSection !== null is exempt: a fixed-price-menu dish is
     * legitimately priced at 0 (its cost is covered by the menu's own
     * price — see $menuSection's docblock), so this only ever gates a
     * normal, individually-priced dish.
     */
    public function isSafeToDisplay(): bool
    {
        return $this->menuSection !== null || $this->basePrice > 0;
    }

    /**
     * Single read-only answer to "is this dish on the public menu?" — null
     * when it is, otherwise the FIRST reason it isn't. Every place that
     * lists dishes goes through it (via isShownOnMenu()): the public menu
     * (Category::getActiveProductsSorted() / getActiveSectionsWithProducts()),
     * Smart Waiter (MenuContextBuilder), the missing-translation checks
     * (ProductRepository::hasAnyMissingTranslation(), AiProductTranslator)
     * and the admin's "not on the menu" notice and banner. Checks: category
     * active, dish active, isSafeToDisplay() (a fixed-price-menu dish is
     * already exempt from the €0 rule there, so this needs no special
     * case), and a translation to show.
     *
     * The translation check is locale-independent on purpose: every
     * template resolves the name as exact locale → restaurant default →
     * translations.first, falling through to whichever translation object
     * it finds first regardless of its own text. A translation ROW existing
     * is therefore not enough — checked and confirmed 2026-09-25 that a row
     * with an empty string name (only reachable today via something writing
     * directly to product_translation/category_translation outside
     * MenuAdminController::saveProduct(), which has required a non-blank
     * name since this same date) used to read as "has a translation" here,
     * so a dish in that state passed this check, showed no admin notice,
     * and rendered on the public menu with a blank name (show.html.twig /
     * _set_menu.html.twig's own `{% if pT %}` has the identical gap — see
     * their own fix, same date). The rule is therefore "has any translation
     * with actual text", for the dish and for its category, not merely
     * "has any translation".
     *
     * Reasons are ordered outermost first (category, dish, price,
     * translation), so a dish in a hidden category reports that even if it
     * is also hidden itself.
     */
    public function menuHiddenReason(): ?MenuHiddenReason
    {
        if (!$this->category->isActive()) {
            return MenuHiddenReason::CategoryHidden;
        }
        if (!$this->active) {
            return MenuHiddenReason::ProductHidden;
        }
        if (!$this->isSafeToDisplay()) {
            return MenuHiddenReason::PriceZero;
        }
        if (!$this->hasMenuName() || !self::hasNamedTranslation($this->category->getTranslations())) {
            return MenuHiddenReason::NoTranslation;
        }

        return null;
    }

    /**
     * Whether this dish has a name the public menu can show — one of
     * menuHiddenReason()'s checks.
     *
     * The restaurant's default language is the one the owner edits (and
     * the one the admin Carta row shows), so when a translation row exists
     * for it, ITS name decides: a blank default-language name hides the
     * dish in every locale, even if an AI/other-language translation has
     * text — otherwise the owner sees a nameless row with no notice while
     * the dish is live in other languages (confirmed 2026-09-25 on a dish
     * with a blank `es` name and a named `en` one). With no row for the
     * default language at all (e.g. it was changed after import), any
     * translation with text is enough — same fallback as
     * getDisplayTranslation().
     */
    public function hasMenuName(): bool
    {
        $default = $this->getTranslation($this->category->getRestaurant()->getDefaultLanguage());
        if ($default !== null) {
            return trim($default->getName()) !== '';
        }

        return self::hasNamedTranslation($this->translations);
    }

    /** @param Collection<int, ProductTranslation|CategoryTranslation> $translations */
    private static function hasNamedTranslation(Collection $translations): bool
    {
        foreach ($translations as $translation) {
            if (trim($translation->getName()) !== '') {
                return true;
            }
        }

        return false;
    }

    public function isShownOnMenu(): bool
    {
        return $this->menuHiddenReason() === null;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function getImportBatch(): ?MenuImportBatch
    {
        return $this->importBatch;
    }

    public function setImportBatch(?MenuImportBatch $importBatch): void
    {
        $this->importBatch = $importBatch;
    }

    public function isNeedsReview(): bool
    {
        return $this->needsReview;
    }

    public function setNeedsReview(bool $needsReview): void
    {
        $this->needsReview = $needsReview;
    }

    public function isImportDuplicate(): bool
    {
        return $this->importDuplicate;
    }

    public function setImportDuplicate(bool $importDuplicate): void
    {
        $this->importDuplicate = $importDuplicate;
    }

    public function getAiConfidence(): ?float
    {
        return $this->aiConfidence;
    }

    public function setAiConfidence(?float $aiConfidence): void
    {
        $this->aiConfidence = $aiConfidence;
    }

    public function getTranslations(): Collection
    {
        return $this->translations;
    }

    public function addTranslation(ProductTranslation $translation): void
    {
        if (!$this->translations->contains($translation)) {
            $this->translations->add($translation);
            $translation->setProduct($this);
        }
    }

    public function removeTranslation(ProductTranslation $translation): void
    {
        $this->translations->removeElement($translation);
    }

    public function getTranslation(string $locale): ?ProductTranslation
    {
        foreach ($this->translations as $translation) {
            if ($translation->getLocale() === $locale) {
                return $translation;
            }
        }

        return null;
    }

    /**
     * Like getTranslation(), but for read-only display: falls back to any
     * other translation this product has (preferring a human-authored one)
     * rather than showing nothing when $preferredLocale is missing — e.g. the
     * restaurant's default language was changed after import and no
     * translation exists for it yet.
     */
    public function getDisplayTranslation(string $preferredLocale): ?ProductTranslation
    {
        $exact = $this->getTranslation($preferredLocale);
        if ($exact !== null) {
            return $exact;
        }

        $fallback = null;
        foreach ($this->translations as $translation) {
            if (!$translation->isAiGenerated()) {
                return $translation;
            }
            $fallback ??= $translation;
        }

        return $fallback;
    }

    public function getIngredientLinks(): Collection
    {
        return $this->ingredientLinks;
    }

    public function addIngredientLink(ProductIngredient $link): void
    {
        if (!$this->ingredientLinks->contains($link)) {
            $this->ingredientLinks->add($link);
            $link->setProduct($this);
        }
    }

    public function removeIngredientLink(ProductIngredient $link): void
    {
        $this->ingredientLinks->removeElement($link);
    }

    /** @return Ingredient[] the restaurant's own private ingredients, in printed/entered order */
    public function getIngredients(): array
    {
        return array_map(static fn (ProductIngredient $link) => $link->getIngredient(), $this->ingredientLinks->toArray());
    }

    public function getGlobalIngredientLinks(): Collection
    {
        return $this->globalIngredientLinks;
    }

    public function addGlobalIngredientLink(ProductGlobalIngredient $link): void
    {
        if (!$this->globalIngredientLinks->contains($link)) {
            $this->globalIngredientLinks->add($link);
            $link->setProduct($this);
        }
    }

    public function removeGlobalIngredientLink(ProductGlobalIngredient $link): void
    {
        $this->globalIngredientLinks->removeElement($link);
    }

    /** @return GlobalIngredient[] the shared-library ingredients, in printed/entered order */
    public function getGlobalIngredients(): array
    {
        return array_map(static fn (ProductGlobalIngredient $link) => $link->getGlobalIngredient(), $this->globalIngredientLinks->toArray());
    }

    /**
     * Resolved, display-ready ingredient names spanning BOTH sources
     * ($ingredientLinks and $globalIngredientLinks), merged by their shared
     * position column so the printed/entered order is respected across the
     * combined list rather than within each source separately (see
     * MenuAdminController::getProduct(), which merges the same way for the
     * admin panel). Each name falls back from $locale to $fallbackLocale to
     * English (the one language the global library always has), then to any
     * name it has in another language, then to the ingredient's raw code if
     * it somehow has no translation at all.
     *
     * $dictionary(sourceLocale, sourceText): ?string, when given, is asked
     * for the AI translation of an ingredient with no native $locale name
     * (see ingredientTranslationSource()) before falling back — the public
     * menu and Smart Waiter pass OwnerTextTranslationService's. Display
     * only: allergens never come from a name (ProductAllergenResolver works
     * on ingredient ids).
     *
     * @param (\Closure(string, string): ?string)|null $dictionary
     * @return string[]
     */
    public function getIngredientNames(string $locale, string $fallbackLocale, ?\Closure $dictionary = null): array
    {
        $names = [];

        foreach ($this->getOrderedIngredients() as $ing) {
            $source = $dictionary !== null ? self::ingredientTranslationSource($ing, $locale, $fallbackLocale) : null;
            $translated = $source !== null ? $dictionary($source[0], $source[1]) : null;
            $names[] = $translated ?? self::ingredientDisplayTranslation($ing, $locale, $fallbackLocale)?->getName() ?? $ing->getCode();
        }

        return $names;
    }

    /**
     * The translation an ingredient's name is shown from: $locale, then
     * $fallbackLocale, then English (the one language the global library
     * always has), then any name it has in another language. Shared by the
     * public menu (getIngredientNames()) and the admin dish editor
     * (MenuAdminController::getProduct()).
     */
    public static function ingredientDisplayTranslation(Ingredient|GlobalIngredient $ingredient, string $locale, string $fallbackLocale): IngredientTranslation|GlobalIngredientTranslation|null
    {
        return $ingredient->getTranslation($locale)
            ?? $ingredient->getTranslation($fallbackLocale)
            ?? $ingredient->getTranslation('en')
            ?? self::anyNamedTranslation($ingredient);
    }

    /**
     * Both ingredient sources ($ingredientLinks and $globalIngredientLinks),
     * merged by their shared position column.
     *
     * @return array<Ingredient|GlobalIngredient>
     */
    public function getOrderedIngredients(): array
    {
        $entries = [];

        foreach ($this->ingredientLinks as $link) {
            $entries[] = ['position' => $link->getPosition(), 'ingredient' => $link->getIngredient()];
        }

        foreach ($this->globalIngredientLinks as $link) {
            $entries[] = ['position' => $link->getPosition(), 'ingredient' => $link->getGlobalIngredient()];
        }

        usort($entries, static fn (array $a, array $b) => $a['position'] <=> $b['position']);

        return array_map(static fn (array $entry) => $entry['ingredient'], $entries);
    }

    /**
     * What an ingredient's AI translation into $locale is made from: null
     * when it already has a native $locale name (never translated), else
     * [sourceLocale, name] — its $defaultLocale name, or its English one
     * when it has none (so an English-only ingredient is translated into
     * the default language too), or else any name it has, in that name's
     * own language. Null when there's nothing to translate from.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function ingredientTranslationSource(Ingredient|GlobalIngredient $ingredient, string $locale, string $defaultLocale): ?array
    {
        if ($ingredient->getTranslation($locale) !== null) {
            return null;
        }

        foreach ([$defaultLocale, 'en'] as $sourceLocale) {
            $name = trim((string) $ingredient->getTranslation($sourceLocale)?->getName());
            if ($name !== '') {
                return [$sourceLocale, $name];
            }
        }

        $any = self::anyNamedTranslation($ingredient);

        return $any !== null ? [$any->getLocale(), trim($any->getName())] : null;
    }

    /** The ingredient's first translation with a non-blank name, in whatever language. */
    private static function anyNamedTranslation(Ingredient|GlobalIngredient $ingredient): IngredientTranslation|GlobalIngredientTranslation|null
    {
        foreach ($ingredient->getTranslations() as $translation) {
            if (trim($translation->getName()) !== '') {
                return $translation;
            }
        }

        return null;
    }

    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function addTag(ProductTag $tag): void
    {
        if (!$this->tags->contains($tag)) {
            $this->tags->add($tag);
        }
    }

    public function removeTag(ProductTag $tag): void
    {
        $this->tags->removeElement($tag);
    }

    public function getAllergenOverrides(): Collection
    {
        return $this->allergenOverrides;
    }

    public function addAllergenOverride(ProductAllergenOverride $override): void
    {
        if (!$this->allergenOverrides->contains($override)) {
            $this->allergenOverrides->add($override);
            $override->setProduct($this);
        }
    }

    public function removeAllergenOverride(ProductAllergenOverride $override): void
    {
        $this->allergenOverrides->removeElement($override);
    }

    public function getAllergenOverride(Allergen $allergen): ?ProductAllergenOverride
    {
        foreach ($this->allergenOverrides as $override) {
            if ($override->getAllergen() === $allergen) {
                return $override;
            }
        }

        return null;
    }
}
