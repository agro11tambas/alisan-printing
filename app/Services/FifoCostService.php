<?php

namespace App\Services;

use App\Models\CostLayer;
use App\Models\CostSetting;
use App\Models\ProductionStockSnapshot;
use App\Models\StockOpname;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Menghitung harga modal (HPP) tiap baris penjualan dengan metode FIFO.
 *
 * Sebuah batch baru lahir ketika barangnya BENAR-BENAR MASUK GUDANG (stock in),
 * bukan ketika Purchase Order atau Purchase List dibuat. Purchase yang sudah
 * diketik tapi barangnya belum datang tidak ikut menilai penjualan mana pun.
 *
 * Cara kerjanya: seluruh stok masuk disusun jadi antrian batch (cost_layers),
 * lalu seluruh penjualan, retur, dan selisih hitung fisik diputar ulang urut
 * tanggal dan memakan antrian itu dari yang paling tua. Satu baris penjualan
 * boleh memakan lebih dari satu batch; harga modal barisnya adalah rata-rata
 * tertimbang batch yang termakan.
 *
 * Stock Opname ikut di sini, bukan cuma menggeser angka kuantitas. Selisih
 * KURANG memakan antrian seperti penjualan, jadi harganya tidak perlu diketik:
 * dia milik batch yang termakan. Selisih LEBIH melahirkan batch baru di ekor
 * antrian, dan itu satu-satunya kasus yang memang butuh harga — diusulkan dari
 * avg cost lalu dibekukan, supaya laporan lama tidak bergeser belakangan.
 *
 * Contoh: batch 1.000@300, 1.000@350, 1.000@400. Setelah terjual 1.500,
 * penjualan berikutnya sebanyak 1.000 memakan 500@350 + 500@400, sehingga
 * total modalnya 375.000 dan harga modal per pcs-nya 375.
 *
 * Konversi satuan ditangani di sini: beli 1 Dus @1.000.000 dengan 1 Dus = 1.000
 * Pcs menghasilkan batch 1.000 Pcs @1.000. Semua kuantitas di kelas ini memakai
 * SATUAN DASAR (qty_base), supaya sisi pembelian dan penjualan sebanding.
 *
 * Batch gudang itu PASIF. Purchase yang stock destination-nya gudang memang
 * melahirkan batch, tapi batch itu duduk di antrian terpisah dan tidak bisa
 * dimakan penjualan. Baru ketika gudang mengirim barang ke produksi lewat
 * Request Stock, batch gudang tertua diambil (FIFO) dan dilahirkan ulang
 * sebagai batch aktif di produksi dengan harga yang sama dan TANGGAL
 * PENGIRIMAN itu. Penjualan hanya memakan batch aktif. Aturan ini berlaku
 * sejak CostSetting::passiveWarehouseFrom(); stok sebelum itu tetap aktif.
 */
class FifoCostService
{
    /** Ukuran batch insert. Menahan memori tetap datar pada data besar. */
    private const INSERT_CHUNK = 500;

    /**
     * Tanggal semu untuk layer opening stock supaya selalu paling depan di
     * antrian FIFO, berapa pun tanggal purchase yang ada.
     */
    private const OPENING_DATE = '1970-01-01 00:00:00';

    /**
     * Status purchase_items yang dianggap pembelian nyata. Item Purchase Order
     * (status null, harganya masih 0) tidak ikut: itu baru pesanan.
     *
     * Ini hanya saringan harga; yang menentukan sebuah batch ada atau tidak
     * adalah kejadian stock in-nya, lihat buildLayers().
     */
    private const PURCHASE_ITEM_STATUS = 'Purchase Account';

    /** Status order yang dianggap penjualan terealisasi. */
    private const SALE_ORDER_STATUS = 'Sale List';

    /** Isi kolom Ket. Modal: modal belum ada batch, dinilai 0 dulu. */
    public const LABEL_PENDING = 'Pending';

    /** Isi kolom Ket. Modal: penjualan lama yang modalnya ditaksir. */
    public const LABEL_TAKSIRAN = 'Taksiran';

    /** transaction_type baris financial_reports untuk selisih opname. */
    public const FINANCIAL_TYPE_OPNAME = 'stock_opname';

    /**
     * Urutan kejadian pada cap waktu yang sama. Angkanya bukan selera:
     * kiriman Request Stock paling depan karena barang harus sampai di
     * produksi dulu sebelum bisa dijual, retur mendahului penjualan supaya
     * stok yang balik bisa langsung dipakai, dan opname paling belakang
     * karena hitung fisik menilai kondisi SETELAH seluruh transaksi hari itu.
     */
    private const ORDER_TRANSFER = 0;

    private const ORDER_RETURN = 1;

    private const ORDER_SALE = 2;

    private const ORDER_OPNAME = 3;

    /** Batas putaran perluasan scope sebelum menyerah dan rebuild penuh. */
    private const SCOPE_EXPANSION_ROUNDS = 5;

    private const EPSILON = 0.00001;

    /** Penanda bahwa ada rebuild penuh yang ditolak dari web dan menunggu cron. */
    private const CACHE_REBUILD_TERTUNDA = 'fifo:rebuild-penuh-tertunda';

    /**
     * Scope terluas yang sempat dicapai expandScope() sebelum menyerah.
     * Dipakai sebagai pengganti rebuild penuh ketika dipanggil dari web.
     *
     * @var array<int>
     */
    private array $scopeTerluas = [];

    /**
     * Antrian batch per produk selama replay berlangsung.
     *
     * @var array<int, array<int, array{id:int, qty:float, cost:float, date:string}>>
     */
    private array $queues = [];

    /** Penunjuk batch terdepan yang belum habis, per produk. */
    private array $cursors = [];

    /**
     * Antrian batch PASIF (barang masih di gudang) per produk. Hanya dimakan
     * oleh Request Stock dan selisih kurang opname gudang, tidak oleh
     * penjualan.
     *
     * @var array<int, array<int, array{id:int, qty:float, cost:float, date:string}>>
     */
    private array $warehouseQueues = [];

    private array $warehouseCursors = [];

    /**
     * Kiriman Request Stock yang belum diputar, urut tanggal. Diselipkan ke
     * garis waktu di replayTimeline().
     *
     * @var array<int, array{date:string, product:int, qty:float, reference:string}>
     */
    private array $pendingTransfers = [];

    private int $transferCursor = 0;

    /** Sejak kapan stock in gudang melahirkan batch pasif; null = fitur mati. */
    private ?Carbon $passiveFrom = null;

    /**
     * Batas batch yang sudah "datang" pada titik waktu replay saat ini, per
     * produk. Penjualan tanggal 1 tidak boleh memakan batch tanggal 5.
     */
    private array $available = [];

    /** Harga batch terakhir yang sudah datang, per produk. */
    private array $lastAvailableCost = [];

    /** Harga batch paling awal per produk, untuk penjualan sebelum ada pembelian. */
    private array $firstLayerCost = [];

    /** Cadangan terakhir untuk produk yang tidak punya batch sama sekali. */
    private array $fallbackProductCost = [];

    /** Sisa kuantitas tiap layer setelah replay, untuk disimpan balik. */
    private array $layerRemaining = [];

    /** Komponen bundle: [bundle_id => [[product_id, qty_per_unit], ...]]. */
    private array $bundleComponents = [];

    /**
     * Batch yang dimakan tiap baris penjualan, dipakai saat retur membalikkan
     * stok ke batch yang sama.
     *
     * @var array<int, array<int, array{product:int, layer:int|null, index:int|null, qty:float, cost:float}>>
     */
    private array $saleAllocations = [];

    /**
     * Bagian penjualan yang belum tertutup batch mana pun, per produk, urut
     * waktu. Batch aktif yang datang belakangan (Request Stock, purchase ke
     * produksi) menutupnya lebih dulu sebelum melayani penjualan berikutnya.
     *
     * @var array<int, array<int, array{event:object, order_item:int, qty:float, cost:float, allocation:int}>>
     */
    private array $deficits = [];

    /** Baris penjualan yang pernah punya kekurangan: [order_item_id => true]. */
    private array $deficitItems = [];

    /** Koreksi total HPP per baris penjualan dari kekurangan yang tertutup. */
    private array $deficitAdjustments = [];

    /** Baris penjualan yang kekurangannya tidak tertutup sampai akhir. */
    private array $stillEstimated = [];

    /** Kuantitas dasar tiap baris penjualan, untuk menghitung porsi retur. */
    private array $saleQtyBase = [];

    /** Akumulasi retur per baris penjualan: [order_item_id => [qty, cost]]. */
    private array $returnAdjustments = [];

    /**
     * Retur yang muncul di garis waktu SEBELUM penjualannya sendiri, per
     * baris penjualan. Terjadi kalau tanggal retur sama persis dengan tanggal
     * order (retur diurut lebih dulu pada cap waktu yang sama) atau lebih
     * awal (misalnya tanggal order diedit mundur). Dulu retur seperti ini
     * dilewati diam-diam: COGS returnya 0 dan barangnya tidak kembali ke
     * batch. Sekarang ditahan, lalu diproses tepat setelah penjualannya.
     *
     * @var array<int, array<int, object>>
     */
    private array $deferredReturns = [];

    private array $consumptionBuffer = [];

    private array $orderCostBuffer = [];

    /** Rincian batch yang dipakai tiap baris Stock Opname. */
    private array $opnameCostBuffer = [];

    /**
     * Hasil hitungan FIFO per baris opname Loss, untuk ditulis balik ke
     * stock_opnames.
     *
     * @var array<int, array{qty:float, value:float, unit_cost:float, source:string, estimated:bool}>
     */
    private array $opnameTotals = [];

    /**
     * Tanggal mulai pembukuan FIFO, atau null kalau seluruh riwayat dipakai.
     * Dibaca sekali per rebuild.
     */
    private ?Carbon $startDate = null;

    /** Produk yang punya stok awal tapi opening rate-nya belum diisi. */
    private array $openingWithoutRate = [];

    private array $stats = [
        'layers' => 0,
        'order_items' => 0,
        'consumptions' => 0,
        'estimated_items' => 0,
        'returns' => 0,
        'opnames' => 0,
        'transfers' => 0,
    ];

    /**
     * Bangun ulang cost layer dan alokasi FIFO dari nol.
     *
     * Rebuild dipilih ketimbang update inkremental karena satu purchase yang
     * diedit atau dibackdate mengubah alokasi seluruh penjualan sesudahnya.
     * Menghitung ulang jauh lebih mudah dipercaya daripada menambal alokasi
     * lama.
     *
     * @param  array<int>|null  $productIds  batasi ke produk tertentu; null = semua
     * @param  bool|null  $izinkanRebuildPenuh  null = otomatis (hanya CLI yang boleh)
     * @return array<string, int> ringkasan jumlah baris yang dihasilkan
     */
    public function rebuild(?array $productIds = null, ?bool $izinkanRebuildPenuh = null): array
    {
        $this->startDate = CostSetting::startDate();
        $this->passiveFrom = CostSetting::passiveWarehouseFrom();

        $scope =$productIds === null ? null : $this->expandScope($productIds);

        // Rebuild penuh menghapus SELURUH ledger FIFO satu perusahaan lalu
        // menyusunnya lagi dari nol. Di CLI itu wajar: cost:rebuild-fifo
        // dijadwalkan tiap malam jam 01:00 justru untuk itu. Di dalam request
        // web itu bencana -- satu user menekan Simpan, dan seluruh perusahaan
        // ikut menunggu.
        //
        // Ini penyakit yang persis sama dengan rebuild katalog e-commerce dulu:
        // kerja berat yang tempatnya di cron, diam-diam jatuh ke request web.
        // Waktunya tidak kelihatan sebagai query lambat karena tersebar di
        // ratusan query kecil, tapi beban servernya nyata dan semua modul ikut
        // melambat.
        //
        // Jadi dari web kita tolak: pakai scope terluas yang sempat dicapai
        // expandScope(), dan rebuild penuhnya dititipkan ke cron malam.
        if ($scope === null && ! $this->bolehRebuildPenuh($izinkanRebuildPenuh)) {
            $this->titipkanRebuildPenuhKeCron($productIds);

            $scope = $this->scopeTerluas;

            // Tidak ada satupun produk yang bisa dihitung sekarang. Menghapus
            // seluruh ledger jelas bukan jawabannya; biarkan data lama berdiri
            // sampai cron malam membangunnya ulang.
            if ($scope === []) {
                return $this->stats;
            }
        }

        DB::transaction(function () use ($scope) {
            $this->clear($scope);
            $this->buildLayers($scope);
            $this->loadQueues($scope);
            $this->replayTimeline($scope);
            $this->applyDeficitAdjustments();
            $this->persistLayerRemaining();
            $this->applyReturnAdjustments();
            $this->persistOpnameCosts($scope);
            $this->syncProductCosts($scope);
            $this->syncFinancialReports($scope);
            $this->syncOpnameFinancialReports($scope);
        });

        return $this->stats;
    }

