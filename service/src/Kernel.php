<?php

declare(strict_types=1);

namespace DailyPass;

use DailyPass\Carrier\CarrierApiClient;
use DailyPass\Config\BillingConfiguration;
use DailyPass\Config\CarrierApplicationId;
use DailyPass\Controller\CarrierWebhookController;
use DailyPass\Controller\ChargeHistoryController;
use DailyPass\Controller\HealthController;
use DailyPass\Controller\SubscriptionController;
use DailyPass\Database\ConnectionFactory;
use DailyPass\Database\TransactionManager;
use DailyPass\Migration\DatabaseMigrator;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    private function configureContainer(ContainerConfigurator $config): void
    {
        $config->extension('framework', [
            'secret' => '%env(trim:file:APP_SECRET_FILE)%',
            'http_method_override' => false,
        ]);
        $services = $config->services();
        $services->defaults()->autowire();
        $services->set(BillingConfiguration::class)->factory([BillingConfiguration::class, 'fromEnvironment'])->public();
        $services->set(Connection::class)->factory([ConnectionFactory::class, 'connect'])->public();
        $services->set(CarrierApplicationId::class)->factory([CarrierApplicationId::class, 'fromEnvironment'])->public();
        $services->set(CarrierApiClient::class)->factory([CarrierApiClient::class, 'fromEnvironment'])->public();
        $services->set(TransactionManager::class)->public();
        $services->set(DatabaseMigrator::class)->public();
        $services->load('DailyPass\\Repository\\', __DIR__.'/Repository/')->public();
        $services->load('DailyPass\\Service\\', __DIR__.'/Service/')->public();
        $services->load('DailyPass\\Controller\\', __DIR__.'/Controller/')->tag('controller.service_arguments');
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('health', '/health')->methods(['GET'])->controller(HealthController::class);
        $routes->add('optIn', '/subscriptions')->methods(['POST'])->controller([SubscriptionController::class, 'optIn']);
        $routes->add('status', '/status')->methods(['GET'])->controller([SubscriptionController::class, 'status']);
        $routes->add('charges', '/charges')->methods(['GET'])->controller(ChargeHistoryController::class);
        $routes->add('notification', '/webhooks/subscription')->methods(['POST'])->controller([CarrierWebhookController::class, 'notification']);
        $routes->add('mo', '/webhooks/mo')->methods(['POST'])->controller([CarrierWebhookController::class, 'incomingSms']);
    }
}
