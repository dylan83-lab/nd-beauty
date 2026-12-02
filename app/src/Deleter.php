<?php
declare(strict_types=1);

/**
 * Hapus data oleh admin: penjualan, reservasi, pelanggan, mutasi kas, dan pergerakan stok.
 * Setiap jenis punya pratinjau akibat (ditampilkan sebelum menghapus), teks konfirmasi yang harus diketik,
 * alasan wajib, dan jejak di log audit. Teks pratinjau memakai **tebal** sederhana (diamankan di klien).
 */
final class Deleter
{
    public const TYPES = ['sale', 'booking', 'customer', 'cash', 'stock'];
    public const STOCK_DELETABLE = ['opening', 'purchase', 'adjust'];

    public static function preview(string $type, int $id): array
    {
        return match ($type) {
            'sale' => self::pvSale($id), 'booking' => self::pvBooking($id), 'customer' => self::pvCustomer($id),
            'cash' => self::pvCash($id), 'stock' => self::pvStock($id),
            default => throw new UserError('Jenis data tidak dikenal.'),
        };
    }

    public static function run(string $type, int $id, string $reason, string $confirm): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) throw new UserError('Alasan penghapusan wajib diisi.');
        $pv = self::preview($type, $id);
        if (trim($confirm) !== $pv['label']) throw new UserError('Konfirmasi tidak cocok. Ketik ' . $pv['label'] . ' persis seperti tertulis.');
        match ($type) {
            'sale' => Pos::deleteSale($id, $reason, null),
            'booking' => self::delBooking($id, $reason),
            'customer' => self::delCustomer($id, $reason),
            'cash' => self::delCash($id, $reason),
            'stock' => self::delStock($id, $reason),
        };
        return $pv;
    }

    private static function num(float $n): string { return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ','); }

    private static function pv(string $title, string $label, string $head, ?string $sub, ?int $amount, array $effects, array $warnings = [], ?string $hint = null): array
    {
        return ['title' => $title, 'label' => $label, 'head' => $head, 'sub' => $sub, 'amount' => $amount, 'effects' => $effects, 'warnings' => $warnings, 'hint' => $hint];
    }

    // ---------------- Penjualan ----------------
    private static function saleEffects(array $p): array
    {
        $e = [];
        if ($p['cash_in']) $e[] = 'Uang masuk **' . rp($p['cash_in']) . '** (' . $p['cash_account'] . ') dihapus dari mutasi kas' . ($p['cash_refund_out'] ? ', termasuk refund keluar ' . rp($p['cash_refund_out']) : '') . '.';
        foreach ($p['stock'] as $s) $e[] = 'Stok **' . $s['name'] . '** ' . ($s['restore'] > 0 ? 'bertambah ' : 'berkurang ') . self::num(abs($s['restore'])) . '.';
        if ($p['points_change']) $e[] = 'Poin pelanggan **' . ($p['points_change'] > 0 ? '+' : '') . $p['points_change'] . '**.';
        foreach ($p['members'] as $m) $e[] = 'Keanggotaan **' . $m . '** pelanggan dicabut.';
        if ($p['refunds']) $e[] = $p['refunds'] . ' refund pada transaksi ini ikut dihapus.';
        return $e;
    }

    private static function saleWarnings(array $p): array
    {
        return $p['session_closed'] ? ['**Kas sesi #' . $p['session_id'] . ' sudah ditutup.** Ringkasan tutup kas yang lama tidak ikut berubah, sehingga selisih kas bisa tampak tidak cocok.'] : [];
    }

    private static function pvSale(int $id): array
    {
        $p = Pos::deletePreview($id);
        $e = ['Transaksi dan struknya **dihapus permanen**. Tindakan ini **tidak bisa dibatalkan**.'];
        $e = array_merge($e, self::saleEffects($p));
        if ($p['booking']) $e[] = 'Reservasi **' . $p['booking'] . '** kembali berstatus belum dibayar dan muncul lagi di antrean kasir.';
        return self::pv('Hapus transaksi ' . ($p['receipt_no'] ?: '(draf)') . '?', $p['receipt_no'] ?: 'HAPUS',
            ($p['customer'] ?: 'Umum') . ($p['paid_at'] ? ' · ' . substr($p['paid_at'], 0, 16) : ''),
            implode(' · ', array_map(fn($i) => $i['qty'] . '× ' . $i['name'], $p['items'])) . ($p['method_label'] ? ' · ' . $p['method_label'] : ''), $p['total'], $e, self::saleWarnings($p),
            'Uang sudah diterima dan perlu dikembalikan ke pelanggan? Pakai **Refund** (di Kasir), bukan hapus — refund meninggalkan jejak keuangan. Hapus hanya untuk transaksi uji atau salah catat.');
    }

    // ---------------- Reservasi ----------------
    private static function pvBooking(int $id): array
    {
        $b = Booking::get($id);
        if (!$b) throw new UserError('Reservasi tidak ditemukan atau sudah dihapus.');
        $e = ['Reservasi **' . $b['code'] . '** dihapus permanen beserta riwayatnya; jadwal (slot) dibebaskan.'];
        $w = [];
        $sale = DB::one('SELECT id, receipt_no, paid_at FROM sales WHERE booking_id=?', [$id]);
        if ($sale) {
            if ($sale['paid_at'] === null) $e[] = 'Transaksi draf (belum dibayar) milik reservasi ini ikut dihapus.';
            else {
                $p = Pos::deletePreview((int)$sale['id']);
                $e[] = 'Transaksi **' . $p['receipt_no'] . '** (' . rp($p['total']) . ') ikut dihapus, dengan akibat:';
                foreach (self::saleEffects($p) as $x) $e[] = '↳ ' . $x;
                $w = self::saleWarnings($p);
            }
        }
        foreach (DB::all("SELECT p.name, p.unit, SUM(-m.qty) AS qty FROM stock_moves m JOIN products p ON p.id=m.product_id WHERE m.ref_type='booking' AND m.ref_id=? GROUP BY p.name, p.unit", [$id]) as $m) {
            $e[] = 'Pemakaian bahan **' . $m['name'] . '** (' . self::num((float)$m['qty']) . ' ' . $m['unit'] . ') dikembalikan ke stok.';
        }
        if (in_array($b['status'], ['checkin', 'inservice'], true)) $w[] = '**Pelanggan sedang dilayani** (' . $b['status_label'] . '). Pastikan reservasi ini memang harus dihapus.';
        return self::pv('Hapus reservasi ' . $b['code'] . '?', $b['code'], $b['customer_name'] . ' · ' . tgl_id($b['book_date'], false) . ' ' . $b['start_hm'],
            ($b['services'] ?? implode(' + ', array_column($b['items'], 'name'))) . ' · ' . $b['status_label'] . ' · ' . $b['pay_label'], (int)$b['total'], $e, $w,
            'Hanya ingin membatalkan jadwal? Gunakan **Batalkan** — riwayatnya tetap tersimpan. Hapus untuk data uji atau salah input.');
    }

    private static function delBooking(int $id, string $reason): void
    {
        DB::tx(function () use ($id, $reason) {
            $b = DB::one('SELECT * FROM bookings WHERE id=?' . DB::forUpdate(), [$id]);
            if (!$b) throw new UserError('Reservasi tidak ditemukan atau sudah dihapus.');
            $sale = DB::val('SELECT id FROM sales WHERE booking_id=?', [$id]);
            if ($sale) Pos::deleteSale((int)$sale, $reason, null);
            DB::exec("DELETE FROM stock_moves WHERE ref_type='booking' AND ref_id=?", [$id]);
            DB::exec('DELETE FROM booking_items WHERE booking_id=?', [$id]);
            DB::exec('DELETE FROM bookings WHERE id=?', [$id]);
            audit('booking.delete', 'booking', $id, $b['code'] . ' ' . $b['book_date'] . ' ' . $b['status'] . ' | alasan: ' . $reason);
            rev_bump();
        });
    }

    // ---------------- Pelanggan ----------------
    private static function pvCustomer(int $id): array
    {
        $c = Customers::get($id);
        if (!$c) throw new UserError('Pelanggan tidak ditemukan atau sudah dihapus.');
        if ($id === Customers::umumId(false)) throw new UserError('Ini penampung riwayat pelanggan yang dihapus; tidak bisa dihapus.');
        $bk = (int)DB::val('SELECT COUNT(*) FROM bookings WHERE customer_id=?', [$id]);
        $sl = (int)DB::val('SELECT COUNT(*) FROM sales WHERE customer_id=?', [$id]);
        $upcoming = (int)DB::val("SELECT COUNT(*) FROM bookings WHERE customer_id=? AND status IN ('booked','checkin','inservice')", [$id]);
        $acct = $c['user_id'] ? DB::one("SELECT username, phone, email FROM users WHERE id=? AND role='pelanggan'", [(int)$c['user_id']]) : null;
        $e = ['Data pelanggan **' . $c['name'] . '** dihapus permanen.'];
        if ($acct) $e[] = 'Akun masuk pelanggan (' . ($acct['username'] ?: ($acct['phone'] ?: $acct['email'])) . ') ikut dihapus; ia tidak bisa masuk lagi.';
        if ($bk || $sl) $e[] = $bk . ' reservasi dan ' . $sl . ' transaksi miliknya **tetap tersimpan**, tetapi namanya menjadi **Pelanggan Umum**.';
        if ((int)$c['points'] > 0) $e[] = 'Poin **' . $c['points'] . '** hilang.';
        if ($c['member']['active']) $e[] = 'Keanggotaan **' . $c['member']['plan']['name'] . '** hilang.';
        $w = $upcoming ? ['**' . $upcoming . ' reservasi yang belum selesai** akan tetap ada tanpa nama pelanggan, sehingga kasir tidak bisa menghubunginya.'] : [];
        return self::pv('Hapus pelanggan ' . $c['name'] . '?', 'HAPUS', $c['name'] . ($c['phone'] ? ' · ' . $c['phone'] : ''), $c['email'] ?: null, null, $e, $w,
            'Riwayat kunjungan dan transaksi tidak ikut terhapus. Untuk menghapusnya juga, hapus dulu reservasi/transaksinya satu per satu.');
    }

    private static function delCustomer(int $id, string $reason): void
    {
        DB::tx(function () use ($id, $reason) {
            $c = DB::one('SELECT * FROM customers WHERE id=?' . DB::forUpdate(), [$id]);
            if (!$c) throw new UserError('Pelanggan tidak ditemukan atau sudah dihapus.');
            $umum = Customers::umumId();
            if ($id === $umum) throw new UserError('Ini penampung riwayat pelanggan yang dihapus; tidak bisa dihapus.');
            DB::exec('UPDATE bookings SET customer_id=? WHERE customer_id=?', [$umum, $id]);
            DB::exec('UPDATE sales SET customer_id=NULL WHERE customer_id=?', [$id]);
            DB::exec('DELETE FROM loyalty_moves WHERE customer_id=?', [$id]);
            if ($c['user_id']) {
                $uid = (int)$c['user_id'];
                DB::exec("DELETE FROM password_resets WHERE user_id=?", [$uid]);
                DB::exec('DELETE FROM login_attempts WHERE ident=?', ['u:' . $uid]);
                DB::exec("DELETE FROM users WHERE id=? AND role='pelanggan'", [$uid]);
            }
            DB::exec('DELETE FROM customers WHERE id=?', [$id]);
            audit('customer.delete', 'customer', $id, $c['name'] . ' ' . ($c['phone'] ?: '-') . ' | alasan: ' . $reason);
            rev_bump();
        });
    }

    // ---------------- Mutasi kas ----------------
    /** Alasan mutasi tidak boleh dihapus langsung (null = boleh). */
    public static function cashBlock(array $m): ?string
    {
        if ($m['category'] === 'penjualan' || $m['ref_type'] === 'sale') return 'Mutasi ini berasal dari penjualan. Hapus lewat transaksinya (menu Cetak Struk).';
        if ($m['category'] === 'refund' || $m['ref_type'] === 'refund') return 'Mutasi ini berasal dari refund. Hapus lewat transaksinya (menu Cetak Struk).';
        if ($m['category'] === 'selisih_kas') return 'Selisih kas dibuat otomatis saat tutup kas dan tidak bisa dihapus.';
        if ($m['ref_type'] === 'stock') return 'Mutasi ini berasal dari pembelian stok. Hapus lewat Kartu Stok produknya.';
        return null;
    }

    /** Sisi-sisi yang ikut terhapus (transfer antarakun = dua sisi). */
    private static function cashLegs(array $m): array
    {
        return $m['group_id'] ? DB::all('SELECT m.*, a.name AS account_name FROM cash_movements m JOIN accounts a ON a.id=m.account_id WHERE m.group_id=? ORDER BY m.id', [$m['group_id']])
            : DB::all('SELECT m.*, a.name AS account_name FROM cash_movements m JOIN accounts a ON a.id=m.account_id WHERE m.id=?', [(int)$m['id']]);
    }

    private static function pvCash(int $id): array
    {
        $m = DB::one('SELECT m.*, a.name AS account_name FROM cash_movements m JOIN accounts a ON a.id=m.account_id WHERE m.id=?', [$id]);
        if (!$m) throw new UserError('Mutasi tidak ditemukan atau sudah dihapus.');
        if ($why = self::cashBlock($m)) throw new UserError($why);
        $e = []; $w = [];
        foreach (self::cashLegs($m) as $l) {
            $bal = Cash::balance((int)$l['account_id']);
            $after = $l['kind'] === 'in' ? $bal - (int)$l['amount'] : $bal + (int)$l['amount'];
            $e[] = 'Saldo **' . $l['account_name'] . '** ' . ($l['kind'] === 'in' ? 'berkurang ' : 'bertambah ') . '**' . rp($l['amount']) . '**: dari ' . rp($bal) . ' menjadi ' . rp($after) . '.';
            if ($after < 0) $w[] = 'Saldo ' . $l['account_name'] . ' akan menjadi **negatif**.';
        }
        if ($m['group_id']) array_unshift($e, 'Ini transfer antarakun: **kedua sisinya** (keluar dan masuk) dihapus bersamaan.');
        $cats = Cash::CATS;
        return self::pv('Hapus mutasi kas?', 'HAPUS', ($m['kind'] === 'in' ? 'Masuk ' : 'Keluar ') . rp($m['amount']) . ' · ' . $m['account_name'], ($cats[$m['category']] ?? $m['category']) . ' · ' . $m['mv_date'] . ($m['note'] !== '' ? ' · ' . $m['note'] : ''), (int)$m['amount'], $e, $w,
            'Salah catat nominal? Hapus lalu catat ulang yang benar. Mutasi dari penjualan, refund, dan tutup kas tidak bisa dihapus dari sini.');
    }

    private static function delCash(int $id, string $reason): void
    {
        DB::tx(function () use ($id, $reason) {
            $m = DB::one('SELECT * FROM cash_movements WHERE id=?', [$id]);
            if (!$m) throw new UserError('Mutasi tidak ditemukan atau sudah dihapus.');
            if ($why = self::cashBlock($m)) throw new UserError($why);
            $legs = self::cashLegs($m);
            foreach ($legs as $l) DB::exec('DELETE FROM cash_movements WHERE id=?', [(int)$l['id']]);
            audit('cash.delete', 'cash_movement', $id, ($m['kind'] === 'in' ? 'masuk ' : 'keluar ') . $m['amount'] . ' ' . $m['category'] . ' ' . $m['mv_date'] . ($m['group_id'] ? ' (transfer, ' . count($legs) . ' sisi)' : '') . ' | alasan: ' . $reason);
            rev_bump();
        });
    }

    // ---------------- Pergerakan stok ----------------
    private static function stockMove(int $id): array
    {
        $m = DB::one('SELECT m.*, p.name AS pname, p.unit FROM stock_moves m JOIN products p ON p.id=m.product_id WHERE m.id=?', [$id]);
        if (!$m) throw new UserError('Catatan stok tidak ditemukan atau sudah dihapus.');
        if (!in_array($m['move_type'], self::STOCK_DELETABLE, true)) {
            throw new UserError($m['move_type'] === 'usage' ? 'Pemakaian bahan berasal dari perawatan reservasi. Hapus lewat reservasinya.' : 'Catatan ini berasal dari transaksi penjualan/refund. Hapus lewat transaksinya (menu Cetak Struk).');
        }
        return $m;
    }

    private static function pvStock(int $id): array
    {
        $m = self::stockMove($id);
        $before = Stock::onHand((int)$m['product_id']);
        $after = $before - (float)$m['qty'];
        $e = ['Stok **' . $m['pname'] . '** berubah dari ' . self::num($before) . ' menjadi **' . self::num($after) . '** ' . $m['unit'] . '.'];
        $w = $after < 0 ? ['Stok akan menjadi **negatif** (' . self::num($after) . '). Hapus dulu penjualan/pemakaian yang bergantung pada stok ini, atau sesuaikan stok setelahnya.'] : [];
        $cash = DB::one("SELECT m.id, m.amount, a.name FROM cash_movements m JOIN accounts a ON a.id=m.account_id WHERE m.ref_type='stock' AND m.ref_id=?", [$id]);
        if ($cash) $e[] = 'Pencatatan uang keluar **' . rp($cash['amount']) . '** (' . $cash['name'] . ') untuk pembelian ini ikut dihapus.';
        elseif ($m['move_type'] === 'purchase') $e[] = 'Pencatatan uang keluar untuk pembelian ini (bila ada) **tidak ikut terhapus** — hapus manual di Kas & Keuangan.';
        return self::pv('Hapus catatan stok?', 'HAPUS', $m['pname'] . ' · ' . Stock::TYPES[$m['move_type']] . ' ' . ((float)$m['qty'] > 0 ? '+' : '') . self::num((float)$m['qty']) . ' ' . $m['unit'],
            substr($m['created_at'], 0, 16) . ($m['note'] !== '' ? ' · ' . $m['note'] : ''), null, $e, $w,
            'Salah hitung stok? Sering lebih mudah memakai **Sesuaikan** di daftar stok. Hapus untuk data uji atau salah catat.');
    }

    private static function delStock(int $id, string $reason): void
    {
        DB::tx(function () use ($id, $reason) {
            $m = self::stockMove($id);
            DB::exec("DELETE FROM cash_movements WHERE ref_type='stock' AND ref_id=?", [$id]);
            DB::exec('DELETE FROM stock_moves WHERE id=?', [$id]);
            audit('stock.delete', 'product', (int)$m['product_id'], Stock::TYPES[$m['move_type']] . ' qty=' . $m['qty'] . ' ' . $m['created_at'] . ' | alasan: ' . $reason);
            rev_bump();
        });
    }
}
