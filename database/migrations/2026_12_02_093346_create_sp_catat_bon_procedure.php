<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('DROP PROCEDURE IF EXISTS sp_catat_bon');
        DB::unprepared("
            CREATE PROCEDURE sp_catat_bon(
                IN p_nama_pelanggan VARCHAR(150),
                IN p_no_hp VARCHAR(20),
                IN p_alamat TEXT,
                IN p_tanggal_bon DATE,
                IN p_jatuh_tempo DATE,
                IN p_user_id BIGINT UNSIGNED,
                IN p_items JSON
            )
            BEGIN
                DECLARE v_pelanggan_id BIGINT UNSIGNED;
                DECLARE v_penjualan_id BIGINT UNSIGNED;
                DECLARE v_bon_id BIGINT UNSIGNED;
                DECLARE v_total DECIMAL(14,2) DEFAULT 0;
                DECLARE v_item_count INT DEFAULT 0;
                DECLARE v_invalid_count INT DEFAULT 0;
                DECLARE EXIT HANDLER FOR SQLEXCEPTION
                BEGIN
                    ROLLBACK;
                    RESIGNAL;
                END;

                IF p_nama_pelanggan IS NULL OR TRIM(p_nama_pelanggan) = '' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nama pelanggan wajib diisi';
                END IF;

                IF p_items IS NULL OR JSON_LENGTH(p_items) = 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Daftar barang bon tidak boleh kosong';
                END IF;

                START TRANSACTION;

                SELECT COUNT(*),
                       SUM(CASE WHEN b.id IS NULL OR jt.jumlah <= 0 THEN 1 ELSE 0 END),
                       COALESCE(SUM(jt.jumlah * b.harga_jual), 0)
                INTO v_item_count, v_invalid_count, v_total
                FROM JSON_TABLE(
                    p_items,
                    '\$[*]' COLUMNS (
                        barang_id BIGINT UNSIGNED PATH '\$.barang_id',
                        jumlah INT PATH '\$.jumlah'
                    )
                ) AS jt
                LEFT JOIN barang b ON b.id = jt.barang_id AND b.deleted_at IS NULL;

                IF v_item_count = 0 OR v_invalid_count > 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Satu atau lebih barang tidak valid atau tidak ditemukan';
                END IF;

                INSERT INTO pelanggan (nama, no_hp, alamat)
                VALUES (TRIM(p_nama_pelanggan), NULLIF(TRIM(COALESCE(p_no_hp, '')), ''), NULLIF(TRIM(COALESCE(p_alamat, '')), ''));
                SET v_pelanggan_id = LAST_INSERT_ID();

                -- kode_transaksi dibiarkan NULL agar trigger trg_t10_penjualan_bi_kode mengisi TRX-xxxx (<= 20 karakter)
                INSERT INTO penjualan (kode_transaksi, tipe, pelanggan_id, nama_pelanggan, metode_bayar, total, user_id, waktu_transaksi)
                VALUES (NULL, 'bon', v_pelanggan_id, TRIM(p_nama_pelanggan), NULL, v_total, p_user_id, NOW());
                SET v_penjualan_id = LAST_INSERT_ID();

                INSERT INTO detail_penjualan (penjualan_id, barang_id, nama_barang, satuan, jumlah, harga_satuan, subtotal)
                SELECT v_penjualan_id, b.id, b.nama_barang, b.satuan, SUM(jt.jumlah), b.harga_jual, SUM(jt.jumlah) * b.harga_jual
                FROM JSON_TABLE(
                    p_items,
                    '\$[*]' COLUMNS (
                        barang_id BIGINT UNSIGNED PATH '\$.barang_id',
                        jumlah INT PATH '\$.jumlah'
                    )
                ) AS jt
                JOIN barang b ON b.id = jt.barang_id AND b.deleted_at IS NULL
                GROUP BY b.id, b.nama_barang, b.satuan, b.harga_jual;

                -- kode_bon dibiarkan NULL agar trigger trg_t4_bon_piutang_bi mengisi BON-xxxx secara aman
                INSERT INTO bon_piutang (kode_bon, penjualan_id, pelanggan_id, alamat_pengantaran, tanggal_bon, jatuh_tempo, total_tagihan, total_terbayar, status_bayar, dibuat_oleh)
                VALUES (NULL, v_penjualan_id, v_pelanggan_id, NULLIF(TRIM(COALESCE(p_alamat, '')), ''), p_tanggal_bon, p_jatuh_tempo, v_total, 0, 'belum_lunas', p_user_id);
                SET v_bon_id = LAST_INSERT_ID();

                CALL sp_catat_aktivitas(
                    p_user_id,
                    'tambah',
                    'bon',
                    v_bon_id,
                    CONCAT('Mencatat bon piutang baru atas nama ', TRIM(p_nama_pelanggan)),
                    NULL,
                    NULL
                );

                COMMIT;

                SELECT v_bon_id AS bon_id;
            END
        ");
    }

    public function down(): void
    {
        DB::unprepared('DROP PROCEDURE IF EXISTS sp_catat_bon');
    }
};
