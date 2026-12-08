<?php

namespace App\Tests\Service;

use App\Service\AI\AIFailureReason;
use App\Service\SmartWaiterService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Smart Waiter's total limit (SmartWaiterService::MAX_SECONDS = 25): the
 * needs detection and the answer, every provider tried, end by then. Each
 * request may take only the time left (max_duration); with under 1 s left
 * no other provider starts. Past it the customer gets the usual error
 * (reply null, error true — the chat shows its existing message in their
 * language) and the "camarero caído" alert goes out as for any failure.
 *
 * Fake AI (SmartWaiterFakeAiTrait) and a fake clock that the slow fake
 * providers move on: no real call, no real wait.
 */
final class SmartWaiterTotalTimeLimitTest extends TestCase
{
    use SmartWaiterFakeAiTrait;

    private MockClock $clock;
    private \DateTimeImmutable $start;

    protected function setUp(): void
    {
        $this->fakeAiSetUp();
        $this->clock = new MockClock('2026-12-08 21:00:00');
        $this->start = $this->clock->now();
        $this->fakeClock = $this->clock;
    }

    protected function tearDown(): void
    {
        $this->fakeAiTearDown();
    }

    private function elapsed(): float
    {
        return (float) $this->clock->now()->format('U.u') - (float) $this->start->format('U.u');
    }

    public function testEachRequestGetsOnlyTheTimeLeft(): void
    {
        $this->secondsPerRequest = [self::GROQ => 5];
        $this->replies = [self::GROQ => [['Tenemos croquetas y ensalada.', 'stop']]];

        $result = $this->service()->reply($this->restaurant(), 'es', 'EUR', null, '¿Qué entrantes hay?');

        self::assertFalse($result['error']);
        self::assertSame((float) SmartWaiterService::MAX_SECONDS, $this->detections[0]['maxDuration'], 'the detection: the whole 25 s');
        self::assertSame(20.0, $this->requests[0]['maxDuration'], 'the answer: what the detection left');
    }

    public function testSlowProvidersStopTheChainAtTwentyFiveSeconds(): void
    {
        // Detection on Groq: 12 s. Answer: Groq fails after 12 s more, Gemini
        // gets the last second and is cut off, OpenAI is never asked.
        $this->secondsPerRequest = [self::GROQ => 12, self::GEMINI => 12, self::OPENAI => 12];
        $this->replies = [
            self::GROQ => [[null, 500]],
            self::GEMINI => [['Demasiado tarde.', 'STOP']],
            self::OPENAI => [['Nunca preguntado.', 'stop']],
        ];

        $result = $this->service()->reply($this->restaurant(), 'es', 'EUR', null, '¿Qué entrantes hay?');

        self::assertTrue($result['error']);
        self::assertNull($result['reply']);
        self::assertSame([self::GROQ, self::GEMINI], $this->hosts(), 'OpenAI not started: out of time');
        self::assertSame(1.0, $this->requests[1]['maxDuration']);
        self::assertLessThanOrEqual((float) SmartWaiterService::MAX_SECONDS, $this->elapsed());
        self::assertSame(AIFailureReason::TIMEOUT, $this->logs[0]->getFailureReason());
        self::assertSame(3, $this->logs[0]->getAttemptsCount(), 'Groq, Gemini cut off, OpenAI out of time');
    }

    public function testADetectionThatUsesUpTheTimeLeavesNoAnswerCall(): void
    {
        $this->secondsPerRequest = [self::GROQ => 40];

        $result = $this->service()->reply($this->restaurant(), 'es', 'EUR', null, '¿Hay algo sin gluten?');

        self::assertTrue($result['error']);
        self::assertSame([self::GROQ], array_column($this->detections, 'host'), 'cut off at 25 s, no other provider started');
        self::assertSame([], $this->requests, 'no answer call');
        self::assertSame(25.0, $this->elapsed());
    }

    public function testOutOfTimeSendsTheUsualCamareroCaidoAlert(): void
    {
        /** @var list<Email> $sent */
        $sent = [];
        $this->alertTransport = new class(function (RawMessage $message) use (&$sent): void { $sent[] = $message; }) implements TransportInterface {
            public function __construct(private readonly \Closure $onSend) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                ($this->onSend)($message);

                return null;
            }

            public function __toString(): string
            {
                return 'fake://transport';
            }
        };
        $this->secondsPerRequest = [self::GROQ => 40];
        $restaurant = $this->restaurant();
        $restaurant->setSlug('casa-test');

        $result = $this->service()->reply($restaurant, 'es', 'EUR', null, '¿Qué postres hay?');

        self::assertTrue($result['error']);
        self::assertCount(1, $sent, 'the platform alert (the test restaurant has no owners)');
        self::assertStringContainsString('Smart Waiter caído', $sent[0]->getSubject());
        self::assertStringContainsString('timeout', $sent[0]->getTextBody());
    }
}
