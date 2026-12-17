<?php

namespace Tests\Feature\Api;

use App\Models\Common\Contact;
use App\Models\Document\Document;
use Tests\Feature\FeatureTestCase;

/**
 * Contacts and documents take their permission from the type in the search string,
 * so a request must only reach records of that type.
 */
class TypeScopeTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withExceptionHandling();
    }

    public function testShowShouldNotFindAContactOfAnotherType()
    {
        $vendor = Contact::factory()->vendor()->enabled()->create();

        $this->api()->getJson('api/contacts/' . $vendor->id . '?search=type:customer')->assertNotFound();
        $this->api()->getJson('api/contacts/' . $vendor->email . '?search=type:customer')->assertNotFound();
        $this->api()->getJson('api/contacts/' . $vendor->id . '?search=type:vendor')->assertOk();
    }

    public function testIndexShouldListOnlyThePermittedContactType()
    {
        Contact::factory()->vendor()->enabled()->create();

        $types = $this->api()
            ->getJson('api/contacts?search=' . urlencode('type:customer or type:vendor'))
            ->assertOk()
            ->json('data.*.type');

        $this->assertSame(['customer'], array_values(array_unique($types)));
    }

    public function testWritesShouldNotReachAContactOfAnotherType()
    {
        $vendor = Contact::factory()->vendor()->enabled()->create();

        $this->api()
            ->patchJson('api/contacts/' . $vendor->id . '?search=type:customer', ['type' => 'vendor', 'name' => 'Renamed', 'currency_code' => default_currency()])
            ->assertNotFound();
        $this->api()->getJson('api/contacts/' . $vendor->id . '/disable?search=type:customer')->assertNotFound();
        $this->api()->deleteJson('api/contacts/' . $vendor->id . '?search=type:customer')->assertNotFound();

        $this->assertDatabaseHas('contacts', ['id' => $vendor->id, 'name' => $vendor->name, 'enabled' => 1, 'deleted_at' => null]);
    }

    public function testDocumentsShouldKeepToThePermittedType()
    {
        $bill = Document::factory()->bill()->draft()->create();

        $this->api()->getJson('api/documents/' . $bill->id . '?search=type:invoice')->assertNotFound();
        $this->api()->getJson('api/documents/' . $bill->document_number . '?search=type:invoice')->assertNotFound();
        $this->api()->deleteJson('api/documents/' . $bill->id . '?search=type:invoice')->assertNotFound();

        $types = $this->api()
            ->getJson('api/documents?search=' . urlencode('type:invoice or type:bill'))
            ->assertOk()
            ->json('data.*.type');

        $this->assertNotContains('bill', $types);
        $this->assertDatabaseHas('documents', ['id' => $bill->id, 'deleted_at' => null]);
        $this->api()->getJson('api/documents/' . $bill->id . '?search=type:bill')->assertOk();
    }

    protected function api()
    {
        return $this->withBasicAuth('test@company.com', '123456');
    }
}
