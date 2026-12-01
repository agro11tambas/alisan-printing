<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Products;
use App\Models\Customers;
use Illuminate\Support\Facades\DB;
use App\Models\CustomerAddresses;
use Carbon\Carbon;
use App\Models\Discount;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Bank;
use App\Models\CanceledProduct;
use App\Models\DefectProduct;
use App\Models\FinancialReport;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\ProductionStock;
use App\Models\RejectProduct;
use App\Models\SaleReturnEditHistory;
use Illuminate\Support\Str;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\Facades\Log;
use App\Services\FifoCostService;
use App\Services\ProductCostService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

class SaleReturnController extends Controller
{
    public function getSaleReturns()
    {
        $order_number = SaleReturn::first();
        $transactionTypes = Account::where('name', 'Sale Return')->get();
        $cashAccounts = Account::where('name', 'Cash')->get();
        $bankAccounts = Account::where('name', 'Bank')->get();

        $defaultAccount = Account::where('is_default', true)->first();

        return view('erp.pages.sales.sale-return.sale-return', compact('order_number', 'transactionTypes', 'cashAccounts', 'bankAccounts', 'defaultAccount'));
    }

    public function dataSaleReturns(Request $request)
    {
        $length = (int) $request->input('length', 15);
        $start = (int) $request->input('start', 0);

        $returns = SaleReturn::with(['customer', 'customerAccount', 'customerAddress', 'items.product', 'saleOrder', 'canceledProducts'])
            ->where('status', 'sale returns')
            ->orderBy('created_at', 'desc');

        if ($request->filter) {
            switch ($request->filter) {
                case 'today':
                    $returns->whereDate('return_date', Carbon::today());
                    break;
                case 'last_7_days':
                    $returns->whereBetween('return_date', [Carbon::now()->subDays(7), Carbon::now()]);
                    break;
                case 'this_month':
                    $returns->whereMonth('return_date', Carbon::now()->month)
                        ->whereYear('return_date', Carbon::now()->year);
                    break;
                case 'last_30_days':
                    $returns->whereBetween('return_date', [Carbon::now()->subDays(30), Carbon::now()]);
                    break;
                case 'year_to_date':
                    $returns->whereBetween('return_date', [Carbon::now()->startOfYear(), Carbon::now()]);
                    break;
                case 'yearly':
                    $returns->whereYear('return_date', Carbon::now()->year);
                    break;
                case 'custom':
                    if ($request->filled('start_date') && $request->filled('end_date')) {
                        $returns->whereBetween('return_date', [$request->start_date, $request->end_date]);
                    }
                    break;
            }
        }

        if ($request->filled('search_keyword')) {
            if ($request->search_type === 'customer') {
                // $keyword = '%' . $request->search_keyword . '%';
                $keyword = '%' . $request->search_keyword . '%';

                $returns->where(function ($q) use ($keyword) {
                    // Cari berdasarkan nama customer
                    $q->whereHas('customer', function ($query) use ($keyword) {
                        $query->where('name', 'like', $keyword);
                    });

                    // Cari berdasarkan business_name
                    $q->orWhereHas('customerAddress', function ($query) use ($keyword) {
                        $query->where('business_name', 'like', $keyword);
                    });
                });
            } else {
                $returns->where('order_number', 'like', '%' . $request->search_keyword . '%');
            }
        }

        if ($request->filled('payment_status')) {

            switch ($request->payment_status) {

                case 'Partially Paid':
                    $returns->whereIn('payment_status', ['Partially Paid', 'Over Refunded']);
                    break;

                case 'Refunded':
                    $returns->whereIn('payment_status', ['Refunded', 'Over Refunded']);
                    break;

                case 'Customer Deposit':
                    $returns->whereIn('payment_status', ['Customer Deposit', 'Over Customer Deposit']);
                    break;

                case 'Unpaid':
                    $returns->where('payment_status', '-');
                    break;

                case 'Progress':
                    $returns->whereIn('payment_status', ['Partially Paid', '-'])
                        ->whereNull('completed_at');
                    break;

                case 'Complete':
                    // Selesai karena pembayarannya, atau ditutup manual lewat tombol Complete.
                    $returns->where(function ($q) {
                        $q->whereIn('payment_status', SaleReturn::COMPLETE_PAYMENT_STATUSES)
                            ->orWhereNotNull('completed_at');
                    });
                    break;

                default:
                    $returns->where('payment_status', $request->payment_status);
                    break;
            }
        }

        // 🔹 Ambil data sesuai offset dan limit
        [$data, $hasMore] = $this->lazyLoadPage($returns, $start, $length);

        // 🔹 Return format JSON untuk lazy-load
        return response()->json([
            'data' => $data->map(function ($return) {
                $totalCanceledQty = $return->items->sum('canceled_quantity');
                $hasRemainingCanceled = $return->canceledProducts
                    ->contains(fn($canceled) => $canceled->quantity > $canceled->completed_quantity);
                $hasStockIn = $return->canceledProducts
                    ->contains(fn($canceled) => $canceled->completed_quantity > 0);

                $date = Carbon::parse($return->return_date)->format('j M y H:i');

                // 🔸 Order number & edited badge
                $html = '';
                if ((int)($return->status_edited ?? 0) === 1) {
                    $html .= '<div class="mb-1"><span class="badge bg-soft-primary text-primary">Edited</span></div>';
                }
                $html .= '
                <div>
                    <div>' . e($return->order_number) . '</div>
                    <small class="text-muted">' . $date . '</small>
                </div>
            ';

                // 🔸 Payment status badge + verified icon
                // $paymentStatus = strtolower($return->payment_status);
                // $badgeClass = match ($paymentStatus) {
                //     'refunded', 'paid' => 'bg-soft-success text-success',
                //     'over refunded'    => 'bg-soft-primary text-primary',
                //     'unpaid'           => 'bg-soft-danger text-danger',
                //     'partially paid'   => 'bg-soft-warning text-warning',
                //     'customer deposit' => 'bg-soft-primary text-primary',
                //     default             => 'bg-soft-warning text-warning',
                // };

                // $verifiedIcon = '';
                // if ($return->verified) {
                //     $verifiedIcon = ' <i class="fa fa-check-circle text-success ms-1" title="Verified"></i>';
                // }

                // $badge = '<div class="badge ' . $badgeClass . '">' . ucfirst($paymentStatus) . '</div>' . $verifiedIcon;

                // 🔸 Order Payment Status
                $orderPaymentStatus = strtolower($return->saleOrder?->payment_status ?? '-');

                $orderBadgeClass = match ($orderPaymentStatus) {
                    'paid'             => 'bg-soft-success text-success',
                    'overpaid'         => 'bg-soft-primary text-primary',
                    'unpaid'           => 'bg-soft-danger text-danger',
                    'partially paid'   => 'bg-soft-warning text-warning',
                    default            => 'bg-soft-secondary text-secondary',
                };

                $orderPaymentBadge = '<div class="badge ' . $orderBadgeClass . '">' . ucwords($orderPaymentStatus) . '</div>';


                // 🔸 Sale Return Payment Status
                $returnPaymentStatusRaw = trim($return->payment_status ?? '');
                $returnPaymentStatus = $returnPaymentStatusRaw !== ''
                    ? strtolower($returnPaymentStatusRaw)
                    : '-';

                $returnBadgeClass = match ($returnPaymentStatus) {
                    'refunded', 'paid' => 'bg-soft-success text-success',
                    'over refunded'    => 'bg-soft-primary text-primary',
                    'unpaid'           => 'bg-soft-danger text-danger',
                    'partially paid'   => 'bg-soft-warning text-warning',
                    'customer deposit' => 'bg-soft-primary text-primary',
                    default            => 'bg-soft-warning text-warning',
                };

                $verifiedIcon = '';
                if ($return->verified) {
                    $verifiedIcon = ' <i class="fa fa-check-circle text-success ms-1" title="Verified"></i>';
                }

                $returnPaymentText = $returnPaymentStatus === '-'
                    ? '-'
                    : ucwords($returnPaymentStatus);

                $returnPaymentBadge = '<div class="badge ' . $returnBadgeClass . '">' . $returnPaymentText . '</div>' . $verifiedIcon;

                if ($return->completed_at) {
                    $returnPaymentBadge .= '<div class="mt-1"><span class="badge bg-soft-success text-success">Completed</span></div>';
                }

                // 🔸 Jenis retur, dari qty item yang diisi saat create/edit sale return.
                // items sudah di-eager-load, jadi tidak ada query tambahan per baris.
                $returnTypes = [
                    'canceled_quantity' => ['Restock Product', 'bg-soft-info text-info'],
                    'recover_quantity'  => ['Recover Product', 'bg-soft-primary text-primary'],
                    'defect_quantity'   => ['Defect Product', 'bg-soft-danger text-danger'],
                ];
                $typeBadges = '';
                foreach ($returnTypes as $column => [$label, $class]) {
                    $qty = (int) $return->items->sum($column);
                    if ($qty > 0) {
                        $typeBadges .= '<span class="badge ' . $class . ' me-1 mb-1">' . $label . ' (' . number_format($qty, 0, ',', '.') . ')</span>';
                    }
                }
                if ($typeBadges !== '') {
                    $returnPaymentBadge .= '<div class="mt-1 d-flex flex-wrap">' . $typeBadges . '</div>';
                }

                // 🔸 Status badge
                $statusBadge = '<div class="badge bg-soft-dark text-dark">' . ucfirst($return->status) . '</div>';

                // 🔸 Produk (termasuk soft deleted)
                $items = $return->items
                    ->map(function ($item) {
                        $product = $item->product;
                        return [
                            'name' => e($product->name ?? '-'),
                            'sku' => e($product->sku ?? '-'),
                            'qty' => number_format($item->quantity, 0, ',', '.'),
                            'price' => number_format($item->price ?? 0, 0, ',', '.'),
                        ];
                    });

                return [
                    'id' => $return->id,
                    'order_number' => $html,
                    'return_date' => $date,
                    'customer' => '
                        <div style="white-space: normal; word-break: break-word; max-width:180px;">
                            <div class="fw-semibold">' . e($return->customer->name ?? '-') . '</div>
                            <div>
                                <small class="text-muted">' . e($return->customerAccount->name ?? '-') . '</small>
                            </div>
                            <small class="text-muted">' . e($return->customerAddress->business_name ?? '-') . '</small>
                        </div>
                    ',
                    // 'total_amount' => 'Rp ' . number_format($return->total_amount, 0, ',', '.'),
                    'total_amount' => '<span class="text-primary fw-semibold">Rp ' . number_format($return->total_amount, 0, ',', '.') . '</span>',
                    // 'refund_amount' => '<span class="text-success">Rp ' . number_format($return->refund_amount, 0, ',', '.') . '</span>',
                    // 'remaining_amount' => '<span class="text-danger">Rp ' . number_format($return->remaining_amount, 0, ',', '.') . '</span>',
                    'refund_amount' => '
                        <div class="text-success fw-semibold">Rp ' . number_format($return->refund_amount, 0, ',', '.') . '</div>'
                        . ($return->remaining_amount > 0
                            ? '<small class="text-danger fw-semibold">Remaining: Rp ' . number_format($return->remaining_amount, 0, ',', '.') . '</small>'
                            : ''
                        ),
                    // 'payment_status' => $badge,
                    'order_payment_status' => $orderPaymentBadge,
                    'return_payment_status' => $returnPaymentBadge,
                    'status' => $statusBadge,
                    'products' => $items,
                    'account' => e($return->account ?? '-'),
                    'note' => '
                        <div style="white-space:normal; word-break:break-word; max-width:220px;" class="">
                            ' . e($return->note ?? '-') . '
                        </div>
                    ',
                    // 'action' => view('erp.pages.sales.sale-return.partials.action-button', compact('return'))->render(),
                    'action' => view(
                        'erp.pages.sales.sale-return.partials.action-button',
                        [
                            'return' => $return,
                            'totalCanceledQty' => $totalCanceledQty,
                            'hasRemainingCanceled' => $hasRemainingCanceled,
                            'hasStockIn' => $hasStockIn,
                        ]
                    )->render(),
                ];
            }),
            'has_more' => $hasMore,
        ]);
    }