    /**
     * Hitung ulang modal untuk produk-produk yang dipakai satu order.
     * Dipanggil setelah order disimpan atau diubah.
     */
    public function rebuildForOrder(int $orderId): array
    {
        // Produk yang SEKARANG ada di order, ditambah produk yang dulu sempat
        // dimakan order ini menurut ledger. Yang kedua penting saat sebuah
        // item dihapus lewat edit, atau seluruh order dihapus: barisnya sudah
        // tidak ada di order_items, tapi batch yang dulu dia makan harus
        // dikembalikan. Tanpa itu sisa batch dan avg cost produk tersebut
        // tertinggal salah sampai cron malam.
        $productIds = array_values(array_unique(array_merge(
            $this->productIdsOfOrders([$orderId]),
            $this->productIdsConsumedByOrder($orderId)
        )));

        // Dulu order tanpa produk yang bisa dikenali ikut mengirim null, dan
        // null berarti rebuild penuh -- satu order aneh cukup untuk menghapus
        // dan menyusun ulang ledger seluruh perusahaan di tengah request.
        // Tidak ada produk berarti tidak ada yang perlu dihitung.
        if ($productIds === []) {
            return $this->stats;
        }

        return $this->rebuild($productIds);
    }

    /**
     * Hitung ulang FIFO setelah order (atau returnya) dihapus/dipulihkan.
     *
     * Dipanggil SESUDAH commit: penghapusannya sendiri tidak boleh batal
     * hanya karena perhitungan ulang gagal. Kalau gagal, dicatat, dan cron
     * cost:rebuild-fifo malam yang membereskan.
     */
    public static function recostOrderSafely(?int $orderId): void
    {
        if (! $orderId) {
            return;
        }

        try {
            app(self::class)->rebuildForOrder($orderId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Sama seperti recostOrderSafely(), untuk daftar produk.
     *
     * @param  array<int>  $productIds
     */
    public static function recostProductsSafely(array $productIds): void
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if ($productIds === []) {
            return;
        }

        try {
            app(self::class)->rebuild($productIds);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Produk yang tercatat dimakan sebuah order di ledger FIFO terakhir.
     *
     * @return array<int>
     */
    private function productIdsConsumedByOrder(int $orderId): array
    {
        return DB::table('cost_consumptions')
            ->where('order_id', $orderId)
            ->distinct()
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Rebuild penuh hanya boleh dari CLI, kecuali pemanggilnya menyatakan
     * secara eksplisit bahwa ia memang menginginkannya (tombol admin
     * "Hitung Ulang HPP", yang memang tugasnya itu).
     */
    private function bolehRebuildPenuh(?bool $izinEksplisit): bool
    {
        if ($izinEksplisit !== null) {
            return $izinEksplisit;
        }

        return app()->runningInConsole();
    }

    /**
     * Catat bahwa ada rebuild penuh yang tertunda, supaya cron malam
     * mengerjakannya dan supaya kejadiannya terlihat -- bukan hilang diam-diam.
     */
    private function titipkanRebuildPenuhKeCron(?array $productIds): void
    {
        Cache::forever(self::CACHE_REBUILD_TERTUNDA, now()->toIso8601String());

        Log::channel('performance')->warning('performance.fifo_rebuild_ditunda', [
            'alasan' => $productIds === null
                ? 'pemanggil meminta rebuild penuh'
                : 'scope melebar melewati '.self::SCOPE_EXPANSION_ROUNDS.' putaran',
            'produk_diminta' => $productIds === null ? null : count($productIds),
            'scope_terluas' => count($this->scopeTerluas),
        ]);
    }

    /** Apakah ada rebuild penuh yang masih tertunda dari sisi web. */
    public function rebuildPenuhTertunda(): ?string
    {
        return Cache::get(self::CACHE_REBUILD_TERTUNDA);
    }

    /** Dipanggil cron setelah rebuild penuh benar-benar selesai. */
    public function tandaiRebuildPenuhSelesai(): void
    {
        Cache::forget(self::CACHE_REBUILD_TERTUNDA);
    }

    /**
     * Total modal FIFO satu order, dari hasil alokasi terakhir.
     *
     * Retur TIDAK dikurangkan di sini: retur punya baris financial_report
     * sendiri yang membalikkan biayanya. Kalau dikurangkan di dua tempat,
     * COGS-nya terhitung dua kali.
     */
    public function costOfOrder(int $orderId): float
    {
        // Join ke order_items supaya baris modal milik item yang sudah dihapus
        // (lewat edit order) tidak ikut terjumlah.
        return (float) DB::table('order_item_costs as oic')
            ->join('order_items as oi', 'oi.id', '=', 'oic.order_item_id')
            ->whereNull('oi.deleted_at')
            ->where('oic.order_id', $orderId)
            ->sum('oic.total_cost');
    }

    /**
     * Total modal barang yang diretur, dihitung dari batch yang benar-benar
     * dimakan penjualan aslinya — bukan dari avg_cost saat retur dibuat.
     *
     * Barang rusak ikut dihitung: biayanya tetap harus dibalikkan, yang tidak
     * kembali hanyalah stoknya.
     */
    public function costOfSaleReturn(int $saleReturnId): float
    {
        $total = DB::table('cost_consumptions')
            ->join('sale_return_items', 'sale_return_items.id', '=', 'cost_consumptions.sale_return_item_id')
            ->where('sale_return_items.sale_return_id', $saleReturnId)
            ->whereNull('sale_return_items.deleted_at')
            ->sum('cost_consumptions.subtotal');

        // Baris retur disimpan negatif; yang dipakai pemanggil nilai positif.
        return abs((float) $total);
    }

    // =====================================================================
    // Scope
    // =====================================================================

    /**
     * Perluas daftar produk sampai tertutup.
     *
     * Kalau produk A ikut dalam bundle A+B, maka baris penjualan bundle itu
     * juga harus dihitung ulang, dan itu menuntut batch B ikut dibangun. Kalau
     * B sendiri masih menarik produk lain, putaran diulang. Bila setelah
     * beberapa putaran masih melebar, lebih murah dan lebih aman rebuild penuh.
     *
     * @param  array<int>  $productIds
     * @return array<int>|null null berarti "lakukan rebuild penuh"
     */
    private function expandScope(array $productIds): ?array
    {
        $scope = array_values(array_unique(array_map('intval', $productIds)));
        $this->scopeTerluas = $scope;

        if ($scope === []) {
            return null;
        }

        for ($round = 0; $round < self::SCOPE_EXPANSION_ROUNDS; $round++) {
            $orderIds = DB::table('order_items')
                ->whereNull('deleted_at')
                ->where(function ($query) use ($scope) {
                    $query->whereIn('product_id', $scope)
                        ->orWhereIn('product_bundle_id', $this->bundlesContaining($scope));
                })
                ->distinct()
                ->pluck('order_id')
                ->all();

            $expanded = array_values(array_unique(array_merge($scope, $this->productIdsOfOrders($orderIds))));

            if (count($expanded) === count($scope)) {
                return $scope;
            }

            $scope = $expanded;
            $this->scopeTerluas = $scope;
        }

        // Masih melebar: rebuild penuh saja, hasilnya pasti konsisten.
        // Catatan: pemanggil dari web akan menolak null ini dan memakai
        // scopeTerluas, lalu menitipkan rebuild penuhnya ke cron malam.
        return null;
    }

    /**
     * @param  array<int>  $productIds
     * @return array<int>
     */
    private function bundlesContaining(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('product_bundle_items')
            ->whereNull('deleted_at')
            ->whereIn('product_id', $productIds)
            ->distinct()
            ->pluck('bundle_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Semua produk yang dipakai order tertentu, termasuk isi bundle-nya.
     *
     * @param  array<int>  $orderIds
     * @return array<int>
     */
    private function productIdsOfOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $items = DB::table('order_items')
            ->whereNull('deleted_at')
            ->whereIn('order_id', $orderIds)
            ->select('product_id', 'product_bundle_id')
            ->get();

        $products = [];
        $bundles = [];

        foreach ($items as $item) {
            if ($item->product_id) {
                $products[] = (int) $item->product_id;
            }

            if ($item->product_bundle_id) {
                $bundles[] = (int) $item->product_bundle_id;
            }
        }

        if ($bundles !== []) {
            $components = DB::table('product_bundle_items')
                ->whereNull('deleted_at')
                ->whereIn('bundle_id', array_unique($bundles))
                ->pluck('product_id');

            foreach ($components as $productId) {
                $products[] = (int) $productId;
            }
        }

        return array_values(array_unique($products));
    }

    /**
     * Baris penjualan yang perlu dihitung ulang untuk scope tertentu.
     *
     * @param  array<int>  $scope
     * @return array<int>
     */
    private function orderItemIdsInScope(array $scope): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('order_items.deleted_at')
            ->whereNull('orders.deleted_at')
            ->where('orders.status', self::SALE_ORDER_STATUS)
            ->where(function ($query) use ($scope) {
                $query->whereIn('order_items.product_id', $scope)
                    ->orWhereIn('order_items.product_bundle_id', $this->bundlesContaining($scope));
            })
            ->pluck('order_items.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function clear(?array $scope): void
    {
        if ($scope === null) {
            DB::table('cost_consumptions')->delete();
            DB::table('order_item_costs')->delete();
            DB::table('stock_opname_cost_layers')->delete();
            DB::table('cost_layers')->delete();

            return;
        }

        DB::table('cost_consumptions')->whereIn('product_id', $scope)->delete();
        DB::table('stock_opname_cost_layers')->whereIn('product_id', $scope)->delete();
        DB::table('cost_layers')->whereIn('product_id', $scope)->delete();

        foreach (array_chunk($this->orderItemIdsInScope($scope), 1000) as $chunk) {
            DB::table('order_item_costs')->whereIn('order_item_id', $chunk)->delete();
        }

        $this->clearOrphanOrderItemCosts();
    }

    /**
     * Buang baris modal yang item atau order-nya sudah tidak dihitung lagi.
     *
     * orderItemIdsInScope() hanya mengenal item yang masih hidup, jadi baris
     * modal milik item yang dihapus lewat edit order, order yang dihapus, atau
     * order yang keluar dari status Sale List tidak pernah ikut terhapus oleh
     * rebuild bertarget. Baris yatim itu ikut terjumlah ke COGS order-nya.
     */
    private function clearOrphanOrderItemCosts(): void
    {
        $orphanIds = DB::table('order_item_costs as oic')
            ->leftJoin('order_items as oi', 'oi.id', '=', 'oic.order_item_id')
            ->leftJoin('orders as o', 'o.id', '=', 'oi.order_id')
            ->where(function ($query) {
                $query->whereNull('oi.id')
                    ->orWhereNotNull('oi.deleted_at')
                    ->orWhereNull('o.id')
                    ->orWhereNotNull('o.deleted_at')
                    ->orWhere('o.status', '<>', self::SALE_ORDER_STATUS);
            })
            ->pluck('oic.id')
            ->all();

        foreach (array_chunk($orphanIds, 1000) as $chunk) {
            DB::table('order_item_costs')->whereIn('id', $chunk)->delete();
        }
    }

    // =====================================================================
    // Tahap 1: menyusun batch stok masuk
    // =====================================================================

    private function buildLayers(?array $scope): void
    {
        $rows = [];
        $now = now();

        // --- Opening stock: batch paling awal, harganya opening_rate. ---
        //
        // Tanggalnya mengikuti tanggal mulai pembukuan kalau disetel, supaya
        // stok awal duduk tepat di titik potongnya. Tanpa setelan itu dia
        // memakai tanggal semu paling lampau agar selalu di depan antrian.
        $openingDate = $this->startDate?->toDateTimeString() ?? self::OPENING_DATE;

        foreach ($this->openingStocks($scope) as $productId => $opening) {
            $rows[] = [
                'product_id' => $productId,
                'source_type' => CostLayer::SOURCE_OPENING,
                'source_id' => null,
                // Stok awal dianggap sudah aktif, di mana pun barangnya.
                'location' => CostLayer::LOCATION_PRODUCTION,
                'reference' => 'Opening Stock',
                'layer_date' => $openingDate,
                'qty_in' => $opening['qty'],
                'qty_remaining' => $opening['qty'],
                'unit_cost' => $opening['rate'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // --- Pembelian: satu kejadian STOCK IN = satu batch. ---
        //
        // Yang membentuk batch adalah barang yang benar-benar diterima, bukan
        // yang baru dipesan atau baru diketik di Purchase List. Konsekuensinya
        // dua: purchase yang belum stock in tidak ikut menilai penjualan, dan
        // penerimaan bertahap (datang dua kali) jadi dua batch dengan tanggal
        // masing-masing. Harganya tetap dari purchase item asalnya.
        DB::table('inventory_stock_in_histories_2 as h')
            ->join('inventory_stock_ins_2 as si', 'si.id', '=', 'h.inventory_stock_in_id')
            ->join('inventory_items_2 as ii', 'ii.id', '=', 'h.inventory_item_id')
            ->join('purchase_items as pi', 'pi.id', '=', 'ii.purchase_item_id')
            ->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
            ->whereNull('h.deleted_at')
            ->whereNull('si.deleted_at')
            ->whereNull('ii.deleted_at')
            ->whereNull('pi.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('pi.status', self::PURCHASE_ITEM_STATUS)
            ->where('h.stock_in', '>', 0)
            ->when($scope !== null, fn ($query) => $query->whereIn('ii.product_id', $scope))
            // Stock in sebelum tanggal mulai pembukuan tidak dibuatkan batch:
            // barangnya sudah terwakili oleh Opening Stock. Kalau tetap ikut,
            // stoknya terhitung dua kali.
            ->when($this->startDate !== null, fn ($query) => $query->whereDate('si.change_date', '>=', $this->startDate))
            ->orderBy('si.change_date')
            ->orderBy('h.id')
            ->select([
                'h.id AS history_id',
                'h.stock_in AS stock_in',
                'h.freight AS stock_in_freight',
                'si.change_date AS change_date',
                'ii.product_id AS product_id',
                'ii.purchase_item_id AS purchase_item_id',
                'pi.unit_conversion_value AS unit_conversion_value',
                'pi.final_price AS final_price',
                'p.purchase_number AS purchase_number',
                'p.purchase_date AS purchase_date',
                'p.stock_destination AS stock_destination',
            ])
            ->chunk(1000, function ($histories) use (&$rows, $now) {
                foreach ($histories as $history) {
                    $qty = (float) $history->stock_in;

                    if ($qty <= 0) {
                        continue;
                    }

                    $date = $history->change_date
                        ? Carbon::parse($history->change_date)->startOfDay()->toDateTimeString()
                        : ($history->purchase_date ?: self::OPENING_DATE);

                    $rows[] = [
                        'product_id' => (int) $history->product_id,
                        'source_type' => CostLayer::SOURCE_PURCHASE,
                        'source_id' => (int) $history->purchase_item_id,
                        'location' => $this->locationOfStockIn($date, $history->stock_destination),
                        'reference' => $history->purchase_number,
                        'layer_date' => $date,
                        'qty_in' => $qty,
                        'qty_remaining' => $qty,
                        // final_price sudah memuat freight untuk data lama, waktu
                        // ongkos angkut masih diketik di Purchase List. Sejak
                        // freight pindah ke Stock In, purchase item barunya
                        // ber-freight 0 dan angkanya datang dari baris stock in
                        // ini â jadi keduanya cukup dijumlah, tidak dobel.
                        'unit_cost' => $this->baseUnitCost(
                            (float) $history->final_price + (float) $history->stock_in_freight,
                            $history->unit_conversion_value
                        ),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            });

        // --- Stok yang KETEMU LEBIH saat hitung fisik. ---
        //
        // Barang ketemu butuh harga, karena batch tanpa harga akan menilai
        // penjualan berikutnya dengan modal nol. Harganya sudah dibekukan di
        // stock_opnames.unit_cost waktu barisnya disimpan (default avg cost),
        // jadi di sini tinggal dipakai — tidak dihitung ulang, supaya angka
        // laporan lama tidak bergeser setiap ada pembelian baru.
        //
        // Tanggalnya akhir hari opname: hitung fisik menilai kondisi setelah
        // seluruh transaksi hari itu, jadi batch ini duduk di ekor antrian.
        $this->appendOpnameGainLayers($rows, $scope, $now);

        // --- Retur pembelian mengurangi batch purchase item yang sama. ---
        $rows = $this->applyPurchaseReturns($rows);

        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            DB::table('cost_layers')->insert($chunk);
        }

        $this->stats['layers'] = count($rows);
    }

    /**
     * Tambahkan batch dari baris Stock Opname berstatus Gain.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int>|null  $scope
     */
    private function appendOpnameGainLayers(array &$rows, ?array $scope, $now): void
    {
        if (! Schema::hasTable('stock_opnames')) {
            return;
        }

        DB::table('stock_opnames')
            ->where('status', 'Gain')
            ->where('quantity', '>', 0)
            ->where('unit_cost', '>', 0)
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            // Opname sebelum tanggal mulai pembukuan dilewati: sisanya sudah
            // terwakili oleh Opening Stock, sama seperti stock in lama.
            ->when($this->startDate !== null, fn ($query) => $query->whereDate('date', '>=', $this->startDate))
            ->select('id', 'product_id', 'date', 'quantity', 'unit_cost')
            ->orderBy('date')
            ->orderBy('id')
            ->chunk(1000, function ($opnames) use (&$rows, $now) {
                foreach ($opnames as $opname) {
                    $rows[] = [
                        'product_id' => (int) $opname->product_id,
                        'source_type' => CostLayer::SOURCE_OPNAME,
                        'source_id' => (int) $opname->id,
                        // Stock Opname ini opname gudang, jadi barang yang
                        // ketemu ikut pasif sampai dikirim ke produksi.
                        'location' => $this->locationOfStockIn((string) $opname->date, null),
                        'reference' => 'Stock Opname #'.$opname->id,
                        'layer_date' => Carbon::parse($opname->date)->endOfDay()->toDateTimeString(),
                        'qty_in' => (float) $opname->quantity,
                        'qty_remaining' => (float) $opname->quantity,
                        'unit_cost' => (float) $opname->unit_cost,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            });
    }

    /**
     * Gudang atau produksi untuk batch yang lahir pada $date.
     *
     * Barang yang masuk ke gudang jadi batch pasif. Pengecualiannya dua:
     * purchase yang stock destination-nya langsung ke produksi, dan stock in
     * sebelum titik potong passiveFrom — stok lama itu dianggap aktif karena
     * riwayat kirimannya ke produksi belum tentu tercatat lengkap.
     */
    private function locationOfStockIn(string $date, ?string $destination): string
    {
        if ($this->passiveFrom === null
            || $destination === CostLayer::LOCATION_PRODUCTION
            || Carbon::parse($date)->lt($this->passiveFrom)) {
            return CostLayer::LOCATION_PRODUCTION;
        }

        return CostLayer::LOCATION_WAREHOUSE;
    }

    /**
     * Kurangi batch dengan retur pembelian, dari batch tertua dulu.
     *
     * Satu purchase item bisa punya beberapa batch kalau barangnya datang
     * bertahap, jadi retur dibagi ke batch-batchnya, bukan ke satu baris.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function applyPurchaseReturns(array $rows): array
    {
        $returned = $this->returnedQtyByPurchaseItem();

        if ($returned === []) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            $purchaseItemId = $row['source_id'];

            if ($row['source_type'] !== CostLayer::SOURCE_PURCHASE || empty($returned[$purchaseItemId])) {
                continue;
            }

            $take = min($returned[$purchaseItemId], $rows[$index]['qty_in']);

            $rows[$index]['qty_in'] -= $take;
            $rows[$index]['qty_remaining'] -= $take;
            $returned[$purchaseItemId] -= $take;
        }

        return array_values(array_filter($rows, fn ($row) => $row['qty_in'] > 0));
    }

    /**
     * Stok awal per produk: kuantitas gudang DITAMBAH kuantitas produksi.
     *
     * Kalau tanggal mulai pembukuan disetel, kuantitas produksinya adalah stok
     * yang BENAR-BENAR ada di produksi pada tanggal itu, diambil dari snapshot
     * harian (closing hari sebelumnya). Dulu dipakai production_stocks.
     * opening_stock, yaitu angka saat sistem pertama dipakai (2025): jumlahnya
     * sudah basi dan harganya 0, sehingga seluruh stok yang ada di tanggal
     * mulai pembukuan dibuang. Begitu batch pembelian sesudahnya habis,
     * penjualan jatuh ke Pending padahal barangnya masih di rak.
     *
     * Kuantitas gudang tetap dari inventory_stocks.opening_stock: gudang tidak
     * punya snapshot harian.
     *
     * Harganya opening_rate kalau diisi, kalau tidak lihat
     * openingRatesFromPurchases().
     *
     * @param  array<int>|null  $scope
     * @return array<int, array{qty: float, rate: float}>
     */
    private function openingStocks(?array $scope): array
    {
        $opening = [];

        // Harga stok awal per produk = rata-rata TERTIMBANG qty dari baris
        // gudang yang rate-nya sudah diisi. Dulu AVG() biasa per baris gudang:
        // gudang A 1.000 @300 dan gudang B 10 @0 (rate belum diisi) menjadi
        // 150, padahal hampir seluruh barangnya bernilai 300. Baris yang rate-nya
        // kosong ikut dinilai dengan rate rata-rata itu, bukan dianggap gratis.
        // Kalau tidak ada qty yang ber-rate, jatuh ke rata-rata rate yang terisi.
        DB::table('inventory_stocks')
            ->select([
                'product_id',
                DB::raw('SUM(opening_stock) AS qty'),
                DB::raw('SUM(CASE WHEN opening_rate > 0 AND opening_stock > 0 THEN opening_stock * opening_rate ELSE 0 END) AS rated_value'),
                DB::raw('SUM(CASE WHEN opening_rate > 0 AND opening_stock > 0 THEN opening_stock ELSE 0 END) AS rated_qty'),
                DB::raw('AVG(CASE WHEN opening_rate > 0 THEN opening_rate END) AS rate_avg'),
            ])
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            ->groupBy('product_id')
            ->orderBy('product_id')
            ->get()
            ->each(function ($row) use (&$opening) {
                $ratedQty = (float) $row->rated_qty;

                $rate = $ratedQty > 0
                    ? round((float) $row->rated_value / $ratedQty, 5)
                    : (float) ($row->rate_avg ?? 0);

                $opening[(int) $row->product_id] = [
                    'qty' => (float) $row->qty,
                    'rate' => $rate,
                ];
            });

        foreach ($this->openingProductionQty($scope) as $productId => $qty) {
            $opening[$productId] ??= ['qty' => 0.0, 'rate' => 0.0];
            $opening[$productId]['qty'] += $qty;
        }

        // Harga: opening_rate kalau diisi, kalau tidak dari harga beli.
        $tanpaRate = array_keys(array_filter($opening, fn ($item) => $item['qty'] > 0 && $item['rate'] <= 0));

        foreach ($this->openingRatesFromPurchases($tanpaRate) as $productId => $rate) {
            $opening[$productId]['rate'] = $rate;
        }

        // Stok awal yang TETAP tidak punya harga tidak dibuatkan batch.
        //
        // Harga 0 itu data yang belum ada, bukan barang gratis. Kalau tetap
        // dijadikan batch, dia duduk paling depan di antrian FIFO dan menelan
        // penjualan-penjualan awal dengan modal nol — dan celakanya tidak
        // ditandai taksiran, karena secara teknis batch-nya "ada". Dilewati
        // saja: penjualannya jatuh ke Pending/Taksiran dan ketahuan sebagai
        // baris yang perlu dibereskan.
        $this->openingWithoutRate = [];

        foreach ($opening as $productId => $item) {
            if ($item['qty'] > 0 && $item['rate'] <= 0) {
                $this->openingWithoutRate[] = $productId;
            }
        }

        return array_filter($opening, fn ($item) => $item['qty'] > 0 && $item['rate'] > 0);
    }

    /**
     * Kuantitas stok produksi saat pembukuan FIFO dimulai, per produk.
     *
     * Dengan tanggal mulai: closing snapshot terakhir sebelum tanggal itu,
     * yaitu stok di awal hari pertama pembukuan. Produk yang tidak punya
     * snapshot sebelum tanggal itu jatuh ke production_stocks.opening_stock.
     * Tanpa tanggal mulai: production_stocks.opening_stock seperti dulu.
     *
     * @param  array<int>|null  $scope
     * @return array<int, float>
     */
    private function openingProductionQty(?array $scope): array
    {
        $qty = [];

        DB::table('production_stocks')
            ->select('product_id', DB::raw('SUM(opening_stock) AS qty'))
            ->where('opening_stock', '>', 0)
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            ->groupBy('product_id')
            ->get()
            ->each(function ($row) use (&$qty) {
                $qty[(int) $row->product_id] = (float) $row->qty;
            });

        if ($this->startDate === null || ! Schema::hasTable('production_stock_snapshots')) {
            return $qty;
        }

        foreach (ProductionStockSnapshot::previousClosingStocks($this->startDate) as $productId => $closing) {
            $productId = (int) $productId;

            if ($scope !== null && ! in_array($productId, $scope, true)) {
                continue;
            }

            // Snapshot ada = itulah stok sebenarnya, berapa pun angkanya
            // (termasuk 0 atau minus, yang berarti tidak ada stok untuk dinilai).
            $qty[$productId] = max(0.0, (float) $closing);
        }

        return $qty;
    }

    /**
     * Harga stok awal untuk produk yang opening_rate-nya belum diisi.
     *
     * Urutannya: harga pembelian PERTAMA sejak tanggal mulai pembukuan, lalu
     * pembelian terakhir SEBELUM tanggal itu kalau sesudahnya tidak ada.
     * Sengaja bukan kebalikannya: pembelian sebelum tanggal mulai masih
     * bercampur data uji coba (mis. 200 per Dus isi 500 = 0,4 per pcs),
     * sedangkan sejak tanggal mulai harganya sudah bersih dan dekat dengan
     * harga barang di rak hari itu. Dua-duanya diambil dari purchase item
     * berstatus Purchase Account dengan harga > 0, jadi angkanya tetap dan
     * tidak bergeser setiap rebuild.
     *
     * Produk yang tidak pernah dibeli tidak dapat harga di sini; stoknya tetap
     * tidak dibuatkan batch.
     *
     * @param  array<int>  $productIds
     * @return array<int, float>
     */
    private function openingRatesFromPurchases(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $start = $this->startDate?->toDateString();
        $before = [];
        $after = [];

        foreach (array_chunk($productIds, 1000) as $chunk) {
            DB::table('purchase_items as pi')
                ->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
                ->whereNull('pi.deleted_at')
                ->whereNull('p.deleted_at')
                ->where('pi.status', self::PURCHASE_ITEM_STATUS)
                ->where('pi.final_price', '>', 0)
                ->whereIn('pi.product_id', $chunk)
                ->orderBy('p.purchase_date')
                ->orderBy('pi.id')
                ->select('pi.product_id', 'pi.final_price', 'pi.unit_conversion_value', 'p.purchase_date')
                ->get()
                ->each(function ($row) use (&$before, &$after, $start) {
                    $productId = (int) $row->product_id;
                    $cost = $this->baseUnitCost($row->final_price, $row->unit_conversion_value);

                    if ($start === null || (string) $row->purchase_date < $start) {
                        // Urut naik, jadi yang terakhir tertulis = paling baru.
                        $before[$productId] = $cost;
                    } else {
                        $after[$productId] ??= $cost;
                    }
                });
        }

        return $after + $before;
    }

    /**
     * Kuantitas retur pembelian per purchase item, dalam satuan dasar.
     *
     * purchase_return_items menyimpan qty dalam satuan beli, jadi dikonversi
     * memakai unit_conversion_value milik purchase item asalnya.
     *
     * @return array<int, float>
     */
    private function returnedQtyByPurchaseItem(): array
    {
        if (! Schema::hasTable('purchase_return_items')) {
            return [];
        }

        $rows = DB::table('purchase_return_items')
            ->join('purchase_items', 'purchase_items.id', '=', 'purchase_return_items.purchase_item_id')
            ->whereNull('purchase_return_items.deleted_at')
            ->groupBy('purchase_return_items.purchase_item_id')
            ->select([
                'purchase_return_items.purchase_item_id AS purchase_item_id',
                DB::raw('SUM(purchase_return_items.quantity * GREATEST(purchase_items.unit_conversion_value, 1)) AS qty'),
            ])
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->purchase_item_id] = (float) $row->qty;
        }

        return $result;
    }

    /**
     * Harga per satuan dasar dari harga per satuan beli.
     *
     * Inilah tempat konversi satuan diselesaikan: beli 1 Dus seharga 1.000.000
     * dengan konversi 1.000 menghasilkan modal 1.000 per Pcs.
     */
    private function baseUnitCost($finalPrice, $conversion): float
    {
        $conversion = (float) $conversion;

        if ($conversion <= 0) {
            $conversion = 1.0;
        }

        return round((float) $finalPrice / $conversion, 5);
    }

    // =====================================================================
    // Tahap 2: memuat antrian ke memori
    // =====================================================================

    private function loadQueues(?array $scope): void
    {
        DB::table('cost_layers')
            ->select('id', 'product_id', 'location', 'qty_remaining', 'unit_cost', 'layer_date')
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            ->orderBy('product_id')
            ->orderBy('layer_date')
            ->orderBy('id')
            ->chunk(2000, function ($layers) {
                foreach ($layers as $layer) {
                    $productId = (int) $layer->product_id;

                    $entry = [
                        'id' => (int) $layer->id,
                        'qty' => (float) $layer->qty_remaining,
                        'cost' => (float) $layer->unit_cost,
                        'date' => (string) $layer->layer_date,
                    ];

                    if ($layer->location === CostLayer::LOCATION_WAREHOUSE) {
                        $this->warehouseQueues[$productId][] = $entry;
                    } else {
                        $this->queues[$productId][] = $entry;
                    }

                    $this->firstLayerCost[$productId] ??= (float) $layer->unit_cost;
                }
            });

        foreach (array_keys($this->queues) as $productId) {
            $this->cursors[$productId] = 0;
            $this->available[$productId] = 0;
        }

        foreach (array_keys($this->warehouseQueues) as $productId) {
            $this->warehouseCursors[$productId] = 0;
        }

        // Produk tanpa batch sama sekali (misalnya hasil produksi) tetap butuh
        // taksiran. avg_cost dipakai hanya sebagai cadangan terakhir; nilainya
        // sendiri sudah diisi ulang dari FIFO oleh syncProductCosts().
        DB::table('products')
            ->select('id', 'avg_cost')
            ->where('avg_cost', '>', 0)
            ->when($scope !== null, fn ($query) => $query->whereIn('id', $scope))
            ->orderBy('id')
            ->chunk(2000, function ($products) {
                foreach ($products as $product) {
                    $this->fallbackProductCost[(int) $product->id] = (float) $product->avg_cost;
                }
            });
    }

    // =====================================================================
    // Tahap 3: memutar ulang penjualan dan retur
    // =====================================================================

    private function replayTimeline(?array $scope): void
    {
        $this->loadBundleComponents();
        $this->pendingTransfers = $this->transferEvents($scope);
        $this->transferCursor = 0;

        DB::query()
            ->fromSub($this->timelineQuery($scope), 'e')
            ->orderBy('event_date')
            ->orderBy('sort_order')
            ->orderBy('ref_id')
            ->chunk(500, function ($events) {
                foreach ($events as $event) {
                    // Kiriman Request Stock dihitung di PHP (lihat
                    // transferEvents), jadi diselipkan di sini: semua kiriman
                    // yang tanggalnya tidak lebih lambat dari kejadian ini
                    // diputar dulu.
                    $this->applyTransfersUntil((string) $event->event_date);

                    match ($event->kind) {
                        'sale' => $this->allocateSale($event),
                        'opname' => $this->applyOpnameLoss($event),
                        default => $this->applyReturn($event),
                    };
                }
            });

        // Kiriman sesudah kejadian terakhir tetap memindahkan sisa batch.
        $this->applyTransfersUntil(null);
        $this->settleDeficits();

        $this->flushConsumptions(true);
        $this->flushOrderCosts(true);
        $this->flushOpnameCosts(true);
    }

    /**
     * Penjualan, retur, dan selisih hitung fisik digabung jadi satu garis
     * waktu supaya urutannya benar: stok yang balik dari retur tanggal 5 harus
     * bisa dipakai penjualan tanggal 6, tapi tidak oleh penjualan tanggal 4.
     *
     * Ketiganya bersaing memakan antrian batch yang sama, jadi urutannya
     * menentukan harga modal masing-masing. Lihat ORDER_* untuk urutan pada
     * cap waktu yang sama.
     */
    private function timelineQuery(?array $scope)
    {
        $bundleIds = $scope === null ? [] : $this->bundlesContaining($scope);

        $inScope = function ($query, string $table) use ($scope, $bundleIds) {
            if ($scope === null) {
                return $query;
            }

            return $query->where(function ($q) use ($scope, $bundleIds, $table) {
                $q->whereIn($table.'.product_id', $scope);

                if ($bundleIds !== []) {
                    $q->orWhereIn($table.'.product_bundle_id', $bundleIds);
                }
            });
        };

        $sales = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->whereNull('oi.deleted_at')
            ->whereNull('o.deleted_at')
            ->where('o.status', self::SALE_ORDER_STATUS)
            ->tap(fn ($query) => $inScope($query, 'oi'))
            // Penjualan sebelum tanggal mulai pembukuan tidak dihitung ulang:
            // stok yang dipakainya sudah habis di periode lama, dan Opening
            // Stock mewakili sisa setelah penjualan-penjualan itu.
            ->when($this->startDate !== null, fn ($query) => $query->where('o.order_date', '>=', $this->startDate))
            ->select([
                DB::raw("'sale' AS kind"),
                DB::raw(self::ORDER_SALE.' AS sort_order'),
                'oi.id AS ref_id',
                'o.order_date AS event_date',
                'oi.order_id AS order_id',
                'oi.id AS order_item_id',
                'oi.product_id AS product_id',
                'oi.product_bundle_id AS product_bundle_id',
                'oi.quantity AS quantity',
                'oi.qty_base AS qty_base',
                'oi.unit_conversion_value AS unit_conversion_value',
                'oi.subtotal AS subtotal',
                'oi.total_after_discount AS total_after_discount',
                DB::raw('0 AS canceled_quantity'),
                DB::raw('0 AS recover_quantity'),
                DB::raw('0 AS defect_quantity'),
            ]);

        $timeline = $sales;

        if (Schema::hasTable('sale_return_items')) {
            $timeline = $timeline->unionAll($this->returnEvents($scope, $inScope));
        }

        if (Schema::hasTable('stock_opnames')) {
            $timeline = $timeline->unionAll($this->opnameLossEvents($scope));
        }

        return $timeline;
    }

    /**
     * Retur penjualan sebagai kejadian garis waktu.
     *
     * @param  array<int>|null  $scope
     */
    private function returnEvents(?array $scope, callable $inScope)
    {
        $returns = DB::table('sale_return_items as sri')
            ->join('sale_returns as sr', 'sr.id', '=', 'sri.sale_return_id')
            ->join('order_items as oi', 'oi.id', '=', 'sri.order_item_id')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->whereNull('sri.deleted_at')
            ->whereNull('sr.deleted_at')
            ->whereNull('oi.deleted_at')
            ->whereNull('o.deleted_at')
            ->tap(fn ($query) => $inScope($query, 'oi'))
            // Retur atas penjualan lama ikut dilewati, karena penjualan yang
            // dibalikkannya memang tidak diputar ulang.
            ->when($this->startDate !== null, fn ($query) => $query->where('o.order_date', '>=', $this->startDate))
            ->select([
                DB::raw("'return' AS kind"),
                DB::raw(self::ORDER_RETURN.' AS sort_order'),
                'sri.id AS ref_id',
                'sr.return_date AS event_date',
                'oi.order_id AS order_id',
                'sri.order_item_id AS order_item_id',
                'oi.product_id AS product_id',
                'oi.product_bundle_id AS product_bundle_id',
                'sri.quantity AS quantity',
                'oi.qty_base AS qty_base',
                'oi.unit_conversion_value AS unit_conversion_value',
                DB::raw('0 AS subtotal'),
                DB::raw('0 AS total_after_discount'),
                'sri.canceled_quantity AS canceled_quantity',
                'sri.recover_quantity AS recover_quantity',
                'sri.defect_quantity AS defect_quantity',
            ]);

        return $returns;
    }

    /**
     * Selisih KURANG hasil hitung fisik sebagai kejadian garis waktu.
     *
     * Barang hilang diperlakukan sama seperti barang terjual: memakan antrian
     * batch dari yang paling tua. Harga modalnya karena itu tidak pernah
     * diinput — dia milik batch yang termakan.
     *
     * Tanggalnya dijadikan akhir hari supaya seluruh batch yang masuk hari itu
     * sudah dianggap 'datang' pada saat dihitung. Tanpa itu opname tanggal 5
     * tidak bisa memakan pembelian tanggal 5, dan selisihnya jatuh ke harga
     * taksiran padahal batch-nya jelas ada.
     *
     * @param  array<int>|null  $scope
     */
    private function opnameLossEvents(?array $scope)
    {
        return DB::table('stock_opnames as so')
            ->where('so.status', 'Loss')
            ->where('so.quantity', '>', 0)
            ->when($scope !== null, fn ($query) => $query->whereIn('so.product_id', $scope))
            ->when($this->startDate !== null, fn ($query) => $query->whereDate('so.date', '>=', $this->startDate))
            ->select([
                DB::raw("'opname' AS kind"),
                DB::raw(self::ORDER_OPNAME.' AS sort_order'),
                'so.id AS ref_id',
                DB::raw("DATE_FORMAT(so.date, '%Y-%m-%d 23:59:59') AS event_date"),
                DB::raw('0 AS order_id'),
                DB::raw('0 AS order_item_id'),
                'so.product_id AS product_id',
                DB::raw('NULL AS product_bundle_id'),
                'so.quantity AS quantity',
                'so.quantity AS qty_base',
                DB::raw('1 AS unit_conversion_value'),
                DB::raw('0 AS subtotal'),
                DB::raw('0 AS total_after_discount'),
                DB::raw('0 AS canceled_quantity'),
                DB::raw('0 AS recover_quantity'),
                DB::raw('0 AS defect_quantity'),
            ]);
    }

    /**
     * Kiriman gudang ke produksi lewat Request Stock, sebagai daftar kejadian
     * urut tanggal.
     *
     * Sumbernya stock out gudang untuk inventory milik Material Request.
     * Tidak bisa ditulis sebagai union SQL seperti kejadian lain, karena baris
     * "Edit Stock Out" menyimpan TOTAL baru, bukan selisihnya — jadi tiap
     * baris histori harus dibaca berurutan per item untuk tahu berapa yang
     * benar-benar dikirim hari itu. Koreksi turun memotong kiriman item yang
     * sama dari yang paling baru.
     *
     * Kiriman sebelum titik potong passiveFrom dilewati: batch-nya sudah
     * aktif dari awal, tidak ada yang perlu diaktifkan.
     *
     * @param  array<int>|null  $scope
     * @return array<int, array{date:string, product:int, qty:float, reference:string}>
     */
    private function transferEvents(?array $scope): array
    {
        if ($this->passiveFrom === null) {
            return [];
        }

        $byItem = [];
        $running = [];

        DB::table('inventory_stock_out_histories_2 as h')
            ->join('inventory_stock_outs_2 as so', 'so.id', '=', 'h.inventory_stock_out_id')
            ->join('inventory_items_2 as ii', 'ii.id', '=', 'h.inventory_item_id')
            ->join('inventories_2 as inv', 'inv.id', '=', 'ii.inventory_id')
            ->whereNotNull('inv.material_request_id')
            ->whereNull('h.deleted_at')
            ->whereNull('so.deleted_at')
            ->whereNull('ii.deleted_at')
            ->whereNull('inv.deleted_at')
            ->when($scope !== null, fn ($query) => $query->whereIn('ii.product_id', $scope))
            ->orderBy('h.inventory_item_id')
            ->orderBy('h.id')
            ->select([
                'h.inventory_item_id AS item_id',
                'h.stock_out AS stock_out',
                'so.status AS status',
                'so.change_date AS change_date',
                'so.created_at AS created_at',
                'ii.product_id AS product_id',
                'inv.material_request_number AS reference',
            ])
            ->chunk(2000, function ($rows) use (&$byItem, &$running) {
                foreach ($rows as $row) {
                    $itemId = (int) $row->item_id;
                    $before = $running[$itemId] ?? 0.0;
                    $value = (float) $row->stock_out;

                    $isEdit = strcasecmp((string) $row->status, 'Edit Stock Out') === 0;
                    $delta = $isEdit ? $value - $before : $value;
                    $running[$itemId] = $before + $delta;

                    if ($delta > self::EPSILON) {
                        $date = Carbon::parse($row->change_date ?: $row->created_at)->startOfDay()->toDateTimeString();

                        $byItem[$itemId][] = [
                            'date' => $date,
                            'product' => (int) $row->product_id,
                            'qty' => $delta,
                            'reference' => 'Request Stock '.($row->reference ?: '#'.$itemId),
                        ];

                        continue;
                    }

                    // Koreksi turun: potong kiriman item ini dari yang terbaru.
                    $cut = -$delta;

                    for ($i = count($byItem[$itemId] ?? []) - 1; $i >= 0 && $cut > self::EPSILON; $i--) {
                        $take = min($byItem[$itemId][$i]['qty'], $cut);
                        $byItem[$itemId][$i]['qty'] -= $take;
                        $cut -= $take;
                    }
                }
            });

        $events = [];
        $from = $this->passiveFrom->toDateTimeString();

        foreach ($byItem as $transfers) {
            foreach ($transfers as $transfer) {
                if ($transfer['qty'] > self::EPSILON && $transfer['date'] >= $from) {
                    $events[] = $transfer;
                }
            }
        }

        usort($events, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return $events;
    }

    /** Putar kiriman yang tanggalnya <= $until; null = putar semuanya. */
    private function applyTransfersUntil(?string $until): void
    {
        while (isset($this->pendingTransfers[$this->transferCursor])
            && ($until === null || $this->pendingTransfers[$this->transferCursor]['date'] <= $until)) {
            $this->applyTransfer($this->pendingTransfers[$this->transferCursor++]);
        }
    }

    /**
     * Aktifkan batch gudang tertua sebanyak qty kiriman.
     *
     * Batch gudang tidak dipindah apa adanya: yang terambil dilahirkan ulang
     * sebagai batch produksi baru bertanggal kiriman, dengan harga batch
     * asalnya. Satu kiriman yang melewati dua batch gudang jadi dua batch
     * produksi dengan harga masing-masing. Batch gudang asalnya tetap ada
     * dengan sisa yang berkurang.
     *
     * Kalau batch gudang tidak cukup (barangnya stok lama yang sudah aktif
     * dari awal), sisanya dibiarkan: tidak ada yang perlu diaktifkan.
     *
     * @param  array{date:string, product:int, qty:float, reference:string}  $transfer
     */
    private function applyTransfer(array $transfer): void
    {
        $productId = $transfer['product'];
        $takes = $this->takeFromWarehouse($productId, $transfer['qty'], $transfer['date']);

        if ($takes === []) {
            return;
        }

        if (! isset($this->queues[$productId])) {
            $this->queues[$productId] = [];
            $this->cursors[$productId] = 0;
            $this->available[$productId] = 0;
        }

        // Batch baru diselipkan tepat setelah batch yang sudah tersedia pada
        // tanggal kiriman, jadi urutan antrian tetap urut tanggal. Indeks
        // yang sudah dicatat alokasi penjualan semuanya di depan titik ini,
        // sehingga tidak ada yang bergeser.
        $this->advanceAvailability($productId, $transfer['date']);
        $position = $this->available[$productId];
        $now = now();
        $newLayers = [];

        foreach ($takes as $take) {
            $layerId = DB::table('cost_layers')->insertGetId([
                'product_id' => $productId,
                'source_type' => CostLayer::SOURCE_TRANSFER,
                'source_id' => $take['layer'],
                'location' => CostLayer::LOCATION_PRODUCTION,
                'reference' => mb_substr($transfer['reference'], 0, 100),
                'layer_date' => $transfer['date'],
                'qty_in' => round($take['qty'], 4),
                'qty_remaining' => round($take['qty'], 4),
                'unit_cost' => $take['cost'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->layerRemaining[$layerId] = $take['qty'];

            $newLayers[] = [
                'id' => (int) $layerId,
                'qty' => $take['qty'],
                'cost' => $take['cost'],
                'date' => $transfer['date'],
            ];
        }

        array_splice($this->queues[$productId], $position, 0, $newLayers);
        $this->available[$productId] = $position + count($newLayers);
        $this->lastAvailableCost[$productId] = end($newLayers)['cost'];

        // Kiriman ini lebih dulu menutup penjualan yang tadinya kekurangan.
        $this->coverDeficits($productId);

        $this->stats['transfers']++;
    }

    /**
     * Ambil $qty dari antrian batch gudang, batch tertua dulu. Batch yang
     * baru masuk sesudah $date belum boleh diambil.
     *
     * @return array<int, array{layer:int, qty:float, cost:float}>
     */
    private function takeFromWarehouse(int $productId, float $qty, string $date): array
    {
        if (! isset($this->warehouseQueues[$productId])) {
            return [];
        }

        $queue = &$this->warehouseQueues[$productId];
        $cursor = $this->warehouseCursors[$productId] ?? 0;
        $remaining = $qty;
        $takes = [];

        while ($remaining > self::EPSILON && isset($queue[$cursor]) && $queue[$cursor]['date'] <= $date) {
            if ($queue[$cursor]['qty'] <= self::EPSILON) {
                $cursor++;

                continue;
            }

            $take = min($queue[$cursor]['qty'], $remaining);
            $queue[$cursor]['qty'] -= $take;
            $this->layerRemaining[$queue[$cursor]['id']] = $queue[$cursor]['qty'];

            $takes[] = [
                'layer' => $queue[$cursor]['id'],
                'qty' => $take,
                'cost' => $queue[$cursor]['cost'],
            ];

            $remaining -= $take;
        }

        $this->warehouseCursors[$productId] = $cursor;
        unset($queue);

        return $takes;
    }

    private function loadBundleComponents(): void
    {
        DB::table('product_bundle_items')
            ->whereNull('deleted_at')
            ->select('bundle_id', 'product_id', 'quantity')
            ->orderBy('bundle_id')
            ->chunk(2000, function ($rows) {
                foreach ($rows as $row) {
                    $this->bundleComponents[(int) $row->bundle_id][] = [
                        'product_id' => (int) $row->product_id,
                        'qty' => (float) ($row->quantity ?: 1),
                    ];
                }
            });
    }

    private function allocateSale(object $event): void
    {
        $qtyBase = (float) ($event->qty_base ?: $event->quantity);

        if ($qtyBase <= 0) {
            return;
        }

        // Bundle dipecah jadi komponennya: modal bundle = jumlah modal isinya.
        $demands = [];

        if ($event->product_bundle_id) {
            foreach ($this->bundleComponents[(int) $event->product_bundle_id] ?? [] as $component) {
                $demands[] = [$component['product_id'], $qtyBase * $component['qty']];
            }
        } elseif ($event->product_id) {
            $demands[] = [(int) $event->product_id, $qtyBase];
        }

        if ($demands === []) {
            return;
        }

        $orderItemId = (int) $event->order_item_id;
        $totalCost = 0.0;
        $estimated = false;

        foreach ($demands as [$productId, $demandQty]) {
            [$cost, $isEstimated] = $this->consume($event, $productId, $demandQty);
            $totalCost += $cost;
            $estimated = $estimated || $isEstimated;
        }

        $revenue = (float) ($event->total_after_discount ?: $event->subtotal);

        $this->saleQtyBase[$orderItemId] = $qtyBase;

        $this->orderCostBuffer[] = [
            'order_id' => (int) $event->order_id,
            'order_item_id' => $orderItemId,
            'product_id' => $event->product_id ? (int) $event->product_id : null,
            'product_bundle_id' => $event->product_bundle_id ? (int) $event->product_bundle_id : null,
            'qty_base' => $qtyBase,
            'returned_qty' => 0,
            'total_cost' => round($totalCost, 4),
            'returned_cost' => 0,
            'unit_cost' => round($totalCost / $qtyBase, 5),
            'revenue' => $revenue,
            'margin' => round($revenue - $totalCost, 4),
            'is_estimated' => $estimated,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $this->stats['order_items']++;

        if ($estimated) {
            $this->stats['estimated_items']++;
        }

        $this->flushOrderCosts();

        // Retur yang tadi datang lebih dulu dari penjualan ini baru bisa
        // diproses sekarang, setelah batch yang dimakan penjualannya jelas.
        foreach ($this->deferredReturns[$orderItemId] ?? [] as $deferredReturn) {
            $this->applyReturn($deferredReturn);
        }

        unset($this->deferredReturns[$orderItemId]);
    }

    /**
     * Makan antrian FIFO satu produk sebanyak $qty.
     *
     * Bagian yang tidak tertutup batch mana pun dicatat sebagai kekurangan
     * (lihat $deficits): nilainya taksiran untuk sementara, dan baris
     * konsumsinya baru ditulis setelah jelas apakah batch yang datang
     * belakangan menutupnya.
     *
     * @return array{0:float, 1:bool} total modal, dan apakah ada bagian taksiran
     */
    private function consume(object $event, int $productId, float $qty): array
    {
        $orderItemId = (int) $event->order_item_id;
        $total = 0.0;
        $estimated = false;

        foreach ($this->takeFromQueue($productId, $qty, (string) $event->event_date) as $take) {
            // Hanya penjualan sejak titik potong passiveFrom yang menunggu
            // batch berikutnya. Penjualan taksiran yang lebih tua dibiarkan
            // apa adanya: kalau ikut, dia menyerobot batch baru dan HPP
            // periode lama bergeser besar.
            //
            // Bagian yang menunggu itu modalnya PENDING: dinilai 0, bukan
            // ditaksir dari harga batch lain. Angka taksiran terlihat seperti
            // modal sungguhan padahal barangnya belum pernah masuk; nol yang
            // ditandai Pending jujur bahwa modalnya belum diketahui. Begitu
            // batch aktif berikutnya datang, coverDeficits() mengisinya.
            $pending = $take['estimated'] && $this->isPendingSale((string) $event->event_date);

            if ($pending) {
                $take['cost'] = 0.0;
            }

            $this->rememberAllocation($orderItemId, $productId, $take['layer'], $take['index'], $take['qty'], $take['cost']);

            if ($pending) {
                $this->deficits[$productId][] = [
                    'event' => $event,
                    'order_item' => $orderItemId,
                    'qty' => $take['qty'],
                    'cost' => 0.0,
                    'allocation' => array_key_last($this->saleAllocations[$orderItemId]),
                ];
                $this->deficitItems[$orderItemId] = true;
            } else {
                $this->pushConsumption($event, $productId, $take['layer'], $take['qty'], $take['cost'], $take['estimated']);
            }

            $total += $take['qty'] * $take['cost'];
            $estimated = $estimated || $take['estimated'];
        }

        return [$total, $estimated];
    }

    /**
     * Ambil $qty dari antrian batch satu produk, batch tertua dulu.
     *
     * Ini satu-satunya tempat antrian FIFO dikurangi, dipakai bersama oleh
     * penjualan dan oleh selisih kurang hasil hitung fisik — keduanya memang
     * kejadian yang sama dari sisi persediaan: barang keluar.
     *
     * Sebelum melayani kejadian ini, batch yang baru tersedia lebih dulu
     * dipakai menutup kekurangan penjualan sebelumnya (coverDeficits): yang
     * meminta lebih dulu, dilayani lebih dulu.
     *
     * Kuantitas yang tidak tertutup batch mana pun tetap dikembalikan, dengan
     * harga taksiran dan ditandai estimated, supaya barisnya ketahuan dan bisa
     * dibereskan — bukan hilang diam-diam bernilai nol.
     *
     * @return array<int, array{layer:int|null, index:int|null, qty:float, cost:float, estimated:bool}>
     */
    private function takeFromQueue(int $productId, float $qty, string $eventDate): array
    {
        $takes = [];

        if (isset($this->queues[$productId])) {
            $this->advanceAvailability($productId, $eventDate);
            $this->coverDeficits($productId);

            $takes = $this->takeAvailable($productId, $qty);
        }

        $remaining = $qty - array_sum(array_column($takes, 'qty'));

        if ($remaining > self::EPSILON) {
            $takes[] = [
                'layer' => null,
                'index' => null,
                'qty' => $remaining,
                'cost' => $this->fallbackCost($productId),
                'estimated' => true,
            ];
        }

        return $takes;
    }

    /**
     * Ambil sampai $qty dari batch aktif yang sudah tersedia, tanpa
     * taksiran. Bisa mengembalikan kurang dari $qty.
     *
     * @return array<int, array{layer:int, index:int, qty:float, cost:float, estimated:bool}>
     */
    private function takeAvailable(int $productId, float $qty): array
    {
        $remaining = $qty;
        $takes = [];
        $limit = $this->available[$productId] ?? 0;
        $queue = &$this->queues[$productId];
        $cursor = $this->cursors[$productId] ?? 0;

        while ($remaining > self::EPSILON && $cursor < $limit && isset($queue[$cursor])) {
            if ($queue[$cursor]['qty'] <= 0) {
                $cursor++;

                continue;
            }

            $take = min($queue[$cursor]['qty'], $remaining);
            $layerId = $queue[$cursor]['id'];

            $queue[$cursor]['qty'] -= $take;
            $this->layerRemaining[$layerId] = $queue[$cursor]['qty'];

            $takes[] = [
                'layer' => $layerId,
                'index' => $cursor,
                'qty' => $take,
                'cost' => $queue[$cursor]['cost'],
                'estimated' => false,
            ];

            $remaining -= $take;
        }

        $this->cursors[$productId] = $cursor;
        unset($queue);

        return $takes;
    }

    /**
     * Tutup kekurangan penjualan lama dengan batch aktif yang tersedia.
     *
     * Kasusnya: penjualan 500 padahal batch tinggal 300, lalu owner Request
     * Stock 200 sesudahnya. Barang yang benar-benar dipakai penjualan itu
     * adalah kiriman tadi, jadi 200-nya dinilai di harga kiriman, bukan
     * taksiran — dan kiriman itu tidak lagi menganggur untuk penjualan lain.
     *
     * Konsekuensinya disengaja: HPP penjualan lama bisa berubah setelah
     * batchnya datang. Yang berubah hanya bagian yang memang taksiran.
     */
    private function coverDeficits(int $productId): void
    {
        if (empty($this->deficits[$productId]) || ! isset($this->queues[$productId])) {
            return;
        }

        foreach ($this->deficits[$productId] as $i => $deficit) {
            foreach ($this->takeAvailable($productId, $deficit['qty']) as $take) {
                $orderItemId = $deficit['order_item'];

                $this->pushConsumption($deficit['event'], $productId, $take['layer'], $take['qty'], $take['cost']);

                // Alokasi taksiran dipecah: bagian yang tertutup menunjuk ke
                // batch aslinya, supaya retur sesudahnya kembali ke sana.
                $this->saleAllocations[$orderItemId][$deficit['allocation']]['qty'] -= $take['qty'];
                $this->rememberAllocation($orderItemId, $productId, $take['layer'], $take['index'], $take['qty'], $take['cost']);

                $this->deficitAdjustments[$orderItemId] = ($this->deficitAdjustments[$orderItemId] ?? 0.0)
                    + $take['qty'] * ($take['cost'] - $deficit['cost']);

                $deficit['qty'] -= $take['qty'];
            }

            if ($deficit['qty'] > self::EPSILON) {
                $this->deficits[$productId][$i] = $deficit;

                break;
            }

            unset($this->deficits[$productId][$i]);
        }

        $this->deficits[$productId] = array_values($this->deficits[$productId]);
    }

    /**
     * Akhir replay: batch yang datang sesudah kejadian terakhir masih boleh
     * menutup kekurangan. Sisanya benar-benar taksiran dan ditulis begitu.
     */
    private function settleDeficits(): void
    {
        foreach (array_keys($this->deficits) as $productId) {
            if (isset($this->queues[$productId])) {
                $this->advanceAvailability($productId, '9999-12-31 23:59:59');
                $this->coverDeficits($productId);
            }

            foreach ($this->deficits[$productId] as $deficit) {
                // Habis karena barangnya sudah diretur: tidak ada lagi yang Pending.
                if ($deficit['qty'] <= self::EPSILON) {
                    continue;
                }

                $this->pushConsumption($deficit['event'], $productId, null, $deficit['qty'], $deficit['cost'], true);
                $this->stillEstimated[$deficit['order_item']] = true;
            }
        }

        $this->deficits = [];
    }

    /**
     * Tulis koreksi HPP baris penjualan yang kekurangannya tertutup batch
     * yang datang belakangan.
     *
     * Urutan SET penting: MySQL memakai nilai total_cost yang BARU untuk
     * kolom-kolom sesudahnya.
     */
    private function applyDeficitAdjustments(): void
    {
        foreach (array_keys($this->deficitItems) as $orderItemId) {
            $delta = round($this->deficitAdjustments[$orderItemId] ?? 0.0, 4);
            $estimated = isset($this->stillEstimated[$orderItemId]);

            DB::table('order_item_costs')
                ->where('order_item_id', $orderItemId)
                ->update([
                    'total_cost' => DB::raw('total_cost + '.number_format($delta, 4, '.', '')),
                    'unit_cost' => DB::raw('CASE WHEN qty_base > 0 THEN ROUND(total_cost / qty_base, 5) ELSE 0 END'),
                    // Masih Pending: modalnya belum final (sebagian 0), jadi
                    // margin ditulis 0, bukan selisih yang kelihatan untung besar.
                    'margin' => $estimated ? 0 : DB::raw('revenue - total_cost'),
                    'is_estimated' => $estimated,
                ]);

            if (! $estimated) {
                $this->stats['estimated_items']--;
            }
        }
    }

    /**
     * Apakah penjualan pada tanggal ini ikut aturan Pending: kekurangan batch
     * dinilai 0 dan menunggu batch aktif berikutnya. Penjualan sebelum titik
     * potong passiveFrom tetap memakai harga taksiran seperti dulu.
     */
    private function isPendingSale(string $eventDate): bool
    {
        return $this->passiveFrom !== null
            && $eventDate >= $this->passiveFrom->toDateTimeString();
    }

    /**
     * Label keterangan modal satu baris penjualan, untuk layar dan export.
     *
     * Pending  : sebagian barangnya belum punya batch; bagian itu bermodal 0
     *            dan akan terisi saat batch aktif berikutnya masuk.
     * Taksiran : penjualan lama (sebelum titik potong batch gudang pasif) yang
     *            kekurangannya dinilai dengan harga batch terdekat.
     *
     * $passiveFrom diminta dari pemanggil (CostSetting::passiveWarehouseFrom())
     * supaya export ribuan baris tidak membaca setelan sekali per baris.
     */
    public static function costStatusLabel(bool $isEstimated, $orderDate, ?Carbon $passiveFrom): ?string
    {
        if (! $isEstimated) {
            return null;
        }

        if ($passiveFrom !== null && $orderDate !== null
            && Carbon::parse($orderDate)->gte($passiveFrom)) {
            return self::LABEL_PENDING;
        }

        return self::LABEL_TAKSIRAN;
    }

    private function rememberAllocation(int $orderItemId, int $productId, ?int $layerId, ?int $index, float $qty, float $cost): void
    {
        $this->saleAllocations[$orderItemId][] = [
            'product' => $productId,
            'layer' => $layerId,
            'index' => $index,
            'qty' => $qty,
            'cost' => $cost,
        ];
    }

    /**
     * Buka batch yang tanggal masuknya sudah lewat pada tanggal penjualan ini.
     *
     * Tanpa batas ini, penjualan tanggal 1 bisa memakan batch yang baru dibeli
     * tanggal 5 — angka export bulan lalu jadi ikut berubah setiap ada
     * pembelian baru.
     */
    private function advanceAvailability(int $productId, string $saleDate): void
    {
        $queue = $this->queues[$productId];
        $index = $this->available[$productId] ?? 0;

        while (isset($queue[$index]) && $queue[$index]['date'] <= $saleDate) {
            $this->lastAvailableCost[$productId] = $queue[$index]['cost'];
            $index++;
        }

        $this->available[$productId] = $index;
    }

    /**
     * Harga taksiran untuk kuantitas yang tidak tertutup batch mana pun:
     * harga batch terakhir yang sudah datang, lalu batch paling awal produk itu
     * (untuk penjualan sebelum pembelian pertama tercatat), lalu avg_cost lama,
     * dan terakhir nol.
     */
    private function fallbackCost(int $productId): float
    {
        return $this->lastAvailableCost[$productId]
            ?? $this->firstLayerCost[$productId]
            ?? $this->fallbackProductCost[$productId]
            ?? 0.0;
    }

    // =====================================================================
    // Retur penjualan
    // =====================================================================

    /**
     * Kembalikan barang retur ke batch asalnya.
     *
     * Porsi retur dihitung dari kuantitas: retur 20% dari sebuah baris
     * penjualan mengembalikan 20% dari tiap batch yang dimakan baris itu, di
     * harga batch masing-masing. Bundle ikut benar dengan sendirinya, karena
     * alokasi aslinya memang sudah per komponen.
     *
     * Kuantitas canceled (Restock) dan recover yang masuk lagi ke antrian;
     * kuantitas defect biayanya tetap dibalikkan tapi barangnya tidak bisa
     * dijual lagi, jadi tidak dikembalikan ke stok.
     */
    private function applyReturn(object $event): void
    {
        $orderItemId = (int) $event->order_item_id;

        // Penjualannya belum diputar: tahan dulu, lihat $deferredReturns.
        if (! isset($this->saleQtyBase[$orderItemId])) {
            $this->deferredReturns[$orderItemId][] = $event;

            return;
        }

        $allocations = $this->saleAllocations[$orderItemId] ?? null;
        $soldQty = $this->saleQtyBase[$orderItemId];

        if ($allocations === null || $soldQty <= 0) {
            return;
        }

        $conversion = max((float) ($event->unit_conversion_value ?: 1), 1);
        // Recover diperlakukan sama seperti restock: barangnya kembali ke batch asal.
        $canceled = ((float) ($event->canceled_quantity ?: 0) + (float) ($event->recover_quantity ?? 0)) * $conversion;
        $defect = (float) ($event->defect_quantity ?: 0) * $conversion;
        $returned = $canceled + $defect;

        if ($returned <= self::EPSILON) {
            // Sebagian data hanya mengisi quantity tanpa rincian canceled/defect.
            $returned = (float) ($event->quantity ?: 0) * $conversion;
            $canceled = $returned;
        }

        if ($returned <= self::EPSILON) {
            return;
        }

        $fraction = min($returned / $soldQty, 1.0);
        $restoreShare = $returned > 0 ? $canceled / $returned : 0.0;
        $creditedCost = 0.0;

        foreach ($allocations as $allocationIndex => $allocation) {
            $qty = $allocation['qty'] * $fraction;

            if ($qty <= self::EPSILON) {
                continue;
            }

            // Bagian Pending yang barangnya sudah kembali tidak perlu lagi
            // ditutup batch. Tanpa ini batch yang datang belakangan tetap
            // memakan qty penuhnya, padahal sebagian sudah diretur.
            if ($allocation['layer'] === null) {
                $this->reduceDeficit($allocation['product'], $orderItemId, $allocationIndex, $qty);
            }

            $restoreQty = $qty * $restoreShare;
            $defectQty = $qty - $restoreQty;

            if ($restoreQty > self::EPSILON) {
                $this->restoreToLayer($allocation, $restoreQty);

                $this->pushReturnConsumption($event, $allocation, $restoreQty, false);
            }

            if ($defectQty > self::EPSILON) {
                $this->pushReturnConsumption($event, $allocation, $defectQty, true);
            }

            $creditedCost += $qty * $allocation['cost'];
        }

        $current = $this->returnAdjustments[$orderItemId] ?? ['qty' => 0.0, 'cost' => 0.0];

        $this->returnAdjustments[$orderItemId] = [
            'qty' => $current['qty'] + $returned,
            'cost' => $current['cost'] + $creditedCost,
        ];

        $this->stats['returns']++;
    }

    /** Kurangi kekurangan (Pending) milik satu alokasi penjualan. */
    private function reduceDeficit(int $productId, int $orderItemId, int $allocationIndex, float $qty): void
    {
        foreach ($this->deficits[$productId] ?? [] as $i => $deficit) {
            if ($deficit['order_item'] !== $orderItemId || $deficit['allocation'] !== $allocationIndex) {
                continue;
            }

            $this->deficits[$productId][$i]['qty'] = max(0.0, $deficit['qty'] - $qty);

            return;
        }
    }

    private function restoreToLayer(array $allocation, float $qty): void
    {
        if ($allocation['layer'] === null || $allocation['index'] === null) {
            return;
        }

        $productId = $allocation['product'];
        $index = $allocation['index'];

        if (! isset($this->queues[$productId][$index])) {
            return;
        }

        $this->queues[$productId][$index]['qty'] += $qty;
        $this->layerRemaining[$allocation['layer']] = $this->queues[$productId][$index]['qty'];

        // Batch ini terisi lagi, jadi penunjuk FIFO harus mundur ke sana supaya
        // penjualan berikutnya memakainya lebih dulu.
        if (($this->cursors[$productId] ?? 0) > $index) {
            $this->cursors[$productId] = $index;
        }
    }

    private function pushReturnConsumption(object $event, array $allocation, float $qty, bool $defect): void
    {
        $this->consumptionBuffer[] = [
            'order_id' => (int) $event->order_id,
            'order_item_id' => (int) $event->order_item_id,
            'sale_return_item_id' => (int) $event->ref_id,
            'product_id' => $allocation['product'],
            'cost_layer_id' => $allocation['layer'],
            'qty' => round(-$qty, 4),
            'unit_cost' => $allocation['cost'],
            'subtotal' => round(-$qty * $allocation['cost'], 4),
            'is_estimated' => $allocation['layer'] === null,
            'is_defect' => $defect,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $this->stats['consumptions']++;

        $this->flushConsumptions();
    }

    private function pushConsumption(object $event, int $productId, ?int $layerId, float $qty, float $unitCost, bool $estimated = false): void
    {
        $this->consumptionBuffer[] = [
            'order_id' => (int) $event->order_id,
            'order_item_id' => (int) $event->order_item_id,
            'sale_return_item_id' => null,
            'product_id' => $productId,
            'cost_layer_id' => $layerId,
            'qty' => round($qty, 4),
            'unit_cost' => $unitCost,
            'subtotal' => round($qty * $unitCost, 4),
            'is_estimated' => $estimated,
            'is_defect' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $this->stats['consumptions']++;

        $this->flushConsumptions();
    }

    // =====================================================================
    // Penulisan
    // =====================================================================

    private function flushConsumptions(bool $force = false): void
    {
        if ($this->consumptionBuffer === [] || (! $force && count($this->consumptionBuffer) < self::INSERT_CHUNK)) {
            return;
        }

        DB::table('cost_consumptions')->insert($this->consumptionBuffer);
        $this->consumptionBuffer = [];
    }

    private function flushOrderCosts(bool $force = false): void
    {
        if ($this->orderCostBuffer === [] || (! $force && count($this->orderCostBuffer) < self::INSERT_CHUNK)) {
            return;
        }

        DB::table('order_item_costs')->insert($this->orderCostBuffer);
        $this->orderCostBuffer = [];
    }

    private function flushOpnameCosts(bool $force = false): void
    {
        if ($this->opnameCostBuffer === [] || (! $force && count($this->opnameCostBuffer) < self::INSERT_CHUNK)) {
            return;
        }

        DB::table('stock_opname_cost_layers')->insert($this->opnameCostBuffer);
        $this->opnameCostBuffer = [];
    }

    /**
     * Simpan sisa tiap batch. Satu UPDATE ... CASE per 200 layer, bukan satu
     * query per layer: pada data produksi jumlah layer bisa puluhan ribu.
     */
    private function persistLayerRemaining(): void
    {
        foreach (array_chunk($this->layerRemaining, 200, true) as $chunk) {
            $cases = [];
            $ids = [];

            foreach ($chunk as $layerId => $remaining) {
                $cases[] = 'WHEN '.(int) $layerId.' THEN '.number_format(max($remaining, 0), 4, '.', '');
                $ids[] = (int) $layerId;
            }

            DB::table('cost_layers')
                ->whereIn('id', $ids)
                ->update([
                    'qty_remaining' => DB::raw('CASE id '.implode(' ', $cases).' END'),
                ]);
        }
    }

    /** Kurangi baris penjualan yang sebagian barangnya sudah diretur. */
    private function applyReturnAdjustments(): void
    {
        foreach ($this->returnAdjustments as $orderItemId => $adjustment) {
            DB::table('order_item_costs')
                ->where('order_item_id', $orderItemId)
                ->update([
                    'returned_qty' => round($adjustment['qty'], 4),
                    'returned_cost' => round($adjustment['cost'], 4),
                ]);
        }
    }

    // =====================================================================
    // Selisih hasil hitung fisik (Stock Opname)
    // =====================================================================

    /**
     * Keluarkan selisih kurang dari antrian batch, tertua dulu.
     *
     * Inilah alasan harga opname tidak perlu diketik: barang hilang tidak punya
     * harga sendiri, dia membawa harga batch tertua yang masih tersisa. Satu
     * selisih bisa memakan beberapa batch sekaligus, tapi seluruh qty-nya
     * dinilai di harga batch pertama yang termakan.
     *
     * Efek sampingnya sengaja: avg cost sisa stok BERGESER setelah opname,
     * karena komposisi batch-nya berubah. Itu memang yang benar -- avg cost di
     * sistem ini turunan dari sisa batch, bukan angka yang disimpan sendiri.
     */
    private function applyOpnameLoss(object $event): void
    {
        $productId = (int) $event->product_id;
        $qty = (float) $event->quantity;

        if ($productId <= 0 || $qty <= 0) {
            return;
        }

        $opnameId = (int) $event->ref_id;
        $now = now();

        // Antrian tetap dimakan lintas batch supaya sisa qty tiap batch benar,
        // tapi nilainya sengaja pakai harga batch pertama (tertua) saja untuk
        // seluruh qty. Konsekuensinya: kalau Loss melewati lebih dari satu
        // batch, beban opname tidak sama persis dengan nilai persediaan yang
        // keluar dari batch.
        //
        // Stock Opname ini hitung fisik GUDANG, jadi yang hilang dimakan dari
        // batch pasif dulu. Sisanya baru dari batch aktif: itu stok lama
        // sebelum titik potong, yang aktif walau barangnya masih di gudang.
        $eventDate = (string) $event->event_date;
        $takes = [];
        $remaining = $qty;

        foreach ($this->takeFromWarehouse($productId, $qty, $eventDate) as $take) {
            $takes[] = $take + ['index' => null, 'estimated' => false];
            $remaining -= $take['qty'];
        }

        if ($remaining > self::EPSILON) {
            $takes = array_merge($takes, $this->takeFromQueue($productId, $remaining, $eventDate));
        }

        if ($takes === []) {
            return;
        }

        $first = $takes[0];
        $unitCost = (float) $first['cost'];
        $total = $qty * $unitCost;

        $this->opnameCostBuffer[] = [
            'stock_opname_id' => $opnameId,
            'product_id' => $productId,
            'cost_layer_id' => $first['layer'],
            'qty' => round($qty, 4),
            'unit_cost' => round($unitCost, 5),
            'subtotal' => round($total, 4),
            'is_estimated' => $first['estimated'],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->opnameTotals[$opnameId] = [
            'qty' => $qty,
            'value' => round($total, 4),
            'unit_cost' => round($unitCost, 5),
            'source' => StockOpname::COST_FIFO,
            'estimated' => $first['estimated'],
        ];

        $this->stats['opnames']++;

        $this->flushOpnameCosts();
    }

    /**
     * Tulis balik harga modal hasil hitungan ke baris opname.
     *
     * Loss : unit_cost, cost_value, dan cost_source seluruhnya turunan, jadi
     *        ditimpa tiap rebuild.
     * Gain : unit_cost-nya masukan, jangan disentuh. Yang dihitung di sini cuma
     *        nilai rupiahnya, dan rincian batch yang dilahirkannya.
     *
     * @param  array<int>|null  $scope
     */
    private function persistOpnameCosts(?array $scope): void
    {
        if (! Schema::hasTable('stock_opnames')) {
            return;
        }

        $this->flushOpnameCosts(true);

        $now = now();

        foreach ($this->opnameTotals as $opnameId => $total) {
            DB::table('stock_opnames')->where('id', $opnameId)->update([
                'unit_cost' => $total['unit_cost'],
                'cost_value' => $total['value'],
                'cost_source' => $total['source'],
                'is_estimated' => $total['estimated'],
                'updated_at' => $now,
            ]);
        }

        $gainRows = [];

        DB::table('cost_layers')
            ->where('source_type', CostLayer::SOURCE_OPNAME)
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            ->select('id', 'product_id', 'source_id', 'qty_in', 'unit_cost')
            ->orderBy('id')
            ->chunk(1000, function ($layers) use (&$gainRows, $now) {
                foreach ($layers as $layer) {
                    // qty_in, bukan qty_remaining: yang dicatat adalah nilai
                    // barang SAAT ketemu. Berapa yang terjual sesudahnya bukan
                    // urusan baris opname ini.
                    $qty = (float) $layer->qty_in;
                    $cost = (float) $layer->unit_cost;

                    $gainRows[] = [
                        'stock_opname_id' => (int) $layer->source_id,
                        'product_id' => (int) $layer->product_id,
                        'cost_layer_id' => (int) $layer->id,
                        'qty' => round($qty, 4),
                        'unit_cost' => round($cost, 5),
                        'subtotal' => round($qty * $cost, 4),
                        'is_estimated' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    DB::table('stock_opnames')->where('id', (int) $layer->source_id)->update([
                        'cost_value' => round($qty * $cost, 4),
                        'is_estimated' => false,
                        'updated_at' => $now,
                    ]);
                }
            });

        foreach (array_chunk($gainRows, self::INSERT_CHUNK) as $chunk) {
            DB::table('stock_opname_cost_layers')->insert($chunk);
        }
    }

    /**
     * Catat selisih opname sebagai beban di financial_reports.
     *
     * Sengaja TIDAK masuk kolom cogs: selisih hitung fisik itu susut atau
     * kelalaian, bukan harga pokok barang yang terjual. Kalau dicampur ke COGS,
     * margin penjualan ikut tercemar dan trennya tidak bisa dilihat sendiri.
     *
     * Loss menambah beban, Gain menguranginya. Halaman Profit & Loss menjumlah
     * seluruh kolom expense apa pun transaction_type-nya, jadi baris ini
     * langsung terbaca di sana tanpa perubahan lain.
     *
     * @param  array<int>|null  $scope
     */
    private function syncOpnameFinancialReports(?array $scope): void
    {
        if (! Schema::hasTable('stock_opnames')) {
            return;
        }

        $opnames = DB::table('stock_opnames')
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            ->select('id', 'date', 'status', 'quantity', 'cost_value', 'notes')
            ->orderBy('id')
            ->get();

        $ids = $opnames->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Baris lama dibuang dulu supaya rebuild tidak menumpuk beban ganda.
        // Sekalian yang yatim: opname yang sudah dihapus tidak boleh
        // meninggalkan beban menggantung di laporan.
        DB::table('financial_reports')
            ->where('transaction_type', self::FINANCIAL_TYPE_OPNAME)
            ->where('reference_table', 'stock_opnames')
            ->where(function ($query) use ($ids) {
                $query->whereNotIn(
                    'reference_id',
                    DB::table('stock_opnames')->select('id')
                );

                if ($ids !== []) {
                    $query->orWhereIn('reference_id', $ids);
                }
            })
            ->delete();

        $rows = [];
        $now = now();

        foreach ($opnames as $opname) {
            $value = round((float) $opname->cost_value, 2);

            if (abs($value) < 0.01) {
                continue;
            }

            $expense = strcasecmp((string) $opname->status, 'Gain') === 0 ? -$value : $value;

            $rows[] = [
                'date' => Carbon::parse($opname->date)->toDateString(),
                'transaction_type' => self::FINANCIAL_TYPE_OPNAME,
                'reference_id' => (int) $opname->id,
                'reference_table' => 'stock_opnames',
                'revenue' => 0,
                'cogs' => 0,
                'cogs_fixed_cost' => 0,
                'gross_profit' => 0,
                'gross_profit_at_fixed_cost' => 0,
                'expense' => $expense,
                'net_profit' => -$expense,
                'net_profit_at_fixed_cost' => -$expense,
                'notes' => trim('Selisih Stock Opname '.$opname->status.' '
                    .number_format((float) $opname->quantity, 0, ',', '.').' pcs. '
                    .(string) $opname->notes),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            DB::table('financial_reports')->insert($chunk);
        }
    }

    /**
     * Harga modal produk saat ini beserta dari mana angkanya datang.
     *
     * Dipakai layar Stock Opname untuk mengusulkan harga batch baru ketika
     * barang ketemu lebih. Urutannya: rata-rata tertimbang SISA batch (itulah
     * "avg cost" yang benar menurut FIFO), lalu harga batch terakhir kalau
     * stoknya sudah habis, lalu avg_cost tersimpan sebagai cadangan terakhir.
     *
     * @return array{0: float, 1: string} harga, dan sumbernya (StockOpname::COST_*)
     */
    public function currentCost(int $productId): array
    {
        $row = DB::table('cost_layers')
            ->where('product_id', $productId)
            ->selectRaw('SUM(qty_remaining) AS qty, SUM(qty_remaining * unit_cost) AS value')
            ->first();

        $qty = (float) ($row->qty ?? 0);

        if ($qty > self::EPSILON) {
            return [round(((float) $row->value) / $qty, 2), StockOpname::COST_AVG];
        }

        $last = (float) (DB::table('cost_layers')
            ->where('product_id', $productId)
            ->orderByDesc('layer_date')
            ->orderByDesc('id')
            ->value('unit_cost') ?? 0);

        if ($last > 0) {
            return [round($last, 2), StockOpname::COST_LAST];
        }

        $stored = (float) (DB::table('products')->where('id', $productId)->value('avg_cost') ?? 0);

        return [round($stored, 2), StockOpname::COST_AVG];
    }

    /**
     * Isi ulang harga modal produk dari sisa batch FIFO.
     *
     * Kolom products.avg_cost dan inventory_stocks.avg_cost dipertahankan
     * namanya supaya layar dan laporan lama tetap jalan, tapi isinya bukan lagi
     * rata-rata bergerak seumur hidup produk: sekarang nilainya adalah harga
     * rata-rata tertimbang dari stok yang MASIH ada menurut FIFO. Produk yang
     * stoknya habis memakai harga batch terakhir sebagai acuan.
     */
    private function syncProductCosts(?array $scope): void
    {
        $rows = DB::table('cost_layers')
            ->select([
                'product_id',
                DB::raw('SUM(qty_remaining) AS qty'),
                DB::raw('SUM(qty_remaining * unit_cost) AS value'),
            ])
            ->when($scope !== null, fn ($query) => $query->whereIn('product_id', $scope))
            ->groupBy('product_id')
            ->get();

        foreach ($rows as $row) {
            $productId = (int) $row->product_id;
            $qty = (float) $row->qty;

            $cost = $qty > 0
                ? round((float) $row->value / $qty, 2)
                : round($this->lastLayerCost($productId), 2);

            DB::table('products')->where('id', $productId)->update(['avg_cost' => $cost]);
            DB::table('inventory_stocks')->where('product_id', $productId)->update(['avg_cost' => $cost]);
        }
    }

    /**
     * Tulis ulang COGS di financial_reports dari hasil FIFO.
     *
     * Tanpa langkah ini, export Sale List dan halaman Profit & Loss bisa
     * menunjukkan harga modal yang berbeda untuk transaksi yang sama: yang satu
     * membaca alokasi FIFO, yang satu masih menyimpan angka avg_cost lama dari
     * saat order disimpan.
     *
     * Baris penjualan dan baris retur sama-sama memakai bentuk
     * gross_profit = revenue - cogs. Pada retur, revenue dan cogs sudah
     * tersimpan negatif, jadi rumusnya tidak perlu dibedakan.
     */
    private function syncFinancialReports(?array $scope): void
    {
        $orderFilter = '';
        $bindings = [];

        if ($scope !== null) {
            $orderIds = DB::table('order_item_costs')
                ->whereIn('order_item_id', $this->orderItemIdsInScope($scope))
                ->distinct()
                ->pluck('order_id')
                ->all();

            if ($orderIds === []) {
                return;
            }

            $orderFilter = ' AND fr.reference_id IN ('.implode(',', array_map('intval', $orderIds)).')';
        }

        DB::statement(
            'UPDATE financial_reports fr
             JOIN (
                 SELECT order_id, SUM(total_cost) AS cost
                 FROM order_item_costs
                 GROUP BY order_id
             ) t ON t.order_id = fr.reference_id
             SET fr.cogs = t.cost,
                 fr.gross_profit = fr.revenue - t.cost,
                 fr.net_profit = fr.revenue - t.cost - COALESCE(fr.expense, 0)
             WHERE fr.transaction_type = \'sale\'
               AND fr.reference_table = \'orders\'
               AND fr.deleted_at IS NULL'.$orderFilter,
            $bindings
        );

        if (! Schema::hasTable('sale_return_items')) {
            return;
        }

        // Retur: biayanya diambil dari baris konsumsi negatif, yang nilainya
        // memakai harga batch asli penjualannya.
        DB::statement(
            'UPDATE financial_reports fr
             JOIN (
                 SELECT sri.sale_return_id, SUM(cc.subtotal) AS cost
                 FROM cost_consumptions cc
                 JOIN sale_return_items sri ON sri.id = cc.sale_return_item_id
                 WHERE sri.deleted_at IS NULL
                 GROUP BY sri.sale_return_id
             ) t ON t.sale_return_id = fr.reference_id
             SET fr.cogs = t.cost,
                 fr.gross_profit = fr.revenue - t.cost,
                 fr.net_profit = fr.revenue - t.cost - COALESCE(fr.expense, 0)
             WHERE fr.transaction_type = \'sale_return\'
               AND fr.reference_table = \'sale_returns\'
               AND fr.deleted_at IS NULL'
        );
    }

    /**
     * Produk yang punya stok awal tapi Opening Rate-nya masih 0, sehingga stok
     * awalnya tidak bisa dinilai. Ini penyebab paling sering harga modal jadi
     * taksiran di sistem yang stok awalnya besar.
     *
     * @return array<int, string>
     */
    public function productsWithoutOpeningRate(): array
    {
        if ($this->openingWithoutRate === []) {
            return [];
        }

        return DB::table('products')
            ->whereIn('id', $this->openingWithoutRate)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Produk yang punya penjualan tapi tidak punya batch pembelian sama sekali.
     * Modalnya pasti taksiran; daftar ini yang perlu dibereskan datanya.
     *
     * @return array<int, string>
     */
    public function productsWithoutLayers(): array
    {
        return DB::table('cost_consumptions')
            ->join('products', 'products.id', '=', 'cost_consumptions.product_id')
            ->whereNull('cost_consumptions.cost_layer_id')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('cost_layers')
                    ->whereColumn('cost_layers.product_id', 'cost_consumptions.product_id');
            })
            ->distinct()
            ->pluck('products.name', 'products.id')
            ->all();
    }

    private function lastLayerCost(int $productId): float
    {
        $queue = $this->queues[$productId] ?? [];

        if ($queue === []) {
            return (float) (DB::table('cost_layers')
                ->where('product_id', $productId)
                ->orderByDesc('layer_date')
                ->orderByDesc('id')
                ->value('unit_cost') ?? 0);
        }

        return (float) end($queue)['cost'];
    }

    /** Kapan alokasi terakhir dibangun, untuk ditampilkan di layar bila perlu. */
    public static function lastRebuiltAt(): ?Carbon
    {
        $value = DB::table('order_item_costs')->max('updated_at');

        return $value ? Carbon::parse($value) : null;
    }
}
