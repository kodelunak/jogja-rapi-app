<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInvoiceRequest;
use App\Http\Requests\UpdateInvoiceRequest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Http\Requests\SetorInvoiceRequest;
use App\Models\ProductBatch;
use App\Models\Product;
use App\Traits\ActivityLogger;
use Illuminate\Support\Facades\Storage;
use App\Models\SuratJalan;
use App\Models\PembayaranInvoice;
use Illuminate\Support\Facades\Log;


class InvoiceController extends Controller
{
    use ActivityLogger;

    public function itemsReport(Request $request)
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        // Report barang terjual: diambil dari invoice_items yang invoicenya lunas
        // dan surat jalannya sudah dikirim (stok benar-benar berkurang di tahap ini).
        $rows = InvoiceItem::query()
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->join('products', 'invoice_items.product_id', '=', 'products.id')
            ->join('surat_jalans', 'surat_jalans.invoice_id', '=', 'invoices.id')
            ->where('invoices.status_pembayaran', 'paid')
            ->where('surat_jalans.status', 'sudah dikirim')
            ->when($dateFrom, fn($q) => $q->whereDate('surat_jalans.tanggal', '>=', $dateFrom))
            ->when($dateTo, fn($q) => $q->whereDate('surat_jalans.tanggal', '<=', $dateTo))
            ->groupBy('products.nama_produk', 'products.harga_beli', 'invoice_items.harga')
            ->orderBy('products.nama_produk')
            ->selectRaw('products.nama_produk as nama_produk')
            ->selectRaw('products.harga_beli as harga_beli')
            ->selectRaw('invoice_items.harga as harga_jual')
            ->selectRaw('SUM(invoice_items.quantity) as terjual')
            ->selectRaw('SUM(invoice_items.sub_total) as total')
            ->get();

