<?php

namespace Tests\Feature;

use App\Models\ConvectionAsset;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\OperationalExpense;
use App\Models\Order;
use App\Models\OrderCost;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\GoogleSheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SpreadsheetDashboardParityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 31)->setTime(12, 0));
        $this->admin = User::factory()->create();
    }

    private function seedOverview(): void
    {
        $customer = Customer::create(['name' => 'Pelanggan Paritas']);
        $categories = [...array_keys(OrderCost::CATEGORIES), 'kategori_lama', 'kategori_lama_lain'];
        for ($i = 0; $i < 14; $i++) {
            $order = Order::create(['order_number' => 'PARITAS-'.$i, 'customer_id' => $customer->id,
                'name' => 'Seragam '.$i, 'grand_total' => 5000000, 'subtotal' => 5000000,
                'status' => $i === 13 ? 'cancelled' : ($i === 12 ? 'completed' : 'active'),
                'current_stage' => $i % 7 + 1, 'deadline' => $i === 12 ? null : ($i < 10 ? '2026-10-20' : '2026-11-10')]);
            $order->forceFill(['created_at' => $i % 2 ? '2026-10-10 10:00:00' : '2026-09-10 10:00:00'])->save();
            $order->createInitialStages();
            $order->stages()->where('stage_number', '<=', $i % 7)->update(['status' => 'completed']);
            $order->payments()->create(['type' => Payment::TYPE_DP, 'amount' => 1500000, 'payment_date' => '2026-09-20', 'method' => 'cash']);
            if ($i % 3 === 0 && $i !== 12) {
                $order->payments()->create(['type' => Payment::TYPE_SETTLEMENT, 'amount' => 3500000, 'payment_date' => '2026-10-25', 'method' => 'cash']);
            }
            $order->refreshPaymentStatus();
            $order->costs()->create(['category' => $categories[$i % count($categories)], 'description' => 'Belanja '.$i,
                'amount' => $i === 0 ? 6000000 : 2000000, 'spent_at' => $i % 2 ? '2026-10-15' : '2026-09-15']);
        }
        for ($i = 0; $i < 12; $i++) {
            OperationalExpense::create(['reference_no' => 'EXP-PARITAS-'.$i, 'title' => 'Pengeluaran '.$i,
                'expense_type' => $i < 10 ? 'personal' : 'convection', 'category' => 'lain_lain', 'amount' => 300000,
                'expense_date' => $i === 9 ? '2026-09-15' : ($i === 10 ? '2026-11-15' : '2026-10-15'), 'payment_method' => 'cash']);
        }
        $loan = Loan::create(['reference_no' => 'PIN-PARITAS', 'lender_name' => 'Kreditur', 'amount' => 12000000, 'loan_date' => '2026-10-01']);
        $loan->payments()->create(['reference_no' => 'CICIL-PARITAS', 'amount' => 2000000, 'payment_date' => '2026-10-15', 'payment_method' => 'cash']);
        foreach (['machinery' => 12000000, 'office_tech' => 0, 'other' => 3000000] as $category => $value) {
            ConvectionAsset::create(['code' => 'AST-'.$category, 'name' => $category, 'category' => $category,
                'quantity' => 2, 'purchase_price' => 20000000, 'current_value' => $value, 'condition' => 'good']);
        }
    }

    private function payload(): array
    {
        $service = app(GoogleSheetService::class);

        return [
            'orders' => Order::with(['customer', 'payments', 'items', 'costs', 'stages'])->latest()->get()->map(fn ($row) => $service->formatOrderData($row))->all(),
            'costs' => OrderCost::with('order')->get()->map(fn ($row) => $service->formatCostData($row))->all(),
            'payments' => Payment::with('order.customer')->get()->map(fn ($row) => $service->formatPaymentData($row))->all(),
            'expenses' => OperationalExpense::all()->map(fn ($row) => $service->formatExpenseData($row))->all(),
            'loans' => Loan::all()->map(fn ($row) => $service->formatLoanData($row))->all(),
            'loan_payments' => LoanPayment::with('loan')->get()->map(fn ($row) => $service->formatLoanPaymentData($row))->all(),
            'assets' => ConvectionAsset::all()->map(fn ($row) => $service->formatAssetData($row))->all(),
        ];
    }

    private function spreadsheet(array $payload, array $options = []): array
    {
        $process = new Process(['node', base_path('tests/Support/spreadsheet-runtime.cjs')]);
        $process->setTimeout(30);
        $process->setInput(json_encode(array_merge(['day' => today()->toDateString(), 'payload' => $payload], $options), JSON_THROW_ON_ERROR));
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertMatchesAdmin(array $sheet): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();
        $financials = $response->viewData('financials');
        $expected = array_intersect_key($financials, $sheet['financials']);
        $expected['order_value'] = $response->viewData('revenue')['order_value'];
        $expected['operating_cost'] = $financials['total_hpp'] + $financials['convection_expenses_total'];
        $this->assertEquals($expected, $sheet['financials'], 'Metrik dashboard berbeda.');
        $this->assertEquals($response->viewData('monthlyTrend')->all(), $sheet['monthly_trend']);
        $this->assertEquals($response->viewData('costComposition')->map(fn ($row) => array_diff_key($row, ['key' => true]))->all(), $sheet['cost_composition']);
        $this->assertSame($response->viewData('criticalOrders')->pluck('order_number')->all(), array_column($sheet['critical_orders'], 'order_number'));
        $this->assertSame($response->viewData('wipOrders')->pluck('order_number')->all(), array_column($sheet['wip_orders'], 'order_number'));
        $this->assertSame($response->viewData('wipOrders')->pluck('progress_pct')->all(), array_column($sheet['wip_orders'], 'progress_pct'));
        $this->assertSame($response->viewData('personalExpensesList')->pluck('reference_no')->all(), array_column($sheet['personal_expenses'], 'reference_no'));
    }

    public function test_cash_advances_net_surplus_and_shortfall_including_orders_without_dp(): void
    {
        $customer = Customer::create(['name' => 'Uji Talangan Bersih']);
        foreach ([
            ['SURPLUS', 'active', 3000000, 1000000],
            ['MINUS', 'active', 1000000, 4000000],
            ['TANPA-DP', 'active', 0, 1000000],
            ['SELESAI', 'completed', 0, 9000000],
            ['BATAL', 'cancelled', 0, 9000000],
        ] as [$number, $status, $dp, $hpp]) {
            $order = Order::create(['order_number' => $number, 'customer_id' => $customer->id,
                'name' => $number, 'status' => $status, 'grand_total' => 10000000, 'subtotal' => 10000000]);
            if ($dp > 0) {
                $order->payments()->create(['type' => Payment::TYPE_DP, 'amount' => $dp, 'payment_date' => today(), 'method' => 'cash']);
            }
            if ($number === 'MINUS') {
                // Pelunasan parsial tidak mengubah kolom Realisasi DP vs HPP.
                $order->payments()->create(['type' => Payment::TYPE_SETTLEMENT, 'amount' => 500000, 'payment_date' => today(), 'method' => 'cash']);
            }
            $order->refreshPaymentStatus();
            $order->costs()->create(['category' => 'fabric', 'description' => 'HPP', 'amount' => $hpp, 'spent_at' => today()]);
        }

        $sheet = $this->spreadsheet($this->payload(), ['rebuild' => true]);
        $this->assertSame(2000000, $sheet['financials']['total_cash_advances']);
        $this->assertMatchesAdmin($sheet);
        $response = $this->actingAs($this->admin)->get(route('admin.orders.index', ['cash_status' => 'deficit']))->assertOk();
        $response->assertSee('MINUS')->assertSee('TANPA-DP')->assertDontSee('SURPLUS')->assertDontSee('Nombok');
        $this->assertSame(2, $response->viewData('deficitCount'));

        $surplus = Order::where('order_number', 'SURPLUS')->firstOrFail();
        $surplus->payments()->create(['type' => Payment::TYPE_DP, 'amount' => 3000000, 'payment_date' => today(), 'method' => 'cash']);
        $surplus->refreshPaymentStatus();
        $sheet = $this->spreadsheet($this->payload());
        $this->assertSame(0, $sheet['financials']['total_cash_advances']);
        $this->assertMatchesAdmin($sheet);
    }

    public function test_all_metrics_match_admin_after_sync_and_rebuild(): void
    {
        $this->seedOverview();
        $sheet = $this->spreadsheet($this->payload(), ['rebuild' => true]);
        $this->assertMatchesAdmin($sheet);
        $this->assertSame(['PARITAS-12'], array_column($sheet['critical_orders'], 'order_number'));
        $this->assertSame(3500000, $sheet['financials']['critical_receivable']);
        $orderRows = array_column($sheet['order_rows'], null, 1);
        $this->assertSame(0, $orderRows['PARITAS-12'][12]);
        $this->assertSame(-500000, $orderRows['PARITAS-1'][12]);
        $this->assertSame([101, 102], array_column($sheet['charts'], 'id'));
        $this->assertSame([48, 48], array_column($sheet['charts'], 'row'));
        $this->assertSame('Tren Dashboard', $sheet['charts'][0]['ranges'][0][0]);
        $this->assertSame(9, $sheet['charts'][0]['ranges'][0][3]);
        $this->assertCount(22, $sheet['order_rows'][0]);
        $keys = [
            ['current_cash_balance', 'total_cash_advances', 'total_active_debt', 'real_cash_balance'],
            ['this_month_cash_inflow', 'this_month_global_outflow', 'critical_receivable', 'active_receivable'],
            ['order_value', 'operating_cost', 'net_profit', 'retained_earnings'],
            ['aset_mesin', 'aset_lain', 'total_aset_investasi', 'total_equity'],
        ];
        foreach ($keys as $row => $columns) {
            $width = intdiv(16, count($columns));
            foreach ($columns as $column => $key) {
                $this->assertSame($sheet['financials'][$key], $sheet['sheet']['grid'][(4 + $row * 3).','.(1 + $column * $width)]['value']);
            }
        }
        $this->assertSame('SISA PINJAMAN', $sheet['sheet']['grid']['3,9']['value']);
        $this->assertSame('KAS RIIL', $sheet['sheet']['grid']['3,13']['value']);
        $this->assertSame(
            $sheet['financials']['current_cash_balance'] + $sheet['financials']['total_cash_advances'] - $sheet['financials']['total_active_debt'],
            $sheet['sheet']['grid']['4,13']['value'],
        );
    }

    public function test_incremental_updates_and_deletions_match_admin_without_full_sync(): void
    {
        $this->seedOverview();
        $before = $this->payload();
        $service = app(GoogleSheetService::class);
        $order = Order::where('order_number', 'PARITAS-1')->firstOrFail();
        $cost = $order->costs()->firstOrFail();
        $costId = 'CST-'.$cost->id;
        $cost->delete();
        $payment = $order->payments()->firstOrFail();
        $paymentId = 'PAY-'.$payment->id;
        $payment->delete();
        $order->refreshPaymentStatus();
        $order->update(['deadline' => '2026-12-01']);
        $expense = OperationalExpense::firstOrFail();
        $expense->update(['expense_type' => 'convection', 'amount' => 900000]);
        $asset = ConvectionAsset::firstOrFail();
        $assetCode = $asset->code;
        $asset->delete();
        $operations = [
            ['action' => 'delete', 'entity' => 'cost', 'id' => $costId],
            ['action' => 'delete', 'entity' => 'payment', 'id' => $paymentId],
            ['type' => 'order', 'order' => $service->formatOrderData($order->fresh())],
            ['type' => 'expense', 'expense' => $service->formatExpenseData($expense->fresh())],
            ['action' => 'delete', 'entity' => 'asset', 'id' => $assetCode],
        ];
        $this->assertMatchesAdmin($this->spreadsheet($before, ['operations' => $operations]));
    }

    public function test_completed_and_paid_order_zeroes_dp_realization_on_sync(): void
    {
        $this->seedOverview();
        $before = $this->payload();
        $order = Order::where('order_number', 'PARITAS-3')->firstOrFail();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(-500000, $order->dp_vs_hpp);
        $order->update(['status' => 'completed']);

        $operations = [['type' => 'order', 'order' => app(GoogleSheetService::class)->formatOrderData($order)]];
        $sheet = $this->spreadsheet($before, ['operations' => $operations]);
        $orderRows = array_column($sheet['order_rows'], null, 1);
        $this->assertSame(0, $orderRows['PARITAS-3'][12]);
        $this->assertSame(0, $orderRows['PARITAS-3'][11]);
        $this->assertSame(['PARITAS-12'], array_column($sheet['critical_orders'], 'order_number'));
    }

    public function test_empty_dashboard_has_zero_totals_and_chart_installation_instructions(): void
    {
        $sheet = $this->spreadsheet($this->payload(), ['withCharts' => false]);
        $this->assertMatchesAdmin($sheet);
        $this->assertSame([], $sheet['charts']);
        $this->assertStringContainsString('Insert > Chart', $sheet['sheet']['grid']['49,1']['value']);
        $this->assertStringContainsString('Line chart', $sheet['sheet']['grid']['49,9']['value']);
    }

    public function test_annual_recap_uses_received_payments_and_all_transactions_for_the_selected_year(): void
    {
        $this->seedOverview();
        $sheet = $this->spreadsheet($this->payload());
        $recap = $sheet['annual_recap'];
        $this->assertSame(2026, $recap['year']);
        $this->assertCount(12, $recap['months']);
        $this->assertSame(21000000, $recap['months'][8]['receipts']);
        $this->assertSame(14000000, $recap['months'][9]['receipts']);
        $this->assertSame(18000000, $recap['months'][8]['hpp']);
        $this->assertSame(14000000, $recap['months'][9]['hpp']);
        $this->assertSame(300000, $recap['months'][9]['convection']);
        $this->assertSame(2700000, $recap['months'][9]['personal']);
        $this->assertSame(300000, $recap['months'][10]['convection']);
        $grid = $sheet['sheet']['grid'];
        $this->assertSame('=M30-M31', $grid['32,13']['value']);
        $this->assertSame('=SUM(M35:M36)', $grid['37,13']['value']);
        $this->assertSame('=M32-M37', $grid['40,13']['value']);
        $this->assertSame('=SUM($D$40:M40)', $grid['41,13']['value']);
        $this->assertSame('=SUM(D40:O40)', $grid['40,16']['value']);
        $this->assertSame('=O41', $grid['41,16']['value']);
        $this->assertStringContainsString('[Red]', $grid['40,13']['setNumberFormat']);

        $this->travelTo(now()->setDate(2027, 1, 31));
        $nextYear = $this->spreadsheet($this->payload());
        $this->assertSame(2027, $nextYear['annual_recap']['year']);
        $this->assertSame(0, array_sum(array_column($nextYear['annual_recap']['months'], 'receipts')));
        $this->assertSame(0, array_sum(array_column($nextYear['annual_recap']['months'], 'hpp')));
    }

    public function test_refresh_upgrades_the_previous_dashboard_layout_and_preserves_manual_charts(): void
    {
        $this->seedOverview();
        $sheet = $this->spreadsheet($this->payload(), ['legacyDashboard' => true]);
        $this->assertMatchesAdmin($sheet);
        $this->assertSame('KAS RIIL', $sheet['sheet']['grid']['3,13']['value']);
        $this->assertSame('TOTAL', $sheet['sheet']['grid']['28,16']['value']);
        $this->assertSame([101, 102], array_column($sheet['charts'], 'id'));
        $this->assertSame([1, 9], array_column($sheet['charts'], 'col'));
    }

    public function test_losses_and_the_eight_month_window_match_at_the_year_boundary(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 31));
        $customer = Customer::create(['name' => 'Uji Kerugian']);
        $order = Order::create(['order_number' => 'RUGI', 'customer_id' => $customer->id, 'name' => 'Uji',
            'grand_total' => 100000, 'subtotal' => 100000, 'status' => 'active']);
        $order->costs()->create(['category' => 'kain', 'description' => 'Rugi', 'amount' => 200050, 'spent_at' => today()]);
        $this->assertMatchesAdmin($this->spreadsheet($this->payload()));
    }

    public function test_deletion_routes_send_the_final_order_and_loan_balances(): void
    {
        $this->seedOverview();
        Setting::set('google_sheet_webhook_url', 'https://example.invalid/webhook');
        Setting::set('google_sheet_auto_sync', '1');
        Http::fake(['https://example.invalid/webhook' => Http::response(['status' => 'success'])]);
        $order = Order::where('order_number', 'PARITAS-1')->firstOrFail();
        $cost = $order->costs()->firstOrFail();
        $this->actingAs($this->admin)->delete(route('admin.orders.costs.destroy', ['order' => $order, 'cost' => $cost]))->assertRedirect();
        $lastOrder = Http::recorded()->filter(fn ($entry) => ($entry[0]->data()['type'] ?? '') === 'order')->last()[0]->data()['order'];
        $this->assertSame(0, $lastOrder['total_cost']);
        $this->assertSame(1500000, $lastOrder['dp_vs_hpp']);

        $payment = $order->payments()->firstOrFail();
        $this->delete(route('admin.payments.destroy', $payment))->assertRedirect();
        $lastOrder = Http::recorded()->filter(fn ($entry) => ($entry[0]->data()['type'] ?? '') === 'order')->last()[0]->data()['order'];
        $this->assertSame(0, $lastOrder['amount_paid']);
        $this->assertSame(0, $lastOrder['dp']);
        $this->assertSame(5000000, $lastOrder['remaining']);

        $loan = Loan::firstOrFail();
        $loanPayment = $loan->payments()->firstOrFail();
        $this->delete(route('admin.loans.payments.destroy', ['loan' => $loan, 'payment' => $loanPayment]))->assertRedirect();
        $lastLoan = Http::recorded()->filter(fn ($entry) => ($entry[0]->data()['type'] ?? '') === 'loan')->last()[0]->data()['loan'];
        $this->assertSame(12000000, $lastLoan['remaining_amount']);
        $this->assertSame(0, $lastLoan['amount_paid']);
    }
}
