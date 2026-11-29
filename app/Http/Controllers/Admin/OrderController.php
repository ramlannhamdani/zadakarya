<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Services\GoogleSheetService;
use App\Support\ImageUploader;
use App\Support\Sequence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $cashStatus = $request->query('cash_status');
        $filter = $request->query('filter');

        $deficitCount = 0;
        try {
            if (Schema::hasTable('order_costs')) {
                $deficitCount = Order::where('status', 'active')
                    ->whereRaw('(SELECT COALESCE(SUM(amount), 0) FROM order_costs WHERE order_costs.order_id = orders.id) > (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payments.order_id = orders.id AND payments.type = ?)', [Payment::TYPE_DP])
                    ->count();
            }
        } catch (\Throwable) {
        }

        $completedUnpaid = Order::where('status', 'completed')->where('payment_status', '!=', 'paid');
        $readyToBillCount = (clone $completedUnpaid)->count();
        $readyToBillReceivable = (int) (clone $completedUnpaid)->get(['grand_total', 'amount_paid'])->sum(fn ($o) => max(0, $o->grand_total - $o->amount_paid));

        $orders = Order::with(['customer', 'items', 'costs', 'payments'])
            ->when($filter === 'ready_to_bill', fn ($q) => $q->where('status', 'completed')->where('payment_status', '!=', 'paid'))
            ->when(! $filter && in_array($status, ['active', 'completed', 'cancelled']), fn ($q) => $q->where('status', $status))
            ->when($cashStatus === 'deficit', function ($q) {
                $q->where('status', 'active')
                    ->whereRaw('(SELECT COALESCE(SUM(amount), 0) FROM order_costs WHERE order_costs.order_id = orders.id) > (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payments.order_id = orders.id AND payments.type = ?)', [Payment::TYPE_DP]);
            })
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->q.'%';
                $q->where(fn ($w) => $w->where('order_number', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $term)->orWhere('company', 'like', $term)));
            })
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $stats = [
            'total' => Order::count(),
            'active' => Order::where('status', 'active')->count(),
            'completed' => Order::where('status', 'completed')->count(),
            'unpaid' => Order::where('payment_status', '!=', 'paid')->where('status', '!=', 'cancelled')->count(),
        ];

        return view('admin.orders.index', compact('orders', 'status', 'cashStatus', 'filter', 'deficitCount', 'readyToBillCount', 'readyToBillReceivable', 'stats'));
    }

    public function create(Request $request)
    {
        return view('admin.orders.create', [
            'customers' => Customer::orderBy('name')->get(),
            'selectedCustomer' => $request->query('customer'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $order = DB::transaction(function () use ($data) {
            $order = Order::create([
                'order_number' => Sequence::orderNumber(),
                'customer_id' => $data['customer_id'],
                'name' => $data['name'],
                'discount' => (int) ($data['discount'] ?? 0),
                'dp_amount' => $data['dp_amount'] ?? null,
                'deadline' => $data['deadline'] ?? null,
                'estimated_completion' => $data['estimated_completion'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $i => $item) {
                $order->items()->create([
                    'product_name' => $item['product_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => (int) $item['quantity'],
                    'unit' => $item['unit'] ?: 'pcs',
                    'unit_price' => (int) $item['unit_price'],
                    'total' => (int) $item['quantity'] * (int) $item['unit_price'],
                    'sort_order' => $i,
                ]);
            }

            $order->createInitialStages();
            $order->refreshTotals();
            $order->logActivity('Pesanan dibuat dengan nomor '.$order->order_number);

            // Invoice otomatis dari item yang sama (bisa dimatikan lewat centang di form).
            $invoice = null;
            if ($data['create_invoice']) {
                $invoice = $order->invoices()->create([
                    'invoice_number' => Invoice::nextNumberFor($order),
                    'date' => now()->toDateString(),
                    'due_date' => $data['deadline'] ?? null,
                    'discount' => (int) ($data['discount'] ?? 0),
                ]);
                foreach ($order->items as $i => $item) {
                    $invoice->items()->create([
                        'description' => trim($item->product_name.($item->description ? ' — '.$item->description : '')),
                        'quantity' => $item->quantity,
                        'unit' => $item->unit,
                        'unit_price' => $item->unit_price,
                        'total' => $item->total,
                        'sort_order' => $i,
                    ]);
                }
                $invoice->refreshTotals();
                $order->logActivity('Invoice '.$invoice->invoice_number.' dibuat otomatis dari pesanan');
            }

            // DP yang sudah diterima langsung dicatat sebagai pembayaran (mengurangi sisa, bukan total).
            if ($data['record_dp'] && ! empty($data['dp_amount'])) {
                $order->payments()->create([
                    'invoice_id' => $invoice?->id,
                    'amount' => (int) $data['dp_amount'],
                    'type' => Payment::TYPE_DP,
                    'payment_date' => $data['dp_date'] ?? now()->toDateString(),
                    'method' => $data['dp_method'] ?? 'transfer',
                    'note' => 'DP',
                    'recorded_by' => auth()->id(),
                ]);
                $order->refreshPaymentStatus();
                $order->logActivity('DP '.rupiah((int) $data['dp_amount']).' dicatat saat pesanan dibuat — status: '.$order->payment_status_label);
            }

            return $order;
        });

        app(GoogleSheetService::class)->syncOrder($order);

        return redirect()
            ->route('admin.orders.show', $order)
            ->with('success', 'Pesanan '.$order->order_number.' berhasil dibuat.');
    }

    public function show(Request $request, Order $order)
    {
        $order->load([
            'customer', 'items', 'stages.updater', 'activities.user',
            'attachments', 'productionPhotos', 'invoices', 'payments.invoice',
            'costs.recorder',
        ]);

        return view('admin.orders.show', [
            'order' => $order,
            'tab' => $request->query('tab', 'overview'),
        ]);
    }

    public function edit(Order $order)
    {
        $order->load('items');

        return view('admin.orders.edit', [
            'order' => $order,
            'customers' => Customer::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Order $order)
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($order, $data) {
            $order->update([
                'customer_id' => $data['customer_id'],
                'name' => $data['name'],
                'discount' => (int) ($data['discount'] ?? 0),
                'dp_amount' => $data['dp_amount'] ?? null,
                'deadline' => $data['deadline'] ?? null,
                'estimated_completion' => $data['estimated_completion'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $order->items()->delete();
            foreach ($data['items'] as $i => $item) {
                $order->items()->create([
                    'product_name' => $item['product_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => (int) $item['quantity'],
                    'unit' => $item['unit'] ?: 'pcs',
                    'unit_price' => (int) $item['unit_price'],
                    'total' => (int) $item['quantity'] * (int) $item['unit_price'],
                    'sort_order' => $i,
                ]);
            }

            $order->refreshTotals();
            $order->logActivity('Data pesanan diperbarui');
        });

        app(GoogleSheetService::class)->syncOrder($order);

        return redirect()
            ->route('admin.orders.show', $order)
            ->with('success', 'Pesanan diperbarui.');
    }

    public function updateStatus(Request $request, Order $order)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Order::STATUSES))],
        ]);

        $order->update(['status' => $data['status']]);
        $order->logActivity('Status pesanan diubah menjadi '.$order->status_label);

        app(GoogleSheetService::class)->syncOrder($order);

        return back()->with('success', 'Status pesanan diperbarui.');
    }

    public function updateNotes(Request $request, Order $order)
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:10000']]);

        $order->update(['notes' => $data['notes']]);

        return back()->with('success', 'Catatan internal disimpan.');
    }

    /**
     * Hapus pesanan beserta seluruh turunannya. Baris invoice, pembayaran,
     * tahap, foto, dan lampiran ikut terhapus lewat cascade di database;
     * file fisiknya dihapus manual di sini agar tidak menumpuk di storage.
     *
     * Pembayaran yang ikut terhapus otomatis mengurangi total pendapatan
     * dan grafik di dashboard, karena keduanya dihitung dari tabel payments.
     */
    public function destroy(Order $order)
    {
        $number = $order->order_number;

        // Dikirim selagi id-nya masih ada; tanpa ini baris pesanan beserta omzet
        // dan labanya tertinggal selamanya di spreadsheet.
        $order->loadMissing(['costs', 'payments']);
        app(GoogleSheetService::class)->deleteOrder($order);

        DB::transaction(function () use ($order) {
            foreach ($order->productionPhotos as $photo) {
                ImageUploader::delete($photo->image_path, 'local');
                ImageUploader::delete($photo->thumb_path, 'local');
            }

            foreach ($order->payments as $payment) {
                ImageUploader::delete($payment->proof_path, 'local');
            }

            foreach ($order->attachments as $attachment) {
                ImageUploader::delete($attachment->file_path, 'local');
            }

            foreach ($order->costs as $cost) {
                ImageUploader::delete($cost->receipt_path, 'local');
            }

            $order->delete();
        });

        return redirect()->route('admin.orders.index')
            ->with('success', "Pesanan {$number} dihapus beserta invoice, pembayaran, dan filenya.");
    }

    private function cleanNumeric(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $cleaned = preg_replace('/[^\d]/', '', (string) $value);

        return $cleaned === '' ? null : (int) $cleaned;
    }

    private function validated(Request $request): array
    {
        $merge = [];
        if ($request->has('discount')) {
            $merge['discount'] = $this->cleanNumeric($request->discount);
        }
        if ($request->has('dp_amount')) {
            $merge['dp_amount'] = $this->cleanNumeric($request->dp_amount);
        }
        if (! empty($merge)) {
            $request->merge($merge);
        }

        $data = $request->validate([
            'customer_id' => ['required', 'exists:customers,id'],
            'name' => ['required', 'string', 'max:200'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'dp_amount' => ['nullable', 'integer', 'min:0'],
            'create_invoice' => ['nullable', 'boolean'],
            'record_dp' => ['nullable', 'boolean'],
            'dp_date' => ['nullable', 'date'],
            'dp_method' => ['nullable', Rule::in(array_keys(Payment::METHODS))],
            'deadline' => ['nullable', 'date'],
            'estimated_completion' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_name' => ['required', 'string', 'max:200'],
            'items.*.description' => ['nullable', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:20'],
            'items.*.unit_price' => ['required', 'integer', 'min:0'],
        ], [
            'items.required' => 'Minimal satu item produk harus diisi.',
            'discount.integer' => 'Nominal diskon harus berupa angka bulat.',
            'dp_amount.integer' => 'Nominal DP harus berupa angka bulat.',
        ]);

        // Default: invoice dibuat otomatis kecuali admin mematikan centangnya.
        $data['create_invoice'] = $request->has('create_invoice') ? $request->boolean('create_invoice') : true;
        $data['record_dp'] = $request->boolean('record_dp');

        return $data;
    }
}
