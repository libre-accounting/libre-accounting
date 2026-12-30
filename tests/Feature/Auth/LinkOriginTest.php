<?php

namespace Tests\Feature\Auth;

use App\Jobs\Document\CreateDocument;
use App\Models\Common\Item;
use App\Models\Document\Document;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FeatureTestCase;

class LinkOriginTest extends FeatureTestCase
{
    protected $elsewhere = ['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://example.com/'];

    // The last word in the name of links (GET) that may be opened from anywhere
    protected $harmless = [
        // Pages, forms and files
        'create', 'dashboard', 'download', 'edit', 'export', 'finish', 'get', 'index', 'inline', 'pdf', 'print', 'show',
        // Redirects to a form or report
        'create-bill', 'create-expense', 'create-income', 'create-invoice', 'create-transfer', 'see-performance',
        // What forms and dialogs look up
        'autocomplete', 'config', 'currencies', 'currency', 'dial', 'fields', 'landingpages', 'transfer-dial',
        // What's new, and looking for updates
        'changelog', 'check',
        // The visitor's session and unread notifications
        'bills', 'forgot', 'invoices', 'login', 'logout', 'read', 'register', 'reset', 'switch',
        // Payment providers send customers back here
        'cancel',
    ];

    public function testEveryLinkThatChangesSomethingShouldWorkOnlyFromTheApp(): void
    {
        $this->loginAs();
        $this->withExceptionHandling();

        $links = collect(Route::getRoutes()->getRoutesByMethod()['GET'])
            ->filter(fn ($route) => array_intersect(['admin', 'common', 'guest', 'portal', 'preview', 'signed', 'wizard'], $route->middleware())
                && method_exists((string) $route->getControllerClass(), $route->getActionMethod())
                && ($route->named('companies.export') || ! in_array(Str::afterLast($route->getName(), '.'), $this->harmless)))
            ->map(fn ($route) => route($route->getName(), array_fill_keys($route->parameterNames(), 1)));

        $this->assertNotEmpty($links);

        foreach ($links as $link) {
            $status = $this->get($link, $this->elsewhere)->status();

            $this->assertSame(403, $status, "$link works from other websites. Add it to VerifyLinkOrigin, which its middleware group needs too, or here if it changes nothing.");

            $this->get($link)->assertDontSeeText(trans('errors.message.link'));
        }
    }

    public function testLinksElsewhereShouldChangeNothing(): void
    {
        $this->loginAs();
        $this->withExceptionHandling();

        $invoice = $this->createInvoice();
        $colleague = $this->createColleague();

        foreach ([route('invoices.cancelled', $invoice->id), route('users.disable', $colleague->id)] as $link) {
            $this->get($link, $this->elsewhere)->assertForbidden()->assertSeeText(trans('errors.message.link'));
        }

        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertTrue((bool) $colleague->fresh()->enabled);

        // Emails link to the page
        $this->get(route('invoices.show', $invoice->id), $this->elsewhere)->assertOk();

        $this->get(route('invoices.cancelled', $invoice->id))->assertRedirect();
        $this->get(route('users.disable', $colleague->id))->assertJson(['success' => true]);

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertFalse((bool) $colleague->fresh()->enabled);
    }

    public function testSigningInShouldNotOpenALinkElsewhere(): void
    {
        $this->loginAs();
        $this->withExceptionHandling();

        $invoice = $this->createInvoice();
        $link = route('invoices.cancelled', $invoice->id);

        $this->get(route('logout'));
        $this->get($link, $this->elsewhere)->assertForbidden();

        $this->assertNotSame($link, session()->previousUrl());
        $this->signIn()->assertJson(['redirect' => route($this->user->landing_page)]);

        $this->get(route('logout'));
        $this->get($link)->assertRedirect(route('login'));

        $this->signIn()->assertJson(['redirect' => $link]);
        $this->assertSame('sent', $invoice->fresh()->status);

        $this->get($link)->assertRedirect();
        $this->assertSame('cancelled', $invoice->fresh()->status);
    }

    public function testOnlyTheAppsOwnPagesShouldCount(): void
    {
        $this->loginAs();
        $this->withExceptionHandling();
        $this->flushHeaders();

        $link = route('items.enable', Item::factory()->create()->id);
        $own = route('items.index');

        foreach ([
            [200, 'same-origin', $own],
            // A proxy may tell browsers to hold back the address of the page
            [200, 'same-origin', null],
            // Browsers send nothing but the address over http
            [200, null, $own],
            [403, null, null],
            [403, null, 'http://example.com/'],
            [403, null, 'http://localhost.example.com/'],
            [403, null, 'http://localhost:8080/'],
            [403, null, 'http://example.com/://localhost/'],
            [403, 'cross-site', 'https://example.com/'],
            [403, 'cross-site', null],
            [403, 'same-site', null],
            // A bookmark, or a link in an email
            [403, 'none', null],
            // An old service worker in Firefox
            [403, 'same-origin', 'https://example.com/'],
        ] as [$status, $site, $referer]) {
            $response = $this->get($link, array_filter(['Sec-Fetch-Site' => $site, 'Referer' => $referer]));

            $this->assertSame($status, $response->status(), "$site, $referer");
        }
    }

    public function testServiceWorkerShouldLeaveRequestsToTheBrowser(): void
    {
        $this->assertDoesNotMatchRegularExpression('/(addEventListener\(\s*.|on)fetch/', file_get_contents(base_path('serviceworker.js')));
    }

    protected function createInvoice(): Document
    {
        return $this->dispatch(new CreateDocument(Document::factory()->invoice()->sent()->items()->raw()));
    }

    protected function signIn(): TestResponse
    {
        return $this->post(route('login.store'), ['email' => 'test@company.com', 'password' => '123456']);
    }
}
