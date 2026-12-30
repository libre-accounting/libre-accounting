<?php

namespace Tests\Feature\Auth;

use App\Events\Common\BulkActionsAdding;
use App\Jobs\Banking\CreateTransaction;
use App\Jobs\Banking\CreateTransfer;
use App\Jobs\Document\CreateDocument;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Banking\Account;
use App\Models\Banking\Transaction;
use App\Models\Banking\Transfer;
use App\Models\Document\Document;
use App\Widgets\CashFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class PermissionsTest extends FeatureTestCase
{
    // These need no permission of their own
    protected $open = [
        // Who's logged in, their own companies and dashboards
        'Auth\Login@destroy',
        'Common\Companies@autocomplete',
        'Common\Companies@index',
        'Common\Companies@switch',
        'Common\Dashboards@switch',
        // Redirects to forms and reports, which have a check
        'Banking\Accounts@createIncome',
        'Banking\Accounts@createExpense',
        'Banking\Accounts@createTransfer',
        'Banking\Accounts@seePerformance',
        'Purchases\Vendors@createBill',
        'Purchases\Vendors@createExpense',
        'Sales\Customers@createIncome',
        'Sales\Customers@createInvoice',
        // What forms look up while they're filled in
        'Auth\Users@landingPages',
        'Banking\Accounts@currency',
        'Banking\Reconciliations@calculate',
        'Common\Items@autocomplete',
        'Settings\Currencies@config',
        // The wizard would be a dead end without a way to finish it
        'Wizard\Finish@index',
        'Wizard\Finish@update',
        // Checked in the method
        'Auth\Users@readOverdueInvoices',
        'Auth\Users@readUpcomingBills',
        'Common\BulkActions@action',
        'Common\Uploads@download',
        'Common\Uploads@get',
        'Common\Widgets@getData',
        'Modals\DocumentTransactions@create',
        'Modals\DocumentTransactions@store',
        'Modals\DocumentTransactions@edit',
        'Modals\DocumentTransactions@update',
    ];

    public function testEveryRouteShouldAskForAPermission(): void
    {
        $this->checkPermissions();

        $unchecked = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->getActionName(), 'App\Http\Controllers\\')
                && method_exists($route->getControllerClass(), $route->getActionMethod())
                && array_intersect(['admin', 'common', 'wizard', 'preview'], $middleware = array_filter($route->gatherMiddleware(), 'is_string'))
                && ! preg_grep('/^permission:(?!read-admin-panel$)/', $middleware))
            ->map(fn ($route) => str_replace('App\Http\Controllers\\', '', $route->getActionName()))
            ->unique()
            ->diff($this->open)
            ->values();

        $this->assertEmpty($unchecked, $unchecked->implode("\n"));
    }

    public function testReadersShouldNotChangeOrSendAnythingByLink(): void
    {
        $links = $this->links();
        $reader = $this->createColleague('accountant');
        $before = $this->state();

        $this->checkPermissions();

        foreach ($links as $name => [$method, $record, $data]) {
            $this->loginAs($reader)->json($method, route($name, $record->id), $data)->assertForbidden();

            $this->assertSame($before, $this->state(), $name);
        }
    }

    #[DataProvider('writers')]
    public function testWritersShouldKeepEveryLink(string $role): void
    {
        $links = $this->links();
        $writer = $this->createColleague($role);

        $this->checkPermissions();

        foreach ($links as $name => [$method, $record, $data]) {
            $before = $this->state();

            $status = $this->loginAs($writer)->json($method, route($name, $record->id), $data)->status();

            $this->assertContains($status, [200, 302], $name);
            $this->assertNotSame($before, $this->state(), $name);
        }
    }

    public static function writers(): array
    {
        return [
            'admin' => ['admin'],
            'manager' => ['manager'],
        ];
    }

    public function testDocumentsShouldNotChangeSettings(): void
    {
        $records = [
            'invoices' => $this->createDocument('invoice', 'sent'),
            'bills' => $this->createDocument('bill', 'received'),
            'recurring-invoices' => $this->createDocument('invoice', 'draft', true),
            'recurring-bills' => $this->createDocument('bill', 'draft', true),
        ];

        setting(['company.logo' => 1])->save();

        $settings = fn () => DB::table('settings')->where('company_id', $this->company->id)->where('key', 'not like', '%.number_next')->orderBy('id')->pluck('value', 'key')->all();
        $before = $settings();
        $other = ['company.email' => 'other@example.com', 'paypal-standard.email' => 'other@example.com'];

        $this->loginAs();

        // A link that somebody else has prepared
        foreach ($records as $type => $record) {
            $this->get(route("$type.duplicate", [$record->id, 'setting' => ['company_logo' => ''] + $other]))->assertRedirect();

            $this->assertSame($before, $settings(), $type);
        }

        // The invoice form sends the logo and no other setting
        $request = Document::factory()->invoice()->items()->raw() + ['setting' => $other];

        $id = $this->post(route('invoices.store', ['type' => '']), $request)->assertJson(['success' => true])->json('data.id');
        $this->patch(route('invoices.update', $id), $request)->assertJson(['success' => true]);

        $this->assertSame($before, $settings());
    }

    public function testReadersShouldOpenWhatTheyMayRead(): void
    {
        $records = [
            'invoices' => $invoice = $this->createDocument('invoice', 'cancelled'),
            'bills' => $bill = $this->createDocument('bill', 'cancelled'),
            'transactions' => $income = $this->createTransaction('income'),
            'transfers' => $this->dispatch(new CreateTransfer(Transfer::factory()->raw())),
        ];

        $templates = [
            'recurring-invoices' => $this->createDocument('invoice', 'draft', true),
            'recurring-bills' => $this->createDocument('bill', 'draft', true),
            'recurring-transactions' => $this->createTransaction('income', true),
        ];

        $reader = $this->createColleague('accountant');

        $this->checkPermissions();

        foreach ($records as $type => $record) {
            foreach (['show', 'print', 'pdf'] as $page) {
                $this->loginAs($reader)->get(route("$type.$page", $record->id))->assertOk();
            }
        }

        $this->loginAs($reader)->get(route('preview.invoices.show', $invoice->id))->assertOk();
        $this->loginAs($reader)->get(route('preview.payments.show', $income->id))->assertOk();

        // The pages don't offer what the links refuse
        foreach (['invoices' => $invoice, 'bills' => $bill] + $templates as $type => $record) {
            $link = route($type . (isset($templates[$type]) ? '.end' : '.restored'), $record->id);

            $this->loginAs($reader)->get(route("$type.show", $record->id))->assertOk()->assertDontSee($link);
            $this->loginAs($this->user)->get(route("$type.show", $record->id))->assertOk()->assertSee($link);
        }
    }

    public function testReadersShouldKeepThePaymentsOfADocument(): void
    {
        $invoice = $this->createDocument('invoice', 'sent');
        $income = $this->createTransaction('income');
        $reader = $this->createColleague('accountant');

        $payment = Transaction::factory()->income()->raw(['amount' => 1, 'document_id' => $invoice->id]);

        $this->checkPermissions();

        $this->loginAs($reader)->getJson(route('modals.documents.document.transactions.create', $invoice->id))->assertOk();
        $this->loginAs($reader)->postJson(route('modals.documents.document.transactions.store', $invoice->id), $payment)->assertJson(['success' => true]);

        $transaction = $invoice->transactions()->sole();

        $this->loginAs($reader)->getJson(route('modals.documents.document.transactions.edit', [$invoice->id, $transaction->id]))->assertOk();
        $this->loginAs($reader)->patchJson(route('modals.documents.document.transactions.update', [$invoice->id, $transaction->id]), ['amount' => 2] + $payment)->assertJson(['success' => true]);

        $this->assertEquals(2, $transaction->fresh()->amount);

        // Any other transaction isn't a payment of this document
        $this->loginAs($reader)->patchJson(route('modals.documents.document.transactions.update', [$invoice->id, $income->id]), ['number' => 'OTHER'] + $payment)->assertNotFound();

        $this->assertNull($income->fresh()->document_id);
    }

    public function testAccessToThePanelShouldNotBeEnough(): void
    {
        $invoice = $this->createDocument('invoice', 'sent');
        $bill = $this->createDocument('bill', 'received');

        $visitor = $this->createVisitor();

        $this->checkPermissions();

        $this->loginAs($visitor);

        foreach ([
            route('invoices.pdf', $invoice->id) => 'GET',
            route('preview.invoices.pdf', $invoice->id) => 'GET',
            route('bills.print', $bill->id) => 'GET',
            route('modals.documents.document.transactions.create', $invoice->id) => 'GET',
            route('modals.documents.document.transactions.store', $bill->id) => 'POST',
            route('users.read.bills', $this->user->id) => 'GET',
            route('users.read.invoices', $this->user->id) => 'GET',
            route('widgets.getData', ['widget' => 'cashFlow', 'method' => 'show', 'dashboard_id' => 1, 'name' => 'Cash', 'class' => CashFlow::class]) => 'POST',
        ] as $url => $method) {
            $this->json($method, $url)->assertForbidden();
        }

        $this->get(route('users.read.bills', $visitor->id))->assertRedirect(route('bills.index'));
    }

    public function testEveryBulkActionShouldAskForAPermission(): void
    {
        foreach (File::allFiles(app_path('BulkActions')) as $file) {
            $class = 'App\BulkActions\\' . strtr($file->getRelativePathname(), ['/' => '\\', '.php' => '']);

            foreach (app($class)->actions as $handle => $action) {
                $this->assertArrayHasKey('permission', $action, "$class $handle");
            }
        }
    }

    public function testBulkActionsShouldDoOnlyWhatTheListOffers(): void
    {
        Notification::fake();

        $invoice = $this->createDocument('invoice', 'sent');
        $bill = $this->createDocument('bill', 'received');
        $income = $this->createTransaction('income');

        $reader = $this->createColleague('accountant');
        $before = $this->state();

        foreach ([$reader, $this->user] as $user) {
            foreach ([
                ['sales', 'invoices', 'duplicate', $invoice],
                ['sales', 'invoices', 'destroy', $invoice],
                ['purchases', 'bills', 'duplicate', $bill],
                ['purchases', 'bills', 'destroy', $bill],
                ['banking', 'transactions', 'destroy', $income],
                ['banking', 'transactions', 'deleteTransactions', $income],
            ] as [$group, $type, $handle, $record]) {
                $this->bulkAction($user, $group, $type, $handle, $record->id)
                    ->assertJson(['success' => false, 'message' => trans('errors.message.403')]);

                $this->assertSame($before, $this->state(), "$type $handle");
            }
        }

        $this->bulkAction($reader, 'sales', 'invoices', 'delete', $invoice->id)->assertJson(['success' => false]);
        $this->assertSame($before, $this->state());

        $this->bulkAction($this->user, 'sales', 'invoices', 'delete', $invoice->id)->assertJson(['success' => true]);
        $this->assertSoftDeleted($invoice);
    }

    public function testModulesShouldKeepTheBulkActionsTheyAdd(): void
    {
        Event::listen(BulkActionsAdding::class, function ($event) {
            $event->bulk_action->actions['duplicate'] = ['name' => 'general.duplicate', 'permission' => 'create-sales-invoices'];
        });

        $invoice = $this->createDocument('invoice', 'sent');
        $reader = $this->createColleague('accountant');

        $this->bulkAction($reader, 'sales', 'invoices', 'duplicate', $invoice->id)->assertJson(['success' => false]);
        $this->assertSame(1, Document::invoice()->count());

        $this->bulkAction($this->user, 'sales', 'invoices', 'duplicate', $invoice->id)->assertJson(['success' => true]);
        $this->assertSame(2, Document::invoice()->count());
    }

    public function testExportsShouldAskForWhatTheyContain(): void
    {
        $invoice = $this->createDocument('invoice', 'sent');
        $visitor = $this->createVisitor();

        $this->bulkAction($visitor, 'sales', 'invoices', 'export', $invoice->id)->assertJson(['success' => false]);

        $this->bulkAction($this->createColleague('accountant'), 'sales', 'invoices', 'export', $invoice->id)->assertDownload();
    }

    public function testLookingUpAnEmailShouldNotTellWhoseItIs(): void
    {
        $manager = $this->createColleague('manager');

        $this->checkPermissions();

        $this->loginAs($manager)
            ->getJson(route('users.autocomplete', ['column' => 'email', 'value' => $this->user->email]))
            ->assertExactJson(['errors' => false, 'success' => true, 'data' => false]);
    }

    /**
     * Somebody with access to the panel and nothing in it.
     */
    protected function createVisitor(): User
    {
        Role::create(['name' => 'visitor', 'display_name' => 'Visitor'])->givePermission('read-admin-panel');

        return $this->createColleague('visitor');
    }

    protected function bulkAction(User $user, string $group, string $type, string $handle, int $id): TestResponse
    {
        return $this->loginAs($user)->postJson(route('bulk-actions.action', [$group, $type]), ['handle' => $handle, 'selected' => [$id]]);
    }

    protected function links(): array
    {
        Notification::fake();

        $connected = $this->createDocument('invoice', 'sent');
        $deposit = $this->createTransaction('income', false, Account::factory()->enabled()->default_currency()->create()->id);

        return [
            'invoices.sent' => ['GET', $this->createDocument('invoice', 'draft'), []],
            'invoices.email' => ['GET', $this->createDocument('invoice', 'draft'), []],
            'invoices.cancelled' => ['GET', $this->createDocument('invoice', 'sent'), []],
            'invoices.restored' => ['GET', $this->createDocument('invoice', 'cancelled'), []],
            'bills.received' => ['GET', $this->createDocument('bill', 'draft'), []],
            'bills.cancelled' => ['GET', $this->createDocument('bill', 'received'), []],
            'bills.restored' => ['GET', $this->createDocument('bill', 'cancelled'), []],
            'recurring-invoices.end' => ['GET', $this->createDocument('invoice', 'draft', true), []],
            'recurring-bills.end' => ['GET', $this->createDocument('bill', 'draft', true), []],
            'recurring-transactions.end' => ['GET', $this->createTransaction('income', true), []],
            'transactions.email' => ['GET', $this->createTransaction('income'), []],
            'transactions.connect' => ['POST', $this->createTransaction('income'), ['data' => ['items' => [['document_id' => $connected->id]]]]],
            'transactions.link-transfer' => ['POST', $this->createTransaction('expense'), ['target_transaction_id' => $deposit->id]],
        ];
    }

    protected function createDocument(string $type, string $status, bool $recurring = false): Document
    {
        $factory = Document::factory()->$type()->items();

        return $this->dispatch(new CreateDocument(($recurring ? $factory->recurring() : $factory->$status())->raw([
            'contact_email' => 'someone@example.com',
        ])));
    }

    protected function createTransaction(string $type, bool $recurring = false, int $account_id = null): Transaction
    {
        $factory = Transaction::factory()->$type();

        return $this->dispatch(new CreateTransaction(($recurring ? $factory->recurring() : $factory)->raw([
            'amount' => 1,
            'account_id' => $account_id ?? setting('default.account'),
        ])));
    }

    protected function state(): string
    {
        return collect(['documents', 'document_histories', 'transactions', 'transfers', 'recurring'])
            ->map(fn ($table) => DB::table($table)->orderBy('id')->get())
            ->push(count(Notification::sentNotifications(), COUNT_RECURSIVE))
            ->toJson();
    }
}