    public function dataDeletedSaleReturns(Request $request)
    {
        $length = (int) $request->input('length', 15);
        $start = (int) $request->input('start', 0);

        $returns = SaleReturn::onlyTrashed()
            ->with(['customer', 'items.product', 'items.productBundle'])
            ->where('status', 'sale returns')
            ->orderBy('deleted_at', 'desc');

        // 🔎 Search customer
        if ($request->search_type === 'customer' && $request->filled('search_keyword')) {
            $returns->whereHas('customer', function ($query) use ($request) {
                $query->where('name', 'like', '%' . $request->search_keyword . '%');
            });
        }

        // 🔹 Ambil data sesuai offset dan limit
        [$data, $hasMore] = $this->lazyLoadPage($returns, $start, $length);

        // 🔹 Return format JSON untuk lazy-load
        return response()->json([
            'data' => $data->map(function ($return) {
                $date = \Carbon\Carbon::parse($return->return_date)->format('j M y');

                $orderNumber = '<div>
                <div>' . e($return->order_number) . '</div>
                <small class="text-muted">' . $date . '</small>
            </div>';

                // 🔹 Produk (termasuk soft deleted)
                $items = $return->items
                    ->map(function ($item) {
                        $product = $item->product;

                        return [
                            'name'  => e($product->name ?? '-'),
                            'sku'   => e($product->sku ?? '-'),
                            'qty'   => number_format($item->quantity, 0, ',', '.'),
                            'price' => number_format($item->price ?? 0, 0, ',', '.'),
                        ];
                    });

                // 🔹 Tombol Action (hanya Owner)
                $action = '';
                if (Auth::check() && Auth::user()->role === 'Owner') {
                    $action = '
                <div class="d-flex gap-2">
                    <button type="button" 
                        class="btn btn-success btn-sm me-1"
                        data-bs-toggle="modal"
                        data-bs-target="#modalRestoreOrder"
                        data-id="' . $return->id . '" 
                        data-name="' . e($return->order_number) . '"
                        data-url="' . route('sale-returns.restore', $return->id) . '">
                            Restore
                    </button>
                    <button type="button" 
                        class="btn btn-danger btn-sm"
                        data-bs-toggle="modal"
                        data-bs-target="#modalForceDeleteOrder"
                        data-id="' . $return->id . '" 
                        data-name="' . e($return->order_number) . '"
                        data-url="' . route('sale-returns.forceDelete', $return->id) . '">
                            Hapus Permanen
                    </button>
                </div>';
                }

                return [
                    'id' => $return->id,
                    'order_number' => $orderNumber,
                    'customer' => e($return->customer->name ?? '-'),
                    'total_amount' => 'Rp ' . number_format($return->total_amount, 0, ',', '.'),
                    'deleted_at' => $return->deleted_at ? $return->deleted_at->format('j M y H:i') : '-',
                    'products' => $items,
                    'delete_notes' => e($return->delete_notes ?? '-'),
                    'deleted_by' => e(optional($return->deletedByUser)->name ?? '-'),
                    'action' => $action,
                ];
            }),
            'has_more' => $hasMore,
        ]);
    }

