<?php

declare(strict_types=1);

namespace DailyPass\Request;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class JsonRequestBody
{
    public static function decode(Request $request): array
    {
        if ($request->getContentTypeFormat() !== 'json') {
            throw new HttpException(415, 'Expected application/json');
        }
        $input = stream_get_contents($request->getContent(true), 65537);
        if ($input === false || strlen($input) > 65536) {
            throw new HttpException(413, 'Request too large');
        }
        try {
            $object = json_decode($input, depth: 32, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Malformed JSON');
        }
        if (!$object instanceof \stdClass) {
            throw new InvalidArgumentException('Expected a JSON object');
        }
        return get_object_vars($object);
    }
}
