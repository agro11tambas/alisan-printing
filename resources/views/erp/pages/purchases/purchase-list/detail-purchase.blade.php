@extends('erp.layouts.main')

@section('breadcrumb')
    <div class="page-header sticky-top">
        <div class="page-header-left d-flex align-items-center">
            <div class="page-header-title">
                <h5 class="m-b-10">Purchase</h5>
            </div>
            <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="/erp/welcome">Home</a></li>
                <li class="breadcrumb-item">Purchase</li>
                <li class="breadcrumb-item">Detail Purchase</li>
            </ul>
        </div>
        <!-- <div class="page-header-right ms-auto">
                <div class="page-header-right-items">
                    <div class="d-flex d-md-none">
                        <a href="javascript:void(0)" class="page-header-right-close-toggle">
                            <i class="feather-arrow-left me-2"></i><span>Back</span>
                        </a>
                    </div>
                    <div class="d-flex align-items-center gap-2 page-header-right-items-wrapper">
                        <a href="/erp/orders/create-order" class="btn btn-primary">
                            <i class="feather-plus me-2"></i>
                            <span>Create Order</span>
                        </a>
                    </div>
                </div>
                <div class="d-md-none d-flex align-items-center">
                    <a href="javascript:void(0)" class="page-header-right-open-toggle">
                        <i class="feather-align-right fs-20"></i>
                    </a>
                </div>
            </div> -->
    </div>
@endsection

