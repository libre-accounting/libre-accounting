<?php

namespace App\Utilities\ApiDocs;

use Dedoc\Scramble\Infer\Extensions\AnyMethodReturnTypeExtension;
use Dedoc\Scramble\Infer\Extensions\Event\AnyMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\StaticMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\StaticMethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Tells the API documentation that the collect() list scope returns a paginator,
 * which it always does for API requests, so list endpoints show their links and meta.
 */
class CollectScope implements AnyMethodReturnTypeExtension, StaticMethodReturnTypeExtension
{
    public function shouldHandle(string $name): bool
    {
        return $this->hasCollectScope($name);
    }

    public function getStaticMethodReturnType(StaticMethodCallEvent $event): ?Type
    {
        if ($event->name !== 'collect') {
            return null;
        }

        return $this->paginatorOf(new ObjectType($event->callee));
    }

    public function getMethodReturnType(AnyMethodCallEvent $event): ?Type
    {
        $query = $event->getInstance();

        if (
            $event->name !== 'collect'
            || ! $query instanceof ObjectType
            || ! ($query->isInstanceOf(Builder::class) || $query->isInstanceOf(Relation::class))
        ) {
            return null;
        }

        $model = (new TypeWalker)->first($query, fn (Type $type) => $type->isInstanceOf(Model::class));

        if (! $model instanceof ObjectType || ! $this->hasCollectScope($model->name)) {
            return null;
        }

        return $this->paginatorOf($model);
    }

    private function hasCollectScope(string $class): bool
    {
        return is_a($class, Model::class, true) && method_exists($class, 'scopeCollect');
    }

    private function paginatorOf(ObjectType $model): Generic
    {
        return new Generic(LengthAwarePaginator::class, [new IntegerType, $model]);
    }
}
