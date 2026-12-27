<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\MembershipController;
use ValeApp\Domain\Membership\Entity\MembershipPlan;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Content\SlugService;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class MembershipControllerValidationTest extends TestCase
{
    private ?MembershipPlan $savedPlan = null;
    /** @var array<string, mixed> */
    private array $flashes = [];

    /** @param array<int, MembershipPlan> $byId */
    private function controller(array $byId = []): MembershipController
    {
        $this->savedPlan = null;
        $this->flashes   = [];

        $plans = $this->createStub(PlanRepositoryInterface::class);
        $plans->method('findById')->willReturnCallback(
            static fn (int $id): ?MembershipPlan => $byId[$id] ?? null,
        );
        $plans->method('save')->willReturnCallback(function (MembershipPlan $plan): MembershipPlan {
            $this->savedPlan = $plan;

            return $plan;
        });

        $slugService = $this->createStub(SlugService::class);
        $slugService->method('unique')->willReturn(new Slug('plan-slug'));
        $slugService->method('generate')->willReturn(new Slug('plan-slug'));

        $session = $this->createStub(SessionManager::class);
        $session->method('flash')->willReturnCallback(function (string $key, mixed $value = null): void {
            $this->flashes[$key] = $value;
        });

        $translator = $this->createStub(Translator::class);
        $translator->method('get')->willReturnCallback(
            static fn (string $key, array $replacements = []): string => strtr($key, $replacements),
        );

        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $subscribers->method('getAllTags')->willReturn([]);

        return new MembershipController(
            translator: $translator,
            twig: $this->createStub(Twig::class),
            plans: $plans,
            slugService: $slugService,
            session: $session,
            subscribers: $subscribers,
        );
    }

    /** @return array<string, mixed> */
    private function body(array $extra = []): array
    {
        return array_merge([
            'name'        => 'Pro Plan',
            'tag'         => 'pro',
            'slug'        => 'pro-plan',
            'description' => 'Pro',
            'price'       => '19.99',
            'interval'    => 'monthly',
            'trial_days'  => '0',
            'trial_price' => '0.00',
            'sort_order'  => '0',
            'is_active'   => '1',
        ], $extra);
    }

    public function testUpdatePreservesGatewayWhenFieldIsOmitted(): void
    {
        $plan = new MembershipPlan('Gold', 'gold', null, '19.99', 'monthly', 'paypal', 'gold', 0, null);
        $plan->setId(7);
        $plan->setPrice('19.99');

        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/membership/plans/7')
            ->withParsedBody($this->body(['name' => 'Gold', 'tag' => 'gold', 'slug' => 'gold']));
        $this->controller([7 => $plan])->update($request, (new ResponseFactory())->createResponse(), ['id' => '7']);

        self::assertInstanceOf(MembershipPlan::class, $this->savedPlan);
        self::assertSame('paypal', $this->savedPlan->getGateway(), 'Editing a plan without the hidden gateway field must keep it.');
    }

    public function testStoreRejectsNegativePrice(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/membership/plans')
            ->withParsedBody($this->body(['price' => '-5']));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedPlan, 'A negative plan price must be rejected.');
        self::assertArrayHasKey('flash_error', $this->flashes);
    }

    public function testStoreRejectsUnknownInterval(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/membership/plans')
            ->withParsedBody($this->body(['interval' => 'fortnightly']));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedPlan, 'An unknown billing interval must be rejected.');
        self::assertArrayHasKey('flash_error', $this->flashes);
    }

    public function testStoreRejectsNegativeTrialDays(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/membership/plans')
            ->withParsedBody($this->body(['trial_days' => '-3']));
        $this->controller()->store($request, (new ResponseFactory())->createResponse());

        self::assertNull($this->savedPlan, 'Negative trial days must be rejected.');
        self::assertArrayHasKey('flash_error', $this->flashes);
    }
}
