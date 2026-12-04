<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RolePengguna;
use App\Enums\StatusPengguna;
use App\Models\Role;
use App\Models\User;
use App\Services\Concerns\HandlesDatabaseExceptions;
use App\Support\NomorHp;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Operasi Manajemen Pengguna (Admin & Owner).
 *
 * Aturan yang dijaga:
 *  - Admin tidak boleh mengubah data, role, status, atau menghapus akun Owner;
 *  - Owner hanya boleh membuat, mengubah, menonaktifkan, atau menghapus akun Kasir & Karyawan;
 *  - Aktor tidak boleh mengubah role / menonaktifkan / menghapus akunnya sendiri;
 *  - Admin aktif terakhir tidak boleh kehilangan statusnya;
 *  - Setiap perubahan dicatat ke `activity_logs` tanpa menyimpan password.
 */
class PenggunaService
{
    use HandlesDatabaseExceptions;

    private const PESAN_ADMIN_TERAKHIR = 'Admin aktif terakhir tidak dapat diubah role-nya, dinonaktifkan, atau dihapus.';

    public function __construct(private readonly ActivityLogService $audit) {}

    /**
     * @param  array{nama: string, email: string, no_hp?: ?string, role: string, password: string}  $data
     *
     * @throws DomainException
     */
    public function buat(User $actor, array $data): User
    {
        if ($actor->hasRole(RolePengguna::Owner)
            && ! in_array($data['role'], [RolePengguna::Kasir->value, RolePengguna::Karyawan->value], true)) {
            throw new DomainException('Owner hanya dapat membuat akun dengan role Kasir atau Karyawan.');
        }

        $role = Role::query()->where('nama', $data['role'])->firstOrFail();
        $noHp = $this->normalisasiNoHp($data['no_hp'] ?? null);

        try {
            return $this->executeWithExceptionHandling(fn (): User => DB::transaction(function () use ($actor, $data, $role, $noHp): User {
                $user = User::create([
                    'role_id' => $role->id,
                    'nama' => $data['nama'],
                    'email' => $data['email'],
                    'no_hp' => $noHp,
                    'password' => $data['password'],
                    'status' => StatusPengguna::Aktif,
                    'email_verified_at' => now(),
                ]);

                $this->audit->catat(
                    'tambah',
                    'pengguna',
                    "Menambah pengguna {$user->nama} ({$role->nama})",
                    $actor,
                    $user->id,
                    null,
                    ['nama' => $user->nama, 'email' => $user->email, 'no_hp' => $noHp, 'role' => $role->nama, 'status' => 'aktif'],
                );

                return $user;
            }));
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('Email atau nomor HP sudah terdaftar.');
        }
    }

    /**
     * Perbarui data pengguna. Kunci `role` bersifat opsional; `password` kosong berarti tidak diubah.
     *
     * @param  array{nama: string, email: string, no_hp?: ?string, role?: ?string, password?: ?string}  $data
     *
     * @throws DomainException
     */
    public function perbarui(User $actor, User $target, array $data): User
    {
        $roleLama = (string) $target->role?->nama;
        $roleBaru = ! empty($data['role']) ? RolePengguna::from($data['role']) : null;
        $ubahRole = $roleBaru !== null && $roleBaru->value !== $roleLama;
        $passwordBaru = ! empty($data['password']) ? (string) $data['password'] : null;

        $this->pastikanBolehKelola($actor, $target, 'mengubah data', $ubahRole ? $roleBaru : null);

        if ($ubahRole) {
            $this->pastikanBukanDiriSendiri($actor, $target, 'mengubah role');
            $this->pastikanBukanAdminTerakhir($target);
        }

        if ($passwordBaru !== null && $actor->is($target)) {
            throw new DomainException('Ubah password akun sendiri melalui halaman Profil.');
        }

        $noHp = $this->normalisasiNoHp($data['no_hp'] ?? null);

        $dataLama = ['nama' => $target->nama, 'email' => $target->email, 'no_hp' => $target->no_hp, 'role' => $roleLama];

        $atribut = ['nama' => $data['nama'], 'email' => $data['email'], 'no_hp' => $noHp];

        if ($ubahRole) {
            $atribut['role_id'] = Role::query()->where('nama', $roleBaru->value)->firstOrFail()->id;
        }

        if ($passwordBaru !== null) {
            $atribut['password'] = $passwordBaru;
        }

        try {
            $this->executeWithExceptionHandling(fn () => DB::transaction(function () use ($actor, $target, $atribut, $dataLama, $roleBaru, $ubahRole, $passwordBaru, $noHp): void {
                $target->update($atribut);

                $this->audit->catat(
                    'ubah',
                    'pengguna',
                    "Memperbarui pengguna {$target->nama}",
                    $actor,
                    $target->id,
                    $dataLama,
                    [
                        'nama' => $target->nama,
                        'email' => $target->email,
                        'no_hp' => $noHp,
                        'role' => $ubahRole ? $roleBaru->value : $dataLama['role'],
                        'password_diubah' => $passwordBaru !== null,
                    ],
                );
            }));
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('Email atau nomor HP sudah terdaftar.');
        }

        return $target->unsetRelation('role');
    }