@section('content')
    @if (session('error'))
        <script>
            Swal.fire({
                icon: 'error',
                title: 'Gagal!',
                text: "{{ session('error') }}",
            });
        </script>
    @endif
    <div class="main-content m-0 m-md-2 m-lg-2 p-0 p-md-0 p-lg-0 pt-1 pt-md-0">
        <div class="tab-content">
            <div class="tab-pane fade active show" id="proposalTab">
                <div class="row g-3">
                    <div class="col-xxl-8 col-xl-6">
                        <div class="card stretch">
                            <div class="card-header">
                                <h5 class="card-title">Products</h5>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>Product</th>
                                                <th>Price</th>
                                                <th>QTY</th>
                                                <th>Stock In</th>
                                                <th class="text-end">Freight</th>
                                                <th class="text-end">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @php
                                                $stockInFreightTotal = 0;
                                            @endphp
                                            @foreach ($purchase->purchaseItems as $item)
                                                @php
                                                    $conversion = max(1, (float) ($item->unit_conversion_value ?: 1));
                                                    $unitName = $item->unit_name ?: 'Pcs';
                                                    $stockInInUnit = $item->stockInBase() / $conversion;

                                                    // Freight Stock In dicatat per satuan beli, jadi
                                                    // totalnya = qty stock in (satuan beli) x freight.
                                                    $itemFreight = $item->inventoryItems
                                                        ->flatMap->inventoryStockIn
                                                        ->sum(fn ($history) => ((float) $history->stock_in / $conversion) * (float) $history->freight);
                                                    $stockInFreightTotal += $itemFreight;
                                                @endphp
                                                <tr>
                                                    <td>{{ $item->purchaseProduct?->name ?? $item->product_name ?? '-' }}</td>
                                                    <td>Rp. {{ number_format($item->price, 0, ',', '.') }}
                                                        <span class="text-muted fs-11">/ {{ $unitName }}</span></td>
                                                    <td>{{ number_format($item->quantity, 0, ',', '.') }} {{ $unitName }}</td>
                                                    <td><span class="fw-bold text-success">{{ number_format($stockInInUnit, 0, ',', '.') }}/{{ number_format($item->quantity, 0, ',', '.') }}</span></td>
                                                    <td class="text-end">
                                                        @if ($itemFreight > 0)
                                                            Rp. {{ number_format($itemFreight, 0, ',', '.') }}
                                                        @else
                                                            <span class="text-muted">-</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-end">Rp.
                                                        {{ number_format($item->subtotal, 0, ',', '.') }}</td>
                                                </tr>
                                            @endforeach
                                            @php
                                                // Rincian dibaca dari header supaya Grand Total di sini
                                                // selalu sama dengan Total Amount di kartu kanan.
                                                $subTotal = (float) $purchase->purchaseItems->sum('subtotal');
                                                $taxPercent = (float) ($purchase->tax_percent ?? 0);
                                                $taxAmount = $purchase->tax_amount !== null
                                                    ? (float) $purchase->tax_amount
                                                    : $subTotal * $taxPercent / 100;
                                                // PL lama: freight masih masuk total_amount header.
                                                $legacyFreight = (float) ($purchase->total_amount_freight ?? 0);
                                                $grandTotal = (float) $purchase->total_amount;
                                                $summaryRows = [
                                                    ['Sub Total', $subTotal, false],
                                                    ['Tax ('.rtrim(rtrim(number_format($taxPercent, 2, ',', '.'), '0'), ',').'%)', $taxAmount, false],
                                                ];
                                                if ($legacyFreight > 0) {
                                                    $summaryRows[] = ['Freight', $legacyFreight, false];
                                                }
                                                $summaryRows[] = ['Grand Total', $grandTotal, true];
                                            @endphp
                                            @foreach ($summaryRows as [$summaryLabel, $summaryValue, $isGrand])
                                                <tr class="{{ $isGrand ? 'bg-gray-100' : '' }}">
                                                    <td colspan="4" class="border-0"></td>
                                                    <td class="{{ $isGrand ? 'fw-bold' : 'fw-semibold' }} text-dark border-bottom text-end">
                                                        {{ $summaryLabel }}</td>
                                                    <td class="fw-bold text-dark border-bottom text-end text-nowrap">Rp.
                                                        {{ number_format($summaryValue, 0, ',', '.') }}</td>
                                                </tr>
                                            @endforeach
                                            @if ($stockInFreightTotal > 0)
                                                <tr>
                                                    <td colspan="4" class="border-0"></td>
                                                    <td class="text-muted border-bottom text-end">Freight Stock In
                                                        <span class="d-block fs-11">ditagih terpisah di Freight Payment</span></td>
                                                    <td class="text-muted border-bottom text-end text-nowrap">Rp.
                                                        {{ number_format($stockInFreightTotal, 0, ',', '.') }}</td>
                                                </tr>
                                            @endif
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <!-- <div class="card-footer">
                                    <div class="row justify-content-end">
                                        <div class="col-sm-3">
                                            <a href="/orders/invoice-order/{{ $purchase->id }}" class="btn btn-primary">Print Invoice</a>
                                        </div>
                                    </div>
                                </div> -->
                        </div>
                    </div>
                    <div class="col-xxl-4 col-xl-6">
                        <div class="card stretch">
                            <div class="card-body task-info">
                                <div class="mb-2">
                                    <h5 class="card-title mb-1">Purchase Information</h5>
                                    <span
                                        class="fs-12 fw-normal text-muted d-block">{{ date('d M Y', strtotime($purchase->created_at)) }}</span>
                                </div>
                                <div class="task-info-list">
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-star me-2"></i>
                                            <span class="fw-semibold">Supplier Name:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span
                                                class="border-bottom border-bottom-dashed border-gray-5">{{ $purchase->supplier?->name ?? '-' }}</span>
                                        </div>
                                    </div>
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-phone me-2"></i>
                                            <span class="fw-semibold">Whatsapp:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span
                                                class="border-bottom border-bottom-dashed border-gray-5">{{ $purchase->supplier?->phone ?? '-' }}</span>
                                        </div>
                                    </div>
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-calendar me-2"></i>
                                            <span class="fw-semibold">Purchase Date:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span
                                                class="border-bottom border-bottom-dashed border-gray-5">{{ date('d M Y', strtotime($purchase->created_at)) }}</span>
                                        </div>
                                    </div>
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-clock me-2"></i>
                                            <span class="fw-semibold">Status:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span
                                                class="border-bottom border-bottom-dashed border-gray-5">{{ $purchase->status }}</span>
                                        </div>
                                    </div>
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-clipboard me-2"></i>
                                            <span class="fw-semibold">Payment Method:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span
                                                class="border-bottom border-bottom-dashed border-gray-5">{{ $purchase->payment_method }}</span>
                                        </div>
                                    </div>
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-clipboard me-2"></i>
                                            <span class="fw-semibold">Payment Status:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span
                                                class="border-bottom border-bottom-dashed border-gray-5">{{ $purchase->payment_status }}</span>
                                        </div>
                                    </div>
                                    @php
                                        // Dokumen fisik yang menyertai barang: invoice, surat jalan
                                        // supplier, dan surat jalan ekspedisi.
                                        $purchaseDocuments = [
                                            ['Invoice Image', $purchase->invoice_image, 'invoice-'.$purchase->id],
                                            ['Supplier Waybill Image', $purchase->waybill_image, 'waybill-'.$purchase->id],
                                            ['Expedition Waybill Image', $purchase->expedition_waybill_image, 'expedition-waybill-'.$purchase->id],
                                        ];
                                    @endphp
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-file-text me-2"></i>
                                            <span class="fw-semibold">Supplier Waybill No:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span class="border-bottom border-bottom-dashed border-gray-5">
                                                {{ $purchase->supplier_waybill_number ?: '-' }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-truck me-2"></i>
                                            <span class="fw-semibold">Expedition Waybill No:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span class="border-bottom border-bottom-dashed border-gray-5">
                                                {{ $purchase->expedition_waybill_number ?: '-' }}
                                            </span>
                                        </div>
                                    </div>
                                    @foreach ($purchaseDocuments as [$documentLabel, $documentPath, $documentGroup])
                                        <div class="row align-items-center mb-2 task-list-row">
                                            <div class="col-6">
                                                <i class="feather-image me-2"></i>
                                                <span class="fw-semibold">{{ $documentLabel }}:</span>
                                            </div>
                                            <div class="col-6 d-flex">
                                                @if ($documentPath)
                                                    <a href="{{ asset($documentPath) }}"
                                                        data-lightbox="{{ $documentGroup }}">
                                                        <img src="{{ asset($documentPath) }}" alt="{{ $documentLabel }}"
                                                            style="width: 60px; height: 60px; border-radius: 8px; object-fit: cover; object-position: center;">
                                                    </a>
                                                @else
                                                    <span class="text-muted">-</span>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                    <div class="row align-items-center mb-2 task-list-row">
                                        <div class="col-6">
                                            <i class="feather-dollar-sign me-2"></i>
                                            <span class="fw-semibold">Total Amount:</span>
                                        </div>
                                        <div class="col-6 d-flex">
                                            <span class="border-bottom border-bottom-dashed border-gray-5">Rp.
                                                {{ number_format($purchase->total_amount, 0, ',', '.') }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
