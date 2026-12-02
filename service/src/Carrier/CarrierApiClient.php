<?php

declare(strict_types=1);

namespace DailyPass\Carrier;

use DailyPass\Config\CarrierApplicationId;
use DailyPass\Config\LocalSecrets;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CarrierApiClient
{
    public function __construct(
        private HttpClientInterface $http,
        private string $baseUrl,
        private string $applicationId,
        #[\SensitiveParameter] private string $password,
    ) {}

    public static function fromEnvironment(CarrierApplicationId $applicationId): self
    {
        return new self(
            HttpClient::create(['timeout' => 3.0, 'max_duration' => 5.0, 'max_redirects' => 0]),
            getenv('CARRIER_URL') ?: 'http://platform-mock:8080',
            $applicationId->value,
            LocalSecrets::read('CARRIER_PASSWORD', 'password'),
        );
    }

    public function call(string $path, array $body): array
    {
        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/').$path, [
                'json' => ['applicationId' => $this->applicationId, 'password' => $this->password] + $body,
            ]);
            $data = $response->toArray();
        } catch (ExceptionInterface) {
            // HTTP exceptions can include upstream body fragments. Do not retain or log them.
            throw new CarrierRequestException('Carrier response unavailable');
        }
        if (!isset($data['statusCode']) || !is_string($data['statusCode'])) {
            throw new CarrierRequestException('Invalid carrier response');
        }
        return $data;
    }
}
