<?php
declare(strict_types=1);

use DailyPass\Kernel;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__).'/vendor/autoload.php';

$request = Request::createFromGlobals();
$kernel = new Kernel('prod', false);
try {
    $response = $kernel->handle($request, catch: false);
} catch (HttpExceptionInterface $error) {
    $status = $error->getStatusCode();
    $response = new JsonResponse(['error' => JsonResponse::$statusTexts[$status] ?? 'Request failed'], $status, $error->getHeaders());
} catch (InvalidArgumentException|BadRequestException $error) {
    $response = new JsonResponse(['error' => 'Invalid request'], 400);
} catch (Throwable $error) {
    error_log('Daily Pass request failed ('.$error::class.')');
    $response = new JsonResponse(['error' => 'Service temporarily unavailable'], 503);
}
$response->send();
