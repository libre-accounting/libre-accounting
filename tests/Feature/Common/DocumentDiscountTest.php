<?php

namespace Tests\Feature\Common;

use App\Jobs\Document\CreateDocument;
use App\Jobs\Document\UpdateDocument;
use App\Models\Common\Item;
use App\Models\Document\Document;
use App\Models\Setting\Tax;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;

class DocumentDiscountTest extends FeatureTestCase
{
    public function testSavingAnUntouchedDocumentShouldKeepItsDiscount()
    {
        $taxes = ['tax_ids' => [
            (string) Tax::factory()->normal()->enabled()->create(['rate' => 21])->id,
            (string) Tax::factory()->withholding()->enabled()->create(['rate' => 15])->id,
        ]];

        // Where the settings offer a discount, the one on the document, the lines by price and the amount
        $cases = [
            ['total', $this->percentage(10), [1000 => []], 900],
            ['total', $this->percentage(2.5), [1000 => []], 975],
            ['total', $this->fixed(10), [100 => $taxes, 60 => $taxes], 159],
            ['total', $this->fixed(10), [-100 => $taxes, -60 => $taxes], -159],
            ['both', $this->percentage(10), [100 => $this->fixed(20), 60 => []], 126],
            ['both', [], [1000 => $this->percentage(2.5)], 975],
            ['both', [], [100 => $this->fixed(10.5)], 89.5],
            // Entered through the API or before the setting was changed
            ['total', [], [1000 => $this->percentage(2.5)], 975],
            ['item', $this->percentage(10), [1000 => []], 900],
            ['no', $this->fixed(10), [100 => $this->percentage(10)], 80],
        ];

        foreach ($cases as $case => [$location, $discount, $lines, $amount]) {
            setting()->set('localisation.discount_location', $location);
            setting()->save();

            foreach (['invoice', 'bill'] as $type) {
                $request = $this->request($type, $lines, $discount);
                $document = $this->dispatch(new CreateDocument($request));

                if ($type === 'bill') {
                    $this->forgetDiscount($document);
                }

                $before = $this->storedAmounts($document);

                $this->saveUntouched($document, $request);

                $this->assertEquals($amount, $before['amount'], 'Case ' . $case . ', ' . $type);
                $this->assertEquals($before, $this->storedAmounts($document), 'Case ' . $case . ', ' . $type);
            }
        }
    }

    public function testAPercentageFromAkaunting2ShouldStayOne()
    {
        $request = $this->request('invoice', [1000 => $this->percentage(10)]);
        $invoice = $this->dispatch(new CreateDocument($request));

        DB::table('document_items')->where('document_id', $invoice->id)->update(['discount_type' => 'normal']);

        $this->saveUntouched($invoice, $request);

        $this->assertEquals(900, $this->storedAmounts($invoice)['amount']);
    }

    public function testOnlyAnUpdateWithLinesShouldChangeTheDiscount()
    {
        $request = $this->request('invoice', [1000 => []], $this->percentage(2.5));
        $invoice = $this->dispatch(new CreateDocument($request));

        $this->dispatch(new UpdateDocument($invoice, $this->fixed(50) + Arr::except($request, 'items')));

        $invoice = Document::find($invoice->id);

        $this->assertEquals([975, 'percentage', 2.5], [$invoice->amount, $invoice->discount_type, $invoice->discount]);

        $this->dispatch(new UpdateDocument($invoice, Arr::except($request, ['discount', 'discount_type'])));

        $invoice = Document::find($invoice->id);

        $this->assertEquals([1000, null, 0], [$invoice->amount, $invoice->discount_type, $invoice->discount]);
    }

    public function testItShouldPrintDiscountsAsEntered()
    {
        setting()->set('localisation.discount_location', 'both');
        setting()->save();

        $lines = [1000 => $this->percentage(2.5), 100 => $this->fixed(10.5)];

        $invoice = $this->dispatch(new CreateDocument($this->request('invoice', $lines, $this->percentage(7.5))));

        foreach ([true, false] as $stored) {
            if (! $stored) {
                $this->forgetDiscount($invoice);
            }

            $this->loginAs()
                ->get(route('invoices.show', $invoice->id))
                ->assertSee('2.5%')
                ->assertSee('$10.50')
                ->assertSee('Discount (7.5%)');
        }

        // Exactly 10%, but it was entered as an amount
        $invoice = $this->dispatch(new CreateDocument($this->request('invoice', $lines, $this->fixed(106.45))));

        $this->loginAs()
            ->get(route('invoices.show', $invoice->id))
            ->assertSee('$106.45')
            ->assertDontSee('Discount (');
    }

    protected function percentage($rate): array
    {
        return ['discount' => $rate, 'discount_type' => 'percentage'];
    }

    protected function fixed($rate): array
    {
        return ['discount' => $rate, 'discount_type' => 'fixed'];
    }

    protected function request(string $type, array $lines, array $discount = []): array
    {
        $item = Item::factory()->enabled()->create();

        return Document::factory()->$type()->draft()->raw($discount + [
            'items' => collect($lines)->map(fn ($line, $price) => $line + [
                'item_id' => $item->id,
                'name' => $item->name,
                'quantity' => ($price < 0) ? -1 : 1,
                'price' => abs($price),
            ])->values()->all(),
        ]);
    }

    /**
     * Open the edit form and send what it loads, the way documents.js does.
     */
    protected function saveUntouched(Document $document, array $request): void
    {
        $route = Str::plural($document->type);
        $loaded = Arr::except($request, ['discount', 'discount_type']);

        $page = $this->loginAs()->get(route($route . '.edit', $document->id))->assertOk()->getContent();

        foreach (['discount', 'discount_type'] as $name) {
            if (preg_match('/name="' . $name . '"\s+id="' . $name . '"\s+value="([^"]+)"/', $page, $matches)) {
                $loaded[$name] = $matches[1];
            }
        }

        preg_match('/var document_items = (.+);/', $page, $matches);

        $loaded['items'] = array_map(fn ($item) => [
            'discount' => $item['discount_rate'],
        ] + Arr::only($item, ['item_id', 'name', 'quantity', 'price', 'tax_ids', 'discount_type']), json_decode($matches[1], true));

        $this->loginAs()
            ->patch(route($route . '.update', $document->id), $loaded + ['discount_type' => 'percentage'])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    /**
     * Leave only the amount the discount came to, as in a document from before the discount was stored.
     */
    protected function forgetDiscount(Document $document): void
    {
        DB::table('documents')->where('id', $document->id)->update(['discount_type' => null, 'discount_rate' => null]);
    }

    protected function storedAmounts(Document $document): array
    {
        $rows = fn ($table, $columns) => DB::table($table)->where('document_id', $document->id)->orderBy('id')->get($columns)->all();

        return [
            'amount' => DB::table('documents')->where('id', $document->id)->value('amount'),
            'items' => $rows('document_items', ['price', 'quantity', 'total', 'tax', 'discount_type', 'discount_rate']),
            'taxes' => $rows('document_item_taxes', ['name', 'amount']),
            'totals' => $rows('document_totals', ['code', 'amount']),
        ];
    }
}
