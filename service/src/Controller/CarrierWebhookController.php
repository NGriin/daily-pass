<?php

declare(strict_types=1);

namespace DailyPass\Controller;

use DailyPass\Config\CarrierApplicationId;
use DailyPass\Request\IncomingSmsRequest;
use DailyPass\Request\JsonRequestBody;
use DailyPass\Request\SubscriptionNotificationRequest;
use DailyPass\Service\SubscriptionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class CarrierWebhookController
{
    public function __construct(private SubscriptionService $subscriptions, private CarrierApplicationId $applicationId) {}

    public function notification(Request $request): JsonResponse
    {
        $notification = SubscriptionNotificationRequest::fromPayload(JsonRequestBody::decode($request), $this->applicationId);
        return new JsonResponse($this->subscriptions->receiveNotification($notification));
    }

    public function incomingSms(Request $request): JsonResponse
    {
        $sms = IncomingSmsRequest::fromPayload(JsonRequestBody::decode($request), $this->applicationId);
        return new JsonResponse($this->subscriptions->receiveSms($sms));
    }
}
