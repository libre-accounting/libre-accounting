<?php

namespace App\Utilities\ApiDocs;

use App\Abstracts\Http\ApiController;
use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodCallExceptionsExtension;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\NeverType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Resources\Json\ResourceResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Tells the API documentation what the response helpers of ApiController do, which Scramble
 * cannot follow through their untyped arguments: created() and accepted() return the resource
 * they get with a 201 or 202 status and a Location header, and the error helpers never return
 * but throw an HttpException with their status.
 */
class ControllerResponses implements MethodCallExceptionsExtension, MethodReturnTypeExtension
{
    const ERRORS = [
        'errorBadRequest' => 400,
        'errorUnauthorized' => 401,
        'errorForbidden' => 403,
        'errorNotFound' => 404,
        'errorMethodNotAllowed' => 405,
        'errorInternal' => 500,
    ];

    public function shouldHandle(ObjectType $type): bool
    {
        return $type->isInstanceOf(ApiController::class);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        if ($event->name === 'error' || isset(static::ERRORS[$event->name])) {
            return new NeverType;
        }

        $status = match ($event->name) {
            'created' => 201,
            'accepted' => 202,
            default => null,
        };

        $resource = $event->getArg('resource', 1);

        if (
            ! $status
            || ! $resource instanceof ObjectType
            || ! $resource->isInstanceOf(JsonResource::class)
            || $resource->isInstanceOf(ResourceCollection::class)
        ) {
            return null;
        }

        return new Generic(JsonResponse::class, [
            new Generic(ResourceResponse::class, [$resource]),
            new LiteralIntegerType($status),
            new KeyedArrayType([new ArrayItemType_('Location', new StringType)]),
        ]);
    }

    public function getMethodCallExceptions(MethodCallEvent $event): array
    {
        $status = $event->name === 'error'
            ? $event->getArg('statusCode', 1)
            : new LiteralIntegerType(static::ERRORS[$event->name] ?? 0);

        if (! $status instanceof LiteralIntegerType || ! $status->value) {
            return [];
        }

        return [
            new Generic(HttpException::class, [$status, new StringType, new ArrayType]),
        ];
    }
}
