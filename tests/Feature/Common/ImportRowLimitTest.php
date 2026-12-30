<?php

namespace Tests\Feature\Common;

use App\Models\Common\Item;
use App\Models\Setting\Tax;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class ImportRowLimitTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAs();

        // One import a minute is allowed
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    #[DataProvider('getExtensions')]
    public function testItShouldRefuseMoreRowsThanItReads(string $extension)
    {
        $response = $this->import('taxes', ['taxes' => $this->getTaxes(1001)], $extension)
            ->assertOk()
            ->assertJson(['success' => false]);

        $this->get($response->json('redirect'))
            ->assertOk()
            ->assertSee('Sheet \"taxes\" has 1001 rows, but only 1000 can be imported at a time.', false);

        $this->assertSame(0, Tax::count());
    }

    public static function getExtensions(): array
    {
        return [['xlsx'], ['xls']];
    }

    public function testItShouldImportAsManyRowsAsItAllows()
    {
        $this->import('taxes', ['taxes' => $this->getTaxes(1000)])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(1000, Tax::count());
        $this->assertTrue(Tax::where('name', 'Tax 1000')->exists());
    }

    /**
     * The library reads in chunks and stops at the limit, even if the last row would begin the next chunk.
     */
    public function testItShouldImportTheLastRowOfAnyLimit()
    {
        config(['excel.imports.row_limit' => 5, 'excel.imports.chunk_size' => 2]);

        $this->import('taxes', ['taxes' => $this->getTaxes(5)])->assertJson(['success' => true]);

        $this->assertSame(5, Tax::count());
    }

    public function testItShouldNotCountRowsThatOnlyHaveAFormat()
    {
        $this->import('taxes', ['taxes' => $this->getTaxes(3)], formatted_rows: 5000)
            ->assertJson(['success' => true]);

        $this->assertSame(3, Tax::count());
    }

    public function testItShouldFindRowsBelowEmptyOnes()
    {
        $rows = array_replace(array_fill(0, 1500, [null, null, null, null]), $this->getTaxes(3));
        $rows[] = ['Tax at the end', 'normal', 5, true];

        $this->import('taxes', ['taxes' => $rows], formatted_rows: 9000)->assertJson([
            'success' => false,
            'message' => 'Error: Sheet "taxes" has 1500 rows, but only 1000 can be imported at a time. Please, split the file.',
        ]);

        $this->assertSame(0, Tax::count());
    }

    public function testItShouldCheckEverySheet()
    {
        $sheets = [
            'items' => [
                ['name', 'type', 'description', 'sale_price', 'purchase_price', 'category_name', 'enabled'],
                ['Work', 'product', null, 100, 50, 'General', true],
            ],
            'item_taxes' => array_merge([['item_name', 'tax_rate']], array_fill(0, 1001, ['Work', 20])),
        ];

        $this->import('items', $sheets)->assertJson([
            'success' => false,
            'message' => 'Error: Sheet "item_taxes" has 1001 rows, but only 1000 can be imported at a time. Please, split the file.',
        ]);

        $this->assertSame(0, Item::count());
    }

    /**
     * The page shows the message as HTML, and the file can be from anybody.
     */
    public function testItShouldEscapeTheNameOfTheSheet()
    {
        $response = $this->import('taxes', ['<img src=x onerror=alert(1)>' => $this->getTaxes(1001)]);

        $this->assertStringContainsString('"&lt;img src=x onerror=alert(1)&gt;"', $response->json('message'));
    }

    /**
     * The headings and as many taxes.
     */
    protected function getTaxes(int $count): array
    {
        $rows = [['name', 'type', 'rate', 'enabled']];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ["Tax $i", 'normal', 5, true];
        }

        return $rows;
    }

    protected function import(string $type, array $sheets, string $extension = 'xlsx', int $formatted_rows = 0)
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach ($sheets as $name => $rows) {
            $sheet = $book->createSheet()->setTitle($name)->fromArray($rows);

            if ($formatted_rows) {
                $sheet->getStyle("A1:D$formatted_rows")->getFill()->setFillType(Fill::FILL_SOLID);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'import');

        IOFactory::createWriter($book, ucfirst($extension))->save($path);

        return $this->post(route("$type.import"), [
            'import' => new UploadedFile($path, "$type.$extension", null, null, true),
        ]);
    }
}
