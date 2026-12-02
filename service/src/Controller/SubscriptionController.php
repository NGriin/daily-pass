<?php

declare(strict_types=1);

namespace DailyPass\Controller;

use DailyPass\Request\OptInRequest;
use DailyPass\Service\SubscriptionService;
use DailyPass\Validation\SubscriberIdentifier;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class SubscriptionController
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function optIn(Request $request): JsonResponse
    {
        $subscription = $this->subscriptions->optIn(OptInRequest::fromHttp($request)->subscriberId);
        return new JsonResponse($subscription, $subscription->state === 'PENDING' ? 202 : 200);
    }

    public function status(Request $request): JsonResponse
    {
        $id = SubscriberIdentifier::fromValue($request->query->get('subscriberId'));
        $subscription = $this->subscriptions->status($id);
        return new JsonResponse($subscription ?? ['error' => 'Subscriber not found'], $subscription === null ? 404 : 200);
    }
}
