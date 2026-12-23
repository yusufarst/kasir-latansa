<?php

namespace App\Support;

/**
 * The audit event catalog of docs/03 §13 with the Indonesian labels of the viewer (SCR-AUDIT). The
 * viewer filters by these event names; an unknown name from an older release still shows, as itself.
 */
final class AuditCatalog
{
    /** @var array<string, array<string, string>> area label => event => label */
    private const AREAS = [
        'Masuk' => [
            'auth.login' => 'Masuk',
            'auth.login_failed' => 'Gagal masuk',
            'auth.logout' => 'Keluar',
            'auth.password_changed' => 'Kata sandi diganti',
            'auth.two_factor_changed' => 'Keamanan dua langkah diubah',
        ],
        'Pengguna' => [
            'user.created' => 'Pengguna dibuat',
            'user.updated' => 'Pengguna diubah',
            'user.password_reset' => 'Kata sandi direset',
            'user.deactivated' => 'Pengguna dinonaktifkan',
            'user.activated' => 'Pengguna diaktifkan',
            'user.pin_changed' => 'PIN diganti',
        ],
        'Katalog' => [
            'product.created' => 'Produk ditambahkan',
            'product.updated' => 'Produk diubah',
            'product.price_changed' => 'Harga produk diubah',
            'product.deactivated' => 'Produk dinonaktifkan',
            'product.activated' => 'Produk diaktifkan',
            'product.barcode_added' => 'Barcode ditambahkan',
            'product.barcode_removed' => 'Barcode dihapus',
            'product.pack_added' => 'Kemasan ditambahkan',
            'product.pack_updated' => 'Kemasan diubah',
            'product.pack_removed' => 'Kemasan dihapus',
            'product.photo_set' => 'Foto produk dipasang',
            'product.photo_removed' => 'Foto produk dihapus',
            'product.quick_registered' => 'Produk didaftarkan cepat',
            'category.created' => 'Kategori ditambahkan',
            'category.updated' => 'Kategori diubah',
            'category.deactivated' => 'Kategori dinonaktifkan',
            'category.activated' => 'Kategori diaktifkan',
            'import.completed' => 'Impor produk selesai',
        ],
        'Penjualan' => [
            'sale.completed' => 'Penjualan selesai',
            'sale.discounted' => 'Diskon diberikan',
            'sale.voided' => 'Transaksi dibatalkan',
            'sale.returned' => 'Retur penjualan',
        ],
        'Shift dan kas' => [
            'shift.opened' => 'Shift dibuka',
            'shift.counted' => 'Kas dihitung',
            'shift.recounted' => 'Kas dihitung ulang',
            'shift.resumed' => 'Kembali berjualan',
            'shift.closed' => 'Shift ditutup',
            'cash.moved' => 'Kas masuk atau keluar',
        ],
        'Stok' => [
            'stock.received' => 'Barang diterima',
            'stock.issued' => 'Barang dikeluarkan',
            'stock.receipt_cancelled' => 'Penerimaan dibatalkan',
            'stock_count.started' => 'Hitung stok dimulai',
            'stock_count.reviewed' => 'Selisih stok ditinjau',
            'stock_count.line_changed' => 'Hitungan diubah setelah ditinjau',
            'stock_count.posted' => 'Selisih stok diposting',
            'stock_count.cancelled' => 'Hitung stok dibatalkan',
        ],
        'Pengaturan' => [
            'outlet.updated' => 'Pengaturan outlet diubah',
            'payment_method.created' => 'Metode pembayaran ditambahkan',
            'payment_method.updated' => 'Metode pembayaran diubah',
            'payment_method.toggled' => 'Metode pembayaran diaktifkan atau dinonaktifkan',
            'unit.created' => 'Satuan ditambahkan',
            'unit.updated' => 'Satuan diubah',
            'numbering.raised' => 'Nomor dokumen dinaikkan',
            'schema.migrated' => 'Skema database dimigrasi',
        ],
        'Backup' => [
            'backup.key_set' => 'Kunci backup diatur',
            'backup.requested' => 'Backup manual diminta',
            'backup.downloaded' => 'Berkas backup diunduh',
            'backup.transfer' => 'Salinan backup dicatat',
        ],
        'Pemulihan' => [
            'backup.uploaded' => 'Berkas backup diunggah dari drive',
            'recovery.requested' => 'Pemulihan diminta',
            'recovery.confirmed' => 'Pemulihan dikonfirmasi',
            'recovery.cancelled' => 'Pemulihan dibatalkan',
            'recovery.completed' => 'Pemulihan selesai',
            'backup.key_kept' => 'Kunci backup sebelum pemulihan dipertahankan',
            'recovery.drill_passed' => 'Uji pemulihan lulus',
            'recovery.failed' => 'Pemulihan gagal',
            'numbering.unblocked' => 'Penomoran dibuka setelah rekonsiliasi',
        ],
        'Persetujuan' => [
            'approval.granted' => 'Persetujuan diberikan',
            'approval.failed' => 'Persetujuan gagal',
        ],
    ];

    /** @return list<string> */
    public static function events(): array
    {
        return array_keys(self::labels());
    }

    /** @return array<string, string> event => label */
    public static function labels(): array
    {
        return array_merge(...array_values(self::AREAS));
    }

    public static function label(string $event): string
    {
        return self::labels()[$event] ?? $event;
    }

    /** @return list<array{area: string, events: list<array{value: string, label: string}>}> */
    public static function groups(): array
    {
        $out = [];
        foreach (self::AREAS as $area => $events) {
            $out[] = [
                'area' => $area,
                'events' => array_map(fn (string $value, string $label) => ['value' => $value, 'label' => $label], array_keys($events), array_values($events)),
            ];
        }

        return $out;
    }
}
