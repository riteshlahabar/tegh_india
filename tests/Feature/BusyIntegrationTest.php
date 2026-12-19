<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Party;
use App\Models\User;
use App\Services\Busy\BusyApiClient;
use App\Services\Busy\BusyApiException;
use App\Services\Busy\BusyEndpoints;
use App\Services\Busy\BusyPayload;
use App\Services\Busy\BusySyncService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BusyIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'busy.base_url' => 'http://api.apnabazarapp.in/WebAPI/V2',
            'busy.timeout' => 10,
            'busy.default_company' => 'mumbai',
            // Only Mumbai is configured by default, matching the live state before
            // the other two credentials are entered. Tests that need a second
            // company opt in with configureGujarat().
            'busy.companies' => [
                'mumbai' => ['label' => 'Mumbai', 'username' => 'tegh-user', 'password' => 'secret'],
                'gujarat' => ['label' => 'Gujarat', 'username' => '', 'password' => ''],
                'pune' => ['label' => 'Pune', 'username' => '', 'password' => ''],
            ],
        ]);
    }

    private function configureGujarat(): void
    {
        config([
            'busy.companies.gujarat.username' => 'tegh-guj',
            'busy.companies.gujarat.password' => 'guj-secret',
        ]);
    }

    public function test_catalog_covers_every_apna_bazar_endpoint(): void
    {
        $this->assertCount(32, BusyEndpoints::CATALOG);
        $this->assertArrayHasKey('get_outstanding', BusyEndpoints::CATALOG);
        $this->assertArrayHasKey('get_accounts', BusyEndpoints::CATALOG);
        $this->assertSame('add_acccounts.php', BusyEndpoints::CATALOG['add_accounts']['path']);
        $this->assertSame('get_listofvoucherswithdetails.php', BusyEndpoints::CATALOG['get_list_of_vouchers_with_details']['path']);
    }

    public function test_client_posts_credentials_to_every_catalogued_endpoint(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => []], 200)]);

        $client = app(BusyApiClient::class);

        foreach (array_keys(BusyEndpoints::CATALOG) as $action) {
            $result = $client->call($action, [
                'Start_date' => '2026-04-01',
                'End_date' => '2026-08-29',
                'sd' => '2026-04-01',
                'ed' => '2026-08-29',
            ]);
            $this->assertIsArray($result);
        }

        Http::assertSentCount(count(BusyEndpoints::CATALOG));
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'get_outstanding.php')
                && $request['Username'] === 'tegh-user'
                && $request['Password'] === 'secret';
        });
        Http::assertSent(fn ($request) => str_contains($request->url(), 'get_accounts.php'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'get_listofvouchers.php'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'add_acccounts.php'));
    }

    public function test_client_rejects_unknown_actions_and_missing_credentials(): void
    {
        $this->expectException(BusyApiException::class);
        app(BusyApiClient::class)->call('not_a_real_action');
    }

    public function test_client_requires_credentials(): void
    {
        config(['busy.companies.mumbai.username' => '', 'busy.companies.mumbai.password' => '']);
        $this->expectException(BusyApiException::class);
        app(BusyApiClient::class)->getOutstanding();
    }

    public function test_client_sends_the_credentials_of_the_company_it_is_bound_to(): void
    {
        $this->configureGujarat();
        Http::fake(['*' => Http::response(['statuscode' => 200, 'result' => []], 200)]);

        app(BusyApiClient::class)->forCompany('gujarat')->getOutstanding();

        Http::assertSent(fn ($request) => $request['Username'] === 'tegh-guj'
            && $request['Password'] === 'guj-secret');
    }

    public function test_binding_a_company_does_not_leak_into_the_shared_client(): void
    {
        $this->configureGujarat();
        Http::fake(['*' => Http::response(['statuscode' => 200, 'result' => []], 200)]);

        $client = app(BusyApiClient::class);
        $client->forCompany('gujarat')->getOutstanding();
        $client->getOutstanding();

        $this->assertSame('mumbai', $client->company());
        Http::assertSent(fn ($request) => $request['Username'] === 'tegh-user');
    }

    public function test_an_unconfigured_company_is_reported_by_name(): void
    {
        $this->expectException(BusyApiException::class);
        $this->expectExceptionMessage('Pune');

        app(BusyApiClient::class)->forCompany('pune')->getOutstanding();
    }

    public function test_sync_upserts_parties_and_invoices_from_busy(): void
    {
        Http::fake($this->syncHttpFake());

        $summary = app(BusySyncService::class)->sync('test');

        $this->assertGreaterThan(0, $summary['parties_upserted']);
        $this->assertGreaterThan(0, $summary['invoices_upserted']);

        $party = Party::where('busy_party_id', 'P-1001')->first();
        $this->assertNotNull($party);
        $this->assertSame('ABC Electricals Pvt Ltd', $party->name);
        $this->assertSame('9810097411', $party->mobile);

        $invoice = Invoice::where('busy_invoice_id', 'INV-UID-2500')->first();
        $this->assertNotNull($invoice);
        $this->assertSame($party->id, $invoice->party_id);
        $this->assertSame('INV-2500', $invoice->invoice_no);
        $this->assertEquals(245000.0, (float) $invoice->outstanding);
        $this->assertEquals(50000.0, (float) $invoice->received_amount);
    }

    public function test_sync_does_not_overwrite_crm_followup_fields(): void
    {
        $assignee = User::factory()->create(['role' => 'telecaller']);
        $party = Party::create([
            'name' => 'Old Name',
            'company' => 'mumbai',
            'code' => 'TC-2000',
            'busy_party_id' => 'P-1001',
            'assigned_to' => $assignee->id,
        ]);
        Invoice::create([
            'party_id' => $party->id,
            'company' => 'mumbai',
            'invoice_no' => 'INV-2500',
            'busy_invoice_id' => 'INV-UID-2500',
            'invoice_date' => '2026-07-01',
            'due_date' => '2026-07-31',
            'invoice_amount' => 295000,
            'received_amount' => 0,
            'outstanding' => 295000,
            'assigned_to' => $assignee->id,
            'next_followup_on' => '2026-09-01',
        ]);

        Http::fake($this->syncHttpFake());

        app(BusySyncService::class)->sync('test');

        $party->refresh();
        $invoice = Invoice::where('busy_invoice_id', 'INV-UID-2500')->first();

        $this->assertSame($assignee->id, $party->assigned_to);
        $this->assertSame($assignee->id, $invoice->assigned_to);
        $this->assertSame('2026-09-01', optional($invoice->next_followup_on)->toDateString());
        $this->assertEquals(245000.0, (float) $invoice->outstanding);
        $this->assertSame('ABC Electricals Pvt Ltd', $party->name);
    }

    public function test_broker_name_is_read_from_the_outstanding_response(): void
    {
        $this->assertSame('MR.BUNNY', BusyPayload::broker(['Brokername' => ' MR.BUNNY ']));
        $this->assertSame('Mrs.Reena', BusyPayload::broker(['Brokername' => 'Mrs.Reena'], 'MR.BUNNY'));
        $this->assertNull(BusyPayload::broker(['Brokername' => ''], 'MR.BUNNY'));
        $this->assertSame('MR.BUNNY', BusyPayload::broker(['Inv_No' => 'TCIPL/1'], 'MR.BUNNY'));
    }

    public function test_sync_stores_changes_and_clears_the_invoice_broker(): void
    {
        $broker = 'MR.BUNNY';
        Http::fake([
            '*get_outstanding.php' => function () use (&$broker) {
                return Http::response(['statuscode' => 200, 'result' => [[
                    'ERPCode' => 423,
                    'Brokername' => $broker,
                    'Inv_Date' => '2026-07-01 00:00:00',
                    'Inv_No' => 'TCIPL/1001/26-27',
                    'Account_Name' => 'ABC Electricals Pvt Ltd',
                    'Inv_Amount' => 1000,
                    'Outstanding_Amt' => 1000,
                    'DueDate' => '2026-07-31 00:00:00',
                ]]], 200);
            },
            '*' => Http::response(['statuscode' => 200, 'result' => []], 200),
        ]);

        foreach (['MR.BUNNY' => 'MR.BUNNY', 'Mrs.Reena' => 'Mrs.Reena', '' => null] as $sent => $stored) {
            $broker = $sent;
            app(BusySyncService::class)->sync('test', company: 'mumbai');

            $this->assertSame($stored, Invoice::where('invoice_no', 'TCIPL/1001/26-27')->firstOrFail()->sales_person);
        }
    }

    public function test_sync_stores_changes_and_clears_the_invoice_po_name(): void
    {
        $poName = 'PO-9000';
        Http::fake([
            '*get_outstanding.php' => function () use (&$poName) {
                return Http::response(['statuscode' => 200, 'result' => [[
                    'ERPCode' => 423,
                    'POName' => $poName,
                    'Inv_Date' => '2026-07-01 00:00:00',
                    'Inv_No' => 'TCIPL/1001/26-27',
                    'Account_Name' => 'ABC Electricals Pvt Ltd',
                    'Inv_Amount' => 1000,
                    'Outstanding_Amt' => 1000,
                    'DueDate' => '2026-07-31 00:00:00',
                ]]], 200);
            },
            '*' => Http::response(['statuscode' => 200, 'result' => []], 200),
        ]);

        foreach (['PO-9000' => 'PO-9000', ' Site B ' => 'Site B', '' => null] as $sent => $stored) {
            $poName = $sent;
            app(BusySyncService::class)->sync('test', company: 'mumbai');

            $this->assertSame($stored, Invoice::where('invoice_no', 'TCIPL/1001/26-27')->firstOrFail()->po_name);
        }
    }

    public function test_sync_marks_invoices_paid_when_they_leave_outstanding(): void
    {
        $party = Party::create([
            'name' => 'Paid Party',
            'company' => 'mumbai',
            'code' => 'TC-PAID',
            'busy_party_id' => 'P-1001',
        ]);
        Invoice::create([
            'party_id' => $party->id,
            'company' => 'mumbai',
            'invoice_no' => 'INV-OLD',
            'busy_invoice_id' => 'INV-OLD-1',
            'invoice_date' => '2026-01-01',
            'due_date' => '2026-01-31',
            'invoice_amount' => 10000,
            'received_amount' => 0,
            'outstanding' => 10000,
        ]);

        Http::fake($this->syncHttpFake());

        app(BusySyncService::class)->sync('test');

        $closed = Invoice::where('busy_invoice_id', 'INV-OLD-1')->first();
        $this->assertEquals(0.0, (float) $closed->outstanding);
        $this->assertSame('Paid', $closed->status);
    }

    public function test_admin_can_list_and_call_busy_apis(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => [['Name' => 'X']]], 200)]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get('/admin/busy')
            ->assertOk()
            ->assertSee('Fetch from BUSY')
            ->assertSee('What do you want to see?')
            ->assertSee('Get Account Outstanding')
            ->assertSee('Add New Account Master')
            ->assertSee('Show records')
            ->assertSee('Which company?')
            ->assertSee('no credentials');

        $this->actingAs($admin)
            ->getJson('/admin/busy/api')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(32, 'data');

        $this->actingAs($admin)
            ->postJson('/admin/busy/api/get_outstanding')
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'get_outstanding.php'));
    }

    public function test_busy_api_page_calls_the_company_that_was_picked(): void
    {
        $this->configureGujarat();
        Http::fake(['*' => Http::response(['statuscode' => 200, 'result' => []], 200)]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->postJson('/admin/busy/api/get_outstanding', ['company' => 'gujarat'])
            ->assertOk()
            ->assertJsonPath('company', 'gujarat');

        Http::assertSent(fn ($request) => $request['Username'] === 'tegh-guj');
    }

    public function test_busy_api_page_does_not_forward_company_to_apna_bazar(): void
    {
        $this->configureGujarat();
        Http::fake(['*' => Http::response(['statuscode' => 200, 'result' => []], 200)]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson('/admin/busy/api/get_outstanding', ['company' => 'gujarat']);

        // Apna Bazar has no company field; passing one through would be noise at
        // best and could confuse an endpoint that echoes unknown params.
        Http::assertSent(fn ($request) => ! isset($request['company']));
    }

    public function test_busy_api_page_rejects_an_unknown_company(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->postJson('/admin/busy/api/get_outstanding', ['company' => 'delhi'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_sync_button_can_target_a_single_company(): void
    {
        $this->configureGujarat();
        Http::fake($this->perCompanyFake());
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/busy-sync', ['company' => 'gujarat'])->assertRedirect();

        $this->assertDatabaseHas('busy_sync_logs', ['company' => 'gujarat']);
        $this->assertDatabaseMissing('busy_sync_logs', ['company' => 'mumbai']);
    }

    public function test_telecaller_cannot_call_busy_api_proxy(): void
    {
        $user = User::factory()->create(['role' => 'telecaller']);

        $this->actingAs($user)
            ->get('/admin/busy')
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson('/admin/busy/api/get_outstanding')
            ->assertForbidden();
    }

    public function test_artisan_busy_sync_runs_the_sync_service(): void
    {
        Http::fake($this->syncHttpFake());

        $this->artisan('busy:sync')->assertSuccessful();

        $this->assertDatabaseHas('parties', ['busy_party_id' => 'P-1001']);
        $this->assertDatabaseHas('invoices', ['busy_invoice_id' => 'INV-UID-2500']);
    }

    public function test_sync_preserves_outstanding_when_sales_vouchers_present_and_stores_narration(): void
    {
        $ok = fn (array $data) => Http::response(['status' => 'success', 'data' => $data], 200);

        Http::fake([
            'api.apnabazarapp.in/WebAPI/V2/get_accounts.php' => $ok([
                [
                    'ERP_code' => 'P-1001',
                    'Name' => 'ABC Electricals Pvt Ltd',
                    'Alias' => 'TC-2000',
                ],
            ]),
            'api.apnabazarapp.in/WebAPI/V2/get_outstanding.php' => $ok([
                [
                    'ERP_code' => 'P-1001',
                    'PartyName' => 'ABC Electricals Pvt Ltd',
                    'Inv_No' => 'TCIPL/5000/26-27',
                    'Inv_Date' => '2026-10-01',
                    'DueDate' => '2026-10-31',
                    'Inv_Amount' => 150000,
                    'Outstanding_Amt' => 150000,
                    'Narration' => 'Project Alpha Payment Pending',
                ],
            ]),
            'api.apnabazarapp.in/WebAPI/V2/get_listofvouchers.php' => $ok([
                [
                    'Date' => '2026-10-01 00:00:00',
                    'VchCode' => 9999,
                    'VoucherNumber' => 'TCIPL/5000/26-27',
                    'VchType' => 9,
                    'Account' => 'ABC Electricals Pvt Ltd',
                    'Amount' => 150000,
                ],
                [
                    'Date' => '2026-10-02 00:00:00',
                    'VchCode' => 8888,
                    'VoucherNumber' => 'TCIPL/9999/26-27',
                    'VchType' => 9,
                    'Account' => 'ABC Electricals Pvt Ltd',
                    'Amount' => 0,
                ],
            ]),
            'api.apnabazarapp.in/WebAPI/V2/get_CancelledVoucherList.php' => $ok([]),
            '*' => $ok([]),
        ]);

        app(BusySyncService::class)->sync('test');

        $invoice = Invoice::where('invoice_no', 'TCIPL/5000/26-27')->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(150000.0, (float) $invoice->outstanding);
        $this->assertEquals(0.0, (float) $invoice->received_amount);
        $this->assertSame('Project Alpha Payment Pending', $invoice->narration);
        $this->assertSame('Project Alpha Payment Pending', $invoice->po_no);
        $this->assertNotSame('Paid', $invoice->computed_status);

        // Ensure TCIPL/9999/26-27 was NOT created as a zombie $0 invoice
        $this->assertNull(Invoice::where('invoice_no', 'TCIPL/9999/26-27')->first());
    }

    public function test_sync_visits_every_configured_company(): void
    {
        $this->configureGujarat();
        Http::fake($this->perCompanyFake());

        $summary = app(BusySyncService::class)->sync('test');

        $this->assertSame(['mumbai', 'gujarat'], array_keys($summary['companies']));
        $this->assertSame([], $summary['errors']);

        $this->assertDatabaseHas('parties', ['busy_party_id' => 'P-1001', 'company' => 'mumbai']);
        $this->assertDatabaseHas('parties', ['busy_party_id' => 'P-1001', 'company' => 'gujarat']);
    }

    public function test_the_same_erp_code_in_two_companies_stays_two_parties(): void
    {
        $this->configureGujarat();
        Http::fake($this->perCompanyFake());

        app(BusySyncService::class)->sync('test');

        // ERP 153 is POLYCAB in Mumbai and YCube in Gujarat on the live data. One
        // row winning would silently reattach the other company's invoices.
        $parties = Party::withoutGlobalScope('busy_source')->where('busy_party_id', 'P-1001')->get();

        $this->assertCount(2, $parties);
        $this->assertEqualsCanonicalizing(
            ['ABC Electricals Pvt Ltd', 'Gujarat Cables LLP'],
            $parties->pluck('name')->all(),
        );
    }

    public function test_syncing_one_company_does_not_close_another_companys_invoices(): void
    {
        $this->configureGujarat();
        $mumbai = Party::create(['name' => 'Mumbai Party', 'company' => 'mumbai', 'code' => 'M-1', 'busy_party_id' => 'P-1001']);
        $untouched = Invoice::create([
            'party_id' => $mumbai->id,
            'company' => 'mumbai',
            'invoice_no' => 'MUM-OPEN',
            'busy_invoice_id' => 'MUM-OPEN-1',
            'invoice_date' => '2026-01-01',
            'due_date' => '2026-01-31',
            'invoice_amount' => 90000,
            'received_amount' => 0,
            'outstanding' => 90000,
        ]);

        Http::fake($this->perCompanyFake());

        app(BusySyncService::class)->sync('test', company: 'gujarat');

        // closeMissingOutstanding() pays off invoices absent from the outstanding
        // response. Unscoped, Gujarat's response would close every Mumbai invoice.
        $untouched->refresh();
        $this->assertEquals(90000.0, (float) $untouched->outstanding);
        $this->assertNotSame('Paid', $untouched->status);
    }

    public function test_one_company_failing_does_not_stop_the_others(): void
    {
        $this->configureGujarat();
        Http::fake([
            '*get_outstanding.php' => function ($request) {
                return $request['Username'] === 'tegh-guj'
                    ? Http::response(['statuscode' => 400, 'statusresponse' => 'unauthorized user details'], 200)
                    : Http::response(['status' => 'success', 'data' => []], 200);
            },
            '*' => Http::response(['status' => 'success', 'data' => []], 200),
        ]);

        $summary = app(BusySyncService::class)->sync('test');

        $this->assertArrayHasKey('gujarat', $summary['errors']);
        $this->assertArrayNotHasKey('mumbai', $summary['errors']);
        $this->assertDatabaseHas('busy_sync_logs', ['company' => 'mumbai', 'status' => 'success']);
        $this->assertDatabaseHas('busy_sync_logs', ['company' => 'gujarat', 'status' => 'error']);
    }

    public function test_outstanding_region_filter_reads_the_company_column(): void
    {
        $this->seedOneInvoicePerCompany();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin/outstanding?city=Gujarat')
            ->assertOk()
            ->assertSee('TCIG/100/26-27')
            ->assertDontSee('TCIPL/200/26-27')
            ->assertDontSee('TCIPLP/300/26-27');
    }

    public function test_a_mumbai_party_addressed_in_pune_stays_under_mumbai(): void
    {
        $this->seedOneInvoicePerCompany();
        $admin = User::factory()->admin()->create();

        // The old filter guessed the region from parties.city, so this row - a
        // Mumbai-company ledger for a Pune-based customer - showed under Pune.
        $this->actingAs($admin)->get('/admin/outstanding?city=Pune')
            ->assertOk()
            ->assertDontSee('TCIPL/200/26-27');

        $this->actingAs($admin)->get('/admin/outstanding?city=Mumbai')
            ->assertOk()
            ->assertSee('TCIPL/200/26-27');
    }

    public function test_each_company_keeps_its_own_invoice_prefix(): void
    {
        $this->seedOneInvoicePerCompany();
        $admin = User::factory()->admin()->create();

        // A single hardcoded TCIPL% hid every Gujarat invoice and matched Pune only
        // because TCIPLP happens to begin with TCIPL.
        $this->actingAs($admin)->get('/admin/outstanding')
            ->assertOk()
            ->assertSee('TCIPL/200/26-27')
            ->assertSee('TCIG/100/26-27')
            ->assertSee('TCIPLP/300/26-27')
            ->assertDontSee('JV-900/26-27');
    }

    public function test_region_and_city_narrow_together(): void
    {
        $this->seedOneInvoicePerCompany();
        $admin = User::factory()->admin()->create();

        // Region alone.
        $this->actingAs($admin)->get('/admin/outstanding?company=Mumbai')
            ->assertOk()
            ->assertSee('TCIPL/200/26-27')
            ->assertDontSee('TCIG/100/26-27');

        // Region plus a city inside it.
        $this->actingAs($admin)->get('/admin/outstanding?company=Mumbai&city=Pune')
            ->assertOk()
            ->assertSee('TCIPL/200/26-27');

        // A city that exists, but not in this region, must exclude everything
        // rather than quietly widening back to the whole region.
        $this->actingAs($admin)->get('/admin/outstanding?company=Mumbai&city=Ahmedabad')
            ->assertOk()
            ->assertDontSee('TCIPL/200/26-27')
            ->assertDontSee('TCIG/100/26-27');
    }

    public function test_city_dropdown_lists_only_the_towns_of_its_region(): void
    {
        $this->seedOneInvoicePerCompany();
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->get('/admin/outstanding')->assertOk();
        $byCompany = $response->viewData('citiesByCompany');

        $this->assertSame(['Ahmedabad'], $byCompany['gujarat']);
        $this->assertSame(['Pune'], $byCompany['pune']);

        // Mumbai's only town here is Pune, from the TCIPL/ invoice. 'Mumbai'
        // belongs to the JV- party, which the page never shows, so offering it
        // would give a city that returns nothing when picked.
        $this->assertSame(['Pune'], $byCompany['mumbai']);
        $this->assertNotContains('Mumbai', $byCompany['']);
    }

    public function test_an_old_link_sending_the_region_as_city_still_works(): void
    {
        $this->seedOneInvoicePerCompany();
        $admin = User::factory()->admin()->create();

        // The mobile API and existing bookmarks send ?city=Gujarat meaning the
        // region. That has to keep filtering by company, not by town.
        $this->actingAs($admin)->get('/admin/outstanding?city=Gujarat')
            ->assertOk()
            ->assertSee('TCIG/100/26-27')
            ->assertDontSee('TCIPL/200/26-27');
    }

    private function seedOneInvoicePerCompany(): void
    {
        $rows = [
            ['mumbai', 'Mumbai Co Party', 'Pune', 'TCIPL/200/26-27'],
            ['gujarat', 'Gujarat Co Party', 'Ahmedabad', 'TCIG/100/26-27'],
            ['pune', 'Pune Co Party', 'Pune', 'TCIPLP/300/26-27'],
            ['mumbai', 'Journal Party', 'Mumbai', 'JV-900/26-27'],
        ];

        foreach ($rows as $i => [$company, $name, $city, $invoiceNo]) {
            $party = Party::create([
                'name' => $name,
                'company' => $company,
                'city' => $city,
                'code' => 'C-'.$i,
                'busy_party_id' => 'P-'.$i,
            ]);

            Invoice::create([
                'party_id' => $party->id,
                'company' => $company,
                'invoice_no' => $invoiceNo,
                'busy_invoice_id' => 'UID-'.$i,
                'invoice_date' => '2026-07-01',
                'due_date' => '2026-07-31',
                'invoice_amount' => 10000,
                'received_amount' => 0,
                'outstanding' => 10000,
            ]);
        }
    }

    /**
     * Mumbai and Gujarat return different parties under the same ERP code, which is
     * what the live companies do. The fake switches on the credentials, since the
     * URL is identical for every company.
     *
     * @return array<string, callable>
     */
    private function perCompanyFake(): array
    {
        $ok = fn (array $data) => Http::response(['status' => 'success', 'data' => $data], 200);

        return [
            '*get_accounts.php' => fn ($request) => $ok($request['Username'] === 'tegh-guj' ? [
                ['ERP_code' => 'P-1001', 'Name' => 'Gujarat Cables LLP', 'Alias' => 'GJ-1', 'City' => 'Ahmedabad'],
            ] : [
                ['ERP_code' => 'P-1001', 'Name' => 'ABC Electricals Pvt Ltd', 'Alias' => 'TC-2000', 'City' => 'Mumbai'],
            ]),
            '*get_outstanding.php' => fn ($request) => $ok($request['Username'] === 'tegh-guj' ? [
                [
                    'ERP_code' => 'P-1001', 'PartyName' => 'Gujarat Cables LLP', 'Alias' => 'GJ-1',
                    'BillNo' => 'GJ-900', 'VchCode' => 'GJ-UID-900', 'BillDate' => '2026-07-01',
                    'DueDate' => '2026-07-31', 'BillAmt' => 50000, 'BalAmt' => 50000,
                ],
            ] : [
                [
                    'ERP_code' => 'P-1001', 'PartyName' => 'ABC Electricals Pvt Ltd', 'Alias' => 'TC-2000',
                    'BillNo' => 'INV-2500', 'VchCode' => 'INV-UID-2500', 'BillDate' => '2026-07-01',
                    'DueDate' => '2026-07-31', 'BillAmt' => 295000, 'RecdAmt' => 50000, 'BalAmt' => 245000,
                ],
            ]),
            '*' => $ok([]),
        ];
    }

    /**
     * @return array<string, PromiseInterface>
     */
    private function syncHttpFake(): array
    {
        $ok = fn (array $data) => Http::response(['status' => 'success', 'data' => $data], 200);

        return [
            'api.apnabazarapp.in/WebAPI/V2/get_accounts.php' => $ok([
                [
                    'ERP_code' => 'P-1001',
                    'Name' => 'ABC Electricals Pvt Ltd',
                    'Alias' => 'TC-2000',
                    'Mobile' => '9810097411',
                    'Email' => 'accounts@abc.com',
                    'City' => 'Mumbai',
                    'State' => 'Maharashtra',
                    'Gst_no' => '27AABCU9603R1ZM',
                    'Print_name' => 'ABC Electricals',
                ],
            ]),
            'api.apnabazarapp.in/WebAPI/V2/get_outstanding.php' => $ok([
                [
                    'ERP_code' => 'P-1001',
                    'PartyName' => 'ABC Electricals Pvt Ltd',
                    'Alias' => 'TC-2000',
                    'BillNo' => 'INV-2500',
                    'VchCode' => 'INV-UID-2500',
                    'BillDate' => '2026-07-01',
                    'DueDate' => '2026-07-31',
                    'BillAmt' => 295000,
                    'RecdAmt' => 50000,
                    'BalAmt' => 245000,
                    'SalesPerson' => 'R. Bhosale',
                    'Branch' => 'Mumbai HQ',
                ],
            ]),
            'api.apnabazarapp.in/WebAPI/V2/get_listofvouchers.php' => $ok([]),
            'api.apnabazarapp.in/WebAPI/V2/get_CancelledVoucherList.php' => $ok([]),
            '*' => $ok([]),
        ];
    }
}