        return view('penjualan.invoices.items_report', compact('rows', 'dateFrom', 'dateTo'));
    }

    public function index(Request $request)
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $statusFilter = $request->input('status_pembayaran');

        Invoice::where('status_pembayaran', 'unpaid')
            ->whereNotNull('tanggal_jatuh_tempo')
            ->whereDate('tanggal_jatuh_tempo', '<', now()->toDateString())
            ->update(['status_pembayaran' => 'overdue']);

        $query = Invoice::with(['customer', 'user', 'pembayarans'])
            ->when($dateFrom, fn($q) => $q->whereDate('tanggal_invoice', '>=', $dateFrom))
            ->when($dateTo, fn($q) => $q->whereDate('tanggal_invoice', '<=', $dateTo))
            ->when($statusFilter, fn($q) => $q->where('status_pembayaran', $statusFilter))
            ->orderByDesc('created_at');

        // $invoices = $query->paginate(50)->appends($request->only('date_from', 'date_to'));
        $invoices = $query->get();

        $paidFilter = Invoice::query()
            ->when($dateFrom, fn($q) => $q->whereDate('tanggal_invoice', '>=', $dateFrom))
            ->when($dateTo, fn($q) => $q->whereDate('tanggal_invoice', '<=', $dateTo));

        $totalCount = (clone $paidFilter)->count();
        $paidCount = (clone $paidFilter)->where('status_pembayaran', 'paid')->count();
        $totalPaid = (clone $paidFilter)->where('status_pembayaran', 'paid')->sum('grand_total');
        $totalSetor = (clone $paidFilter)->where('status_pembayaran', 'paid')
            ->where('status_setor', 'sudah')
            ->sum('grand_total');

        return view('penjualan.invoices.index', compact('invoices', 'totalPaid', 'totalSetor', 'paidCount', 'totalCount', 'dateFrom', 'dateTo', 'statusFilter'));
    }

    public function create()
    {
        $customers = \App\Models\Customer::all();
        $products = \App\Models\Product::query()
            ->whereHas('batches', function ($q) {
                $q->where('quantity_sekarang', '>', 0)
                    ->where(function ($sq) {
                        $sq->whereNull('tanggal_expired')
                            ->orWhereDate('tanggal_expired', '>=', now()->toDateString());
                    });
            })
            ->orderBy('nama_produk')
            ->get();

        $batches = \App\Models\ProductBatch::query()
            ->where(function ($q) {
                $q->whereNull('tanggal_expired')
                    ->orWhereDate('tanggal_expired', '>=', now()->toDateString());
            })
            ->where('quantity_sekarang', '>', 0)
            ->orderByDesc('created_at')
            ->get();

        return view('penjualan.invoices.create', compact('customers', 'products', 'batches'));
    }

    public function store(StoreInvoiceRequest $request)
    {
        $data = $request->validated();

        // Normalisasi input tambahan dari form
        $ongkir = (int) preg_replace('/\D/', '', (string) ($request->input('ongkos_kirim') ?? 0));
        $biayaLainnya = (int) preg_replace('/\D/', '', (string) ($request->input('biaya_lainnya') ?? 0));
        $diskon = (int) preg_replace('/\D/', '', (string) ($request->input('diskon') ?? 0));
        $metodePembayaran = $request->input('metode_pembayaran');

        $totalItem = collect($data['items'])->sum(fn ($item) => (int) $item['quantity'] * (float) $item['harga']);
        $grandTotalInput = max(0, (float) $totalItem + (float) $ongkir + (float) $biayaLainnya - (float) $diskon);
        if (($data['status_pembayaran'] ?? 'unpaid') === 'unpaid'
            && (float) ($data['cicilan_jumlah_bayar'] ?? 0) > $grandTotalInput) {
            return back()->withErrors([
                'cicilan_jumlah_bayar' => 'Jumlah pembayaran tidak boleh melebihi total tagihan.',
            ])->withInput();
        }

        return DB::transaction(function () use ($data, $request, $ongkir, $biayaLainnya, $diskon, $metodePembayaran) {
            // Tentukan customer_id
            $customerId = null;
            if (($data['customer_type'] ?? 'existing') === 'new') {
                $newCustomer = Customer::create([
                    'nama_customer' => $data['customer_name'],
                    'kategori_pelanggan' => $data['kategori_pelanggan'] ?? 'Konsumen',
                    'no_hp' => $data['no_hp'] ?? null,
                    'alamat' => $data['alamat'] ?? null,
                ]);
                $customerId = $newCustomer->id;
            } else {
                $customerId = $data['customer_id'];
            }

            $statusPembayaran = $data['status_pembayaran'] ?? 'unpaid';

            $invoice = Invoice::create([
                'invoice_number' => $data['invoice_number'] ?? Str::upper(Str::random(8)),
                'customer_id' => $customerId,
                'user_id' => $data['user_id'],
                'tanggal_invoice' => $data['tanggal_invoice'],
                'tanggal_jatuh_tempo' => $data['tanggal_jatuh_tempo'],
                'tanggal_setor' => null,
                'status_pembayaran' => $statusPembayaran,
                'status_setor' => 'belum',
                'bukti_setor' => null,
                'alasan_cancel' => $data['alasan_cancel'] ?? null,
                'grand_total' => 0,
            ]);

            // Set metode pembayaran dan nilai tambahan
            if (!is_null($metodePembayaran)) {
                $invoice->metode_pembayaran = $metodePembayaran;
            }
            $invoice->ongkos_kirim = $ongkir;
            $invoice->biaya_lainnya = $biayaLainnya;
            $invoice->diskon = $diskon;
            $invoice->save();

            $grandTotal = 0;
            foreach ($data['items'] as $item) {
                $subTotal = (int)$item['quantity'] * (float)$item['harga'];
                $grandTotal += $subTotal;

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'],
                    'quantity' => $item['quantity'],
                    'harga' => $item['harga'],
                    'sub_total' => $subTotal,
                ]);
            }

            // Terapkan ongkos kirim dan biaya lainnya (+), serta diskon (-), ke grand total
            $grandTotal = max(0, (float) $grandTotal + (float) $ongkir + (float) $biayaLainnya - (float) $diskon);
            $invoice->update(['grand_total' => $grandTotal]);

            // Seluruh penerimaan customer dicatat sebagai riwayat pembayaran.
            // Status "Lunas" membuat satu pembayaran penuh; "Belum Lunas" boleh memiliki pembayaran awal.
            $jumlahBayarAwal = $statusPembayaran === 'paid'
                ? $grandTotal
                : (float) ($data['cicilan_jumlah_bayar'] ?? 0);

            if ($jumlahBayarAwal > 0) {
                $buktiPembayaranPath = $request->hasFile('cicilan_bukti_pembayaran')
                    ? $request->file('cicilan_bukti_pembayaran')->store('bukti-pembayaran-invoice', 'public')
                    : null;

                PembayaranInvoice::create([
                    'invoice_id' => $invoice->id,
                    'user_id' => auth()->id(),
                    'jumlah_bayar' => $jumlahBayarAwal,
                    'tanggal_bayar' => $data['cicilan_tanggal_bayar'] ?? $data['tanggal_invoice'],
                    'metode_pembayaran' => $metodePembayaran ?? 'tunai',
                    'bukti_pembayaran' => $buktiPembayaranPath,
                    'catatan' => $statusPembayaran === 'paid'
                        ? 'Pembayaran lunas saat pembuatan invoice'
                        : ($data['cicilan_catatan'] ?? null),
                ]);

                $invoice->update([
                    'status_pembayaran' => $jumlahBayarAwal >= $grandTotal ? 'paid' : 'partial',
                ]);
            }

            // Tambah poin customer jika lunas
            if (($invoice->status_pembayaran ?? 'unpaid') === 'paid') {
                try {
                    $customer = \App\Models\Customer::find($invoice->customer_id);
                    if ($customer) {
                        if ($customer->point === null) {
                            $customer->point = 0;
                            $customer->save();
                        }

                        $customer->increment('point', 1);
                    }
                } catch (\Throwable $e) {
                }
            }

            // Auto-create Surat Jalan
            SuratJalan::create([
                'nomor_surat_jalan' => 'SJ-' . now()->format('ymd') . '-' . Str::upper(Str::random(5)),
                'customer_id'       => $invoice->customer_id,
                'invoice_id'        => $invoice->id,
                'tanggal'           => $invoice->tanggal_invoice ?? now()->toDateString(),
                'status'            => 'belum dikirim',
                'bukti_pengiriman'  => null,
                'alasan_cancel'     => null,
            ]);

            self::logCreate($invoice, 'Invoice', 'Penjualan');

            return redirect()->route('invoices.index')->with('success', 'Invoice created successfully');
        });
    }

    public function edit(Invoice $invoice)
    {
        $customers = \App\Models\Customer::all();
        $products = \App\Models\Product::all();
        $invoice->load(['items.product', 'items.batch']);
        $usedBatchIds = $invoice->items
            ->pluck('batch_id')
            ->filter()
            ->unique()
            ->values();

        $batches = \App\Models\ProductBatch::query()
            ->where(function ($q) {
                $q->whereNull('tanggal_expired')
                    ->orWhereDate('tanggal_expired', '>=', now()->toDateString());
            })
            ->where(function ($q) use ($usedBatchIds) {
                $q->where('quantity_sekarang', '>', 0);
                if ($usedBatchIds->isNotEmpty()) {
                    $q->orWhereIn('id', $usedBatchIds);
                }
            })
            ->orderByDesc('created_at')
            ->get();

        return view('penjualan.invoices.edit', compact('invoice', 'customers', 'products', 'batches'));
    }

    public function update(UpdateInvoiceRequest $request, Invoice $invoice)
    {
        $data = $request->validated();

        $oldCustomerId = $invoice->customer_id;
        $oldGrandTotal = $invoice->grand_total;
        $wasPaid = $invoice->status_pembayaran === 'paid';

        $oldValues = $invoice->only([
            'customer_id',
            'user_id',
            'tanggal_invoice',
            'tanggal_jatuh_tempo',
            'status_pembayaran',
            'grand_total',
            'alasan_cancel'
        ]);

        $ongkir = (int) preg_replace('/\D/', '', (string) ($request->input('ongkos_kirim') ?? 0));
        $biayaLainnya = (int) preg_replace('/\D/', '', (string) ($request->input('biaya_lainnya') ?? 0));
        $diskon = (int) preg_replace('/\D/', '', (string) ($request->input('diskon') ?? 0));
        $metodePembayaran = $request->input('metode_pembayaran');

        // Handle upload bukti_setor
        $buktiSetorPath = $invoice->bukti_setor;
        if ($request->hasFile('bukti_setor')) {
            if ($invoice->bukti_setor && Storage::disk('public')->exists($invoice->bukti_setor)) {
                Storage::disk('public')->delete($invoice->bukti_setor);
            }
            $buktiSetorPath = $request->file('bukti_setor')->store('setor', 'public');
        }

        return DB::transaction(function () use ($request, $invoice, $data, $ongkir, $biayaLainnya, $diskon, $metodePembayaran, $buktiSetorPath, $wasPaid, $oldCustomerId, $oldGrandTotal, $oldValues) {

            $customerId = null;
            if (($data['customer_type'] ?? 'existing') === 'new') {
                $newCustomer = Customer::create([
                    'nama_customer' => $data['customer_name'],
                    'kategori_pelanggan' => $data['kategori_pelanggan'] ?? 'Konsumen',
                ]);
                $customerId = $newCustomer->id;
            } else {
                $customerId = $data['customer_id'];
            }

            $isCancelled = isset($data['status_pembayaran']) && $data['status_pembayaran'] === 'cancelled';

            // Hapus items lama (stok tidak diubah pada tahap invoice)
            $invoice->items()->delete();

            // 🔥 LOGIKA BARU:
            // Status pembayaran: sesuai input user
            // Status setor: HANYA "sudah" jika ada bukti setor

            $statusPembayaran = $data['status_pembayaran'] ?? 'unpaid';
            $statusSetor = $invoice->status_setor ?? 'belum';
            $tanggalSetor = $invoice->tanggal_setor;

            // Jika ada bukti setor (baru atau existing) -> status setor = "sudah"
            if ($buktiSetorPath) {
                $statusSetor = 'sudah';
                $tanggalSetor = $tanggalSetor ?? now()->toDateString();
            } else {
                // Jika tidak ada bukti setor -> status setor = "belum"
                $statusSetor = 'belum';
                $tanggalSetor = null;
            }

            $invoice->update([
                'customer_id' => $customerId,
                'user_id' => $data['user_id'],
                'tanggal_invoice' => $data['tanggal_invoice'],
                'tanggal_jatuh_tempo' => $data['tanggal_jatuh_tempo'],
                'status_pembayaran' => $statusPembayaran,
                'status_setor' => $statusSetor,
                'tanggal_setor' => $tanggalSetor,
                'bukti_setor' => $buktiSetorPath,
                'alasan_cancel' => $data['alasan_cancel'] ?? null,
            ]);

            if (!is_null($metodePembayaran)) {
                $invoice->metode_pembayaran = $metodePembayaran;
            }
            $invoice->ongkos_kirim = $ongkir;
            $invoice->biaya_lainnya = $biayaLainnya;
            $invoice->diskon = $diskon;
            $invoice->save();

            $grandTotal = 0;
            if (!$isCancelled) {
                foreach ($data['items'] as $item) {
                    $qty = (int) $item['quantity'];
                    $harga = (float) $item['harga'];

                    // Stok tidak berubah saat edit invoice; akan dikurangi saat Surat Jalan dikirim

                    $subTotal = $qty * $harga;
                    $grandTotal += $subTotal;

                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'product_id' => $item['product_id'],
                        'batch_id' => $item['batch_id'] ?? null,
                        'quantity' => $qty,
                        'harga' => $harga,
                        'sub_total' => $subTotal,
                    ]);
                }
            }

            // Terapkan ongkos kirim dan biaya lainnya (+), serta diskon (-), ke grand total
            $grandTotal = max(0, (float) $grandTotal + (float) $ongkir + (float) $biayaLainnya - (float) $diskon);
            $invoice->update(['grand_total' => $grandTotal]);

            // Update surat jalan jika invoice dibatalkan
            try {
                $suratJalans = SuratJalan::where('invoice_id', $invoice->id)->get();

                foreach ($suratJalans as $sj) {
                    if ($isCancelled) {
                        Log::info('Before update', ['status' => $sj->status]);

                        $sj->update([
                            'status'        => 'cancel',
                            'alasan_cancel' => $data['alasan_cancel'] ?? null,
                        ]);

                        $sj->refresh();
                        Log::info('After update', ['status' => $sj->status]);
                    }
                }
            } catch (\Throwable $e) {
                // optional: log error
            }

            // ✅ Update poin customer (OPS I A: paid = +1 poin)
            $isNowPaid = $invoice->status_pembayaran === 'paid';

            try {
                // helper kecil biar aman saat point null
                $ensurePointNotNull = function ($customer) {
                    if ($customer && $customer->point === null) {
                        $customer->point = 0;
                        $customer->save();
                    }
                };

                // CASE 1: Customer berubah
                if ($oldCustomerId !== $invoice->customer_id) {

                    // kalau dulu PAID => customer lama -1
                    if ($wasPaid && $oldCustomerId) {
                        $oldCustomer = \App\Models\Customer::find($oldCustomerId);
                        if ($oldCustomer) {
                            $ensurePointNotNull($oldCustomer);
                            $curr = (int) ($oldCustomer->point ?? 0);
                            $oldCustomer->update(['point' => max(0, $curr - 1)]);
                        }
                    }

                    // kalau sekarang PAID => customer baru +1
                    if ($isNowPaid && $invoice->customer_id) {
                        $newCustomer = \App\Models\Customer::find($invoice->customer_id);
                        if ($newCustomer) {
                            $ensurePointNotNull($newCustomer);
                            $newCustomer->increment('point', 1);
                        }
                    }
                } else {
                    // CASE 2: Customer sama, status pembayaran berubah / tetap
                    $customer = \App\Models\Customer::find($invoice->customer_id);
                    if ($customer) {
                        $ensurePointNotNull($customer);

                        // unpaid -> paid : +1
                        if ($isNowPaid && !$wasPaid) {
                            $customer->increment('point', 1);
                        }

                        // paid -> bukan paid : -1
                        if (!$isNowPaid && $wasPaid) {
                            $curr = (int) ($customer->point ?? 0);
                            $customer->update(['point' => max(0, $curr - 1)]);
                        }

                        // paid -> paid : tidak ada perubahan poin
                        // unpaid -> unpaid : tidak ada perubahan poin
                    }
                }
            } catch (\Throwable $e) {
                // optional: log error
            }

            $newValues = $invoice->only([
                'customer_id',
                'user_id',
                'tanggal_invoice',
                'tanggal_jatuh_tempo',
                'status_pembayaran',
                'grand_total',
                'alasan_cancel'
            ]);
            self::logUpdate($invoice, 'Invoice', $oldValues, $newValues, 'Penjualan');

            return redirect()->route('invoices.index')->with('success', 'Invoice updated successfully');
        });
    }
    public function show(Invoice $invoice)
    {
        $invoice->load(['items.product', 'customer', 'user', 'pembayarans.user', 'surat_jalan']);
        if (request()->ajax()) {
            return view('penjualan.invoices.partials.show_modal', compact('invoice'));
        }
        return view('penjualan.invoices.show', compact('invoice'));
    }

    public function pdf(Invoice $invoice)
    {
        $invoice->load(['items.product', 'customer', 'user', 'pembayarans']);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('penjualan.invoices.pdf', compact('invoice'))
            ->setPaper('a4');
        $filename = 'Invoice-' . ($invoice->invoice_number ?? $invoice->id) . '.pdf';
        return $pdf->stream($filename);
    }

     public function destroy(Request $request, Invoice $invoice)
    {
        self::logDelete($invoice, 'Invoice', 'Penjualan');

        // Kembalikan stok jika user memilih opsi restore
        if ($request->input('restore_stock') == '1') {
            $invoice->load('items.batch');

            foreach ($invoice->items as $item) {
                // Kembalikan stok ke product_batches.quantity_sekarang
                if ($item->batch) {
                    $item->batch->increment('quantity_sekarang', $item->quantity);
                }
            }
        }

        // Hapus bukti setor jika ada
        if ($invoice->bukti_setor && Storage::disk('public')->exists($invoice->bukti_setor)) {
            Storage::disk('public')->delete($invoice->bukti_setor);
        }

        $invoice->delete();
        return redirect()->route('invoices.index')->with('success', 'Invoice deleted successfully');
    }


    public function indexSetor(Request $request)
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $statusFilter = $request->input('status_setor');

        $base = Invoice::with(['customer', 'user'])
            ->where('status_pembayaran', 'paid')
            ->when($dateFrom, fn($q) => $q->whereDate('tanggal_invoice', '>=', $dateFrom))
            ->when($dateTo, fn($q) => $q->whereDate('tanggal_invoice', '<=', $dateTo))
            ->when($statusFilter, function ($q) use ($statusFilter) {
                if ($statusFilter === 'sudah') {
                    $q->where('status_setor', 'sudah');
                } elseif ($statusFilter === 'belum') {
                    $q->where(function ($sq) {
                        $sq->whereNull('status_setor')->orWhere('status_setor', '!=', 'sudah');
                    });
                }
            });

        // Total hanya hitung yang PAID
        $notDepositedTotal = (clone $base)
            ->where('status_pembayaran', 'paid') // Hanya hitung yang lunas
            ->where(function ($q) {
                $q->whereNull('status_setor')->orWhere('status_setor', '!=', 'sudah');
            })
            ->sum('grand_total');

        $depositedTotal = (clone $base)
            ->where('status_pembayaran', 'paid')
            ->where('status_setor', 'sudah')
            ->sum('grand_total');

        $invoices = (clone $base)
            ->orderByDesc('created_at')
            ->get();

        return view('penjualan.invoices.setor_index', compact(
            'invoices',
            'notDepositedTotal',
            'depositedTotal',
            'dateFrom',
            'dateTo',
            'statusFilter'
        ));
    }
    public function editSetor(Invoice $invoice)
    {
        if ($invoice->status_pembayaran !== 'paid') {
            return redirect()->route('invoices.setor')->withErrors([
                'status_setor' => 'Setor hanya tersedia untuk invoice yang sudah lunas.',
            ]);
        }

        $invoice->load(['customer', 'user']);
        return view('penjualan.invoices.setor_edit', compact('invoice'));
    }

    public function updateSetor(Request $request, Invoice $invoice)
    {
        if ($invoice->status_pembayaran !== 'paid') {
            return redirect()->route('invoices.setor')->withErrors([
                'status_setor' => 'Setor hanya dapat dicatat setelah invoice berstatus lunas.',
            ]);
        }

        // VALIDASI BARU: Status "sudah" wajib ada bukti setor
        $request->validate([
            'status_setor' => 'required|in:belum,sudah',
            'bukti_setor' => [
                function ($attribute, $value, $fail) use ($request, $invoice) {
                    $statusSetor = $request->input('status_setor');

                    // Jika status "sudah", wajib ada bukti (baik upload baru atau sudah ada)
                    if ($statusSetor === 'sudah') {
                        $hasNewFile = $request->hasFile('bukti_setor');
                        $hasExistingFile = !empty($invoice->bukti_setor);

                        if (!$hasNewFile && !$hasExistingFile) {
                            $fail('Bukti setor wajib diisi jika status setor adalah "Sudah".');
                        }
                    }
                },
                'nullable',
                'image',
                'max:2048'
            ]
        ], [
            'status_setor.required' => 'Status setor wajib dipilih.',
            'status_setor.in' => 'Status setor tidak valid.',
            'bukti_setor.image' => 'Bukti setor harus berupa gambar.',
            'bukti_setor.max' => 'Ukuran bukti setor maksimal 2MB.',
        ]);

        $statusSetor = $request->input('status_setor');
        $buktiSetorPath = $invoice->bukti_setor;

        // Upload file baru jika ada
        if ($request->hasFile('bukti_setor')) {
            // Hapus file lama jika ada
            if ($invoice->bukti_setor && Storage::disk('public')->exists($invoice->bukti_setor)) {
                Storage::disk('public')->delete($invoice->bukti_setor);
            }
            $buktiSetorPath = $request->file('bukti_setor')->store('setor', 'public');
        }

        // LOGIKA BARU: Status setor "sudah" HANYA jika ada bukti setor
        if ($statusSetor === 'sudah' && !empty($buktiSetorPath)) {
            $invoice->update([
                'status_setor' => 'sudah',
                'bukti_setor' => $buktiSetorPath,
                'tanggal_setor' => now()->toDateString(),
            ]);
        } elseif ($statusSetor === 'belum') {
            // Jika diubah ke "belum", tetap simpan bukti setor jika ada (untuk history)
            $invoice->update([
                'status_setor' => 'belum',
                'bukti_setor' => $buktiSetorPath,
                'tanggal_setor' => null,
            ]);
        }

        return redirect()->route('invoices.setor')->with('success', 'Setor berhasil diperbarui.');
    }
}
