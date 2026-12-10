<?php

namespace App\Command;

use App\Entity\Restaurant;
use App\Service\AI\AiKeyScope;
use App\Service\AiAccess;
use App\Service\MenuPreferencesResolver;
use App\Service\MenuTranslationWarmer;
use App\Service\OwnerTextTranslationService;
use App\Service\TranslationAiCallMeter;
use App\Service\TranslationAiUsageCounter;
use App\Service\TranslationDeadline;
use App\Service\WarmTranslationLock;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Translates menus in the background, so customers don't wait for it:
 *
 * 1. First, what a menu's loading screen left "for the next visit" — its
 *    20 s ran out (or the AI failed) before every owner text, category,
 *    tag, dish or ingredient name was translated — in the languages the
 *    restaurant's menu has ALREADY been opened in: the ones it has some
 *    dish, category or owner-text translation in, plus its default
 *    language (English-only ingredient names). Tag translations don't
 *    count: the preset tags come in every language.
 * 2. Then, for a restaurant that pays (pays()), every other public-menu
 *    language (config/languages.php) in advance, so its first visitor in
 *    it doesn't wait either.
 *
 * Exactly what the loading screen does (MenuTranslationWarmer, same AI
 * chain: Groq, then the usual fallback), and the same skips: no AI for a
 * restaurant AiAccess blocks (expired), one whose owner hasn't confirmed
 * the email (its menu is hidden), or one changing its main language.
 *
 * Per run: at most --max-pairs restaurant+language pairs that need work
 * (group 1 before group 2, random order within each, so one that keeps
 * failing can't starve the rest), and no new pair or AI batch once
 * --seconds have passed. Each pair takes the loading screen's own lock
 * (WarmTranslationLock) without waiting: if a visit is translating it right
 * now, it's skipped. A failed batch stays missing and the next run tries
 * again; the run itself always ends OK.
 *
 * Safety net: at most --monthly-calls AI calls per restaurant and calendar
 * month (TranslationAiUsageCounter), counted together with the loading
 * screen's (same cap, MONTHLY_CALLS). Only calls a
 * provider ANSWERED count (TranslationAiCallMeter) — a cut-off or useless
 * answer too, it's paid; a rate limit or network error doesn't. A batch
 * that could go over (TranslationDeadline::CALLS_PER_BATCH) isn't started;
 * the restaurant then waits for next month, logged once per run. The
 * loading screen's 10-minute pause after a failure (WarmTranslationCooldown)
 * doesn't apply here.
 *
 * When one call finds every provider rate limited (Groq and the whole
 * fallback chain), the run stops there — no more batches nor pairs, logged
 * — and the next run tries again.
 *
 * deploy/crontab runs it every 5 minutes under flock -n, so two runs never
 * overlap.
 */
#[AsCommand(
    name: 'app:translations:complete',
    description: 'Completes menu translations in the background: unfinished ones first, then every language for paying restaurants',
)]
final class CompleteTranslationsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface      $em,
        private readonly MenuTranslationWarmer       $warmer,
        private readonly OwnerTextTranslationService $ownerTextTranslationService,
        private readonly WarmTranslationLock         $lock,
        private readonly AiAccess                    $aiAccess,
        private readonly MenuPreferencesResolver     $menuPreferencesResolver,
        private readonly TranslationAiUsageCounter   $usage,
        private readonly TranslationAiCallMeter      $meter,
        private readonly ClockInterface              $clock,
        private readonly LoggerInterface             $logger,
        private readonly AiKeyScope                  $keyScope,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('max-pairs', null, InputOption::VALUE_REQUIRED, 'Max restaurant+language pairs translated this run', 5)
            ->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'No new pair or AI batch after this many seconds', 120)
            ->addOption('monthly-calls', null, InputOption::VALUE_REQUIRED, 'Max AI calls per restaurant and month (the loading screen\'s included)', TranslationAiUsageCounter::MONTHLY_CALLS)
            ->addOption('restaurant', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this restaurant id (repeatable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $maxPairs     = filter_var($input->getOption('max-pairs'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $seconds      = filter_var($input->getOption('seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $monthlyCalls = filter_var($input->getOption('monthly-calls'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $only = [];
        foreach ((array) $input->getOption('restaurant') as $id) {
            $only[] = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        }
        if ($maxPairs === false || $seconds === false || $monthlyCalls === false || in_array(false, $only, true)) {
            $output->writeln('<error>--max-pairs, --seconds and --restaurant must be whole numbers ≥ 1, --monthly-calls ≥ 0.</error>');

            return Command::INVALID;
        }

        $deadline = TranslationDeadline::in($this->clock, (float) $seconds);
        $month = $this->usage->currentMonth();
        $pairs = $this->pairs($only);

        $done = 0;
        /** @var array<int, true> restaurants already reported at the cap this run */
        $capped = [];
        foreach ($pairs as [$restaurantId, $locale, $opened]) {
            if ($done >= $maxPairs || $deadline->isPassed()) {
                break;
            }
            if (isset($capped[$restaurantId])) {
                continue;
            }

            $this->em->clear();
            $this->ownerTextTranslationService->reset();
            $restaurant = $this->em->find(Restaurant::class, $restaurantId);
            if (!$restaurant instanceof Restaurant || !$this->eligible($restaurant, $locale)
                || (!$opened && !$this->pays($restaurant))
                || !$this->warmer->hasAnyMissing($restaurant, $locale, $this->activeCategories($restaurant))
            ) {
                continue;
            }

            $budget = $monthlyCalls - $this->usage->used($restaurantId, $month);
            $this->meter->reset();
            $pairDeadline = $deadline->withCallBudget($budget, $this->meter);
            if ($pairDeadline->isOutOfCalls()) {
                $this->reportCap($output, $restaurantId, $month, $monthlyCalls);
                $capped[$restaurantId] = true;
                continue;
            }

            // Never wait: a deadline already passed = one try.
            if (!$this->lock->acquire($restaurantId, $locale, TranslationDeadline::in($this->clock, 0.0))) {
                $output->writeln(sprintf('r%d %s: a visit is translating it, skipped', $restaurantId, $locale));
                continue;
            }

            $done++;
            // Its own keys, paid or free (pairs() checked every restaurant first).
            $this->keyScope->selectFor($restaurant);
            try {
                $this->warmer->warm($restaurant, $locale, $pairDeadline);
            } catch (\Throwable $e) {
                $this->logger->warning('Background translation failed; the next run tries again.', [
                    'restaurantId' => $restaurantId,
                    'locale'       => $locale,
                    'exception'    => $e,
                ]);
            } finally {
                $this->keyScope->reset();
                $this->lock->release($restaurantId, $locale);
                $this->usage->add($restaurantId, $month, $pairDeadline->callsUsed());
            }

            $this->em->clear();
            $this->ownerTextTranslationService->reset();
            $restaurant = $this->em->find(Restaurant::class, $restaurantId);
            $left = $restaurant instanceof Restaurant && $this->warmer->hasAnyMissing($restaurant, $locale, $this->activeCategories($restaurant));
            $output->writeln(sprintf('r%d %s%s: %s (%d AI calls)', $restaurantId, $locale, $opened ? '' : ' (in advance)', $left ? 'still missing some, next run' : 'complete', $pairDeadline->callsUsed()));

            if ($pairDeadline->isRateLimitedEverywhere()) {
                $output->writeln('Every AI provider is rate limited: run stopped, the next one tries again');
                $this->logger->warning('Background translation: every AI provider rate limited; run stopped, the next run tries again.', [
                    'restaurantId' => $restaurantId,
                    'locale'       => $locale,
                ]);
                break;
            }
            if ($left && $pairDeadline->isOutOfCalls()) {
                $this->reportCap($output, $restaurantId, $month, $monthlyCalls);
                $capped[$restaurantId] = true;
            }
        }

        $output->writeln(sprintf('Pairs translated: %d', $done));

        return Command::SUCCESS;
    }

    /**
     * [restaurantId, locale, opened]: every language already opened (random
     * order), then every other public-menu language of the restaurants that
     * may pay — paid at least once, or a reseller's (random order); whether
     * they pay now is checked per pair (pays()).
     *
     * @param int[] $only
     * @return list<array{0: int, 1: string, 2: bool}>
     */
    private function pairs(array $only): array
    {
        $opened = [];
        foreach ($this->openedPairs() as [$restaurantId, $locale]) {
            if ($only === [] || in_array($restaurantId, $only, true)) {
                $opened[$restaurantId][$locale] = true;
            }
        }

        $first = [];
        foreach ($opened as $restaurantId => $locales) {
            foreach (array_keys($locales) as $locale) {
                $first[] = [$restaurantId, (string) $locale, true];
            }
        }

        $second = [];
        $languages = array_keys($this->menuPreferencesResolver->getLanguages());
        $mayPay = array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT id FROM restaurant WHERE last_paid_at IS NOT NULL OR reseller_id IS NOT NULL ORDER BY id'));
        foreach ($mayPay as $restaurantId) {
            if ($only !== [] && !in_array($restaurantId, $only, true)) {
                continue;
            }
            foreach ($languages as $locale) {
                if (!isset($opened[$restaurantId][$locale])) {
                    $second[] = [$restaurantId, (string) $locale, false];
                }
            }
        }

        shuffle($first);
        shuffle($second);

        return [...$first, ...$second];
    }

    /**
     * Every [restaurantId, locale] the menu has already been opened in.
     *
     * @return list<array{0: int, 1: string}>
     */
    private function openedPairs(): array
    {
        $rows = $this->em->getConnection()->fetchAllNumeric(<<<'SQL'
            SELECT c.restaurant_id, pt.locale FROM product_translation pt
                JOIN product p ON p.id = pt.product_id JOIN category c ON c.id = p.category_id
            UNION
            SELECT c.restaurant_id, ct.locale FROM category_translation ct JOIN category c ON c.id = ct.category_id
            UNION
            SELECT o.restaurant_id, o.locale FROM owner_text_translation o
            UNION
            SELECT r.id, r.default_language FROM restaurant r
            ORDER BY 1, 2
            SQL);

        return array_map(static fn (array $row) => [(int) $row[0], (string) $row[1]], $rows);
    }

    /**
     * Pays now: not blocked (AiAccess — i.e. not expired: its own period,
     * card-renewal grace, archiving and its reseller's own period, see
     * Restaurant::isExpired()) and either has paid at least once, or is a
     * reseller's restaurant (up to date, or isExpired() would say so) that
     * isn't on a card free trial. A restaurant on its own free trial never.
     */
    private function pays(Restaurant $restaurant): bool
    {
        return $this->aiAccess->allows($restaurant, AiAccess::TRANSLATIONS)
            && AiAccess::usesPaidKeys($restaurant);
    }

    private function eligible(Restaurant $restaurant, string $locale): bool
    {
        return $this->menuPreferencesResolver->isLanguageSupported($locale)
            && $this->aiAccess->allows($restaurant, AiAccess::TRANSLATIONS)
            && !$restaurant->isAwaitingEmailConfirmation()
            && $restaurant->getLanguageChangeTo() === null;
    }

    private function reportCap(OutputInterface $output, int $restaurantId, string $month, int $monthlyCalls): void
    {
        $output->writeln(sprintf('r%d: monthly translation AI cap reached (%d calls in %s), waits for next month', $restaurantId, $monthlyCalls, $month));
        $this->logger->warning('Background translation: monthly AI call cap reached; nothing more this month.', [
            'restaurantId' => $restaurantId,
            'month'        => $month,
            'cap'          => $monthlyCalls,
        ]);
    }

    /** @return \App\Entity\Category[] */
    private function activeCategories(Restaurant $restaurant): array
    {
        return $restaurant->getCategories()->filter(fn($c) => $c->isActive())->toArray();
    }
}
