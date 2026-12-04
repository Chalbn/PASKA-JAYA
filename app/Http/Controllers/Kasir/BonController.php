<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kasir;

use App\Enums\RolePengguna;
use App\Enums\StatusPengguna;
use App\Http\Controllers\Controller;
use App\Models\Barang;
use App\Models\BonPiutang;
use App\Models\User;
use App\Services\BonService;
use App\Services\RoleNotificationService;
use App\Support\ActivityLogger;
use App\Support\NomorHp;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class BonController extends Controller
{
    public function create(): View
    {
        $masterItems = Barang::query()
            ->selectRingkas()
            ->orderBy('nama_barang')
            ->get();

        return view('kasir.catat-bon', compact('masterItems'));
    }

    public function index(Request $request): View|JsonResponse
    {
        $filterStatus = (string) $request->input('filterStatus', $request->input('status_bayar', 'semua'));
        $search = trim((string) $request->input('search', ''));

        $query = BonPiutang::query()
            ->selectRingkas()
            ->with([
                'pelanggan:id,nama,no_hp,alamat',
                'penjualan:id,kode_transaksi,pelanggan_id,nama_pelanggan,total',
                'penjualan.pelanggan:id,nama,no_hp',
                'penjualan.detailPenjualan:id,penjualan_id,barang_id,nama_barang,satuan,jumlah,harga_satuan,subtotal',
                'penjualan.detailPenjualan.masterItem:id,nama_barang,satuan',
                'pengiriman:id,bon_id,karyawan_id,status',
                'pengiriman.karyawan:id,nama',
            ]);

        if (in_array($filterStatus, ['belum_lunas', 'lunas'], true)) {
            $query->where('status_bayar', $filterStatus);
        }

        if ($search !== '') {
            $pola = '%' . $search . '%';
            $query->where(function ($sub) use ($pola): void {
                $sub->where('kode_bon', 'like', $pola)
                    ->orWhereHas('pelanggan', fn ($q) => $q->where('nama', 'like', $pola))
                    ->orWhereHas('penjualan', fn ($q) => $q->where('nama_pelanggan', 'like', $pola));
            });
        }

        $daftarBon = $query->orderByDesc('id')->paginate(10)->withQueryString();

        $daftarKaryawan = User::query()
            ->select(['id', 'nama'])
            ->whereHas('role', fn ($q) => $q->where('nama', RolePengguna::Karyawan->value))
            ->where('status', StatusPengguna::Aktif->value)
            ->orderBy('nama')
            ->get();

        $piutangAktif = collect();
        try {
            $piutangAktif = DB::table('v_piutang_aktif')->get();
        } catch (Throwable) {
            // Fallback bila view belum ada
        }

        if ($request->wantsJson()) {
            return response()->json([
                'daftarBon' => $daftarBon,
                'piutangAktif' => $piutangAktif,
            ]);
        }

        return view('kasir.daftar-bon', compact(
            'daftarBon',
            'piutangAktif',
            'filterStatus',
            'search',
            'daftarKaryawan'
        ));
    }

    public function store(Request $request, BonService $bonService): JsonResponse|RedirectResponse
    {
        if ($request->filled('tanggal') && ! $request->filled('tanggal_bon')) {
            $request->merge(['tanggal_bon' => $request->input('tanggal')]);
        }
        if ($request->filled('kontak') && ! $request->filled('no_hp')) {
            $request->merge(['no_hp' => $request->input('kontak')]);
        }

        $validated = $request->validate([
            'nama_pelanggan' => ['required', 'string', 'max:120'],
            'no_hp' => ['required', 'string', 'max:20'],
            'alamat' => ['nullable', 'string'],
            'tanggal_bon' => ['required', 'date'],
            'jatuh_tempo' => ['nullable', 'date', 'after_or_equal:tanggal_bon'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.barang_id' => ['nullable', 'integer', 'exists:barang,id'],
            'items.*.master_item_id' => ['nullable', 'integer', 'exists:barang,id'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
        ]);

        $noHp = ! empty($validated['no_hp']) ? NomorHp::normalisasi((string) $validated['no_hp']) : null;
        $alamat = ! empty($validated['alamat']) ? trim((string) $validated['alamat']) : null;
        $jatuhTempo = ! empty($validated['jatuh_tempo'])
            ? $validated['jatuh_tempo']
            : \Carbon\Carbon::parse($validated['tanggal_bon'])->addDays(30)->toDateString();

        $normalizedItems = collect($validated['items'])->map(fn ($row) => [
            'barang_id' => (int) ($row['barang_id'] ?? $row['master_item_id'] ?? 0),
            'jumlah' => (int) $row['jumlah'],
        ])->values()->all();

        try {
            $bonId = $this->simpanBonViaProcedureOrTransaction(
                trim($validated['nama_pelanggan']),
                $noHp,
                $alamat,
                $validated['tanggal_bon'],
                $jatuhTempo,
                (int) Auth::id(),
                $normalizedItems,
            );
        } catch (QueryException $e) {
            $msg = $this->dbErrorMessage($e);
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->withInput()->with('error', $msg);
        }

        try {
            $notif = app(RoleNotificationService::class);
            $notif->syncForRole('owner');
            $notif->syncForRole('kasir');
        } catch (Throwable) {
            // Sinkronisasi notifikasi aman
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Bon berhasil dicatat.',
                'bon_id' => $bonId,
            ], 201);
        }

        return redirect()->route('kasir.daftar-bon')->with('success', 'Bon berhasil dicatat! Status awal: Belum Dikirim.');
    }

    /**
     * @param  array<int, array{barang_id: int, jumlah: int}>  $normalizedItems
     */
    private function simpanBonViaProcedureOrTransaction(
        string $namaPelanggan,
        ?string $noHp,
        ?string $alamat,
        string $tanggalBon,
        ?string $jatuhTempo,
        int $userId,
        array $normalizedItems,
    ): int {
        try {
            $hasil = DB::select('CALL sp_catat_bon(?, ?, ?, ?, ?, ?, ?)', [
                $namaPelanggan,
                $noHp,
                $alamat,
                $tanggalBon,
                $jatuhTempo,
                $userId,
                json_encode($normalizedItems, JSON_THROW_ON_ERROR),
            ]);

            return (int) ($hasil[0]->bon_id ?? 0);
        } catch (QueryException $e) {
            // Fallback aman bila migrasi sp_catat_bon belum dijalankan (MySQL error 1305: PROCEDURE does not exist)
            $code = (int) ($e->errorInfo[1] ?? 0);
            if ($code !== 1305) {
                throw $e;
            }
        }

        $bonId = DB::transaction(function () use ($namaPelanggan, $noHp, $alamat, $tanggalBon, $jatuhTempo, $userId, $normalizedItems): int {
            $pelangganId = (int) DB::table('pelanggan')->insertGetId([
                'nama' => $namaPelanggan,
                'no_hp' => $noHp,
                'alamat' => $alamat,
            ]);

            $barangIds = collect($normalizedItems)->pluck('barang_id')->all();
            $master = DB::table('barang')
                ->select(['id', 'nama_barang', 'satuan', 'harga_jual'])
                ->whereIn('id', $barangIds)
                ->whereNull('deleted_at')
                ->get()
                ->keyBy('id');

            $aggregated = [];
            foreach ($normalizedItems as $row) {
                $bid = $row['barang_id'];
                $aggregated[$bid] = ($aggregated[$bid] ?? 0) + $row['jumlah'];
            }

            $total = 0;
            $barisDetail = [];

            foreach ($aggregated as $barangId => $jumlah) {
                $item = $master->get($barangId);
                abort_if($item === null, 422, 'Barang tidak ditemukan.');

                $harga = (int) $item->harga_jual;
                $subtotal = $jumlah * $harga;
                $total += $subtotal;

                $barisDetail[] = [
                    'barang_id' => $item->id,
                    'nama_barang' => $item->nama_barang,
                    'satuan' => $item->satuan,
                    'jumlah' => $jumlah,
                    'harga_satuan' => $harga,
                    'subtotal' => $subtotal,
                ];
            }

            // kode_transaksi = null agar trigger trg_t10_penjualan_bi_kode menghasilkan TRX-xxxx (<= 20 karakter)
            $penjualanId = (int) DB::table('penjualan')->insertGetId([
                'kode_transaksi' => null,
                'tipe' => 'bon',
                'pelanggan_id' => $pelangganId,
                'nama_pelanggan' => $namaPelanggan,
                'metode_bayar' => null,
                'total' => $total,
                'user_id' => $userId,
                'waktu_transaksi' => now('Asia/Jakarta'),
            ]);

            foreach ($barisDetail as $detail) {
                $detail['penjualan_id'] = $penjualanId;
                DB::table('detail_penjualan')->insert($detail);
            }

            // kode_bon = null agar trigger trg_t4_bon_piutang_bi menghasilkan BON-xxxx secara aman
            return (int) DB::table('bon_piutang')->insertGetId([
                'kode_bon' => null,
                'penjualan_id' => $penjualanId,
                'pelanggan_id' => $pelangganId,
                'alamat_pengantaran' => $alamat,
                'tanggal_bon' => $tanggalBon,
                'jatuh_tempo' => $jatuhTempo,
                'total_tagihan' => $total,
                'total_terbayar' => 0,
                'status_bayar' => 'belum_lunas',
                'dibuat_oleh' => $userId,
            ]);
        });

        ActivityLogger::log(
            'tambah',
            'bon',
            "Mencatat bon piutang baru atas nama {$namaPelanggan}",
            $bonId
        );

        return $bonId;
    }

    public function show(int $id): JsonResponse
    {
        $sets = $this->callMultiResultProcedure($this->reportConnection(), 'CALL sp_detail_bon(?)', [$id]);
        abort_if(empty($sets[0]), 404, 'Bon tidak ditemukan.');

        $statusDb = DB::selectOne('SELECT fn_sisa_bon(?) AS sisa, fn_status_bon(?) AS status', [$id, $id]);

        return response()->json([
            'bon' => $sets[0][0],
            'items' => $sets[1] ?? [],
            'log_pengiriman' => $sets[2] ?? [],
            'pembayaran' => $sets[3] ?? [],
            'sisa_terkini' => $statusDb?->sisa,
            'status_terkini' => $statusDb?->status,
        ]);
    }

    public function kirim(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'karyawan_id' => ['required', 'integer', 'exists:users,id'],
            'jadwal_kirim' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $hasil = DB::select('CALL sp_kirim_bon(?, ?, ?, ?, ?)', [
                $id,
                $validated['karyawan_id'],
                $validated['jadwal_kirim'] ?? null,
                $validated['catatan'] ?? null,
                Auth::id(),
            ]);
        } catch (QueryException $e) {
            $msg = $this->dbErrorMessage($e);
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        try {
            app(RoleNotificationService::class)->syncForRole('karyawan', (int) $validated['karyawan_id']);
        } catch (Throwable) {
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Bon berhasil dikirim ke karyawan.',
                'pengiriman_id' => $hasil[0]->pengiriman_id ?? null,
            ]);
        }

        return back()->with('success', 'Bon berhasil dikirim ke karyawan.');
    }

    public function batalkanPengiriman(Request $request, int $pengirimanId): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'alasan' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            DB::statement('CALL sp_batalkan_pengiriman(?, ?, ?)', [
                $pengirimanId,
                Auth::id(),
                $validated['alasan'] ?? null,
            ]);
        } catch (QueryException $e) {
            $msg = $this->dbErrorMessage($e);
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Pengiriman dibatalkan dan stok barang telah dikembalikan.']);
        }

        return back()->with('success', 'Pengiriman dibatalkan dan stok barang telah dikembalikan.');
    }

    public function gantiKaryawan(Request $request, int $pengirimanId): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'karyawan_baru_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        try {
            DB::statement('CALL sp_ganti_karyawan(?, ?, ?)', [
                $pengirimanId,
                $validated['karyawan_baru_id'],
                Auth::id(),
            ]);
        } catch (QueryException $e) {
            $msg = $this->dbErrorMessage($e);
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        try {
            app(RoleNotificationService::class)->syncForRole('karyawan', (int) $validated['karyawan_baru_id']);
        } catch (Throwable) {
        }

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Karyawan pengantar berhasil diganti.']);
        }

        return back()->with('success', 'Karyawan pengantar berhasil diganti.');
    }

    public function kirimPeringatan(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'no_hp' => ['required', 'string', 'max:20'],
            'pesan' => ['required', 'string', 'max:1000'],
        ]);

        $bon = BonPiutang::query()->with('pelanggan')->findOrFail($id);
        $noHpNormal = NomorHp::normalisasi($validated['no_hp']);

        if ($bon->pelanggan) {
            $bon->pelanggan->update(['no_hp' => $noHpNormal]);
        }

        ActivityLogger::log(
            'peringatan_wa',
            'bon',
            "Mengirim peringatan piutang {$bon->kode_bon} ke {$noHpNormal}",
            $bon->id
        );

        return back()->with('success', "Peringatan piutang {$bon->kode_bon} dicatat dan diarahkan ke WhatsApp.");
    }

    public function bayar(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'jumlah' => ['nullable', 'integer', 'min:1'],
            'metode' => ['required', Rule::in(['cash', 'transfer'])],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $hasil = DB::select('CALL sp_bayar_bon(?, ?, ?, ?, ?)', [
                $id,
                $validated['jumlah'] ?? null,
                $validated['metode'],
                $validated['catatan'] ?? null,
                Auth::id(),
            ]);
        } catch (QueryException $e) {
            $msg = $this->dbErrorMessage($e);
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        try {
            $notif = app(RoleNotificationService::class);
            $notif->syncForRole('owner');
            $notif->syncForRole('kasir');
        } catch (Throwable) {
            // Sinkronisasi notifikasi aman
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Pembayaran bon berhasil dicatat.',
                'data' => $hasil[0] ?? null,
            ]);
        }

        return back()->with('success', 'Pembayaran bon berhasil dicatat.');
    }

    public function cetakFaktur(int $id): Response
    {
        $bon = BonPiutang::query()
            ->selectRingkas()
            ->with(['pelanggan:id,nama,no_hp,alamat', 'penjualan.detailPenjualan', 'pembuatBon:id,nama', 'pembayaran'])
            ->findOrFail($id);

        $pdf = Pdf::loadView('exports.faktur-bon-pdf', [
            'bon' => $bon,
        ])->setPaper('a4', 'portrait');

        $namaFile = 'faktur-' . ($bon->kode_bon ?: $bon->id) . '.pdf';

        return $pdf->stream($namaFile);
    }
}
