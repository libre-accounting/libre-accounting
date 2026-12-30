<?php

namespace Tests\Feature\Common;

use App\Jobs\Document\CreateDocument;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class ContactsTest extends FeatureTestCase
{
    #[DataProvider('types')]
    public function testRecurringTemplateShouldFollowItsContact(string $type, string $group, string $types, string $document_type): void
    {
        $this->loginAs();

        $contact = Contact::factory()->$type()->enabled()->create();

        $template = $this->dispatch(new CreateDocument(Document::factory()->$document_type()->items()->recurring()->raw([
            'contact_id' => $contact->id,
            'contact_name' => $contact->name,
            'contact_phone' => $contact->phone,
            'contact_city' => 'Madrid',
        ])));

        // Switching the contact off and on says nothing about its name or address
        $before = $template->fresh()->getAttributes();

        foreach (['disable' => false, 'enable' => true] as $action => $enabled) {
            $this->get(route("$types.$action", $contact->id))->assertJson(['success' => true]);
            $this->assertSame($enabled, (bool) $contact->fresh()->enabled);

            $this->post(route('bulk-actions.action', [$group, $types]), ['handle' => $action, 'selected' => [$contact->id]]);
            $this->assertSame($enabled, (bool) $contact->fresh()->enabled);

            $this->api()->getJson("api/contacts/{$contact->id}/$action?search=type:$type")->assertOk();
            $this->assertSame($enabled, (bool) $contact->fresh()->enabled);
        }

        $this->assertSame($before, $template->fresh()->getAttributes());

        // An API client may leave fields out, and those stay
        $required = ['type' => $type, 'name' => 'New name', 'currency_code' => $contact->currency_code];

        $this->api()->patchJson("api/contacts/{$contact->id}?search=type:$type", $required)->assertOk();

        $this->assertDatabaseHas('documents', [
            'id' => $template->id,
            'contact_name' => 'New name',
            'contact_phone' => $contact->phone,
            'contact_city' => 'Madrid',
        ]);

        // The form sends them all, and an empty one empties it
        $this->patch(route("$types.update", $contact->id), $required + ['phone' => '', 'city' => 'Valencia'])->assertJson(['success' => true]);

        $this->assertDatabaseHas('documents', [
            'id' => $template->id,
            'contact_phone' => null,
            'contact_city' => 'Valencia',
        ]);
    }

    public static function types(): array
    {
        return [
            'customer' => ['customer', 'sales', 'customers', 'invoice'],
            'vendor' => ['vendor', 'purchases', 'vendors', 'bill'],
        ];
    }

    protected function api()
    {
        return $this->withBasicAuth('test@company.com', '123456');
    }
}
