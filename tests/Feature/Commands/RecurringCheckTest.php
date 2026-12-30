<?php

namespace Tests\Feature\Commands;

use App\Exports\Sales\RecurringInvoices\RecurringInvoices as Export;
use App\Imports\Sales\RecurringInvoices\RecurringInvoices as Import;
use App\Jobs\Banking\CreateTransaction;
use App\Jobs\Banking\SplitTransaction;
use App\Jobs\Banking\UpdateTransaction;
use App\Jobs\Common\UpdateCompany;
use App\Jobs\Document\CreateDocument;
use App\Jobs\Document\DeleteDocument;
use App\Jobs\Document\UpdateDocument;
use App\Models\Auth\User;
use App\Models\Banking\Transaction;
use App\Models\Common\Recurring;
use App\Models\Document\Document;
use App\Notifications\Sale\Invoice as InvoiceNotification;
use App\Traits\Uploads;
use App\Utilities\Date;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class RecurringCheckTest extends FeatureTestCase
{
    use Uploads;

    public $recurring_count;

    protected $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->recurring_count = 7;
        $this->today = Date::today();
    }

    public function testItShouldCreateCorrectNumberOfRecurringInvoicesByCount(): void
    {
        Notification::fake();

        $this->dispatch(new CreateDocument($this->getInvoiceRequest('count')));

        Date::setTestNow(Date::today());

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('documents', $this->recurring_count + 1);

        Notification::assertSentToTimes($this->user, InvoiceNotification::class, $this->recurring_count);
    }

    public function testItShouldCreateCorrectNumberOfRecurringInvoicesByDate(): void
    {
        Notification::fake();

        $this->dispatch(new CreateDocument($this->getInvoiceRequest('date')));

        Date::setTestNow(Date::today());

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('documents', $this->recurring_count + 1);

        Notification::assertSentToTimes($this->user, InvoiceNotification::class, $this->recurring_count);
    }

    public function testItShouldNotCreateAnyRecurringInvoiceByCount(): void
    {
        Notification::fake();

        $this->dispatch(new CreateDocument($this->getInvoiceRequest('count')));

        Date::setTestNow(Date::today()->subDays($this->recurring_count));

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('documents', 1);

        Notification::assertNotSentTo($this->user, InvoiceNotification::class);
    }

    public function testItShouldNotCreateAnyRecurringInvoiceByDate(): void
    {
        Notification::fake();

        $this->dispatch(new CreateDocument($this->getInvoiceRequest('date')));

        Date::setTestNow(Date::today()->subDays($this->recurring_count));

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('documents', 1);

        Notification::assertNotSentTo($this->user, InvoiceNotification::class);
    }

    public function testItShouldNotCreateRecurringInvoicesAgainAfterImport(): void
    {
        Notification::fake();
        Storage::fake('uploads');

        $template = $this->dispatch(new CreateDocument($this->getInvoiceRequest('count')));

        Date::setTestNow(Date::today()->subDays(2));

        $this->artisan('recurring:check');

        Date::setTestNow(Date::today()->addDay()->setHour(14));

        $this->company->makeCurrent();

        Excel::store(new Export([$template->id]), 'recurring-invoices.xlsx');

        $this->dispatch(new DeleteDocument($template));

        (new Import())->import('recurring-invoices.xlsx');

        Date::setTestNow(Date::today()->addDay());

        $this->artisan('recurring:check');

        // The deleted and the imported template
        $this->assertDatabaseCount('documents', $this->recurring_count + 2);

        Notification::assertSentToTimes($this->user, InvoiceNotification::class, $this->recurring_count);
    }

    #[DataProvider('documentTypes')]
    public function testItShouldKeepThePaymentTermOfTheTemplate(string $type): void
    {
        Notification::fake();

        $this->createTemplateDueAtNight($type);

        $this->artisan('recurring:check');

        company($this->company->id)->makeCurrent();

        $this->assertSame([15, 15, 15], Document::$type()->get()->map(function ($document) {
            return (int) round($document->issued_at->diffInDays($document->due_at));
        })->all());
    }

    #[DataProvider('documentTypes')]
    public function testTheEditFormShouldShowThePaymentTermOfTheTemplate(string $type): void
    {
        $template = $this->createTemplateDueAtNight($type);

        $form = $this->loginAs()->get(route('recurring-' . $type . 's.edit', $template->id))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/name="payment_terms".*? value="(.*?)"/s', $form, $payment_terms));
        $this->assertSame('15', $payment_terms[1]);
    }

    /**
     * Issued in the afternoon and due 15 days later, but at the time of day that the form used to send.
     */
    protected function createTemplateDueAtNight(string $type): Document
    {
        $started_at = Date::today()->subDays(2)->setTime(14, 29, 5);

        return $this->dispatch(new CreateDocument(array_merge(Document::factory()->$type()->items()->recurring()->raw(), [
            'issued_at' => $started_at->toDateTimeString(),
            'due_at' => $started_at->copy()->addDays(15)->setTime(2, 29, 5)->toDateTimeString(),
            'recurring_started_at' => $started_at->toDateTimeString(),
        ])));
    }

    public static function documentTypes(): array
    {
        return ['invoice' => ['invoice'], 'bill' => ['bill']];
    }

    #[DataProvider('templateTypes')]
    public function testItShouldKeepTheTemplatesOfADisabledCompany(string $type): void
    {
        $template = $this->createTemplate($type);
        $recurring = $template->recurring;

        $this->company->update(['enabled' => 0]);

        $this->artisan('recurring:check');

        $this->assertNotSoftDeleted($template);
        $this->assertNotSoftDeleted($recurring);
        $this->assertDatabaseCount($template->getTable(), 1);
    }

    #[DataProvider('templateTypes')]
    public function testItShouldRunForACompanyWhereNobodyLogsIn(string $type): void
    {
        $template = $this->createTemplate($type);
        $recurring = $template->recurring;

        User::query()->update(['last_logged_in_at' => Date::now()->subYear()]);

        $this->artisan('recurring:check');

        $this->assertNotSoftDeleted($template);
        $this->assertNotSoftDeleted($recurring);
        $this->assertDatabaseCount($template->getTable(), $this->recurring_count + 1);
    }

    #[DataProvider('limitsPastTwoYears')]
    public function testItShouldNotStopAfterTwoYears(array $limit, int $created, string $status): void
    {
        $template = $this->createTemplate('expense', $limit + [
            'recurring_frequency' => 'yearly',
            'recurring_started_at' => Date::today()->subYears(4),
        ]);

        // The first run creates what's missing, the second one looks if anything is left
        $this->check();
        $this->check();

        $this->assertDatabaseCount('transactions', $created + 1);
        $this->assertSame($status, $template->recurring()->value('status'));
    }

    public static function limitsPastTwoYears(): array
    {
        return [
            'never' => [['recurring_limit' => 'count', 'recurring_limit_count' => 0], 5, Recurring::ACTIVE_STATUS],
            'after 6 times' => [['recurring_limit' => 'count', 'recurring_limit_count' => 6], 5, Recurring::ACTIVE_STATUS],
            'after 4 times' => [['recurring_limit' => 'count', 'recurring_limit_count' => 4], 4, Recurring::COMPLETE_STATUS],
            'on a date' => [['recurring_limit' => 'date', 'recurring_limit_date' => Date::today()->addYears(5)->toDateString()], 5, Recurring::ACTIVE_STATUS],
        ];
    }

    #[DataProvider('frequencies')]
    public function testAnEndlessTemplateShouldAlwaysHaveANextDate(string $frequency): void
    {
        $recurring = new Recurring([
            'frequency' => $frequency,
            'interval' => 1,
            'started_at' => Date::now()->subYears(5),
            'limit_by' => 'count',
            'limit_count' => 0,
        ]);

        $this->assertNotFalse($recurring->getNextRecurring());
    }

    public static function frequencies(): array
    {
        return ['daily' => ['daily'], 'weekly' => ['weekly'], 'monthly' => ['monthly'], 'yearly' => ['yearly']];
    }

    #[DataProvider('templateTypes')]
    public function testEndingATemplateShouldOnlyChangeItsStatus(string $type): void
    {
        Storage::fake('uploads');

        $template = $this->createTemplate($type, ['recurring_send_email' => 1] + $this->getRecurringData('date'));
        $template->attachMedia($this->getMedia(UploadedFile::fake()->create('contract.pdf'), 'contracts'), 'attachment');

        $schedule = $template->recurring->only(['started_at', 'limit_by', 'limit_date', 'auto_send']);
        $route = $this->getTemplateRoute($template);

        $this->loginAs()->get(route($route . '.end', $template->id))->assertRedirect(route($route . '.index'));

        $template->refresh();

        $this->assertSame(Recurring::END_STATUS, $template->recurring->status);
        $this->assertSame($schedule, $template->recurring->only(array_keys($schedule)));
        $this->assertCount(1, $template->attachment);
    }

    #[DataProvider('templateTypes')]
    public function testACopyOfAFinishedTemplateShouldCreateTheNextOne(string $type): void
    {
        $this->assertCopyCreatesTheNextOne($this->createFinishedTemplate($type));
    }

    public function testACopyOfAnEndedTemplateShouldCreateTheNextOne(): void
    {
        $template = $this->createTemplate('invoice');

        $this->loginAs()->get(route('recurring-invoices.end', $template->id));

        $this->assertCopyCreatesTheNextOne($template);
    }

    public function testACopyOfARunningTemplateShouldNotRepeatWhatItCreated(): void
    {
        $template = $this->createTemplate('invoice');

        $this->check();

        $this->assertCopyCreatesTheNextOne($template);
    }

    protected function assertCopyCreatesTheNextOne(Document|Transaction $template): void
    {
        $this->loginAs()->get(route($this->getTemplateRoute($template) . '.duplicate', $template->id))->assertRedirect();

        $copy = $template->newQuery()->isRecurring()->latest('id')->first();

        $this->check();

        $this->assertSame([Date::today()->toDateString()], $this->getCreatedDates($copy));
        $this->assertSame(Recurring::ACTIVE_STATUS, $copy->recurring->status);
    }

    #[DataProvider('templateTypes')]
    public function testAFinishedTemplateShouldGoOnFromTheDayItsEndIsChanged(string $type): void
    {
        $template = $this->createFinishedTemplate($type);
        $created = $this->getCreatedDates($template);

        $this->updateTemplate($template, ['recurring_limit_count' => 0]);

        $this->check();

        $this->assertSame([...$created, Date::today()->toDateString()], $this->getCreatedDates($template));
        $this->assertSame(Recurring::ACTIVE_STATUS, $template->refresh()->recurring->status);
    }

    public function testAFinishedTemplateShouldStayFinishedWithoutDatesToCome(): void
    {
        $template = $this->createFinishedTemplate('invoice');

        $this->updateTemplate($template, ['recurring_limit_count' => 3]);

        $this->assertSame(Recurring::COMPLETE_STATUS, $template->refresh()->recurring->status);
    }

    public function testARestartedTemplateShouldCreateAsManyAsItSays(): void
    {
        $template = $this->createFinishedTemplate('invoice');

        $this->updateTemplate($template, ['recurring_limit_count' => 5]);

        $this->checkForAWeek();

        $this->assertSame([-6, -5, -4, 0, 1], $this->getCreatedDays($template));
        $this->assertSame(Recurring::COMPLETE_STATUS, $template->refresh()->recurring->status);
    }

    #[DataProvider('templateTypes')]
    public function testAnEndedTemplateShouldStayEnded(string $type): void
    {
        $template = $this->createTemplate($type);

        $this->loginAs()->get(route($this->getTemplateRoute($template) . '.end', $template->id));

        $this->updateTemplate($template, ['recurring_limit_count' => 0]);

        $this->check();

        $this->assertSame([], $this->getCreatedDates($template));
        $this->assertSame(Recurring::END_STATUS, $template->refresh()->recurring->status);
    }

    #[DataProvider('changedSchedules')]
    public function testARunningTemplateShouldFollowAChangedScheduleFromThatDay(array $change, array $created_later): void
    {
        $template = $this->createTemplate('invoice', $weekly = [
            'recurring_frequency' => 'weekly',
            'recurring_started_at' => Date::today()->subWeeks(3),
            'recurring_limit_count' => 7,
        ]);

        $this->check();

        $this->updateTemplate($template, $change + $weekly);

        $this->checkForAWeek();

        $this->assertSame([-21, -14, -7, 0, ...$created_later], $this->getCreatedDays($template));
    }

    public static function changedSchedules(): array
    {
        return [
            'frequency' => [['recurring_frequency' => 'daily'], [1, 2, 3]],
            'interval' => [['recurring_frequency' => 'custom', 'recurring_custom_frequency' => 'daily', 'recurring_interval' => 2], [1, 3, 5]],
            'start' => [['recurring_started_at' => Date::today()->subDays(19)], [2]],
        ];
    }

    public function testAnEditShouldNotSkipWhatIsStillMissing(): void
    {
        $template = $this->createTemplate('invoice');

        $this->travelTo(Date::today()->subDays(5));
        $this->check();
        $this->travelBack();

        // The form sends the current time with the same day
        $this->updateTemplate($template, ['recurring_started_at' => $this->getRecurringData('count')['recurring_started_at']->setTime(14, 29, 5)]);

        $this->check();

        $this->assertCount($this->recurring_count, $this->getCreatedDates($template));
    }

    public function testACompanyShouldGoOnFromTheDayItIsEnabledAgain(): void
    {
        $template = $this->createTemplate('invoice');

        $this->travelTo(Date::today()->subDays(5));
        $this->check();
        $this->company->update(['enabled' => 0]);
        $this->travelBack();

        $elsewhere = $template->recurring->replicate()->fill(['company_id' => $this->company->id + 1]);
        $elsewhere->save();

        $this->loginAs();
        $this->dispatch(new UpdateCompany($this->company, ['enabled' => 1]));

        $this->assertNull($elsewhere->fresh()->resumed_at);

        $this->check();

        $this->assertSame([-6, -5, 0], $this->getCreatedDays($template));
    }

    #[DataProvider('templateTypes')]
    public function testItShouldNotCreateAgainWhatWasMoved(string $type): void
    {
        $template = $this->createTemplate($type);

        $this->check();

        // To the day of the next one
        $this->move($template->children()->latest('id')->first(), 1);

        $this->check();

        $this->assertSame([-6, -5, -4, -3, -2, -1, 1], $this->getCreatedDays($template));

        $this->travelTo($this->today->copy()->addDay());
        $this->check();

        $this->assertSame([-6, -5, -4, -3, -2, -1, 1, 1], $this->getCreatedDays($template));
    }

    #[DataProvider('templateTypes')]
    public function testACopyMadeByHandShouldNotReplaceTheNextOne(string $type): void
    {
        $template = $this->createTemplate($type);

        $this->check();

        $created = $template->children()->latest('id')->first();

        $this->loginAs()->get(route(Str::after($this->getTemplateRoute($template), 'recurring-') . '.duplicate', $created->id))->assertRedirect();

        $copy = $created->newQuery()->latest('id')->first();

        $this->move($copy, 1);

        $this->travelTo($this->today->copy()->addDay());
        $this->check();

        $this->assertSame([-6, -5, -4, -3, -2, -1, 0, 1], $this->getCreatedDays($template));
        $this->assertNotContains($copy->id, $template->children()->pluck('id')->all());
    }

    public function testThePartsOfASplitOneShouldNotReplaceTheNextOne(): void
    {
        $template = $this->createTemplate('income', ['amount' => 3]);

        $this->check();

        $income = $template->children()->latest('id')->first();

        $this->dispatch(new SplitTransaction($income, ['items' => array_map(fn ($amount) => [
            'amount' => $amount,
            'document_id' => $this->dispatch(new CreateDocument(Document::factory()->invoice()->sent()->items()->raw()))->id,
        ], [1, 2])]));

        $this->move($income->splits()->first(), 1);

        $this->travelTo($this->today->copy()->addDay());
        $this->check();

        // Today: the one that was split and a part of it, tomorrow: the other part and the next one
        $this->assertSame([-6, -5, -4, -3, -2, -1, 0, 0, 1, 1], $this->getCreatedDays($template));
    }

    protected function move(Document|Transaction $model, int $days): void
    {
        [$job, $date_field] = $model instanceof Transaction ? [UpdateTransaction::class, 'paid_at'] : [UpdateDocument::class, 'issued_at'];

        $this->dispatch(new $job($model, [$date_field => $this->today->copy()->addDays($days)->toDateTimeString()]));
    }

    /**
     * Created three, the last one four days ago.
     */
    protected function createFinishedTemplate(string $type): Document|Transaction
    {
        $template = $this->createTemplate($type, ['recurring_limit_count' => 3]);

        $this->check();
        $this->check();

        $this->assertSame(Recurring::COMPLETE_STATUS, $template->recurring()->value('status'));

        return $template;
    }

    protected function updateTemplate(Document|Transaction $template, array $recurring): void
    {
        $job = $template instanceof Transaction ? UpdateTransaction::class : UpdateDocument::class;

        $this->dispatch(new $job($template->refresh(), $recurring + ['recurring_frequency' => 'daily'] + $this->getRecurringData('count')));
    }

    protected function check(): void
    {
        $this->artisan('recurring:check');

        // The command forgets it
        $this->company->makeCurrent();
    }

    protected function checkForAWeek(): void
    {
        foreach (range(0, 7) as $day) {
            $this->travelTo($this->today->copy()->addDays($day));

            $this->check();
        }
    }

    protected function getCreatedDays(Document|Transaction $template): array
    {
        return array_map(fn ($date) => (int) $this->today->diffInDays($date), $this->getCreatedDates($template));
    }

    protected function getCreatedDates(Document|Transaction $template): array
    {
        $date_field = $template instanceof Transaction ? 'paid_at' : 'issued_at';

        return $template->children()->orderBy($date_field)->get()->map(fn ($child) => $child->$date_field->toDateString())->all();
    }

    protected function getTemplateRoute(Document|Transaction $template): string
    {
        return $template instanceof Transaction ? 'recurring-transactions' : 'recurring-' . Str::before($template->type, '-') . 's';
    }

    protected function createTemplate(string $type, array $recurring = []): Document|Transaction
    {
        $recurring += $this->getRecurringData('count');

        return in_array($type, ['invoice', 'bill'])
            ? $this->dispatch(new CreateDocument(array_merge(Document::factory()->$type()->items()->recurring()->raw(), $recurring)))
            : $this->dispatch(new CreateTransaction(array_merge(Transaction::factory()->$type()->recurring()->raw(), $recurring)));
    }

    public static function templateTypes(): array
    {
        return ['invoice' => ['invoice'], 'bill' => ['bill'], 'income' => ['income'], 'expense' => ['expense']];
    }

    public function testItShouldCreateCorrectNumberOfRecurringExpensesByCount(): void
    {
        $this->dispatch(new CreateTransaction($this->getExpenseRequest('count')));

        Date::setTestNow(Date::today());

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('transactions', $this->recurring_count + 1);
    }

    public function testItShouldCreateCorrectNumberOfRecurringExpensesByDate(): void
    {
        $this->dispatch(new CreateTransaction($this->getExpenseRequest('date')));

        Date::setTestNow(Date::today());

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('transactions', $this->recurring_count + 1);
    }

    public function testItShouldNotCreateAnyRecurringExpenseByCount(): void
    {
        $this->dispatch(new CreateTransaction($this->getExpenseRequest('count')));

        Date::setTestNow(Date::today()->subDays($this->recurring_count));

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('transactions', 1);
    }

    public function testItShouldNotCreateAnyRecurringExpenseByDate(): void
    {
        $this->dispatch(new CreateTransaction($this->getExpenseRequest('date')));

        Date::setTestNow(Date::today()->subDays($this->recurring_count));

        $this->artisan('recurring:check');

        $this->assertDatabaseCount('transactions', 1);
    }

    public function getInvoiceRequest(string $limit_by): array
    {
        $request = Document::factory()->invoice()->items()->sent()->recurring()->raw();

        return array_merge($request, $this->getRecurringData($limit_by));
    }

    public function getExpenseRequest(string $limit_by): array
    {
        $request = Transaction::factory()->expense()->recurring()->raw();

        return array_merge($request, $this->getRecurringData($limit_by));
    }

    public function getRecurringData(string $limit_by): array
    {
        $data = [
            'recurring_started_at' => Date::today()->subDays($this->recurring_count - 1),
            'recurring_limit' => $limit_by,
        ];

        if ($limit_by == 'count') {
            $data['recurring_limit_count'] = 20;
        }

        if ($limit_by == 'date') {
            $data['recurring_limit_date'] = Date::today()->addDays($this->recurring_count + 5)->toDateTimeString();
        }

        return $data;
    }
}
