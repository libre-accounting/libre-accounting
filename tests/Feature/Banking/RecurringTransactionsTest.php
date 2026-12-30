<?php

namespace Tests\Feature\Banking;

use App\Exports\Banking\RecurringTransactions as Export;
use App\Imports\Banking\RecurringTransactions as Import;
use App\Jobs\Banking\CreateTransaction;
use App\Jobs\Banking\DeleteTransaction;
use App\Models\Banking\Transaction;
use App\Models\Common\Recurring;
use App\Utilities\Date;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('types')]
    public function testANewOneShouldTakeItsNumberFromTheRecurringSeries(string $type)
    {
        setting()->set(['transaction.number_next' => 7, 'transaction-recurring.number_next' => 3]);
        setting()->save();

        $number = $this->loginAs()
            ->get(route('recurring-transactions.create', ['type' => $type . '-recurring']))
            ->assertOk()
            ->viewData('number');

        $this->assertSame('RCT-00003', $number);

        $request = array_merge(Transaction::factory()->$type()->recurring()->raw(), ['number' => $number]);

        setting()->set(['transaction.number_next' => 7, 'transaction-recurring.number_next' => 3]);
        setting()->save();

        $this->post(route('recurring-transactions.store'), $request)->assertOk();

        $this->assertFlashLevel('success');

        $this->assertSame([$number], Transaction::isRecurring()->pluck('number')->all());
        $this->assertNextNumbers(7, 4);
    }

    #[DataProvider('types')]
    public function testSavingTheEditFormShouldKeepTheNumber(string $type)
    {
        $this->loginAs();

        // Saved before the recurring ones had a series of their own
        $transaction = $this->createRecurringTransaction($type, ['number' => 'TRA-00005']);

        setting()->set(['transaction.number_next' => 8, 'transaction-recurring.number_next' => 1]);
        setting()->save();

        $number = $this->get(route('recurring-transactions.edit', $transaction->id))->assertOk()->viewData('number');

        $request = array_merge($transaction->only(['type', 'account_id', 'amount', 'currency_code', 'currency_rate', 'contact_id', 'category_id', 'payment_method']), [
            'number' => $number,
            'paid_at' => $transaction->paid_at->toDateTimeString(),
            'recurring_frequency' => 'monthly',
            'recurring_started_at' => $transaction->recurring->started_at,
            'recurring_limit' => 'count',
            'recurring_limit_count' => 0,
        ]);

        $this->patch(route('recurring-transactions.update', $transaction->id), $request)->assertOk();

        $this->assertFlashLevel('success');

        $transaction = Transaction::isRecurring()->sole();

        $this->assertSame('TRA-00005', $transaction->number);
        $this->assertSame('monthly', $transaction->recurring->frequency);
        $this->assertNextNumbers(8, 1);
    }

    #[DataProvider('types')]
    public function testTheEditFormShouldKeepTheAutomaticEmails(string $type)
    {
        $transaction = $this->createRecurringTransaction($type, ['recurring_send_email' => 1]);

        $this->loginAs()
            ->get(route('recurring-transactions.edit', $transaction->id))
            ->assertOk()
            ->assertSee('send-email-value="1"', false);
    }

    #[DataProvider('types')]
    public function testACopyShouldTakeTheNextRecurringNumber(string $type)
    {
        $this->loginAs();

        $transaction = $this->createRecurringTransaction($type, ['number' => 'RCT-00001']);

        setting()->set(['transaction.number_next' => 8, 'transaction-recurring.number_next' => 2]);
        setting()->save();

        $this->get(route('recurring-transactions.duplicate', $transaction->id))->assertRedirect();
        $this->get(route('recurring-transactions.duplicate', $transaction->id))->assertRedirect();

        $this->assertSame(['RCT-00001', 'RCT-00002', 'RCT-00003'], Transaction::isRecurring()->orderBy('id')->pluck('number')->all());
        $this->assertSame(8, (int) setting('transaction.number_next'));
    }

    #[DataProvider('types')]
    public function testTheScheduleShouldTakeNormalNumbers(string $type)
    {
        $this->createRecurringTransaction($type, [
            'number' => 'RCT-00001',
            'recurring_started_at' => Date::today()->subDays(2)->toDateTimeString(),
        ]);

        setting()->set(['transaction.number_next' => 8, 'transaction-recurring.number_next' => 2]);
        setting()->save();

        $this->artisan('recurring:check');

        company($this->company->id)->makeCurrent();

        $this->assertSame(['TRA-00008', 'TRA-00009', 'TRA-00010'], Transaction::orderBy('id')->pluck('number')->all());
        $this->assertNextNumbers(11, 2);
    }

    #[DataProvider('types')]
    public function testANormalOneShouldNotTakeTheNumberOfARecurringOne(string $type)
    {
        $this->loginAs();

        $this->createRecurringTransaction($type, ['number' => 'TRA-00008']);

        setting()->set('transaction.number_next', 8);
        setting()->save();

        $this->assertSame('TRA-00009', $this->get(route('transactions.create', ['type' => $type]))->assertOk()->viewData('number'));
    }

    public static function types(): array
    {
        return ['income' => ['income'], 'expense' => ['expense']];
    }

    protected function assertNextNumbers(int $normal, int $recurring): void
    {
        $this->assertSame([$normal, $recurring], [(int) setting('transaction.number_next'), (int) setting('transaction-recurring.number_next')]);
    }

    protected function createRecurringTransaction(string $type, array $attributes = []): Transaction
    {
        return $this->dispatch(new CreateTransaction(array_merge(Transaction::factory()->$type()->recurring()->raw(), $attributes)));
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
