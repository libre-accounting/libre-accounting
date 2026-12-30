<?php

namespace Tests\Feature\Common;

use App\Jobs\Common\CreateCompany;
use App\Jobs\Common\CreateDashboard;
use App\Jobs\Document\CreateDocument;
use App\Models\Auth\Role;
use App\Models\Banking\Account;
use App\Models\Common\Company;
use App\Models\Common\Contact;
use App\Models\Common\Item;
use App\Models\Document\Document;
use App\Models\Setting\Category;
use App\Models\Setting\Currency;
use App\Models\Setting\Tax;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class OnOffLinksTest extends FeatureTestCase
{
    #[DataProvider('types')]
    public function testSwitchingOffAndOnShouldChangeNothingElse(string $group, string $type, string $api): void
    {
        $this->loginAs();

        $record = $this->createRecord($type);
        $before = $this->state();

        // Whatever a prepared link may carry
        $changes = [
            'name' => 'Changed',
            'email' => 'changed@example.com',
            'password' => 'changed',
            'number' => 'changed',
            'tax_number' => 'changed',
            'color' => '#000000',
            'rate' => 50,
            'sale_price' => 50,
            'default_account' => 1,
            'default_currency' => 1,
            'user_id' => $this->user->id,
            'users' => [$this->user->id, $this->customer()->id],
            'roles' => [Role::where('name', 'admin')->value('id')],
        ];

        foreach (['link', 'bulk', 'api'] as $way) {
            foreach (['disable' => false, 'enable' => true] as $action => $enabled) {
                $this->switch($way, $action, $record, $group, $type, $api, $changes)->assertOk();

                $this->assertSame($enabled, (bool) $record->fresh()->enabled, "$way, $action");
                $this->assertSame($before, $this->state(), "$way, $action");
            }
        }
    }

    #[DataProvider('typesInUse')]
    public function testRecordsInUseShouldStayOn(string $group, string $type, string $api): void
    {
        $this->loginAs();
        $this->withExceptionHandling();

        $record = $this->createRecordInUse($type);

        foreach (['link', 'bulk', 'api'] as $way) {
            $this->switch($way, 'disable', $record, $group, $type, $api);

            $this->assertTrue((bool) $record->fresh()->enabled, $way);
        }
    }

    public function testCustomersShouldSignInAgainOnceTheyAreSwitchedOn(): void
    {
        $this->loginAs();

        $customer = $this->customer();

        foreach (['link', 'bulk', 'api'] as $way) {
            foreach (['disable' => false, 'enable' => true] as $action => $enabled) {
                $this->switch($way, $action, $customer->contact, 'sales', 'customers', 'contacts');

                $this->assertSame($enabled, (bool) $customer->fresh()->enabled, "$way, $action");
            }
        }
    }

    public static function types(): array
    {
        return [
            'accounts' => ['banking', 'accounts', 'accounts'],
            'categories' => ['settings', 'categories', 'categories'],
            'companies' => ['common', 'companies', 'companies'],
            'currencies' => ['settings', 'currencies', 'currencies'],
            'customers' => ['sales', 'customers', 'contacts'],
            'dashboards' => ['common', 'dashboards', 'dashboards'],
            'items' => ['common', 'items', 'items'],
            'taxes' => ['settings', 'taxes', 'taxes'],
            'users' => ['auth', 'users', 'users'],
            'vendors' => ['purchases', 'vendors', 'contacts'],
        ];
    }

    public static function typesInUse(): array
    {
        return Arr::except(static::types(), 'items');
    }

    protected function switch(string $way, string $action, Model $record, string $group, string $type, string $api, array $changes = []): TestResponse
    {
        return match ($way) {
            'link' => $this->get(route("$type.$action", [$record->id] + $changes)),
            'bulk' => $this->post(route('bulk-actions.action', [$group, $type]), $changes + ['handle' => $action, 'selected' => [$record->id]]),
            'api' => $this->withBasicAuth('test@company.com', '123456')
                ->getJson("api/$api/{$record->id}/$action?" . http_build_query($changes + ['search' => 'type:' . Str::singular($type)])),
        };
    }

    protected function createRecord(string $type): Model
    {
        return match ($type) {
            'accounts' => Account::factory()->enabled()->create(),
            'categories' => Category::factory()->enabled()->create(),
            'companies' => $this->dispatch(new CreateCompany(Company::factory()->enabled()->raw())),
            'currencies' => Currency::factory()->enabled()->create(),
            'customers' => $this->customer()->contact,
            'dashboards' => $this->dispatch(new CreateDashboard(['company_id' => $this->company->id, 'name' => 'Mine', 'users' => [$this->user->id]])),
            'items' => Item::factory()->enabled()->create(),
            'taxes' => Tax::factory()->enabled()->create(),
            'users' => $this->createColleague('accountant'),
            'vendors' => Contact::factory()->vendor()->enabled()->create(),
        };
    }

    protected function createRecordInUse(string $type): Model
    {
        $document = fn (string $type) => $this->dispatch(new CreateDocument(Document::factory()->$type()->items()->raw()));

        return match ($type) {
            'accounts' => Account::find(setting('default.account')),
            'categories' => $document('invoice')->category,
            'companies' => $this->company,
            'currencies' => Currency::code(default_currency())->sole(),
            'customers' => $document('invoice')->contact,
            'dashboards' => $this->user->dashboards()->sole(),
            'taxes' => $document('invoice')->item_taxes->sole()->tax,
            'users' => $this->user,
            'vendors' => $document('bill')->contact,
        };
    }

    protected function state(): array
    {
        $tables = ['accounts', 'categories', 'companies', 'contacts', 'currencies', 'dashboards', 'item_taxes', 'items', 'settings', 'taxes', 'user_dashboards', 'user_roles', 'users'];

        return array_map(fn ($table) => DB::table($table)->get()->map(fn ($row) => json_encode(Arr::except((array) $row, ['enabled', 'updated_at'])))->sort()->values()->all(), array_combine($tables, $tables));
    }
}
