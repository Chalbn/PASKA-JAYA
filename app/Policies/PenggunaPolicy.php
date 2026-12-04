<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RolePengguna;
use App\Models\User;

/**
 * Otorisasi Manajemen Pengguna (F03):
 *  - Admin dapat mengelola semua role KECUALI Owner (Owner tidak dapat diubah/dinonaktifkan/dihapus oleh Admin).
 *  - Owner dapat mengelola akun Kasir dan Karyawan.
 *  - Aksi destruktif terhadap akun sendiri tetap ditolak.
 */
class PenggunaPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasRole(RolePengguna::Admin) || $actor->hasRole(RolePengguna::Owner);
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole(RolePengguna::Admin) || $actor->hasRole(RolePengguna::Owner);
    }

    public function update(User $actor, User $target): bool
    {
        if ($actor->hasRole(RolePengguna::Admin)) {
            return ! $target->hasRole(RolePengguna::Owner);
        }

        if ($actor->hasRole(RolePengguna::Owner)) {
            return $target->hasRole(RolePengguna::Kasir) || $target->hasRole(RolePengguna::Karyawan);
        }

        return false;
    }

    public function ubahRole(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return false;
        }

        if ($actor->hasRole(RolePengguna::Admin)) {
            return ! $target->hasRole(RolePengguna::Owner);
        }

        if ($actor->hasRole(RolePengguna::Owner)) {
            return $target->hasRole(RolePengguna::Kasir) || $target->hasRole(RolePengguna::Karyawan);
        }

        return false;
    }

    public function ubahStatus(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return false;
        }

        if ($actor->hasRole(RolePengguna::Admin)) {
            return ! $target->hasRole(RolePengguna::Owner);
        }

        if ($actor->hasRole(RolePengguna::Owner)) {
            return $target->hasRole(RolePengguna::Kasir) || $target->hasRole(RolePengguna::Karyawan);
        }

        return false;
    }

    public function delete(User $actor, User $target): bool
    {
        if ($actor->is($target)) {
            return false;
        }

        if ($actor->hasRole(RolePengguna::Admin)) {
            return ! $target->hasRole(RolePengguna::Owner);
        }

        if ($actor->hasRole(RolePengguna::Owner)) {
            return $target->hasRole(RolePengguna::Kasir) || $target->hasRole(RolePengguna::Karyawan);
        }

        return false;
    }
}
