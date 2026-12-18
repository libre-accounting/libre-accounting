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

    public function testSpecificationDescribesRequestBodies()
    {
        $spec = $this->loginAs()->get('/docs/api.json')->assertOk()->json();

        $schema = fn (string $name) => $spec['components']['schemas']['App.Http.Requests.' . $name]['properties'];

        // Updates whose rules read the route model, and settings, whose rules are for the web pages
        foreach (['/documents/{document}' => 'patch', '/transactions/{transaction}' => 'patch', '/settings' => 'post', '/settings/{setting}' => 'patch'] as $path => $method) {
            $this->assertArrayHasKey('requestBody', $spec['paths'][$path][$method], "$method $path");
        }

        $settings = $spec['paths']['/settings']['post']['requestBody']['content']['application/json']['schema']['allOf'][1];
        $this->assertSame(['key'], $settings['required']);
        $this->assertArrayHasKey('value', $settings['properties']);

        // Document lines and the fields the jobs read without rules
        $document = $schema('Document.Document');
        $line = $document['items']['items'];
        $this->assertSame(['name', 'price', 'quantity'], $line['required']);
        $this->assertSame('number', $line['properties']['quantity']['type']);
        $this->assertSame(['integer', 'null'], $line['properties']['item_id']['type']);
        $this->assertSame('integer', $line['properties']['tax_ids']['items']['type']);
        $this->assertSame(['percentage', 'fixed', null], $line['properties']['discount_type']['enum']);
        $this->assertSame(['percentage', 'fixed', null], $document['discount_type']['enum']);

        foreach (['description', 'discount'] as $field) {
            $this->assertArrayHasKey($field, $line['properties']);
        }

        foreach (['discount', 'contact_email', 'contact_tax_number', 'contact_address', 'contact_country', 'notes'] as $field) {
            $this->assertArrayHasKey($field, $document);
        }

        // Enums
        $this->assertSame(['draft', 'sent', 'viewed', 'received', 'partial', 'paid', 'cancelled'], $document['status']['enum']);
        $this->assertSame(['customer', 'vendor'], $schema('Common.Contact')['type']['enum']);
        $this->assertSame(['product', 'service'], $schema('Common.Item')['type']['enum']);
        $this->assertSame(['income', 'expense', 'item', 'other'], $schema('Setting.Category')['type']['enum']);
        $this->assertStringContainsString('offline-payments.methods', $schema('Banking.Transaction')['payment_method']['description']);

        // Amounts are numbers; amount:0 and gte:0 let zero through
        $transaction = $schema('Banking.Transaction');
        $this->assertSame(['type' => 'number', 'minimum' => 0], $transaction['amount']);
        $this->assertSame('number', $transaction['currency_rate']['type']);
        $this->assertSame('number', $document['amount']['type']);
        $this->assertSame('number', $line['properties']['price']['type']);
        $this->assertArrayNotHasKey('minimum', $line['properties']['price']);
        $this->assertSame(['number', 'null'], $schema('Common.Item')['sale_price']['type']);

        // Dates are sent as Y-m-d H:i:s, which is not ISO 8601; Y-m-d stays a date
        $this->assertArrayNotHasKey('format', $document['issued_at']);
        $this->assertStringContainsString('ISO 8601', $document['issued_at']['description']);
        $this->assertSame('date', $schema('Banking.Transfer')['transferred_at']['format']);
    }

    public function testSearchParametersListTheirKeys()
    {
        $spec = $this->loginAs()->get('/docs/api.json')->assertOk()->json();

        $search = fn (string $path) => collect($spec['paths'][$path]['get']['parameters'])->firstWhere('name', 'search')['description'];

        $documents = $search('/documents');
        $this->assertStringContainsString('`document_number`', $documents);
        $this->assertStringContainsString('`invoiced_at` (date), `billed_at` (date)', $documents);
        $this->assertStringContainsString('`recurring` (boolean)', $documents);
        $this->assertStringContainsString('Words without a key search `type`, `document_number`', $documents);

        // Lists of a relation take the keys of the related model, not of the user
        $this->assertStringContainsString('`domain`', $search('/companies'));
        $this->assertStringNotContainsString('`email`', $search('/dashboards'));
    }
}
