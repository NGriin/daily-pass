<?php

declare(strict_types=1);

namespace DailyPass\Controller;

use DailyPass\Repository\SubscriptionRepository;
use Symfony\Component\HttpFoundation\JsonResponse;

final readonly class HealthController
{
    public function __construct(private SubscriptionRepository $subscriptions) {}

    public function __invoke(): JsonResponse
    {
        $this->subscriptions->assertReady();
        return new JsonResponse(['ready' => true]);
    }
}
