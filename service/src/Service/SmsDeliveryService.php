<?php

declare(strict_types=1);

namespace DailyPass\Service;

use DailyPass\Carrier\CarrierApiClient;
use DailyPass\Carrier\CarrierRequestException;
use DailyPass\Repository\SmsOutboxRepository;

final readonly class SmsDeliveryService
{
    public function __construct(private SmsOutboxRepository $outbox, private CarrierApiClient $carrier) {}

    public function flush(): int
    {
        $sent = 0;
        for ($i = 0; $i < 50; ++$i) {
            $message = $this->outbox->reserveNext();
            if ($message === null) {
                break;
            }
            try {
                $reply = $this->carrier->call('/sms/send', [
                    'destinationAddresses' => [$message->subscriberId],
                    'message' => $message->text,
                    'version' => '1.0',
                    'sourceAddress' => getenv('SMS_SOURCE') ?: '7700',
                    'encoding' => '0',
                ]);
                $code = $reply['statusCode'];
            } catch (CarrierRequestException) {
                $code = 'UNKNOWN';
            }
            if ($code === 'S1000') {
                $this->outbox->markSent($message);
                ++$sent;
            } else {
                $retry = in_array($code, ['UNKNOWN', 'E1318', 'E1326'], true) && $message->attempts < 5;
                $safeCode = preg_match('/^[ES][0-9]{4}$/D', $code) ? $code : 'UNKNOWN';
                $this->outbox->recordFailure($message, $safeCode, 2 ** $message->attempts, $retry);
            }
        }
        return $sent;
    }
}