    /**
     * Ubah role langsung (dropdown pada tabel).
     *
     * @throws DomainException
     */
    public function ubahRole(User $actor, User $target, RolePengguna $roleBaru): void
    {
        $roleLama = (string) $target->role?->nama;

        if ($roleBaru->value === $roleLama) {
            return;
        }

        $this->pastikanBukanDiriSendiri($actor, $target, 'mengubah role');
        $this->pastikanBolehKelola($actor, $target, 'mengubah role', $roleBaru);
        $this->pastikanBukanAdminTerakhir($target);

        $roleId = Role::query()->where('nama', $roleBaru->value)->firstOrFail()->id;

        $this->executeWithExceptionHandling(fn () => DB::transaction(function () use ($actor, $target, $roleId, $roleLama, $roleBaru): void {
            $target->update(['role_id' => $roleId]);

            $this->audit->catat(
                'ubah',
                'pengguna',
                "Mengubah role {$target->nama} dari {$roleLama} menjadi {$roleBaru->value}",
                $actor,
                $target->id,
                ['role' => $roleLama],
                ['role' => $roleBaru->value],
            );
        }));

        $target->unsetRelation('role');
    }

    /**
     * Aktifkan / nonaktifkan akun.
     *
     * @throws DomainException
     */
    public function ubahStatus(User $actor, User $target, StatusPengguna $statusBaru): void
    {
        if ($target->status === $statusBaru) {
            return;
        }

        $this->pastikanBukanDiriSendiri($actor, $target, 'mengubah status');
        $this->pastikanBolehKelola($actor, $target, 'mengubah status');

        if ($statusBaru === StatusPengguna::Nonaktif) {
            $this->pastikanBukanAdminTerakhir($target);
        }

        $statusLama = $target->status->value;

        $this->executeWithExceptionHandling(fn () => DB::transaction(function () use ($actor, $target, $statusBaru, $statusLama): void {
            $target->update(['status' => $statusBaru]);

            $this->audit->catat(
                'ubah',
                'pengguna',
                ($statusBaru === StatusPengguna::Aktif ? 'Mengaktifkan' : 'Menonaktifkan')." pengguna {$target->nama}",
                $actor,
                $target->id,
                ['status' => $statusLama],
                ['status' => $statusBaru->value],
            );
        }));
    }

    /**
     * Hapus akun (soft delete; riwayat transaksi tetap utuh).
     *
     * @throws DomainException
     */
    public function hapus(User $actor, User $target): void
    {
        $this->pastikanBukanDiriSendiri($actor, $target, 'menghapus');
        $this->pastikanBolehKelola($actor, $target, 'menghapus');
        $this->pastikanBukanAdminTerakhir($target);

        $dataLama = ['nama' => $target->nama, 'email' => $target->email, 'role' => $target->role?->nama];

        $this->executeWithExceptionHandling(fn () => DB::transaction(function () use ($actor, $target, $dataLama): void {
            $this->audit->catat('hapus', 'pengguna', "Menghapus pengguna {$target->nama}", $actor, $target->id, $dataLama, null);

            $target->delete();
        }));
    }

    /**
     * True bila target adalah satu-satunya admin aktif.
     */
    public function adalahAdminAktifTerakhir(User $target): bool
    {
        if (! $target->hasRole(RolePengguna::Admin) || ! $target->isAktif()) {
            return false;
        }

        return ! User::query()
            ->whereHas('role', fn ($q) => $q->where('nama', RolePengguna::Admin->value))
            ->where('status', StatusPengguna::Aktif->value)
            ->whereKeyNot($target->getKey())
            ->exists();
    }

    private function pastikanBolehKelola(User $actor, User $target, string $aksi, ?RolePengguna $roleBaru = null): void
    {
        if ($actor->hasRole(RolePengguna::Admin) && $target->hasRole(RolePengguna::Owner)) {
            throw new DomainException("Admin tidak diperbolehkan {$aksi} akun Owner.");
        }

        if ($actor->hasRole(RolePengguna::Owner)) {
            if (! $target->hasRole(RolePengguna::Kasir) && ! $target->hasRole(RolePengguna::Karyawan)) {
                throw new DomainException("Owner hanya dapat {$aksi} akun Kasir atau Karyawan.");
            }

            if ($roleBaru !== null && ! in_array($roleBaru, [RolePengguna::Kasir, RolePengguna::Karyawan], true)) {
                throw new DomainException('Owner hanya dapat menetapkan role Kasir atau Karyawan.');
            }
        }
    }

    private function pastikanBukanDiriSendiri(User $actor, User $target, string $aksi): void
    {
        if ($actor->is($target)) {
            throw new DomainException("Anda tidak dapat {$aksi} akun sendiri.");
        }
    }

    private function pastikanBukanAdminTerakhir(User $target): void
    {
        if ($this->adalahAdminAktifTerakhir($target)) {
            throw new DomainException(self::PESAN_ADMIN_TERAKHIR);
        }
    }

    private function normalisasiNoHp(?string $noHp): ?string
    {
        $noHp = trim((string) $noHp);

        return $noHp !== '' ? NomorHp::normalisasi($noHp) : null;
    }
}
