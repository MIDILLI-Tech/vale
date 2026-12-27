<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Newsletter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Newsletter\AutomationService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Newsletter\Entity\AutomationEnrollment;
use ValeApp\Domain\Newsletter\Entity\AutomationSequence;
use ValeApp\Domain\Newsletter\Entity\AutomationStep;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\AutomationRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;

class AutomationServiceTest extends TestCase
{
    private $automations;
    private $subscribers;
    private $mail;
    private $orders;
    private $service;

    protected function setUp(): void
    {
        $this->automations = $this->createStub(AutomationRepositoryInterface::class);
        $this->subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $this->mail        = $this->createStub(MailInterface::class);
        $this->orders      = $this->createStub(OrderRepositoryInterface::class);
        $this->service     = $this->buildService();
    }

    private function buildService(): AutomationService
    {
        return new AutomationService(
            $this->automations,
            $this->subscribers,
            $this->mail,
            $this->orders,
            'http://localhost'
        );
    }

    public function testProcessDueAppliesSegmentation(): void
    {
        $subscriber = new Subscriber('test@example.com', 'token');
        $subscriber->setId(1);
        $subscriber->setUserId(100);
        $subscriber->setStatus('active');

        $enrollment = new AutomationEnrollment(1, 1, 0, new \DateTimeImmutable('-1 hour'));
        $enrollment->setId(1);

        $step = new AutomationStep(1, 0, 60, 'Subject', 'Body');
        $step->setMinOrdersFilter(5);

        $this->automations = $this->createMock(AutomationRepositoryInterface::class);
        $this->mail        = $this->createMock(MailInterface::class);
        $this->orders      = $this->createMock(OrderRepositoryInterface::class);
        $this->service     = $this->buildService();

        $this->automations->method('findDueEnrollments')->willReturn([$enrollment]);
        $this->subscribers->method('findById')->willReturn($subscriber);
        $this->automations->method('findStepsBySequenceId')->willReturn([$step]);

        $this->orders->expects($this->once())
            ->method('countByUserId')
            ->with(100)
            ->willReturn(2); // Less than 5

        $this->mail->expects($this->never())->method('send');
        $this->automations->expects($this->once())->method('updateEnrollment')
            ->with($this->callback(fn ($e) => $enrollment->getStatus() === 'completed'));

        $this->service->processDue();
    }

    /** @return iterable<string, array{0: callable(AutomationStep): void, 1: int}> */
    public static function guestFilters(): iterable
    {
        yield 'minimum spend' => [static fn (AutomationStep $s) => $s->setMinTotalSpendFilter(100.0), 0];
        yield 'maximum spend' => [static fn (AutomationStep $s) => $s->setMaxTotalSpendFilter(0.0), 1];
        yield 'recent buyers' => [static fn (AutomationStep $s) => $s->setMaxDaysSinceLastPurchaseFilter(30), 0];
        yield 'lapsed buyers' => [static fn (AutomationStep $s) => $s->setMinDaysSinceLastPurchaseFilter(30), 1];
    }

    #[DataProvider('guestFilters')]
    public function testGuestsCountAsSubscribersWithoutPurchases(callable $filter, int $mails): void
    {
        $enrollment = new AutomationEnrollment(1, 7, 0, new \DateTimeImmutable('-1 hour'));
        $enrollment->setId(1);
        $step = new AutomationStep(1, 0, 60, 'Subject', 'Body');
        $filter($step);

        $this->mail    = $this->createMock(MailInterface::class);
        $this->service = $this->buildService();
        $this->automations->method('findDueEnrollments')->willReturn([$enrollment]);
        $this->automations->method('findStepsBySequenceId')->willReturn([$step]);
        $this->subscribers->method('findById')->willReturn($this->subscriber('active'));

        $this->mail->expects($this->exactly($mails))->method('send');

        $this->service->processDue();
    }

