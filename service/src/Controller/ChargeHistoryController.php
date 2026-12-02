<?php

declare(strict_types=1);

namespace DailyPass\Controller;

use DailyPass\Repository\BillingRepository;
use DailyPass\Validation\SubscriberIdentifier;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class ChargeHistoryController
{
    public function __construct(private BillingRepository $billing) {}

    public function __invoke(Request $request): JsonResponse
    {
        $id = SubscriberIdentifier::fromValue($request->query->get('subscriberId'));
        return new JsonResponse(['charges' => $this->billing->history($id)]);
    }
}
