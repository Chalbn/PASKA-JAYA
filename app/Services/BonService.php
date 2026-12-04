<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\BonPiutang;
use App\Models\DetailPenjualan;
use App\Models\Pelanggan;
use App\Models\Penjualan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BonService
{
    public function buat(array $data): BonPiutang
    {
        return DB::transaction(function () use ($data): BonPiutang {
            $pelanggan = Pelanggan::firstOrCreate(
                ['nama' => trim((string) $data['nama_pelanggan'])],
                [
                    'alamat' => $data['alamat'] ?? null,
                    'no_hp' => $data['no_hp'] ?? $data['kontak'] ?? null,
                ]
            );

            $tanggal = $data['tanggal_bon'] ?? $data['tanggal'] ?? Carbon::now()->toDateString();

            $totalNominal = collect($data['items'])->sum(function ($item) {
                return (int) $item['jumlah'] * (int) $item['harga_satuan'];
            });

            $penjualan = Penjualan::create([
                'kode_transaksi' => null,
                'tipe' => 'bon',
                'pelanggan_id' => $pelanggan->id,
                'nama_pelanggan' => $pelanggan->nama,
                'metode_bayar' => null,
                'total' => $totalNominal,
                'user_id' => Auth::id(),
                'waktu_transaksi' => now('Asia/Jakarta'),
            ]);

            foreach ($data['items'] as $item) {
                $barangId = (int) ($item['barang_id'] ?? $item['master_item_id']);
                $barangModel = Barang::query()->select(['id', 'nama_barang', 'satuan'])->find($barangId);

                DetailPenjualan::create([
                    'penjualan_id' => $penjualan->id,
                    'barang_id' => $barangId,
                    'nama_barang' => $item['nama_barang'] ?? $barangModel?->nama_barang ?? 'Barang',
                    'satuan' => $barangModel ? $barangModel->satuan : 'pcs',
                    'jumlah' => (int) $item['jumlah'],
                    'harga_satuan' => (int) $item['harga_satuan'],
                    'subtotal' => (int) $item['jumlah'] * (int) $item['harga_satuan'],
                ]);
            }

            $jatuhTempo = $data['jatuh_tempo'] ?? Carbon::parse($tanggal)->addDays(30)->toDateString();

            return BonPiutang::create([
                'kode_bon' => null,
                'penjualan_id' => $penjualan->id,
                'pelanggan_id' => $pelanggan->id,
                'alamat_pengantaran' => $data['alamat'] ?? null,
                'tanggal_bon' => $tanggal,
                'jatuh_tempo' => $jatuhTempo,
                'total_tagihan' => $totalNominal,
                'total_terbayar' => 0,
                'status_bayar' => 'belum_lunas',
                'dibuat_oleh' => Auth::id(),
            ]);
        });
    }
}