    public function testProcessDueUsesVariationB(): void
    {
        $subscriber = new Subscriber('test@example.com', 'token');
        $subscriber->setId(1);
        $subscriber->setStatus('active');

        $enrollment = new AutomationEnrollment(1, 1, 0, new \DateTimeImmutable('-1 hour'));
        $enrollment->setId(1);

        $step = new AutomationStep(1, 0, 60, 'Subject A', 'Body A');
        $step->setSubjectB('Subject B');
        $step->setAbTestEnabled(true);
        $step->setVariationBWeight(100); // Force B

        $this->mail    = $this->createMock(MailInterface::class);
        $this->service = $this->buildService();

        $this->automations->method('findDueEnrollments')->willReturn([$enrollment]);
        $this->subscribers->method('findById')->willReturn($subscriber);
        $this->automations->method('findStepsBySequenceId')->willReturn([$step]);

        $this->mail->expects($this->once())
            ->method('send')
            ->with($this->callback(fn ($msg) => $msg->subject === 'Subject B'));

        $this->service->processDue();
    }

    private function sequence(int $id, string $trigger, string $status = 'active'): AutomationSequence
    {
        $sequence = new AutomationSequence('Sequence ' . $id, $trigger, status: $status);
        $sequence->setId($id);

        return $sequence;
    }

    private function subscriber(string $status): Subscriber
    {
        $subscriber = new Subscriber('manual@example.com', 'token');
        $subscriber->setId(7);
        $subscriber->setStatus($status);

        return $subscriber;
    }

    public function testFindManualSequencesListsOnlyStartableOnes(): void
    {
        $this->automations->method('findAllSequences')->willReturn([
            $this->sequence(1, 'subscribe'),
            $this->sequence(2, 'manual'),
            $this->sequence(3, 'manual', 'paused'),
            $this->sequence(4, 'manual'),
        ]);
        $this->automations->method('getStepSummaries')->willReturn([
            1 => ['count' => 1, 'total_minutes' => 0],
            2 => ['count' => 2, 'total_minutes' => 60],
            3 => ['count' => 1, 'total_minutes' => 0],
        ]);

        $ids = array_map(static fn (AutomationSequence $s): ?int => $s->getId(), $this->service->findManualSequences());

        $this->assertSame([2], $ids);
    }

    public function testEnrollManuallyUsesTheFirstStepDelay(): void
    {
        $this->automations = $this->createMock(AutomationRepositoryInterface::class);
        $this->service     = $this->buildService();

        $this->automations->method('findSequenceById')->willReturn($this->sequence(2, 'manual'));
        $this->automations->method('findStepsBySequenceId')->willReturn([new AutomationStep(2, 0, 60, 'Subject', 'Body')]);
        $this->automations->expects($this->once())->method('enroll')
            ->with(2, 7, $this->callback(
                static fn (\DateTimeImmutable $at): bool => abs($at->getTimestamp() - time() - 3600) < 30,
            ))
            ->willReturn(true);

        $this->assertTrue($this->service->enrollManually($this->subscriber('active'), 2));
    }

    #[DataProvider('refusedManualEnrollments')]
    public function testEnrollManuallyRefuses(string $subscriber, string $trigger, string $status, bool $hasStep): void
    {
        $this->automations = $this->createMock(AutomationRepositoryInterface::class);
        $this->service     = $this->buildService();

        $this->automations->method('findSequenceById')->willReturn($this->sequence(2, $trigger, $status));
        $this->automations->method('findStepsBySequenceId')
            ->willReturn($hasStep ? [new AutomationStep(2, 0, 0, 'Subject', 'Body')] : []);
        $this->automations->expects($this->never())->method('enroll');

        $this->assertFalse($this->service->enrollManually($this->subscriber($subscriber), 2));
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function refusedManualEnrollments(): array
    {
        return [
            'pending subscriber'      => ['pending', 'manual', 'active', true],
            'unsubscribed subscriber' => ['unsubscribed', 'manual', 'active', true],
            'automatic trigger'       => ['active', 'subscribe', 'active', true],
            'paused automation'       => ['active', 'manual', 'paused', true],
            'automation without step' => ['active', 'manual', 'active', false],
        ];
    }
}