    public function create($id)
    {
        $order = Order::with(['orderItems.product', 'orderItems.productBundle.items.product', 'customer.addresses', 'customerAddress'])
            ->findOrFail($id);

        $expandedItems = collect();

        // Angka shipped dan returned diambil sekali untuk seluruh item, bukan
        // satu query per item (dan per komponen bundle). Order dengan puluhan
        // baris sebelumnya menembak ratusan query hanya untuk membuka halaman.
        $orderItemIds = $order->orderItems->pluck('id');

        $shippedPerItem = \App\Models\DeliveryOrderItem::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, SUM(shipped_qty) as shipped')
            ->pluck('shipped', 'order_item_id');

        $shippedPerItemProduct = \App\Models\DeliveryOrderItem::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->groupBy('order_item_id', 'product_id')
            ->selectRaw('order_item_id, product_id, SUM(shipped_qty) as shipped')
            ->get()
            ->keyBy(fn ($row) => $row->order_item_id.':'.$row->product_id);

        $returnedPerItem = \App\Models\SaleReturnItem::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, COALESCE(SUM(canceled_quantity + recover_quantity + defect_quantity), 0) as total_return')
            ->pluck('total_return', 'order_item_id');

        $returnedPerItemProduct = \App\Models\SaleReturnItem::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->groupBy('order_item_id', 'product_id')
            ->selectRaw('order_item_id, product_id, COALESCE(SUM(canceled_quantity + recover_quantity + defect_quantity), 0) as total_return')
            ->get()
            ->keyBy(fn ($row) => $row->order_item_id.':'.$row->product_id);

        foreach ($order->orderItems as $item) {
            // 🔹 Hitung total sudah dikirim (shipped) untuk item ini
            $totalShipped = (float) ($shippedPerItem[$item->id] ?? 0);

            if ($item->product_id) {
                // 🔹 Hitung total sudah diretur (gabungan canceled + defect)
                $returnedQty = (float) ($returnedPerItem[$item->id] ?? 0);

                // 🔹 Remaining qty = shipped - returned
                $item->remaining_qty = max(0, $totalShipped - $returnedQty);

                $expandedItems->push($item);
            } elseif ($item->product_bundle_id) {
                foreach ($item->productBundle->items as $bundleItem) {
                    $key = $item->id.':'.$bundleItem->product_id;

                    // 🔹 Hitung total sudah dikirim (shipped)
                    $totalShipped = (float) (optional($shippedPerItemProduct->get($key))->shipped ?? 0);

                    // 🔹 Hitung total sudah diretur (gabungan canceled + defect)
                    $returnedQty = (float) (optional($returnedPerItemProduct->get($key))->total_return ?? 0);

                    $expandedItems->push((object) [
                        'id'            => $item->id,
                        'order_id'      => $item->order_id,
                        'product_id'    => $bundleItem->product_id,
                        'product'       => $bundleItem->product,
                        'quantity'      => $item->quantity,
                        'remaining_qty' => max(0, $totalShipped - $returnedQty),
                        'price'         => $bundleItem->product->price ?? 0,
                    ]);
                }
            }
        }

        $products     = Products::with(['categories', 'discounts', 'categories.discounts'])->orderBy('name', 'asc')->get();
        $customers    = Customers::with('addresses')->orderBy('name', 'asc')->get();
        $cashAccounts = Account::where('name', 'Cash')->orderBy('name', 'asc')->get();
        $bankAccounts = Account::where('name', 'Bank')->orderBy('name', 'asc')->get();
        $discount     = Discount::first();

        return view('erp.pages.sales.sale-return.create-order', [
            'order'          => $order,
            'products'       => $products,
            'remainingItems' => $expandedItems,
            'customers'      => $customers,
            'cashAccounts'   => $cashAccounts,
            'bankAccounts'   => $bankAccounts,
            'discount'       => $discount,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'order_number'      => 'required|string',
            'sale_order_id'     => 'required|exists:orders,id',
            'customer_id'           => 'required|exists:customers,id',
            'customer_account_id' => 'nullable|exists:customer_accounts,id',
            'customer_address_id'   => 'required|exists:customer_addresses,id',
            'return_date'       => 'required|date_format:Y-m-d\TH:i',
            'order_item_ids'    => 'required|array',
            'product_id'        => 'required|array',
            'canceled_quantity' => 'required|array',
            'recover_quantity'  => 'nullable|array',
            'defect_quantity' => 'required|array',
            'price'             => 'required|array',
            'total'             => 'required|array',
            'sub_total'         => 'required|numeric|min:0',
            'total_amount'      => 'required|numeric|min:0',
            'return_type' => 'nullable|string|in:canceled,defect',
            'note'              => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();
        try {
            $order = Order::with(['orderItems.product', 'orderItems.productBundle.items.product'])
                ->findOrFail($request->sale_order_id);

            $address = CustomerAddresses::find($request->customer_address_id);

            $grandTotal = array_sum($request->total);
            $paidAmount = $request->refund_amount ?? 0;
            $remainingAmount = $grandTotal - $paidAmount;
            $status = 'Sale Returns';
            $account = 'Sale Return';
            // $paymentStatus = ($paidAmount <= 0) ? 'Unpaid' : (($paidAmount < $grandTotal) ? 'Partially Paid' : 'Refunded');
            $paymentStatus = '-';

            // Buat SaleReturn
            $saleReturn = SaleReturn::create([
                'sale_order_id'     => $order->id,
                'customer_id'          => $request->customer_id,
                'customer_account_id' => $request->customer_account_id,
                'customer_address_id'  => $request->customer_address_id,
                'order_number'      => $request->order_number,
                'return_date'       => $request->return_date,
                'payment_status'    => $paymentStatus,
                'status'            => $status,
                'account'           => $account,
                'total_amount'      => $grandTotal,
                'refund_amount'     => $paidAmount,
                'remaining_amount'  => $remainingAmount,
                'business_name'     => $address?->business_name,
                'return_address'    => $address?->address,
                'google_map'        => $address?->google_maps,
                'note'              => $request->note,
            ]);

            $returnType = $request->return_type; // satu kali di atas foreach

            foreach ($request->order_item_ids as $index => $orderItemId) {
                if (empty($orderItemId)) continue;

                $orderItem = $order->orderItems->firstWhere('id', (int) $orderItemId);
                if (!$orderItem) continue;

                $productId = $request->product_id[$index] ?? null;
                $canceledQty = (int)($request->canceled_quantity[$index] ?? 0);
                $recoverQty = (int)($request->recover_quantity[$index] ?? 0);
                $defectQty = (int)($request->defect_quantity[$index] ?? 0);
                $totalQty = $canceledQty + $recoverQty + $defectQty;

                if ($totalQty <= 0) continue;
                $price     = (float)($request->price[$index] ?? 0);
                $subtotal  = (float)($request->total[$index] ?? ($totalQty * $price));

                if ($totalQty <= 0 || !$productId) continue;

                // Validasi retur
                $returnedQty = SaleReturnItem::where('order_item_id', $orderItem->id)
                    ->where('product_id', $productId)
                    ->sum(DB::raw('COALESCE(canceled_quantity, 0) + COALESCE(recover_quantity, 0) + COALESCE(defect_quantity, 0)'));

                $maxQty = max(0, $orderItem->quantity - $returnedQty);
                if ($totalQty > $maxQty) {
                    $pname = optional(\App\Models\Products::find($productId))->name ?? 'Produk';
                    throw new \Exception("Qty retur melebihi sisa qty untuk: {$pname}");
                }

                // Ambil avg_cost
                $component = \App\Models\OrderItemComponent::where('order_item_id', $orderItem->id)
                    ->where('product_id', $productId)
                    ->first();

                $avgCostAtSale = $component?->avg_cost_at_sale ?? 0;
                $fixedCostAtSale = $component?->fixed_cost_at_sale ?? 0;

                $totalCostAtSale = $avgCostAtSale * $totalQty;
                $totalFixedCostAtSale = $fixedCostAtSale * $totalQty;

                // Simpan SaleReturnItem
                $saleReturnItem = SaleReturnItem::create([
                    'sale_return_id'       => $saleReturn->id,
                    'product_id'           => $productId,
                    'order_item_id'        => $orderItem->id,
                    'canceled_quantity'    => $canceledQty,
                    'recover_quantity'     => $recoverQty,
                    'defect_quantity'      => $defectQty,
                    'price'                => $price,
                    'total'                => $subtotal,
                    'avg_cost_at_return'   => $avgCostAtSale,
                    'fixed_cost_at_return' => $fixedCostAtSale,
                    'total_cost'           => $totalCostAtSale,
                    'total_fixed_cost'     => $totalFixedCostAtSale,
                ]);

                if ($recoverQty > 0) {
                    $this->syncRecoverProduct($saleReturn, $saleReturnItem, $orderItem, $productId, $recoverQty, $request->return_date);
                }

                if ($defectQty > 0) {
                    DefectProduct::create([
                        'product_id'   => $productId,
                        'quantity'     => $defectQty,
                        'defect_date'  => $request->return_date,
                        'defect_type'  => 'from_sale_return',
                        'status'       => 'pending',
                        'note'         => 'Defect product from Sale Return',
                        'user_id'      => Auth::id(),
                        'sale_return_id'      => $saleReturn->id,
                        'sale_return_item_id' => $saleReturnItem->id,
                    ]);
                }

                if ($canceledQty > 0) {
                    $productionStock = ProductionStock::firstOrCreate(
                        [
                            'product_id' => $productId,
                            'production_warehouse_id' => $orderItem->order->warehouse_id ?? 2,
                        ],
                        [
                            'opening_stock' => 0,
                            'finished_product_stock' => 0,
                            'canceled_product_stock' => 0,
                            'available_quantity' => 0,
                        ]
                    );
                    $productionStock->increment('canceled_product_stock', $canceledQty);

                    CanceledProduct::create([
                        'production_stock_id' => $productionStock->id,
                        'product_id'          => $productId,
                        'warehouse_id'        => $productionStock->production_warehouse_id,
                        'sale_return_id'      => $saleReturn->id,
                        'sale_return_item_id' => $saleReturnItem->id,
                        'order_id'            => $order->id,
                        'order_item_id'       => $orderItem->id,
                        'quantity'            => $canceledQty,
                        'avg_cost_at_cancel'  => $avgCostAtSale,
                        'fixed_cost_at_cancel' => $fixedCostAtSale,
                        'total_cost'          => $totalCostAtSale,
                        'total_fixed_cost'    => $totalFixedCostAtSale,
                        'date'                => $request->return_date,
                        'type'                => 'from_sale_return',
                        'status'              => 'pending',
                        'note'                => 'Canceled product from Sale Return',
                        'created_by'          => Auth::id(),
                    ]);
                }
            }

            $groupId = Str::uuid();

            $saleAccount = Account::findOrFail($request->transaction_type);

            // **Transaksi CREDIT (sale return refund ke customer)**
            AccountTransaction::create([
                'sale_return_id'      => $saleReturn->id,
                'order_number'        => $saleReturn->order_number,
                'transaction_date'    => $request->return_date,
                'account_id'          => $saleAccount->id,
                'credit'              => 0,
                'debit'               => $grandTotal,
                'note'                => $request->note ?? '',
                'particular'          => '',
                'transaction_group_id' => $groupId,
                'verified'            => 1,
            ]);

            $saleAccount->closing_balance += $grandTotal;
            $saleAccount->save();

            // =====================================================
            // 🔹 Tambahkan ke Customer Deposit (DEBIT)
            // =====================================================
            // $customerDepositAccount = Account::where('type', 'Customer Deposit')->first();

            // if ($customerDepositAccount) {
            //     AccountTransaction::create([
            //         'sale_return_id'       => $saleReturn->id,
            //         'order_number'         => $saleReturn->order_number,
            //         'transaction_date'     => $request->return_date,
            //         'account_id'           => $customerDepositAccount->id,
            //         'debit'                => 0, // deposit bertambah
            //         'credit'               => $grandTotal,
            //         'note'                 => $request->note ?? '',
            //         'particular'           => 'Customer Deposit from Sale Return',
            //         'transaction_group_id' => $groupId,
            //         'verified'             => 1,
            //         'customer_id'          => $saleReturn->customer_id,
            //     ]);

            //     // 🔹 Update closing balance akun Customer Deposit
            //     $customerDepositAccount->closing_balance += $grandTotal;
            //     $customerDepositAccount->save();

            //     // 🔹 Increment deposit customer
            //     $saleReturn->customer->customer_deposit += $grandTotal;
            //     $saleReturn->customer->save();
            // }

            // ================== CATAT FINANCIAL REPORT ==================
            try {
                $returnDate = Carbon::parse($request->return_date);
                $returnRevenue = (float) $grandTotal;

                // 🔹 COGS retur diambil dari batch FIFO yang dimakan penjualan
                // aslinya, bukan dari avg_cost saat retur dibuat. Rebuild dulu
                // supaya baris retur ini masuk ke alokasi.
                $fifo = app(FifoCostService::class);
                $fifo->rebuildForOrder($saleReturn->sale_order_id);
                $returnCogs = $fifo->costOfSaleReturn($saleReturn->id);

                // 🔹 Karena ini retur, nilainya negatif (revenue & cogs berkurang)
                $grossLoss = -1 * ($returnRevenue - $returnCogs);
                $netLoss   = $grossLoss;

                FinancialReport::create([
                    'date'             => $returnDate,
                    'transaction_type' => 'sale_return',
                    'reference_id'     => $saleReturn->id,
                    'reference_table'  => 'sale_returns',
                    'revenue'          => -$returnRevenue,  // pendapatan berkurang
                    'cogs'             => -$returnCogs,     // cost ikut dikembalikan
                    'gross_profit'     => $grossLoss,
                    'expense'          => 0,
                    'net_profit'       => $netLoss,
                    'notes'            => 'Auto-generated from Sale Return (based on avg_cost_at_return)',
                ]);
            } catch (\Exception $e) {
                Log::error('Gagal mencatat laporan keuangan Sale Return ID ' . $saleReturn->id . ': ' . $e->getMessage());
            }

            DB::commit();
            return redirect('/erp/sales/sale-returns')->with('success', 'Sale return berhasil disimpan.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sale Return Store Failed', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
            ]);
            return redirect()->back()->with('error', 'Gagal menyimpan sale return: ' . $e->getMessage());
        }
    }

    public function edit($id)
    {
        $saleReturn = SaleReturn::with([
            'items.product',
            'items.orderItem.product',
            'items.orderItem.productBundle.items.product',
            'customer.addresses',
            'customer.accounts',
            'customerAddress',
            'customerAccount',
        ])->findOrFail($id);

        $order = $saleReturn->saleOrder()
            ->with(['orderItems.product', 'orderItems.productBundle.items.product'])
            ->first();

        $expandedItems = collect();

        // Qty yang sudah diretur diambil sekali untuk seluruh item, bukan satu
        // query per item (dan per komponen bundle).
        $orderItemIds = $order->orderItems->pluck('id');

        $returnedPerItem = SaleReturnItem::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->where('sale_return_id', '!=', $saleReturn->id)
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, COALESCE(SUM(COALESCE(canceled_quantity,0) + COALESCE(recover_quantity,0) + COALESCE(defect_quantity,0)), 0) as total_return')
            ->pluck('total_return', 'order_item_id');

        $returnedPerItemProduct = SaleReturnItem::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->where('sale_return_id', '!=', $saleReturn->id)
            ->groupBy('order_item_id', 'product_id')
            ->selectRaw('order_item_id, product_id, COALESCE(SUM(COALESCE(canceled_quantity,0) + COALESCE(recover_quantity,0) + COALESCE(defect_quantity,0)), 0) as total_return')
            ->get()
            ->keyBy(fn ($row) => $row->order_item_id.':'.$row->product_id);

        foreach ($order->orderItems as $item) {
            $returnedQty = (float) ($returnedPerItem[$item->id] ?? 0);

            if ($item->product_id) {
                $existingItem = $saleReturn->items
                    ->where('order_item_id', $item->id)
                    ->where('product_id', $item->product_id)
                    ->first();

                $expandedItems->push((object) [
                    'order_item_id'     => $item->id,                   // 🟢 WAJIB
                    'product_id'        => $item->product_id,
                    'product'           => $item->product,
                    'quantity'          => $item->quantity,
                    'remaining_qty'     => max(0, $item->quantity - $returnedQty),
                    'canceled_quantity' => $existingItem->canceled_quantity ?? 0,
                    'recover_quantity'  => $existingItem->recover_quantity ?? 0,
                    'defect_quantity'   => $existingItem->defect_quantity ?? 0,
                    'price'             => $existingItem->price ?? ($item->product->price ?? 0),
                    'total'             => $existingItem->total ?? 0,
                ]);
            } elseif ($item->product_bundle_id) {
                foreach ($item->productBundle->items as $bundleItem) {
                    // Diambil dari agregat yang sudah dihitung sekali di atas.
                    // Sebelumnya satu query per komponen bundle: order dengan 20
                    // bundle berisi 10 komponen berarti 200 query untuk membuka
                    // satu halaman edit retur.
                    $bundleReturnedQty = (float) ($returnedPerItemProduct
                        ->get($item->id.':'.$bundleItem->product_id)?->total_return ?? 0);

                    $existingItem = $saleReturn->items
                        ->where('order_item_id', $item->id)
                        ->where('product_id', $bundleItem->product_id)
                        ->first();

                    $expandedItems->push((object) [
                        'order_item_id'     => $item->id,                 // 🟢 WAJIB
                        'product_id'        => $bundleItem->product_id,
                        'product'           => $bundleItem->product,
                        'quantity'          => $item->quantity,
                        'remaining_qty'     => max(0, $item->quantity - $bundleReturnedQty),
                        'canceled_quantity' => $existingItem->canceled_quantity ?? 0,
                        'recover_quantity'  => $existingItem->recover_quantity ?? 0,
                        'defect_quantity'   => $existingItem->defect_quantity ?? 0,
                        'price'             => $existingItem->price ?? ($bundleItem->product->price ?? 0),
                        'total'             => $existingItem->total ?? 0,
                    ]);
                }
            }
        }

        $products     = Products::with(['categories', 'discounts', 'categories.discounts'])
            ->orderBy('name', 'asc')->get();
        $customers    = Customers::with(['addresses', 'accounts'])->orderBy('name', 'asc')->get();
        $cashAccounts = Account::where('name', 'Cash')->orderBy('name', 'asc')->get();
        $bankAccounts = Account::where('name', 'Bank')->orderBy('name', 'asc')->get();
        $discount     = Discount::first();

        return view('erp.pages.sales.sale-return.edit-order', [
            'saleReturn'     => $saleReturn,
            'order'          => $order,
            'products'       => $products,
            'remainingItems' => $expandedItems,
            'customers'      => $customers,
            'cashAccounts'   => $cashAccounts,
            'bankAccounts'   => $bankAccounts,
            'discount'       => $discount
        ]);
    }

    public function update(Request $request, $id)
    {
        // dd($request->all());
        $request->validate([
            'order_number'      => 'required|string',
            'sale_order_id'     => 'required|exists:orders,id',
            'customer_id'         => 'required|exists:customers,id',
            'customer_account_id' => 'nullable|exists:customer_accounts,id',
            'customer_address_id' => 'required|exists:customer_addresses,id',
            'return_date'       => 'required|date_format:Y-m-d\TH:i',
            'order_item_ids'    => 'required|array',
            'product_id'        => 'required|array',
            'canceled_quantity' => 'required|array',
            'recover_quantity'  => 'nullable|array',
            'defect_quantity'   => 'required|array',
            'price'             => 'required|array',
            'total'             => 'required|array',
            'sub_total'         => 'required|numeric|min:0',
            'total_amount'      => 'required|numeric|min:0',
            'edit_note'         => 'required|string|max:500',
            'note'              => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();
        try {
            $saleReturn = SaleReturn::with(['items'])->findOrFail($id);

            if ($saleReturn->hasStockIn()) {
                return back()->with(
                    'error',
                    'Tidak bisa mengubah Sale Return ini karena produk sudah dikembalikan ke Warehouse (completed quantity > 0).'
                );
            }

            $order = Order::with(['orderItems.product', 'orderItems.productBundle.items.product'])
                ->findOrFail($request->sale_order_id);

            // 🔹 VALIDASI TAMBAHAN:
            // Pastikan quantity defect dan canceled tidak kurang dari item sale return
            foreach ($saleReturn->items as $item) {
                // Cek Defect Product
                $defect = DefectProduct::where('sale_return_item_id', $item->id)->first();
                if ($defect && $defect->quantity < $item->defect_quantity) {
                    DB::rollBack();
                    return back()->with(
                        'error',
                        "Gagal memperbarui: Quantity defect untuk produk {$item->product->name} ({$defect->quantity}) lebih kecil dari jumlah di Sale Return ({$item->defect_quantity})."
                    );
                }

                // Cek Canceled Product
                $canceled = CanceledProduct::where('sale_return_item_id', $item->id)->first();
                if ($canceled && $canceled->quantity < $item->canceled_quantity) {
                    DB::rollBack();
                    return back()->with(
                        'error',
                        "Gagal memperbarui: Quantity restock untuk produk {$item->product->name} ({$canceled->quantity}) lebih kecil dari jumlah di Sale Return ({$item->canceled_quantity})."
                    );
                }

                // Cek Recover Product
                $recover = RejectProduct::where('sale_return_item_id', $item->id)->first();
                if ($recover && $recover->quantity < $item->recover_quantity) {
                    DB::rollBack();
                    return back()->with(
                        'error',
                        "Gagal memperbarui: Quantity recover untuk produk {$item->product->name} ({$recover->quantity}) lebih kecil dari jumlah di Sale Return ({$item->recover_quantity})."
                    );
                }
            }

            $address = CustomerAddresses::find($request->customer_address_id);

            $grandTotal = array_sum($request->total);
            $paidAmount = $request->refund_amount ?? $saleReturn->refund_amount ?? 0;
            $remainingAmount = $grandTotal - $paidAmount;
            $status = 'Sale Returns';
            $account = 'Sale Return';
            // $paymentStatus = ($paidAmount <= 0) ? 'Unpaid' : (($paidAmount < $grandTotal) ? 'Partially Paid' : 'Refunded');
            $paymentStatus = '-';

            // === SNAPSHOT LAMA ===
            $oldHeader = Arr::only($saleReturn->toArray(), [
                'order_number',
                'customer_id',
                'customer_account_id',
                'customer_address_id',
                'return_date',
                'payment_status',
                'status',
                'account',
                'total_amount',
                'refund_amount',
                'remaining_amount',
                'return_address',
                'google_map',
                'note'
            ]);

            $oldItems = $saleReturn->items->mapWithKeys(function ($item) {
                return [$item->id => [
                    'product' => $item->product->name ?? '-',
                    'canceled_qty' => (int)$item->canceled_quantity,
                    'recover_qty' => (int)$item->recover_quantity,
                    'defect_qty' => (int)$item->defect_quantity,
                    'price' => (float)$item->price,
                    'total' => (float)$item->total,
                ]];
            });

            // === UPDATE SALE RETURN HEADER ===
            $saleReturn->update([
                'sale_order_id'     => $order->id,
                'customer_id'          => $request->customer_id,
                'customer_account_id'    => $request->customer_account_id,
                'customer_address_id'  => $request->customer_address_id,
                'order_number'      => $request->order_number,
                'return_date'       => $request->return_date,
                'payment_status' => $saleReturn->payment_status,
                'status'            => $status,
                'account'           => $account,
                'total_amount'      => $grandTotal,
                'refund_amount'     => $paidAmount,
                'remaining_amount'  => $remainingAmount,
                'business_name'     => $address?->business_name,
                'return_address'    => $address?->address,
                'google_map'        => $address?->google_maps,
                'note'              => $request->note,
            ]);

            // === UPDATE ITEMS ===
            $existingItems = $saleReturn->items->keyBy(fn($i) => $i->order_item_id . '-' . $i->product_id);
            $requestKeys = [];

            foreach ($request->order_item_ids as $index => $orderItemId) {
                $orderItem = $order->orderItems->firstWhere('id', (int)$orderItemId);
                if (!$orderItem) continue;

                $productId = $request->product_id[$index] ?? null;
                $canceledQty = (int)($request->canceled_quantity[$index] ?? 0);
                $recoverQty = (int)($request->recover_quantity[$index] ?? 0);
                $defectQty = (int)($request->defect_quantity[$index] ?? 0);

                $totalQty = $canceledQty + $recoverQty + $defectQty;

                if ($totalQty <= 0 || !$productId) continue;

                $price = (float)($request->price[$index] ?? 0);
                $subtotal = (float)($request->total[$index] ?? ($totalQty * $price));
                $key = $orderItem->id . '-' . $productId;
                $requestKeys[] = $key;

                // Ambil avg_cost
                $component = \App\Models\OrderItemComponent::where('order_item_id', $orderItem->id)
                    ->where('product_id', $productId)
                    ->first();

                $avgCostAtSale = $component?->avg_cost_at_sale ?? 0;
                $fixedCostAtSale = $component?->fixed_cost_at_sale ?? 0;
                $totalCostAtSale = $avgCostAtSale * $totalQty;
                $totalFixedCostAtSale = $fixedCostAtSale * $totalQty;

                // ===== ITEM SUDAH ADA =====
                if ($existingItems->has($key)) {
                    $item = $existingItems[$key];
                    $item->update([
                        'canceled_quantity'    => $canceledQty,
                        'recover_quantity'     => $recoverQty,
                        'defect_quantity'      => $defectQty,
                        'price'                => $price,
                        'total'                => $subtotal,
                        'avg_cost_at_return'   => $avgCostAtSale,
                        'fixed_cost_at_return' => $fixedCostAtSale,
                        'total_cost'           => $totalCostAtSale,
                        'total_fixed_cost'     => $totalFixedCostAtSale,
                    ]);
                } else {
                    // ===== ITEM BARU =====
                    $item = SaleReturnItem::create([
                        'sale_return_id'       => $saleReturn->id,
                        'product_id'           => $productId,
                        'order_item_id'        => $orderItem->id,
                        'canceled_quantity'    => $canceledQty,
                        'recover_quantity'     => $recoverQty,
                        'defect_quantity'      => $defectQty,
                        'price'                => $price,
                        'total'                => $subtotal,
                        'avg_cost_at_return'   => $avgCostAtSale,
                        'fixed_cost_at_return' => $fixedCostAtSale,
                        'total_cost'           => $totalCostAtSale,
                        'total_fixed_cost'     => $totalFixedCostAtSale,
                    ]);
                }

                // ===== RECOVER =====
                // 0 berarti record Recover Product untuk baris ini dihapus.
                $this->syncRecoverProduct($saleReturn, $item, $orderItem, $productId, $recoverQty, $request->return_date);

                // ===== DEFECT =====
                if ($defectQty > 0) {
                    $defectProduct = DefectProduct::updateOrCreate(
                        [
                            'sale_return_id' => $saleReturn->id,
                            'product_id'     => $productId,
                        ],
                        [
                            'quantity'     => $defectQty,
                            'defect_date'  => $request->return_date,
                            'defect_type'  => 'from_sale_return',
                            'status'       => 'pending',
                            'note'         => 'Defect product from Sale Return (edit)',
                            'user_id'      => Auth::id(),
                            'sale_return_item_id'  => $item->id ?? null,
                        ]
                    );

                    // pastikan relasi tambahan ikut diupdate juga (kayak store)
                    $defectProduct->update([
                        'sale_return_item_id' => $item->id ?? null,
                        'order_id'            => $order->id,
                        'order_item_id'       => $orderItem->id,
                    ]);
                } else {
                    // kalau defectQty 0, hapus record lama
                    DefectProduct::where('sale_return_id', $saleReturn->id)
                        ->where('product_id', $productId)
                        ->delete();
                }

                // ===== CANCELED =====
                if ($canceledQty > 0) {
                    $productionStock = ProductionStock::firstOrCreate(
                        [
                            'product_id' => $productId,
                            'production_warehouse_id' => $orderItem->order->warehouse_id ?? 2,
                        ],
                        [
                            'opening_stock' => 0,
                            'finished_product_stock' => 0,
                            'canceled_product_stock' => 0,
                            'available_quantity' => 0,
                        ]
                    );

                    // update stok canceled_product_stock dengan nilai baru (bukan increment terus)
                    $oldCanceled = $existingItems->has($key)
                        ? (int)$existingItems[$key]->canceled_quantity
                        : 0;

                    $delta = $canceledQty - $oldCanceled;
                    if ($delta !== 0) {
                        $productionStock->canceled_product_stock += $delta;
                        $productionStock->save();
                    }

                    $canceled = CanceledProduct::updateOrCreate(
                        [
                            'sale_return_id' => $saleReturn->id,
                            'product_id'     => $productId,
                            'order_item_id'  => $orderItem->id,
                        ],
                        [
                            'production_stock_id'  => $productionStock->id,
                            'warehouse_id'         => $productionStock->production_warehouse_id,
                            'sale_return_item_id'  => $item->id ?? null,
                            'order_id'             => $order->id,
                            'quantity'             => $canceledQty,
                            'avg_cost_at_cancel'   => $avgCostAtSale,
                            'fixed_cost_at_cancel' => $fixedCostAtSale,
                            'total_cost'           => $totalCostAtSale,
                            'total_fixed_cost'     => $totalFixedCostAtSale,
                            'date'                 => $request->return_date,
                            'type'                 => 'from_sale_return',
                            'status'               => 'pending',
                            'note'                 => 'Canceled product from Sale Return (edit)',
                            'created_by'           => Auth::id(),
                        ]
                    );
                } else {
                    // kalau canceledQty 0, hapus record lama
                    CanceledProduct::where('sale_return_id', $saleReturn->id)
                        ->where('product_id', $productId)
                        ->delete();
                }
            }

            // Hapus item yang tidak ada di request
            foreach ($existingItems as $key => $item) {
                if (!in_array($key, $requestKeys)) {
                    RejectProduct::where('sale_return_item_id', $item->id)->forceDelete();
                    $item->delete();
                }
            }

            // === CATAT HISTORY EDIT ===
            SaleReturnEditHistory::create([
                'sale_return_id' => $saleReturn->id,
                'edited_by'      => Auth::id(),
                'changes'        => 'Sale Return updated',
                'text'           => $request->edit_note,
                'edited_at'      => now(),
            ]);

            // === UPDATE FINANCIAL REPORT ===
            try {
                $returnDate = Carbon::parse($request->return_date);
                $returnRevenue = (float)$grandTotal;

                // COGS retur dari alokasi FIFO, sama seperti saat retur dibuat.
                $fifo = app(FifoCostService::class);
                $fifo->rebuildForOrder($saleReturn->sale_order_id);
                $returnCogs = $fifo->costOfSaleReturn($saleReturn->id);

                $grossLoss = -1 * ($returnRevenue - $returnCogs);
                $netLoss = $grossLoss;

                FinancialReport::updateOrCreate(
                    [
                        'reference_id' => $saleReturn->id,
                        'reference_table' => 'sale_returns',
                    ],
                    [
                        'date'          => $returnDate,
                        'transaction_type' => 'sale_return',
                        'revenue'       => -$returnRevenue,
                        'cogs'          => -$returnCogs,
                        'gross_profit'  => $grossLoss,
                        'expense'       => 0,
                        'net_profit'    => $netLoss,
                        'notes'         => 'Updated from Sale Return edit',
                    ]
                );
            } catch (\Exception $e) {
                Log::error('Gagal update laporan keuangan Sale Return ID ' . $saleReturn->id . ': ' . $e->getMessage());
            }

            // =====================================================
            // 🔹 ACCOUNT TRANSACTION: SALE RETURN (DEBIT)
            // =====================================================

            $groupId = $saleReturn->transaction_group_id ?? Str::uuid();

            $saleReturnAccount = Account::where('type', 'Sale Return')->first();

            if ($saleReturnAccount) {
                AccountTransaction::updateOrCreate(
                    [
                        'sale_return_id' => $saleReturn->id,
                        'account_id'     => $saleReturnAccount->id,
                    ],
                    [
                        'order_number'         => $saleReturn->order_number,
                        'transaction_date'     => $request->return_date,
                        'debit'                => $grandTotal,
                        'credit'               => 0,
                        'note'                 => $request->edit_note,
                        'particular'           => 'Sale Return Updated',
                        'transaction_group_id' => $groupId,
                        'verified'             => 1,
                        'customer_id'          => $saleReturn->customer_id,
                    ]
                );

                // Update closing balance
                $saleReturnAccount->closing_balance =
                    AccountTransaction::where('account_id', $saleReturnAccount->id)->sum('debit')
                    - AccountTransaction::where('account_id', $saleReturnAccount->id)->sum('credit');

                $saleReturnAccount->save();
            }


            // =====================================================
            // 🔹 ACCOUNT TRANSACTION: CUSTOMER DEPOSIT (DEBIT)
            // =====================================================

            $customerDepositAccount = Account::where('type', 'Customer Deposit')->first();

            if ($customerDepositAccount) {

                AccountTransaction::updateOrCreate(
                    [
                        'sale_return_id' => $saleReturn->id,
                        'account_id'     => $customerDepositAccount->id,
                    ],
                    [
                        'order_number'         => $saleReturn->order_number,
                        'transaction_date'     => $request->return_date,
                        'debit'                => 0,
                        'credit'               => $grandTotal,
                        'note'                 => $request->edit_note,
                        'particular'           => 'Customer Deposit from Sale Return (edited)',
                        'transaction_group_id' => $groupId,
                        'verified'             => 1,
                        'customer_id'          => $saleReturn->customer_id,
                    ]
                );

                // Update closing balance Customer Deposit Account
                $customerDepositAccount->closing_balance =
                    AccountTransaction::where('account_id', $customerDepositAccount->id)->sum('debit')
                    - AccountTransaction::where('account_id', $customerDepositAccount->id)->sum('credit');

                $customerDepositAccount->save();

                // Update customer table deposit
                $saleReturn->customer->customer_deposit =
                    AccountTransaction::where('customer_id', $saleReturn->customer_id)
                    ->where('account_id', $customerDepositAccount->id)
                    ->sum('debit')
                    -
                    AccountTransaction::where('customer_id', $saleReturn->customer_id)
                    ->where('account_id', $customerDepositAccount->id)
                    ->sum('credit');

                $saleReturn->customer->save();
            }

            DB::commit();
            return redirect('/erp/sales/sale-returns')->with('success', 'Sale return berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sale Return Update Failed', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
            return redirect()->back()->with('error', 'Gagal memperbarui sale return: ' . $e->getMessage());
        }
    }

    public function delete($id, Request $request)
    {
        $request->validate([
            'delete_notes' => 'required|string|max:1000',
        ]);

        DB::beginTransaction();

        try {
            // Ambil SaleReturn + items
            $saleReturn = SaleReturn::with('items')->findOrFail($id);

            foreach ($saleReturn->items as $item) {
                // Cek Defect Product
                $defect = DefectProduct::where('sale_return_item_id', $item->id)->first();
                if ($defect && $defect->quantity < $item->defect_quantity) {
                    DB::rollBack();
                    return back()->with(
                        'error',
                        "Tidak bisa menghapus Sale Return: Quantity defect untuk produk {$item->product->name} ({$defect->quantity}) lebih kecil dari jumlah di Sale Return ({$item->defect_quantity})."
                    );
                }

                // Cek Canceled Product
                $canceled = CanceledProduct::where('sale_return_item_id', $item->id)->first();
                if ($canceled && $canceled->quantity < $item->canceled_quantity) {
                    DB::rollBack();
                    return back()->with(
                        'error',
                        "Tidak bisa menghapus Sale Return: Quantity restock untuk produk {$item->product->name} ({$canceled->quantity}) lebih kecil dari jumlah di Sale Return ({$item->canceled_quantity})."
                    );
                }

                // Cek Recover Product
                $recover = RejectProduct::where('sale_return_item_id', $item->id)->first();
                if ($recover && $recover->quantity < $item->recover_quantity) {
                    DB::rollBack();
                    return back()->with(
                        'error',
                        "Tidak bisa menghapus Sale Return: Quantity recover untuk produk {$item->product->name} ({$recover->quantity}) lebih kecil dari jumlah di Sale Return ({$item->recover_quantity})."
                    );
                }
            }

            // Simpan product_id untuk update stok nanti
            $items = $saleReturn->items;

            $transactions = AccountTransaction::where('sale_return_id', $saleReturn->id)->get();

            $customer = $saleReturn->customer;
            $customerDepositAccount = Account::where('type', 'Customer Deposit')->first();

            foreach ($transactions as $trx) {

                $account = Account::find($trx->account_id);
                if (!$account) continue;

                $debit  = (float) $trx->debit;
                $credit = (float) $trx->credit;

                // 1️⃣ Rollback Customer Deposit (CREDIT)
                if ($account->type === 'Customer Deposit') {

                    // deposit dibuat saat STORE → deposit meningkat via CREDIT
                    // rollback harus mengurangi deposit customer
                    if ($credit > 0) {
                        if ($customer) {
                            $customer->customer_deposit -= $credit;
                            if ($customer->customer_deposit < 0) $customer->customer_deposit = 0;
                            $customer->save();
                        }

                        // closing balance akun deposit turun
                        $account->closing_balance -= $credit;
                        $account->save();
                    }

                    // hapus transaksi deposit
                    $trx->delete();
                    continue;
                }

                // 2️⃣ Rollback Sale Return Account (DEBIT)
                if ($account->type === 'Sale Return') {

                    // di STORE → debit = grandTotal
                    if ($debit > 0) {
                        $account->closing_balance -= $debit;
                        $account->save();
                    }

                    $trx->delete();
                    continue;
                }

                // 3️⃣ BANK/CASH
                // Transaksi refund TIDAK BOLEH dihapus hanya karena sale return dihapus
                // → cukup lepaskan sale_return_id agar tidak mengganggu history refund
                $trx->sale_return_id = null;
                $trx->note = trim(($trx->note ?? '') . ' [SaleReturn deleted]');
                $trx->save();
            }

            // Soft delete SaleReturn → otomatis cascade ke items & editHistories
            $saleReturn->delete();

            $saleReturn->delete_notes = $request->input('delete_notes'); // catatan hapus dari form
            $saleReturn->deleted_by = Auth::id(); // user yang login
            $saleReturn->save();

            FinancialReport::where('reference_table', 'sale_returns')
                ->where('reference_id', $saleReturn->id)
                ->update(['deleted_at' => now()]);

            DB::commit();

            // Barang retur yang tadinya kembali ke batch harus ditarik lagi
            // sekarang, bukan menunggu cron malam.
            FifoCostService::recostOrderSafely($saleReturn->sale_order_id);

            return redirect()->back()->with('success', 'Sale return berhasil dihapus.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sale return delete failed: ' . $e->getMessage());
            return back()->with('error', 'Gagal menghapus sale return: ' . $e->getMessage());
        }
    }

    public function forceDeleteOwner($id, Request $request)
    {
        // ⛔️ Batasi hanya untuk Owner
        if (!Auth::check() || Auth::user()->role !== 'Owner') {
            abort(403, 'Only Owner can force delete Sale Return.');
        }

        $request->validate([
            'delete_notes' => 'required|string|max:1000',
        ]);

        DB::beginTransaction();

        try {
            $saleReturn = SaleReturn::with(['items'])->findOrFail($id);

            // 🔹 rollback stok produksi (canceled_product_stock)
            foreach ($saleReturn->items as $item) {
                $productId = $item->product_id;
                $qty       = $item->quantity;

                $productionStock = ProductionStock::firstOrCreate(
                    ['product_id' => $productId, 'production_warehouse_id' => 2],
                    [
                        'available_quantity'     => 0,
                        'finished_product_stock' => 0,
                        'pending_waiting_list'   => 0,
                        'canceled_product_stock' => 0,
                    ]
                );

                // rollback canceled stock (pastikan tidak minus)
                $beforeCanceled = (int) $productionStock->canceled_product_stock;
                $productionStock->canceled_product_stock = max(0, $beforeCanceled - $qty);
                $productionStock->save();

                // hapus ledger canceled_products
                CanceledProduct::where('sale_return_id', $saleReturn->id)
                    ->where('product_id', $productId)
                    ->where('order_item_id', $item->order_item_id)
                    ->delete();

                Log::debug('Force delete SaleReturn rollback stok', [
                    'sale_return_id' => $saleReturn->id,
                    'product_id' => $productId,
                    'qty' => $qty,
                    'before_canceled' => $beforeCanceled,
                    'after_canceled' => $productionStock->canceled_product_stock,
                ]);
            }

            // 🔹 hapus semua transaksi akunting yang terhubung
            AccountTransaction::where('sale_return_id', $saleReturn->id)->delete();

            // 🔹 hapus edit history (kalau ada relasi)
            if (method_exists($saleReturn, 'editHistories')) {
                $saleReturn->editHistories()->forceDelete();
            }

            // 🔹 hapus semua item SaleReturn
            if ($saleReturn->items()->exists()) {
                $saleReturn->items()->forceDelete();
            }

            // 🔹 hapus SaleReturn itu sendiri (force delete total)
            $saleReturn->delete_notes = $request->input('delete_notes');
            $saleReturn->deleted_by = Auth::id();
            $saleReturn->save();
            $saleReturn->forceDelete();

            // 🔹 tandai laporan keuangan
            FinancialReport::where('reference_table', 'sale_returns')
                ->where('reference_id', $saleReturn->id)
                ->update(['deleted_at' => now()]);

            DB::commit();

            FifoCostService::recostOrderSafely($saleReturn->sale_order_id);

            return back()->with('success', 'Sale Return berhasil dihapus permanen oleh Owner.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Force delete SaleReturn failed', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);
            return back()->with('error', 'Gagal menghapus Sale Return: ' . $e->getMessage());
        }
    }

    /**
     * Recover Qty dicatat sebagai record pending di modul Recover Product
     * (tabel reject_products), satu record per baris sale return. Dari sana
     * barangnya di-"Return to Warehouse" seperti reject produksi.
     *
     * Qty 0 menghapus record-nya. forceDelete, bukan soft delete, supaya tidak
     * ikut hidup lagi saat sale return di-restore.
     */
    private function syncRecoverProduct(SaleReturn $saleReturn, SaleReturnItem $item, $orderItem, $productId, int $recoverQty, $returnDate): void
    {
        if ($recoverQty <= 0) {
            RejectProduct::where('sale_return_item_id', $item->id)->forceDelete();
            return;
        }

        RejectProduct::updateOrCreate(
            ['sale_return_item_id' => $item->id],
            [
                'sale_return_id' => $saleReturn->id,
                'order_item_id'  => $orderItem->id,
                'product_id'     => $productId,
                'quantity'       => $recoverQty,
                'reject_date'    => Carbon::parse($returnDate)->toDateString(),
                'status'         => 'pending',
                'note'           => 'Recover product from Sale Return ' . $saleReturn->order_number,
                'user_id'        => Auth::id(),
            ]
        );
    }

    public function getSaleReturnDetail($id)
    {
        $return = SaleReturn::with('items')->findOrFail($id);
        return view('erp.pages.sales.sale-return.detail-order', compact('return'));
    }

    public function markAsRefund($id, Request $request)
    {
        $request->merge([
            'refund_amount' => str_replace('.', '', $request->refund_amount),
        ]);

        $request->validate([
            'sale_return_id'        => 'required|exists:sale_returns,id',
            'refund_amount'           => 'required|numeric|min:0',
            'cash_bank_account_id'  => 'nullable|exists:accounts,id',
            'transaction_date'      => 'required|date',
            'transaction_type'      => 'required|exists:accounts,id',
            'note'                  => 'nullable|string',
            'particular'            => 'nullable|string',
            'payment_proof'        => 'nullable|array',
            'payment_proof.*'      => 'file|mimes:jpg,jpeg,png,webp,pdf|max:4096',
            'note_per_image'       => 'nullable|array',
        ]);

        DB::beginTransaction();

        try {
            $saleReturn = SaleReturn::findOrFail($request->sale_return_id);

            // Ambil transaction_group_id yang sudah ada (jika tidak ada, generate baru)
            $groupId = Str::uuid();

            $saleAccount     = Account::findOrFail($request->transaction_type); // Akun retur penjualan
            $cashBankAccount = Account::findOrFail($request->cash_bank_account_id); // Akun kas/bank

            // =====================================================
            // 🔹 Handle Multiple Uploads (bukti + note)
            // =====================================================
            $uploadedProofs = [];
            $notes = $request->note_per_image ?? [];

            if ($request->hasFile('payment_proof')) {
                $uploadPath = public_path('uploads/payment_proofs');

                if (!file_exists($uploadPath)) {
                    mkdir($uploadPath, 0755, true);
                }

                foreach ($request->file('payment_proof') as $index => $file) {
                    $fileName = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                    $file->move($uploadPath, $fileName);

                    $uploadedProofs[] = [
                        'file' => 'uploads/payment_proofs/' . $fileName,
                        'note' => $notes[$index] ?? '',
                    ];
                }
            }

            // Simpan ke kolom proof (JSON)
            $proofJson = !empty($uploadedProofs) ? json_encode($uploadedProofs) : null;

            // =====================================================
            // 🔹 Tambahkan ke Customer Deposit (DEBIT)
            // =====================================================

            // Ambil akun Customer Deposit
            // $customerDepositAccount = Account::where('type', 'Customer Deposit')->first();

            // if ($customerDepositAccount) {
            //     AccountTransaction::create([
            //         'sale_return_id'      => $saleReturn->id,
            //         'customer_id'         => $saleReturn->customer_id, // penting!
            //         'order_number'        => $saleReturn->order_number,
            //         'transaction_date'    => $request->transaction_date,
            //         'account_id'          => $customerDepositAccount->id,
            //         'debit'               => 0, // deposit bertambah
            //         'credit'              => $request->refund_amount,
            //         'note'                => $request->note ?? '',
            //         'particular'          => $saleAccount->name . ' - ' . $saleAccount->type,
            //         'transaction_group_id' => $groupId,
            //         'proof'               => $proofJson,
            //     ]);

            //     // Update closing balance customer deposit
            //     $customerDepositAccount->closing_balance += $request->refund_amount;
            //     $customerDepositAccount->save();

            //     $saleReturn->customer->customer_deposit += $request->refund_amount;
            //     $saleReturn->customer->save();
            // }

            AccountTransaction::create([
                'sale_return_id'      => $saleReturn->id,
                'customer_id'         => $saleReturn->customer_id,
                'order_number'        => $saleReturn->order_number,
                'transaction_date'    => $request->transaction_date,
                'account_id'          => $cashBankAccount->id,
                'debit'               => 0,
                'credit'              => $request->refund_amount, // CREDIT → kas berkurang
                'note'                => $request->note ?? '',
                'particular'          => 'Refund Sale Return',
                'transaction_group_id' => $groupId,
            ]);

            $cashBankAccount->closing_balance -= $request->refund_amount;
            $cashBankAccount->save();

            // 🔹 DECREMENT customer deposit
            // if ($saleReturn->customer) {
            //     $saleReturn->customer->customer_deposit -= $request->refund_amount;

            //     if ($saleReturn->customer->customer_deposit < 0) {
            //         $saleReturn->customer->customer_deposit = 0;
            //     }

            //     $saleReturn->customer->save();
            // }

            // $cashBankAccount->closing_balance -= $request->refund_amount;
            // $cashBankAccount->save();

            // **Update refund_amount & remaining_amount di SaleReturn**
            $saleReturn->refund_amount = ($saleReturn->refund_amount ?? 0) + $request->refund_amount;
            $saleReturn->remaining_amount = max(0, $saleReturn->total_amount - $saleReturn->refund_amount);

            // **Update Payment Status**
            if ($saleReturn->refund_amount <= 0) {
                $saleReturn->payment_status = 'Unpaid';
            } elseif ($saleReturn->refund_amount == $saleReturn->total_amount) {
                $saleReturn->payment_status = 'Refunded';
            } elseif ($saleReturn->refund_amount > $saleReturn->total_amount) {
                $saleReturn->payment_status = 'Overpaid';
            } else {
                $saleReturn->payment_status = 'Partially Paid';
            }

            // **Simpan transaction_group_id**
            // $saleReturn->transaction_group_id = $groupId;
            $saleReturn->verified = false;
            $saleReturn->save();

            DB::commit();
            if ($request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Pembayaran berhasil disimpan.',
                ]);
            }
            return redirect()->back()->with('success', 'Refund berhasil diproses.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Sale Return Refund Failed', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
            if ($request->ajax()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Pembayaran berhasil disimpan.',
                ]);
            }
            return redirect()->back()->with('error', 'Gagal memproses refund: ' . $e->getMessage());
        }
    }

    public function markAsCustomerDeposit($id, Request $request)
    {
        $request->merge([
            'deposit_amount' => str_replace('.', '', $request->deposit_amount),
        ]);

        $request->validate([
            'sale_return_id'   => 'required|exists:sale_returns,id',
            'deposit_amount'  => 'required|numeric|min:1',
            'transaction_date' => 'required|date',
            'note'            => 'nullable|string',
        ]);

        DB::beginTransaction();

        try {
            $saleReturn = SaleReturn::findOrFail($request->sale_return_id);
            $customer   = $saleReturn->customer;

            if (!$customer) {
                throw new \Exception('Customer tidak ditemukan');
            }

            if ($request->deposit_amount > $saleReturn->remaining_amount) {
                throw new \Exception('Jumlah deposit melebihi sisa nilai retur');
            }

            $groupId = Str::uuid();

            // 🔹 Ambil akun Customer Deposit
            $customerDepositAccount = Account::where('type', 'Customer Deposit')->firstOrFail();

            // =====================================================
            // 🔹 Transaksi Customer Deposit (CREDIT)
            // =====================================================
            AccountTransaction::create([
                'sale_return_id'       => $saleReturn->id,
                'customer_id'          => $customer->id,
                'order_number'         => $saleReturn->order_number,
                'transaction_date'     => $request->transaction_date,
                'account_id'           => $customerDepositAccount->id,
                'debit'                => 0,
                'credit'               => $request->deposit_amount,
                'note'                 => $request->note ?? '',
                'particular'           => 'Customer Deposit from Sale Return',
                'transaction_group_id' => $groupId,
                'verified'             => 1,
            ]);

            // 🔹 Update closing balance akun
            $customerDepositAccount->closing_balance += $request->deposit_amount;
            $customerDepositAccount->save();

            // 🔹 Increment saldo deposit customer
            $customer->customer_deposit += $request->deposit_amount;
            $customer->save();

            // =====================================================
            // 🔹 Update Sale Return
            // =====================================================
            $saleReturn->refund_amount =
                ($saleReturn->refund_amount ?? 0) + $request->deposit_amount;

            $saleReturn->remaining_amount =
                max(0, $saleReturn->total_amount - $saleReturn->refund_amount);

            // 🔹 Update payment status
            if ($saleReturn->refund_amount >= $saleReturn->total_amount) {
                $saleReturn->payment_status = 'Customer Deposit';
            } else {
                $saleReturn->payment_status = 'Partially Paid';
            }

            $saleReturn->verified = false;
            $saleReturn->save();

            DB::commit();

            return redirect()->back()
                ->with('success', 'Sale Return berhasil dijadikan Customer Deposit.');
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Mark As Customer Deposit Failed', [
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
            ]);

            return redirect()->back()
                ->with('error', 'Gagal menjadikan customer deposit: ' . $e->getMessage());
        }
    }


    public function getInvoice($id)
    {
        $order = SaleReturn::with('items')->findOrFail($id);
        $invoice = Invoice::with('termAndConditions')->first();
        return view('erp.pages.sales.invoice.index', compact('order', 'invoice'));
    }

    public function getPaymentHistory($id)
    {
        $saleReturn = SaleReturn::with('customer')->findOrFail($id);

        // Group transaksi per pembayaran
        $transactions = AccountTransaction::with('account')
            ->where('sale_return_id', $saleReturn->id)
            ->orderBy('transaction_date', 'desc')
            ->get()
            ->groupBy('transaction_group_id');

        $cashAccounts = Account::where('name', 'Cash')->get();
        $bankAccounts = Account::where('name', 'Bank')->get();

        return view('erp.pages.sales.sale-return.payment-history', [
            'saleReturn'   => $saleReturn,
            'transactions' => $transactions,
            'cashAccounts' => $cashAccounts,
            'bankAccounts' => $bankAccounts,
        ]);
    }

    public function updatePayment(Request $request, $groupId)
    {
        $request->merge([
            'paid_amount' => str_replace('.', '', $request->paid_amount),
        ]);

        $request->validate([
            'transaction_date'      => 'required|date',
            'paid_amount'           => 'required|numeric|min:0',
            'cash_bank_account_id'  => 'required|exists:accounts,id',
            'note'                  => 'nullable|string',
            'payment_proof'         => 'nullable|array',
            'payment_proof.*'       => 'file|mimes:jpg,jpeg,png,webp,pdf|max:4096',
            'note_per_image'        => 'nullable|array',
        ]);

        DB::beginTransaction();
        try {
            $transactions = AccountTransaction::where('transaction_group_id', $groupId)->get();
            if ($transactions->isEmpty()) {
                throw new \Exception("Refund not found");
            }

            $saleReturnId = $transactions->first()->sale_return_id;
            $saleReturn   = SaleReturn::findOrFail($saleReturnId);

            foreach ($transactions as $trx) {
                $trx->update(['verified' => false]);
            }
            $saleReturn->update(['verified' => false]);

            // =====================================================
            // 🔹 Handle Multiple Uploads (bukti + note)
            // =====================================================
            $uploadedProofs = [];
            $notes = $request->note_per_image ?? [];

            // Ambil proof lama biar gak hilang
            $oldProofs = [];
            $oldProofJson = $transactions->first()?->proof;
            if ($oldProofJson && is_string($oldProofJson)) {
                $decoded = json_decode($oldProofJson, true);
                if (is_array($decoded)) {
                    $oldProofs = $decoded;
                }
            }

            if ($request->hasFile('payment_proof')) {
                $uploadPath = public_path('uploads/payment_proofs');
                if (!file_exists($uploadPath)) {
                    mkdir($uploadPath, 0755, true);
                }

                foreach ($request->file('payment_proof') as $index => $file) {
                    $fileName = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                    $file->move($uploadPath, $fileName);

                    $path = 'uploads/payment_proofs/' . $fileName;
                    $uploadedProofs[] = [
                        'file' => str_replace('\\', '/', $path),
                        'note' => $notes[$index] ?? '',
                    ];
                }
            }

            // 🔹 Kalau gak ada file baru → pakai proof lama tapi update note kalau dikirim ulang
            if (empty($uploadedProofs)) {
                foreach ($oldProofs as $index => &$proof) {
                    $proof['note'] = $notes[$index] ?? ($proof['note'] ?? '');
                }
                $uploadedProofs = $oldProofs;
            }

            $proofJson = !empty($uploadedProofs) ? json_encode($uploadedProofs) : null;

            if ($request->paid_amount == 0) {

                // rollback saldo account utk semua transaksi
                foreach ($transactions as $trx) {
                    $account = $trx->account;

                    if ($trx->credit > 0) {
                        // rollback refund keluar → tambahkan kembali ke saldo
                        $account->closing_balance += $trx->credit;
                    } elseif ($trx->debit > 0) {
                        // rollback debit (pengembalian item)
                        $account->closing_balance -= $trx->debit;
                    }

                    $account->save();
                    $trx->delete();
                }

                // hitung ulang refund sale return
                $totalRefund = AccountTransaction::where('sale_return_id', $saleReturn->id)
                    ->where('credit', '>', 0)
                    ->sum('credit');

                $saleReturn->refund_amount    = $totalRefund;
                $saleReturn->remaining_amount = max(0, $saleReturn->total_amount - $totalRefund);
                $saleReturn->payment_status   = $totalRefund == 0 ? 'Unpaid'
                    : ($totalRefund < $saleReturn->total_amount ? 'Partially Paid' : 'Refunded');
                $saleReturn->verified         = false;
                $saleReturn->save();

                DB::commit();

                // AJAX → kirim sinyal delete card
                if ($request->ajax()) {
                    return response()->json([
                        'status'    => 'deleted',
                        'message'   => 'Refund dihapus.',
                        'group_id'  => $groupId,
                    ]);
                }

                return redirect()->back()->with('success', 'Refund dihapus.');
            }

            // =====================================================
            // 🔹 Refund Process (asli dari kode lama)
            // =====================================================
            $oldCredit = $transactions->firstWhere('credit', '>', 0);
            if (!$oldCredit) {
                throw new \Exception("Credit transaction not found in this group");
            }

            $oldAccount = $oldCredit->account;
            $oldAmount  = $oldCredit->credit;

            // rollback saldo akun lama
            $oldAccount->closing_balance += $oldAmount;
            $oldAccount->save();

            // update transaksi credit lama → ganti akun/amount/date/note/proof
            $cashBankAccount = Account::findOrFail($request->cash_bank_account_id);
            $oldCredit->update([
                'transaction_date' => $request->transaction_date,
                'account_id'       => $cashBankAccount->id,
                'credit'           => $request->paid_amount,
                'note'             => $request->note ?? '',
                'proof'            => $proofJson, // 🔹 disimpan ke kolom proof
            ]);

            // update saldo akun baru
            $cashBankAccount->closing_balance -= $request->paid_amount;
            $cashBankAccount->save();

            // update juga tanggal/note untuk baris debit Sale Return biar sinkron
            $returnTrx = $transactions->firstWhere('debit', '>', 0);
            if ($returnTrx) {
                $returnTrx->update([
                    'transaction_date' => $request->transaction_date,
                    'note'             => $request->note ?? '',
                ]);
            }

            // hitung ulang refund status sale return
            $totalRefund = AccountTransaction::where('sale_return_id', $saleReturn->id)
                ->where('credit', '>', 0)
                ->sum('credit');

            $saleReturn->refund_amount    = $totalRefund;
            $saleReturn->remaining_amount = max(0, $saleReturn->total_amount - $totalRefund);

            if ($saleReturn->refund_amount == 0) {
                $saleReturn->payment_status = 'Unpaid';
            } elseif ($saleReturn->refund_amount < $saleReturn->total_amount) {
                $saleReturn->payment_status = 'Partially Paid';
            } elseif ($saleReturn->refund_amount == $saleReturn->total_amount) {
                $saleReturn->payment_status = 'Refunded';
            } else {
                $saleReturn->payment_status = 'Overpaid';
            }

            $saleReturn->save();

            DB::commit();
            if ($request->ajax()) {
                return response()->json([
                    'status'  => 'success',
                    'message' => 'Refund berhasil diperbarui.',
                    'data'    => [
                        'transaction_group_id' => $groupId,
                        'transaction_date'     => \Carbon\Carbon::parse($request->transaction_date)->format('d-m-Y'),
                        'paid_amount'          => number_format($request->paid_amount, 0, ',', '.'),
                        'account_id'           => $cashBankAccount->id,
                        'account_name'         => $cashBankAccount->name,
                        'account_type'         => $cashBankAccount->type,
                        'note'                 => $request->note ?? '',
                        'proofs'               => $uploadedProofs,
                        'verified'             => false,
                    ],
                ]);
            }
            return redirect()->back()->with('success', 'Refund berhasil diperbarui.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'Gagal update refund: ' . $e->getMessage());
        }
    }

    public function verifyPayment($groupId)
    {
        try {
            // 🔍 Ambil semua transaksi dalam group ini
            $transactions = AccountTransaction::where('transaction_group_id', $groupId)->get();

            if ($transactions->isEmpty()) {
                return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
            }

            // ✅ Update semua transaksi di group ini jadi verified
            foreach ($transactions as $trx) {
                $trx->update(['verified' => true]);
            }

            // ✅ Ambil sale_return_id dari transaksi di group ini
            $saleReturnId = $transactions->first()->sale_return_id;

            if ($saleReturnId) {
                // 🔍 Ambil semua transaksi yang punya sale_return_id sama
                $saleReturnTransactions = AccountTransaction::where('sale_return_id', $saleReturnId)->get();

                // 🔎 Hitung berapa transaksi verified
                $verifiedCount = $saleReturnTransactions->where('verified', true)->count();
                $totalCount = $saleReturnTransactions->count();

                // ✅ Kalau semua verified → update sale_return.verified = true
                if ($totalCount > 0 && $verifiedCount === $totalCount) {
                    \App\Models\SaleReturn::where('id', $saleReturnId)->update(['verified' => true]);
                } else {
                    // ❌ Kalau masih ada yang belum verified → tetap false
                    \App\Models\SaleReturn::where('id', $saleReturnId)->update(['verified' => false]);
                }
            }

            return response()->json([
                'message' => 'Refund berhasil diverifikasi.',
                'group_id' => $groupId
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal verifikasi refund: ' . $e->getMessage()
            ], 500);
        }
    }

    public function markAsRetur($id)
    {
        try {
            $saleReturn = \App\Models\SaleReturn::find($id);

            if (!$saleReturn) {
                return response()->json([
                    'message' => 'Sale return tidak ditemukan.'
                ], 404);
            }

            $saleReturn->update([
                'payment_status' => 'Retur',
            ]);

            return response()->json([
                'message' => 'Payment status sale return berhasil diubah menjadi Retur.',
                'sale_return_id' => $saleReturn->id,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal mengubah payment status sale return: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Tutup sale return secara manual: pindah dari tab Progress ke Complete.
     * payment_status tidak diubah, jadi status pembayarannya tetap terbaca.
     */
    public function markAsComplete($id)
    {
        try {
            $saleReturn = SaleReturn::find($id);

            if (!$saleReturn) {
                return response()->json(['message' => 'Sale return tidak ditemukan.'], 404);
            }

            if ($saleReturn->isCompleted()) {
                return response()->json(['message' => 'Sale return ini sudah complete.'], 422);
            }

            $saleReturn->update([
                'completed_at' => now(),
                'completed_by' => Auth::id(),
            ]);

            return response()->json([
                'message' => "Sale return {$saleReturn->order_number} dipindah ke Complete.",
                'sale_return_id' => $saleReturn->id,
            ]);
        } catch (\Exception $e) {
            Log::error('Mark sale return complete gagal: ' . $e->getMessage());
            return response()->json([
                'message' => 'Gagal menandai sale return complete: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getEditHistory($id)
    {
        $saleReturn = SaleReturn::findOrFail($id);

        $histories = SaleReturnEditHistory::with('user')
            ->where('sale_return_id', $id)
            ->orderBy('edited_at', 'desc')
            ->get();

        return view('erp.pages.sales.sale-return.edit-order-histories', compact('saleReturn', 'histories'));
    }

    public function forceDelete($id)
    {
        DB::beginTransaction();

        try {
            $saleReturn = SaleReturn::onlyTrashed()->findOrFail($id);

            // 🔥 trigger booted() => otomatis hapus semua relasi
            $saleReturn->forceDelete();

            FinancialReport::withTrashed()
                ->where('reference_table', 'sale_returns')
                ->where('reference_id', $saleReturn->id)
                ->forceDelete();

            DB::commit();

            FifoCostService::recostOrderSafely($saleReturn->sale_order_id);

            return redirect()->back()->with('success', 'Order beserta item & relasinya berhasil dihapus permanen!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Force delete sale return gagal', [
                'sale_return_id' => $id,
                'error' => $e->getMessage()
            ]);
            return redirect()->back()->with('error', 'Gagal menghapus permanen order!');
        }
    }

    public function restore($id)
    {
        DB::beginTransaction();

        try {
            $saleReturn = SaleReturn::onlyTrashed()
                ->with('items')
                ->findOrFail($id);

            // Restore SaleReturn & Items
            $saleReturn->restore();
            if (method_exists($saleReturn, 'items')) {
                $saleReturn->items()->withTrashed()->restore();
            }

            $customer = $saleReturn->customer;
            $customerDepositAccount = Account::where('type', 'Customer Deposit')->first();

            $transactions = AccountTransaction::withTrashed()
                ->where(function ($q) use ($saleReturn) {
                    $q->where('sale_return_id', $saleReturn->id)
                        ->orWhere('note', 'like', '%[SaleReturn deleted]%');
                })
                ->get();

            foreach ($transactions as $trx) {
                $account = Account::find($trx->account_id);
                if (!$account) continue;

                $debit  = (float) $trx->debit;
                $credit = (float) $trx->credit;

                // 1️⃣ CUSTOMER DEPOSIT
                if ($account->type === 'Customer Deposit') {

                    // transaksi deposit sebelumnya CREDIT (bertambah)
                    if ($trx->trashed()) {
                        $trx->restore();
                    }

                    // restore saldo akun deposit
                    if ($credit > 0) {
                        $account->closing_balance += $credit;
                    }

                    // restore customer deposit
                    if ($customer) {
                        $customer->customer_deposit += $credit;
                        $customer->save();
                    }

                    $account->save();
                    continue;
                }

                // 2️⃣ SALE RETURN ACCOUNT
                if ($account->type === 'Sale Return') {

                    if ($trx->trashed()) {
                        $trx->restore();
                    }

                    // restore saldo sale return
                    if ($debit > 0) {
                        $account->closing_balance += $debit;
                    }
                    if ($credit > 0) {
                        $account->closing_balance -= $credit;
                    }

                    $account->save();
                    continue;
                }

                // 3️⃣ CASH / BANK → hanya balikkan relasi
                $trx->sale_return_id = $saleReturn->id;
                $trx->note = str_replace('[SaleReturn deleted]', '', $trx->note ?? '');
                $trx->save();
            }

            // Restore Financial Report
            FinancialReport::withTrashed()
                ->where('reference_table', 'sale_returns')
                ->where('reference_id', $saleReturn->id)
                ->update(['deleted_at' => null]);

            DB::commit();

            FifoCostService::recostOrderSafely($saleReturn->sale_order_id);

            return redirect()->back()->with('success', 'Sale Return berhasil direstore!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Restore sale return gagal', [
                'sale_return_id' => $id,
                'error' => $e->getMessage()
            ]);
            return redirect()->back()->with('error', 'Gagal mengembalikan sale return!');
        }
    }

    public function getCanceledProducts($id)
    {
        Log::debug("Getting canceled products for sale return ID: {$id}");

        try {
            $saleReturn = SaleReturn::with([
                'items.product',
                'canceledProducts.product'
            ])->findOrFail($id);

            Log::debug("Sale Return found: " . $saleReturn->order_number);

            $canceledProducts = CanceledProduct::where('sale_return_id', $id)
                ->with('product')
                ->get();

            Log::debug("Canceled Products count: " . $canceledProducts->count());

            $mapped = $canceledProducts->map(function ($item) {
                $remainingQty = $item->quantity - $item->completed_quantity;

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product->name ?? '-',
                    'sku' => $item->product->sku ?? '-',
                    'canceled_quantity' => $item->quantity,
                    'completed_quantity' => $item->completed_quantity,
                    'remaining_quantity' => $remainingQty,
                ];
            })->filter(fn($item) => $item['remaining_quantity'] > 0);

            Log::debug("Mapped data: ", $mapped->toArray());

            return response()->json([
                'success' => true,
                'order_number' => $saleReturn->order_number,
                'data' => $mapped->values()
            ]);
        } catch (\Exception $e) {
            Log::error("Error getting canceled products: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // public function processReturnToWarehouse(Request $request, $id)
    // {
    //     $request->validate([
    //         'return_date' => 'required|date',
    //         'products' => 'required|array',
    //         'products.*.quantity' => 'required|integer|min:0',
    //         'products.*.canceled_product_id' => 'required|exists:canceled_products,id',
    //     ]);

    //     DB::beginTransaction();

    //     try {
    //         $saleReturn = SaleReturn::findOrFail($id);
    //         $totalProcessed = 0;
    //         $processedProducts = [];

    //         // 🔥 Buat 1 Inventory dulu (di luar loop)
    //         $inventory = Inventory::create([
    //             'date'           => $request->return_date,
    //             'order_number'   => $saleReturn->order_number,
    //             'sale_return_id' => $saleReturn->id,
    //             'status'         => 'Stock In',
    //             'note'           => "Return Canceled Product to Warehouse - Sale Return: {$saleReturn->order_number}",
    //         ]);

    //         foreach ($request->products as $productData) {
    //             $quantity = (int) $productData['quantity'];

    //             if ($quantity <= 0) continue;

    //             $canceledProduct = CanceledProduct::with('stock', 'product')->findOrFail($productData['canceled_product_id']);

    //             // Validasi quantity
    //             $maxQty = $canceledProduct->quantity - $canceledProduct->completed_quantity;
    //             if ($quantity > $maxQty) {
    //                 throw new \Exception("Quantity for {$canceledProduct->product->name} exceeds available quantity ({$maxQty})");
    //             }

    //             // 🔥 Buat inventory item untuk INVENTORY yang sama
    //             InventoryItem::create([
    //                 'inventory_warehouse_id' => $request->warehouse_id ?? 1,
    //                 'inventory_id'        => $inventory->id, // ← pakai inventory yang sama
    //                 'product_id'          => $canceledProduct->product_id,
    //                 'canceled_product_id' => $canceledProduct->id, // ← tambahkan ini biar tracking
    //                 'quantity'            => $quantity,
    //                 'stock_in'            => 0,
    //                 'remaining_stock_in'  => $quantity,
    //                 'stock_out'           => 0,
    //             ]);

    //             // Update stok production
    //             $productionStock = $canceledProduct->stock;
    //             if ($productionStock) {
    //                 $productionStock->decrement('canceled_product_stock', $quantity);
    //             }

    //             // Update canceled product
    //             // $canceledProduct->decrement('quantity', $quantity);
    //             $canceledProduct->increment('completed_quantity', $quantity);

    //             // Update status jika semua sudah completed
    //             if ($canceledProduct->quantity <= 0 || $canceledProduct->completed_quantity >= ($canceledProduct->quantity + $canceledProduct->completed_quantity - $quantity)) {
    //                 $canceledProduct->update(['status' => 'completed']);
    //             }

    //             $totalProcessed += $quantity;
    //             $processedProducts[] = $canceledProduct->product->name ?? 'Unknown Product';
    //         }

    //         if ($totalProcessed === 0) {
    //             throw new \Exception("No products were processed. Please enter quantity for at least one product.");
    //         }

    //         DB::commit();

    //         Log::debug("Return to Warehouse Success - Sale Return: {$saleReturn->order_number}, Inventory ID: {$inventory->id}, Total: {$totalProcessed}, Products: " . implode(', ', $processedProducts));

    //         return response()->json([
    //             'success' => true,
    //             'message' => "{$totalProcessed} products successfully returned to warehouse"
    //         ]);
    //     } catch (\Exception $e) {
    //         DB::rollBack();

    //         Log::error("Return to Warehouse Failed - Sale Return ID: {$id}, Error: " . $e->getMessage());

    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage()
    //         ], 422);
    //     }
    // }

    public function processReturnToWarehouse(Request $request, $id)
    {
        $request->validate([
            'return_date' => 'required|date',
            'stock_destination' => 'required|in:warehouse,production',
            'inventory_warehouse_id' => 'required_if:stock_destination,warehouse|nullable|exists:inventory_warehouses,id',
            'production_warehouse_id' => 'required_if:stock_destination,production|nullable|exists:production_warehouses,id',
            'products' => 'required|array',
            'products.*.quantity' => 'required|integer|min:0',
            'products.*.canceled_product_id' => 'required|exists:canceled_products,id',
        ]);

        DB::beginTransaction();

        try {
            $saleReturn = SaleReturn::findOrFail($id);
            $totalProcessed = 0;
            $processedProducts = [];

            // Tentukan inventory status berdasarkan destination
            $inventoryStatus = match ($request->stock_destination) {
                'warehouse'  => 'Stock In',
                'production' => 'Stock In Production',
            };

            // Buat 1 Inventory dulu (di luar loop)
            $inventory = Inventory::create([
                'date'           => $request->return_date,
                'order_number'   => $saleReturn->order_number,
                'sale_return_id' => $saleReturn->id,
                'status'         => $inventoryStatus,
                'note'           => "Return Canceled Product to {$request->stock_destination} - Sale Return: {$saleReturn->order_number}",
            ]);

            foreach ($request->products as $productData) {
                $quantity = (int) $productData['quantity'];

                if ($quantity <= 0) continue;

                $canceledProduct = CanceledProduct::with('stock', 'product')->findOrFail($productData['canceled_product_id']);

                // Validasi quantity
                $maxQty = $canceledProduct->quantity - $canceledProduct->completed_quantity;
                if ($quantity > $maxQty) {
                    throw new \Exception("Quantity for {$canceledProduct->product->name} exceeds available quantity ({$maxQty})");
                }

                // Buat inventory item
                InventoryItem::create([
                    'inventory_id'        => $inventory->id,
                    'product_id'          => $canceledProduct->product_id,
                    'canceled_product_id' => $canceledProduct->id,

                    // Set warehouse/production based on destination
                    'inventory_warehouse_id' => $request->stock_destination === 'warehouse'
                        ? $request->inventory_warehouse_id
                        : null,

                    'production_warehouse_id' => $request->stock_destination === 'production'
                        ? $request->production_warehouse_id
                        : null,

                    'quantity'            => $quantity,
                    'stock_in'            => 0,
                    'remaining_stock_in'  => $quantity,
                    'stock_out'           => 0,
                ]);

                // Update stock berdasarkan destination
                if ($request->stock_destination === 'warehouse') {
                    // Update Inventory Stock
                    $inventoryStock = InventoryStock::firstOrCreate(
                        [
                            'product_id' => $canceledProduct->product_id,
                            'inventory_warehouse_id' => $request->inventory_warehouse_id,
                        ],
                        ['incoming_stock' => 0]
                    );
                    $inventoryStock->increment('incoming_stock', $quantity);
                } else {
                    // Update Production Stock
                    $productionStock = ProductionStock::firstOrCreate(
                        [
                            'product_id' => $canceledProduct->product_id,
                            'production_warehouse_id' => $request->production_warehouse_id,
                        ],
                        ['incoming_stock' => 0]
                    );
                    $productionStock->increment('incoming_stock', $quantity);
                }

                // Decrement canceled_product_stock dari stock asal
                $originalStock = $canceledProduct->stock;
                if ($originalStock) {
                    $originalStock->decrement('canceled_product_stock', $quantity);
                }

                // Update canceled product
                $canceledProduct->increment('completed_quantity', $quantity);

                // Update status jika semua sudah completed
                if ($canceledProduct->completed_quantity >= $canceledProduct->quantity) {
                    $canceledProduct->update(['status' => 'completed']);
                }

                $totalProcessed += $quantity;
                $processedProducts[] = $canceledProduct->product->name ?? 'Unknown Product';
            }

            if ($totalProcessed === 0) {
                throw new \Exception("No products were processed. Please enter quantity for at least one product.");
            }

            DB::commit();

            Log::debug("Return to {$request->stock_destination} Success - Sale Return: {$saleReturn->order_number}, Inventory ID: {$inventory->id}, Total: {$totalProcessed}, Products: " . implode(', ', $processedProducts));

            return response()->json([
                'success' => true,
                'message' => "{$totalProcessed} products successfully returned to {$request->stock_destination}"
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error("Return to Warehouse Failed - Sale Return ID: {$id}, Error: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        }
    }
}
