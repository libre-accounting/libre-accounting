<?php

namespace Tests\Feature\Banking;

use App\Exports\Banking\RecurringTransactions as Export;
use App\Imports\Banking\RecurringTransactions as Import;
use App\Jobs\Banking\CreateTransaction;
use App\Jobs\Banking\DeleteTransaction;
use App\Models\Banking\Transaction;
use App\Models\Common\Recurring;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\FeatureTestCase;

class RecurringTransactionsTest extends FeatureTestCase
{
    public function testExportShouldHaveTheSelectedTransactionsWithTheirSchedules()
    {
        Storage::fake('uploads');

        $this->loginAs();

        $income = $this->createRecurringTransaction('income');
        $expense = $this->createRecurringTransaction('expense');

        $this->assertExported([$income->number, $expense->number], null);
        $this->assertExported([$expense->number], [$expense->id]);
        $this->assertExported([], []);
    }

    public function testExportedTransactionsShouldComeBackWithTheirSchedule()
    {
        Storage::fake('uploads');

        $this->loginAs();

        $expense = $this->createRecurringTransaction('expense');
        $this->createRecurringTransaction('income');

        $schedule = fn () => Recurring::where('recurable_id', Transaction::isRecurring()->number($expense->number)->value('id'))
            ->sole(['recurable_type', 'frequency', 'interval', 'started_at', 'status', 'limit_by', 'limit_count', 'limit_date', 'auto_send'])
            ->getAttributes();

        $before = $schedule();

        $this->assertNotNull($before['limit_date']);

        Excel::store(new Export([$expense->id]), 'recurring.xlsx');

        $this->dispatch(new DeleteTransaction($expense));

        (new Import())->import('recurring.xlsx');

        $this->assertEquals($before, $schedule());
        $this->assertSame(2, Recurring::transaction()->count());
    }

    protected function createRecurringTransaction(string $type): Transaction
    {
        return $this->dispatch(new CreateTransaction(Transaction::factory()->$type()->recurring()->raw()));
    }

    protected function assertExported(array $numbers, ?array $ids): void
    {
        Excel::store(new Export($ids), 'recurring.xlsx');

        $file = IOFactory::load(Storage::disk('uploads')->path('recurring.xlsx'));

        foreach (['recurring_transactions' => 'number', 'recurring' => 'transaction_number'] as $sheet => $column) {
            $rows = $file->getSheetByName($sheet)->toArray();

            $this->assertEqualsCanonicalizing($numbers, array_column(array_slice($rows, 1), array_search($column, $rows[0])), $sheet);
        }
    }
}
