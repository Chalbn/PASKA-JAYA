<x-layouts.app title="Daftar Bon" role="kasir">
    <div
        class="max-w-7xl mx-auto py-6 sm:px-6 lg:px-8"
        x-data="{
            modalKirimOpen: false,
            modalBayarOpen: false,
            modalPeringatanOpen: false,
            selectedBonId: null,
            peringatanNama: '',
            peringatanKode: '',
            peringatanNoHp: '',
            peringatanPesan: '',
            bukaModalKirim(id) {
                this.selectedBonId = id;
                this.modalKirimOpen = true;
            },
            bukaModalBayar(id) {
                this.selectedBonId = id;
                this.modalBayarOpen = true;
            },
            bukaModalPeringatan(data) {
                this.selectedBonId = data.id;
                this.peringatanNama = data.nama;
                this.peringatanKode = data.kode;
                this.peringatanNoHp = data.no_hp || '';

                const daftarBarang = (data.items || [])
                    .map((item, idx) => `${idx + 1}. ${item.nama} (${item.qty} ${item.satuan} x ${item.harga}) = ${item.subtotal}`)
                    .join('\n');

                this.peringatanPesan =
`*TOKO BAHAN BANGUNAN PASKA JAYA*
Faktur Penjualan & Piutang (Bon)

No. Bon : ${data.kode}
Tanggal : ${data.tanggal}
Kepada  : ${data.nama}
Alamat  : ${data.alamat}

*Rincian Barang:*
${daftarBarang || '-'}

Total Tagihan : ${data.total}
Sudah Dibayar : ${data.terbayar}
*Sisa Tagihan : ${data.sisa}*
Status : BELUM LUNAS

Mohon kesediaannya untuk segera melakukan pelunasan. Terima kasih.`;

                this.modalPeringatanOpen = true;
            },
            kirimViaWa() {
                let hp = (this.peringatanNoHp || '').replace(/[^0-9]/g, '');
                if (hp.startsWith('0')) hp = '62' + hp.slice(1);
                if (hp.length >= 9) {
                    window.open(`https://wa.me/${hp}?text=${encodeURIComponent(this.peringatanPesan)}`, '_blank', 'noopener,noreferrer');
                }
            }
        }"
    >
        <div class="bg-white overflow-hidden shadow-sm sm:rounded-2xl p-4 sm:p-6 border border-surface-border">
            <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-3 mb-6">
                <h2 class="text-xl sm:text-2xl font-bold text-gray-800">Daftar Bon Kasir</h2>
                <a href="{{ route('kasir.catat-bon') }}" class="inline-flex items-center justify-center gap-2 bg-primary text-white px-4 py-2 rounded-xl hover:bg-primary-deep font-semibold shadow-xs text-sm whitespace-nowrap">
                    <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                    </svg>
                    <span>Catat Bon Baru</span>
                </a>
            </div>

            <form method="GET" action="{{ route('kasir.daftar-bon') }}" class="flex flex-col md:flex-row justify-between items-stretch md:items-center mb-6 gap-4">
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('kasir.daftar-bon', ['filterStatus' => 'semua', 'search' => $search ?? '']) }}" class="px-4 py-2 rounded-xl text-xs font-semibold {{ ($filterStatus ?? 'semua') === 'semua' ? 'bg-primary text-white' : 'bg-gray-100 text-gray-700' }}">Semua</a>
                    <a href="{{ route('kasir.daftar-bon', ['filterStatus' => 'belum_lunas', 'search' => $search ?? '']) }}" class="px-4 py-2 rounded-xl text-xs font-semibold {{ ($filterStatus ?? '') === 'belum_lunas' ? 'bg-amber-500 text-white' : 'bg-gray-100 text-gray-700' }}">Belum Lunas</a>
                    <a href="{{ route('kasir.daftar-bon', ['filterStatus' => 'lunas', 'search' => $search ?? '']) }}" class="px-4 py-2 rounded-xl text-xs font-semibold {{ ($filterStatus ?? '') === 'lunas' ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-700' }}">Lunas</a>
                </div>

                <div class="w-full md:w-64">
                    <input type="hidden" name="filterStatus" value="{{ $filterStatus ?? 'semua' }}" />
                    <input type="text" name="search" value="{{ $search ?? '' }}" placeholder="Cari pelanggan / kode bon..." class="border border-surface-border rounded-xl p-2 w-full text-sm shadow-xs" />
                </div>
            </form>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 border border-surface-border rounded-xl overflow-hidden">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">No / Kode</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Pelanggan &amp; Kontak WA</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ringkasan Barang</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Total / Sisa</th>
                            <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase">Status Pembayaran</th>
                            <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase">Status Pengiriman</th>
                            <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase">Aksi Kasir</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200 text-sm">
                        @forelse($daftarBon as $bon)
                            @php
                                $statusVal = $bon->status_bayar instanceof \BackedEnum ? $bon->status_bayar->value : (string) ($bon->status_bayar ?? $bon->status_pembayaran ?? 'belum_lunas');
                                $totalTagihan = (int) ($bon->total_tagihan ?? $bon->total_nominal ?? 0);
                                $sisaTagihan = $totalTagihan - (int) $bon->total_terbayar;
                                $namaPelanggan = $bon->pelanggan?->nama ?? $bon->penjualan?->pelanggan?->nama ?? $bon->penjualan?->nama_pelanggan ?? 'Umum';
                                $noHpPelanggan = $bon->pelanggan?->no_hp ?? '';

                                $pengirimanAktif = ($bon->pengiriman ?? collect())
                                    ->sortByDesc('id')
                                    ->first(function ($p) {
                                        $st = $p->status instanceof \BackedEnum ? $p->status->value : (string) $p->status;
                                        return $st !== 'dibatalkan';
                                    });

                                $statusKirimVal = $pengirimanAktif
                                    ? ($pengirimanAktif->status instanceof \BackedEnum ? $pengirimanAktif->status->value : (string) $pengirimanAktif->status)
                                    : null;

                                $statusKirimLabel = match ($statusKirimVal) {
                                    'dikirim_ke_karyawan' => 'Terkirim ke Karyawan',
                                    'sedang_disiapkan' => 'Sedang Disiapkan',
                                    'siap_berangkat' => 'Siap Berangkat',
                                    'selesai' => 'Selesai Diantar',
                                    default => 'Belum Dikirim',
                                };

                                $statusKirimBadge = match ($statusKirimVal) {
                                    'dikirim_ke_karyawan' => 'bg-blue-100 text-blue-800',
                                    'sedang_disiapkan' => 'bg-indigo-100 text-indigo-800',
                                    'siap_berangkat' => 'bg-sky-100 text-sky-800',
                                    'selesai' => 'bg-emerald-100 text-emerald-800',
                                    default => 'bg-slate-100 text-slate-600',
                                };

                                $tanggalBon = $bon->tanggal_bon
                                    ? \Carbon\Carbon::parse($bon->tanggal_bon)->format('d/m/Y')
                                    : ($bon->created_at ? $bon->created_at->format('d/m/Y') : '-');
                                $alamatPelanggan = $bon->alamat_pengantaran ?: ($bon->pelanggan?->alamat ?: '-');
                                $rincianItems = ($bon->penjualan?->detailPenjualan ?? collect())->map(fn ($d) => [
                                    'nama' => $d->nama_barang ?? $d->masterItem?->nama_barang ?? 'Barang',
                                    'qty' => (int) $d->jumlah,
                                    'satuan' => $d->satuan ?? 'unit',
                                    'harga' => rupiah((int) $d->harga_satuan),
                                    'subtotal' => rupiah((int) $d->subtotal),
                                ])->values()->all();
                            @endphp
                            <tr>
                                <td class="px-4 py-4 whitespace-nowrap">
                                    <span class="font-bold text-gray-900">{{ $bon->kode_bon }}</span>
                                    <div class="text-xs text-gray-500">
                                        Dibuat: {{ $tanggalBon }}
                                    </div>
                                </td>
                                <td class="px-4 py-4 whitespace-nowrap">
                                    <div class="font-semibold text-gray-800">{{ $namaPelanggan }}</div>
                                    <div class="text-xs text-gray-500">
                                        {{ $noHpPelanggan !== '' ? $noHpPelanggan : 'Belum ada No. HP' }}
                                    </div>
                                </td>
                                <td class="px-4 py-4">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach(($bon->penjualan?->detailPenjualan ?? collect())->take(3) as $detail)
                                            <span class="px-2 py-1 bg-gray-100 text-gray-700 text-xs rounded">
                                                {{ $detail->nama_barang ?? $detail->masterItem?->nama_barang ?? 'Barang' }} ({{ $detail->jumlah }})
                                            </span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="px-4 py-4 whitespace-nowrap">
                                    <div class="font-bold text-gray-900">{{ rupiah($totalTagihan) }}</div>
                                    @if($statusVal !== 'lunas')
                                        <div class="text-xs text-red-600 font-semibold">Sisa: {{ rupiah($sisaTagihan) }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-4 whitespace-nowrap text-center">
                                    @if($statusVal === 'lunas')
                                        <span class="px-2.5 py-1 text-xs bg-emerald-100 text-emerald-800 rounded-full font-bold">✓ Lunas</span>
                                    @else
                                        <span class="px-2.5 py-1 text-xs bg-amber-100 text-amber-800 rounded-full font-bold">Belum Lunas</span>
                                    @endif
                                </td>
                                <td class="px-4 py-4 whitespace-nowrap text-center">
                                    <span class="inline-block px-2.5 py-1 text-xs rounded-full font-bold {{ $statusKirimBadge }}">
                                        {{ $statusKirimLabel }}
                                    </span>
                                    @if($pengirimanAktif?->karyawan?->nama)
                                        <div class="text-[11px] text-gray-500 mt-1">
                                            {{ $pengirimanAktif->karyawan->nama }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-4 py-4 whitespace-nowrap text-center">
                                    <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                                        @if(! $pengirimanAktif)
                                            <button type="button" x-on:click="bukaModalKirim({{ $bon->id }})" class="bg-blue-600 text-white px-3 py-1 rounded-lg text-xs hover:bg-blue-700 shadow-xs cursor-pointer">Kirim</button>
                                        @endif
                                        @if($statusVal !== 'lunas')
                                            <button type="button" x-on:click="bukaModalBayar({{ $bon->id }})" class="bg-emerald-600 text-white px-3 py-1 rounded-lg text-xs hover:bg-emerald-700 shadow-xs cursor-pointer">Bayar</button>
                                            <button
                                                type="button"
                                                x-on:click="bukaModalPeringatan(@js([
                                                    'id' => $bon->id,
                                                    'kode' => $bon->kode_bon,
                                                    'tanggal' => $tanggalBon,
                                                    'nama' => $namaPelanggan,
                                                    'no_hp' => $noHpPelanggan,
                                                    'alamat' => $alamatPelanggan,
                                                    'total' => rupiah($totalTagihan),
                                                    'terbayar' => rupiah((int) $bon->total_terbayar),
                                                    'sisa' => rupiah($sisaTagihan),
                                                    'items' => $rincianItems,
                                                ]))"
                                                class="bg-amber-500 text-white px-3 py-1 rounded-lg text-xs hover:bg-amber-600 font-semibold shadow-xs cursor-pointer"
                                            >
                                                Peringatan WA
                                            </button>
                                        @endif
                                        <a
                                            href="{{ route('kasir.bon.faktur', $bon->id) }}"
                                            target="_blank"
                                            class="inline-block bg-slate-100 text-slate-700 px-3 py-1 rounded-lg text-xs hover:bg-slate-200 font-semibold shadow-xs"
                                        >
                                            Faktur PDF
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-6 py-8 text-center text-gray-500">Belum ada data bon tersimpan di database.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if(method_exists($daftarBon, 'links'))
                <div class="mt-4">
                    {{ $daftarBon->links() }}
                </div>
            @endif
        </div>

        {{-- Modal Kirim ke Karyawan --}}
        <div x-show="modalKirimOpen" style="display: none;" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs">
            <div x-on:click.outside="modalKirimOpen = false" class="bg-white rounded-2xl shadow-xl max-w-md w-full p-6 space-y-4">
                <h3 class="text-base font-bold text-slate-900">Kirim Bon ke Karyawan Pengantar</h3>
                <form method="POST" x-bind:action="'{{ url('/kasir/bon') }}/' + selectedBonId + '/kirim'" class="space-y-4">
                    @csrf
                    <div>
                        @php
                            $karyawanOptions = collect($daftarKaryawan ?? [])->mapWithKeys(fn ($k) => [
                                (string) $k->id => $k->nama,
                            ])->all();
                        @endphp
                        <x-ui.select
                            name="karyawan_id"
                            label="Pilih Karyawan"
                            placeholder="-- Pilih Karyawan --"
                            :required="true"
                            :options="$karyawanOptions"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Jadwal Kirim (Opsional)</label>
                        <input type="datetime-local" name="jadwal_kirim" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Catatan Kasir</label>
                        <textarea name="catatan" rows="2" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <x-ui.button type="button" variant="outline" size="sm" x-on:click="modalKirimOpen = false">Batal</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">Kirim Sekarang</x-ui.button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Modal Bayar Bon --}}
        <div x-show="modalBayarOpen" style="display: none;" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs">
            <div x-on:click.outside="modalBayarOpen = false" class="bg-white rounded-2xl shadow-xl max-w-md w-full p-6 space-y-4">
                <h3 class="text-base font-bold text-slate-900">Catat Pembayaran Bon</h3>
                <form method="POST" x-bind:action="'{{ url('/kasir/bon') }}/' + selectedBonId + '/bayar'" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Jumlah Bayar (Rp) — kosongkan jika lunas penuh</label>
                        <input type="number" name="jumlah" min="1" placeholder="Kosongkan untuk lunas penuh" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <x-ui.select
                            name="metode"
                            label="Metode Pembayaran"
                            :required="true"
                            :searchable="false"
                            value="cash"
                            :options="[
                                'cash' => 'Cash (Tunai)',
                                'transfer' => 'Transfer Bank',
                            ]"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Catatan</label>
                        <input type="text" name="catatan" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <x-ui.button type="button" variant="outline" size="sm" x-on:click="modalBayarOpen = false">Batal</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">Simpan Pembayaran</x-ui.button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Modal Kirim Peringatan Piutang --}}
        <div x-show="modalPeringatanOpen" style="display: none;" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-xs">
            <div x-on:click.outside="modalPeringatanOpen = false" class="bg-white rounded-2xl shadow-xl max-w-lg w-full p-6 space-y-4">
                <div>
                    <h3 class="text-base font-bold text-slate-900">Kirim Peringatan Piutang</h3>
                    <p class="text-xs text-slate-500 mt-0.5">
                        Pelanggan: <span class="font-semibold text-slate-700" x-text="peringatanNama"></span> (<span x-text="peringatanKode"></span>)
                    </p>
                </div>

                <form
                    method="POST"
                    x-bind:action="'{{ url('/kasir/bon') }}/' + selectedBonId + '/peringatan'"
                    x-on:submit="kirimViaWa()"
                    class="space-y-4"
                >
                    @csrf
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Nomor WhatsApp / HP <span class="text-red-500">*</span></label>
                        <input
                            type="text"
                            name="no_hp"
                            x-model="peringatanNoHp"
                            required
                            placeholder="0812xxxxxxxx"
                            class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Pesan Peringatan <span class="text-red-500">*</span></label>
                        <textarea
                            name="pesan"
                            x-model="peringatanPesan"
                            rows="8"
                            required
                            class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-mono"
                        ></textarea>
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <x-ui.button type="button" variant="outline" size="sm" x-on:click="modalPeringatanOpen = false">Batal</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">Kirim via WhatsApp</x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.app>