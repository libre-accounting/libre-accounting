<?php

namespace App\Providers;

use App\Utilities\ApiDocs\ValidationRules;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type as SchemaType;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ServiceProvider;

class ApiDocs extends ServiceProvider
{
    /**
     * Add to the generated API documentation what Scramble cannot read from the
     * controllers: the version, Basic auth, the company header and list parameters.
     *
     * @return void
     */
    public function boot()
    {
        Scramble::configure()
            // Update routes take PUT and PATCH alike; document them as PATCH.
            ->preferPatchMethod()
            ->withRuleTransformers(ValidationRules::class)
            ->withDocumentTransformers(function (OpenApi $openApi) {
                $openApi->info
                    ->setVersion(version('short'))
                    ->setDescription(file_get_contents(resource_path('docs/api.md')));

                $openApi->secure(SecurityScheme::http('basic'));
            })
            ->withOperationTransformers(function (Operation $operation, RouteInfo $route) {
                $this->useRouteParameterNames($operation, $route);

                $this->addParameters($operation, $this->parameters($route));
            });
    }

    /**
     * Name path parameters as the route does. Scramble takes the names of the action's
     * arguments, so show($id) would document /items/{id} next to /items/{item}.
     */
    protected function useRouteParameterNames(Operation $operation, RouteInfo $route): void
    {
        $names = $route->route->parameterNames();

        $parameters = array_values(array_filter(
            $operation->parameters,
            fn ($parameter) => $parameter instanceof Parameter && $parameter->in === 'path'
        ));

        $renames = [];

        foreach ($parameters as $position => $parameter) {
            $name = $names[$position] ?? null;

            if (! $name || $name === $parameter->name) {
                continue;
            }

            $renames['{' . $parameter->name . '}'] = '{' . $name . '}';

            $parameter->setName($name);
        }

        // strtr() renames all at once, so one rename cannot catch another's result
        $operation->setPath(strtr($operation->path, $renames));
    }

    /**
     * @return Parameter[]
     */
    protected function parameters(RouteInfo $route): array
    {
        $parameters = [
            $this->parameter('header', 'X-Company', new IntegerType, 'The company to work in, unless `company_id` is in the query. Without either, the first enabled company of the user.'),
        ];

        $paginator = $this->paginator($route);

        if (! $paginator) {
            return $parameters;
        }

        $parameters[] = $this->parameter('query', 'page', (new IntegerType)->setMin(1), 'The page to return.');
        $parameters[] = $this->parameter('query', 'limit', (new IntegerType)->setMin(1), 'Records per page. Defaults to the list limit in the company settings, 25 out of the box.');

        // Every paginated index action lists through the collect() scope, which reads these too.
        if ($route->methodName() === 'index') {
            $parameters[] = $this->parameter('query', 'search', new StringType, 'A search string, such as `name:"Acme Ltd" enabled:1`. The introduction has the syntax.' . $this->searchKeys($paginator));
            $parameters[] = $this->parameter('query', 'sort', new StringType, 'The column to sort by. Send `direction` with it.');
            $parameters[] = $this->parameter('query', 'direction', (new StringType)->enum(['asc', 'desc']), 'The sort direction.');
        }

        return $parameters;
    }

    protected function parameter(string $in, string $name, SchemaType $type, string $description): Parameter
    {
        return Parameter::make($name, $in)
            ->setSchema(Schema::fromType($type))
            ->description($description);
    }

    protected function paginator(RouteInfo $route): ?Type
    {
        $type = $route->getReturnType();

        return $type ? (new TypeWalker)->first($type, fn (Type $type) => $type->isInstanceOf(LengthAwarePaginator::class)) : null;
    }

    /**
     * The keys the listed model's search string takes, as the search-string config and the model define them.
     */
    protected function searchKeys(Type $paginator): string
    {
        // CollectScope types the paginator as LengthAwarePaginator<int, Model>
        $model = $paginator instanceof Generic ? ($paginator->templateTypes[1] ?? null) : null;

        if (! $model instanceof ObjectType || ! method_exists($model->name, 'getSearchStringManager')) {
            return '';
        }

        $rules = (new $model->name)->getSearchStringManager()->getColumnRules();

        $keys = $rules->flatMap(function ($rule) {
            // Rules hold their key as a pattern: /^name$/, or /^(invoiced_at|billed_at)$/ to take several
            $names = explode('|', trim(stripslashes(trim($rule->key, '/^$')), '()'));

            $kind = $rule->date ? ' (date)' : ($rule->boolean ? ' (boolean)' : '');

            return array_map(fn ($name) => '`' . $name . '`' . $kind, $names);
        })->unique();

        $text = ' Keys: ' . $keys->implode(', ') . '.';

        $searchables = $rules->filter->searchable->keys();

        if ($searchables->isNotEmpty()) {
            $text .= ' Words without a key search ' . $searchables->map(fn ($column) => '`' . $column . '`')->implode(', ') . '.';
        }

        return $text;
    }

    /**
     * Add the parameters the operation does not document yet.
     *
     * @param  Parameter[]  $parameters
     */
    protected function addParameters(Operation $operation, array $parameters): void
    {
        $documented = collect($operation->parameters)
            ->filter(fn ($parameter) => $parameter instanceof Parameter)
            ->map(fn (Parameter $parameter) => $parameter->in . ':' . $parameter->name);

        $operation->addParameters(array_values(array_filter(
            $parameters,
            fn (Parameter $parameter) => ! $documented->contains($parameter->in . ':' . $parameter->name)
        )));
    }
}
