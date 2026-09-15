<?php

namespace Tests\Feature\Api;

use App\Models\Auth\User;
use Tests\Feature\FeatureTestCase;

class DocsTest extends FeatureTestCase
{
    public function testGuestsAreSentToLogin()
    {
        $this->withExceptionHandling();

        $this->get('/docs/api')->assertRedirect(route('login'));
        $this->get('/docs/api.json')->assertRedirect(route('login'));
    }

    public function testUsersWithoutApiAccessAreForbidden()
    {
        $this->withExceptionHandling();

        $customer = User::where('email', 'customer@company.com')->first();

        $this->assertFalse($customer->can('read-api'));

        $this->actingAs($customer)->get('/docs/api.json')->assertForbidden();
    }

    public function testDocsPageLoads()
    {
        $this->loginAs()
            ->get('/docs/api')
            ->assertOk()
            ->assertSee('elements-api', false);
    }

    public function testSpecificationDescribesTheApi()
    {
        $spec = $this->loginAs()->get('/docs/api.json')->assertOk()->json();

        $this->assertSame(version('short'), $spec['info']['version']);
        $this->assertSame(['type' => 'http', 'scheme' => 'basic'], $spec['components']['securitySchemes']['http']);

        // created() returns the record with a 201 and a Location header
        $store = $spec['paths']['/items']['post']['responses']['201'];
        $this->assertSame('#/components/schemas/Item', $store['content']['application/json']['schema']['properties']['data']['$ref']);
        $this->assertArrayHasKey('Location', $store['headers']);

        // collect() lists are paginated and take the list parameters
        $index = $spec['paths']['/items']['get'];
        $this->assertArrayHasKey('meta', $index['responses']['200']['content']['application/json']['schema']['properties']);
        $this->assertSame(['X-Company', 'page', 'limit', 'search', 'sort', 'direction'], array_column($index['parameters'], 'name'));

        // Updates are documented as PATCH, and error helpers as their status
        $this->assertArrayHasKey('patch', $spec['paths']['/items/{item}']);
        $this->assertArrayHasKey('400', $spec['paths']['/items/{item}/stock-adjustments']['post']['responses']);

        foreach ($spec['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                foreach ($operation['responses'] as $status => $response) {
                    $schema = $response['content']['application/json']['schema'] ?? null;

                    if (! str_starts_with($status, '2') || ! $schema) {
                        continue;
                    }

                    $this->assertArrayNotHasKey('anyOf', $schema, "$method $path $status");
                    $this->assertNotSame(['type' => 'object'], $schema, "$method $path $status");
                }
            }
        }

        // Paths use the route parameter names, so no two paths are the same template
        $templates = array_map(fn ($path) => preg_replace('/{[^}]+}/', '{}', $path), array_keys($spec['paths']));
        $this->assertSame(array_unique($templates), $templates);
    }
}
