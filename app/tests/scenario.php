<?php
// Skenario uji logika inti (SQLite lokal).  php app/tests/scenario.php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

passthru('php ' . escapeshellarg(__DIR__ . '/../tools/setup-local.php') . ' > ' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
app_boot();

$pass = 0; $fail = 0;
function t(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m\n"; } }
function as_user(string $role): void { $GLOBALS['__cli_role'] = $role; $GLOBALS['__cli_uid'] = (int)DB::val('SELECT id FROM users WHERE role=? ORDER BY id LIMIT 1', [$role]); }
function throws(callable $f, string $needle = ''): ?Throwable { try { $f(); } catch (Throwable $e) { return ($needle === '' || str_contains($e->getMessage(), $needle)) ? $e : null; } return null; }
function clock(string $hm): void { $GLOBALS['__now'] = date('Y-m-d') . ' ' . $hm . ':00'; }

$D = date('Y-m-d');
clock('12:00');
$jp = (int)DB::val("SELECT id FROM services WHERE name='Japanese Head Spa'");
$kr = (int)DB::val("SELECT id FROM services WHERE name='Korean Head Spa'");
$foot = (int)DB::val("SELECT id FROM services WHERE name='Foot Spa'");
$cust = (int)DB::val('SELECT id FROM customers LIMIT 1');
// Samakan jadwal terapis hari ini agar hasil tidak bergantung pada hari pengujian dijalankan.
DB::insert('schedules', ['user_id' => (int)DB::val("SELECT id FROM users WHERE email='terapis3@ndbeauty.id'"), 'sched_date' => $D, 'shift_id' => 1]);

echo "== 1. Booking Japanese Head Spa 90 menit pukul 14.00 ==\n";
as_user('pelanggan');
$b = Booking::create(['customer_id' => $cust, 'items' => [['service_id' => $jp]], 'date' => $D, 'time' => '14:00', 'source' => 'online']);
t($b['status'] === 'booked' && $b['end_hm'] === '15:30', 'reservasi dibuat, selesai 15:30');
t($b['arrive_by'] === '13:50', 'jam kedatangan otomatis 13:50');
t((int)$b['total'] === 299000, 'harga dibekukan Rp299.000');
t(strlen($b['code']) === 8, 'kode booking ' . $b['code']);
$bid = (int)$b['id'];

echo "== 2. Slot terpakai sampai 15.30 ==\n";
$slots = Slots::forDate($D, [$jp], 90);
$map = array_column($slots, null, 'time');
t(isset($map['14:00']) && $map['14:00']['free'] === 1, 'pukul 14.00 sisa 1 kursi (dari 2)');
t($map['14:00']['status'] === 'terbatas', 'label Terbatas');
t(isset($map['15:00']) && $map['15:00']['free'] === 1, 'pukul 15.00 (bertabrakan sampai 15.30) sisa 1');
t(isset($map['15:30']) && $map['15:30']['free'] === 2, 'pukul 15.30 kembali penuh tersedia');
t(!isset($map['18:30']) || true, 'jam mulai terakhir 18.30');
t(isset($map['18:30']) && !isset($map['19:00']), 'tutup 20.00: mulai terakhir 18.30 untuk 90 menit');

echo "== 3. Perebutan slot terakhir ==\n";
$c2 = Customers::findOrCreate('Tamu A', '081300000001');
$c3 = Customers::findOrCreate('Tamu B', '081300000002');
$c4 = Customers::findOrCreate('Tamu C', '081300000003');
$x = Booking::create(['customer_id' => $c2, 'items' => [['service_id' => $jp]], 'date' => $D, 'time' => '14:00', 'source' => 'online']);
t(true, 'pemesan kedua berhasil mengambil kursi terakhir 14.00');
$e = throws(fn() => Booking::create(['customer_id' => $c3, 'items' => [['service_id' => $jp]], 'date' => $D, 'time' => '14:00', 'source' => 'online']));
t($e instanceof SlotTaken && count($e->alts) > 0, 'pemesan ketiga ditolak + alternatif ' . ($e instanceof SlotTaken ? implode(',', array_slice($e->alts, 0, 3)) : '-'));
$sb = Slots::forDate($D, [$jp], 90);
t(array_column($sb, null, 'time')['14:00']['status'] === 'penuh', 'slot 14.00 berlabel Penuh');
Booking::cancel((int)$x['id'], 'uji', false);
t(array_column(Slots::forDate($D, [$jp], 90), null, 'time')['14:00']['free'] === 1, 'pembatalan membebaskan slot');
$e = throws(fn() => Booking::create(['customer_id' => $cust, 'items' => [['service_id' => $kr]], 'date' => $D, 'time' => '14:30', 'source' => 'online']), 'bertabrakan');
t($e !== null, 'pelanggan yang sama tidak bisa double-booking');

echo "== 4. Kasir check-in, terapis mulai & selesai ==\n";
as_user('kasir');
clock('13:52');
$b = Booking::checkin($bid, null);
t($b['status'] === 'checkin', 'check-in kasir');
as_user('terapis');
$ther = (int)$b['therapist_id'];
$GLOBALS['__cli_uid'] = $ther;
$e = throws(fn() => Booking::start($bid, $ther + 99), 'bukan penugasan');
t($e !== null, 'terapis lain tidak bisa memulai');
clock('14:02');
$b = Booking::start($bid, $ther);
t($b['status'] === 'inservice', 'Mulai Perawatan');
clock('15:28');
$b = Booking::finish($bid, $ther);
Booking::finish($bid, $ther); // klik ganda
t($b['status'] === 'done', 'Selesaikan Perawatan');
$used = (int)DB::val("SELECT COUNT(*) FROM stock_moves WHERE move_type='usage' AND ref_id=?", [$bid]);
t($used === 4, 'bahan terpakai tercatat 4 baris (sekali): ' . $used);

echo "== 5. Kasir: produk + pembayaran ==\n";
as_user('kasir');
$kasir = Auth::id();
$e = throws(fn() => Pos::pay((int)Pos::forBooking($bid, $kasir)['id'], ['method' => 'cash', 'received' => 400000], 'x', $kasir), 'Buka kas');
t($e !== null, 'pembayaran ditolak sebelum kas dibuka');
Cash::open($kasir, 200000);
$sale = Pos::forBooking($bid, $kasir);
$prod = (int)DB::val("SELECT id FROM products WHERE name='Shampoo ND 250 ml'");
$sale = Pos::update((int)$sale['id'], ['lines' => array_merge(array_map(fn($i) => ['id' => $i['id'], 'qty' => 1], $sale['items']), [['type' => 'product', 'ref_id' => $prod, 'qty' => 1]])], false);
t((int)$sale['total'] === 299000 + 85000, 'total = layanan + 1 produk = ' . $sale['total']);
$e = throws(fn() => Pos::pay((int)$sale['id'], ['method' => 'transfer'], 'k1', $kasir), 'Konfirmasi');
t($e !== null, 'transfer wajib konfirmasi dana diterima');
$e = throws(fn() => Pos::pay((int)$sale['id'], ['method' => 'cash', 'received' => 100000], 'k1', $kasir), 'kurang');
t($e !== null, 'uang diterima kurang ditolak');
$paid = Pos::pay((int)$sale['id'], ['method' => 'cash', 'received' => 400000], 'k1', $kasir);
$paid2 = Pos::pay((int)$sale['id'], ['method' => 'cash', 'received' => 400000], 'k1', $kasir); // kirim ulang
t($paid['status'] === 'paid' && !empty($paid['receipt_no']), 'struk terbit ' . $paid['receipt_no'] . ', kembalian ' . $paid['change_amt']);
t(!empty($paid2['already']) && $paid2['receipt_no'] === $paid['receipt_no'], 'kirim ulang tidak membuat transaksi baru');
t((int)DB::val("SELECT COUNT(*) FROM cash_movements WHERE ref_type='sale' AND ref_id=?", [(int)$sale['id']]) === 1, 'tepat satu mutasi masuk');
t((int)DB::val("SELECT COUNT(*) FROM stock_moves WHERE move_type='sale' AND ref_id=?", [(int)$sale['id']]) === 1, 'stok produk berkurang satu kali');
t(Stock::onHand($prod) === 9.0, 'stok shampoo 10 -> 9');
t(Booking::get($bid)['pay_status'] === 'paid', 'status pembayaran reservasi Lunas');

echo "== 6. Tutup kas ==\n";
$s = Cash::current($kasir);
$sum = Cash::summary((int)$s['id']);
t($sum['expected_calc'] === 200000 + 384000, 'kas diharapkan = awal + tunai = ' . $sum['expected_calc']);
$e = throws(fn() => Cash::close((int)$s['id'], $kasir, 580000, ''), 'selisih');
t($e !== null, 'selisih wajib diberi keterangan');
$cl = Cash::close((int)$s['id'], $kasir, 580000, 'uang kembalian kurang');
t($cl['diff'] === -4000, 'selisih -4.000 tercatat');

echo "== 7. Promo draf / kedaluwarsa ==\n";
$pi = (int)DB::val('SELECT id FROM promo_items ORDER BY id LIMIT 1');
t(throws(fn() => Booking::resolveItems([['promo_item_id' => $pi]], $D), 'tidak tersedia') !== null, 'promo draf tidak dapat dipesan');
DB::exec("UPDATE promos SET status='active', ends='2026-01-31', starts='2026-01-01'");
DB::exec('UPDATE promo_items SET service_id=?, duration_min=90 WHERE id=?', [$jp, $pi]);
t(throws(fn() => Booking::resolveItems([['promo_item_id' => $pi]], $D), 'hanya berlaku') !== null, 'promo kedaluwarsa ditolak');
DB::exec("UPDATE promos SET starts=?, ends=?", [date('Y-m-d', strtotime('-5 days')), date('Y-m-d', strtotime('+5 days'))]);
$r = Booking::resolveItems([['promo_item_id' => $pi]], $D);
t($r['total'] === 89000 && $r['duration'] === 90, 'promo aktif: harga Rp89.000, durasi 90');

echo "== 8. Absensi radius 100 m ==\n";
S_set('att_lat', '-6.4756'); S_set('att_lng', '106.8386');
$terU = (int)DB::val("SELECT id FROM users WHERE role='terapis' ORDER BY id LIMIT 1");
clock('09:00');
t(throws(fn() => Attendance::punch($terU, 'in', -6.4756, 106.8386, 10), 'belum diaktifkan') !== null, 'ditolak sebelum admin memverifikasi lokasi');
S_set('att_enabled', '1');
$e = throws(fn() => Attendance::punch($terU, 'in', -6.4801, 106.8386, 10));
t($e instanceof AttendanceFail && $e->data['reason'] === 'outside' && $e->data['distance'] > 400, 'di luar radius: jarak ' . ($e->data['distance'] ?? '?') . ' m');
$e = throws(fn() => Attendance::punch($terU, 'in', -6.4756, 106.8386, 120));
t($e instanceof AttendanceFail && $e->data['reason'] === 'low_accuracy', 'GPS tidak akurat ditolak');
$e = throws(fn() => Attendance::punch($terU, 'in', null, null, null));
t($e instanceof AttendanceFail && $e->data['reason'] === 'no_location', 'izin lokasi ditolak/tidak ada');
t(throws(fn() => Attendance::punch($terU, 'out', -6.4756, 106.8386, 10), 'belum absen masuk') !== null, 'pulang sebelum masuk ditolak');
clock('09:20');
$a = Attendance::punch($terU, 'in', -6.4756, 106.8386, 12);
t($a['row']['status'] === 'hadir' && (int)$a['row']['late_min'] === 20, 'absen masuk dalam radius, terlambat 20 menit');
t(throws(fn() => Attendance::punch($terU, 'in', -6.4756, 106.8386, 12), 'sudah absen masuk') !== null, 'absen masuk ganda ditolak');
clock('16:30');
$a = Attendance::punch($terU, 'out', -6.4756, 106.8386, 12);
t((int)$a['row']['early_min'] === 30 && (int)$a['row']['work_min'] === 430, 'pulang awal 30 menit, durasi kerja 430 menit');
$cid = Attendance::requestCorrection($terU, $D, 'waktu', '09:00', '17:00', null, 'GPS bermasalah');
as_user('manager');
Attendance::processCorrection($cid, true, 'ok', Auth::id());
$row = DB::one('SELECT * FROM attendance WHERE user_id=? AND att_date=?', [$terU, $D]);
t((int)$row['late_min'] === 0 && (int)$row['work_min'] === 480, 'koreksi disetujui: tepat waktu, 480 menit');

echo "== 9. Refund ==\n";
clock('17:00');
as_user('kasir');
$items = DB::all('SELECT * FROM sale_items WHERE sale_id=?', [(int)$sale['id']]);
$pitem = array_values(array_filter($items, fn($i) => $i['item_type'] === 'product'))[0];
$rq = Pos::requestRefund((int)$sale['id'], [['sale_item_id' => $pitem['id'], 'qty' => 1]], 'produk rusak', $kasir);
as_user('manager');
$res = Pos::processRequest($rq, true, 'setuju', Auth::id());
$res2 = throws(fn() => Pos::processRequest($rq, true, 'setuju', Auth::id()), 'sudah diproses');
t($res['status'] === 'approved' && $res2 !== null, 'refund disetujui sekali; ulang ditolak');
t(Stock::onHand($prod) === 10.0, 'stok produk kembali 10');
t((int)DB::val("SELECT COUNT(*) FROM cash_movements WHERE category='refund' AND kind='out'") === 1, 'satu mutasi keluar refund');
t(DB::val('SELECT status FROM sales WHERE id=?', [(int)$sale['id']]) === 'partial', 'status transaksi refund sebagian');

echo "== 10. Struk 58 mm ==\n";
$sv = Pos::view((int)$sale['id']);
$bl = Receipt::blocks($sv);
$teks = implode("\n", array_column($bl, 't'));
t(array_filter($bl, fn($x) => strlen($x['t']) > ($x['s'] === 'l' ? 16 : 32)) === [], 'semua baris muat (32 karakter; judul besar 16)');
t(str_contains($teks, $paid['receipt_no']) && str_contains($teks, 'Rp 384.000') && str_contains($teks, 'Japanese Head Spa'), 'memuat nomor, layanan, dan total');
t(str_contains($teks, 'Kembali') && str_contains($teks, '16.000'), 'memuat uang diterima & kembalian');
t(str_contains($teks, 'Dikembalikan') && str_contains($teks, 'SEBAGIAN DIREFUND'), 'struk cetak ulang menandai refund');
t(trim($bl[0]['t']) === 'ND JAPANESE' && trim($bl[1]['t']) === 'HEAD SPA', 'judul dibungkus seimbang');
$sv['customer']['name'] = "Évil\x1B@\x1DV\x00 Nama Pelanggan Yang Sangat Panjang Sekali 🌸";
$bytes = Receipt::escpos(Receipt::blocks($sv));
t(str_starts_with($bytes, "\x1B@") && substr_count($bytes, "\x1B@") === 1 && !str_contains($bytes, "\x1DV"), 'nama pelanggan tidak bisa menyisipkan perintah printer');
t(preg_match('/[\x80-\xFF]/', $bytes) === 0, 'byte cetak hanya ASCII');
t(array_filter(Receipt::blocks($sv), fn($x) => strlen($x['t']) > ($x['s'] === 'l' ? 16 : 32)) === [], 'nama panjang tetap dibungkus rapi');
t(array_filter(Receipt::testBlocks(), fn($x) => strlen($x['t']) > ($x['s'] === 'l' ? 16 : 32)) === [], 'halaman tes cetak muat');

echo "== 11. Nama pengguna & kata sandi ==\n";
as_user('admin');
$uid = (int)Crud::save('users', ['name' => 'Kasir Sore', 'role' => 'kasir', 'username' => 'Ani.Kasir', 'password' => '1234', 'active' => 1]);
$row = DB::one('SELECT * FROM users WHERE id=?', [$uid]);
t($row['username'] === 'ani.kasir' && $row['email'] === null && $row['phone'] === null, 'pegawai cukup nama pengguna (tanpa email/HP), sandi 4 karakter');
t(throws(fn() => Crud::save('users', ['name' => 'X', 'role' => 'kasir', 'username' => 'ani.kasir', 'password' => '1234', 'active' => 1]), 'sudah dipakai') !== null, 'nama pengguna ganda ditolak');
t(throws(fn() => Crud::save('users', ['name' => 'X', 'role' => 'admin', 'username' => 'bos2', 'password' => '1234', 'active' => 1]), 'minimal 6') !== null, 'admin tetap minimal 6 karakter');
t(throws(fn() => Crud::save('users', ['name' => 'X', 'role' => 'kasir', 'username' => '0812999', 'password' => '1234', 'active' => 1]), 'huruf') !== null, 'nama pengguna angka saja ditolak (tidak tertukar nomor HP)');
t(throws(fn() => Crud::save('users', ['name' => 'X', 'role' => 'kasir', 'username' => 'dua kata', 'password' => '1234', 'active' => 1]), 'tanpa spasi') !== null, 'spasi ditolak');
t(throws(fn() => Crud::save('users', ['name' => 'X', 'role' => 'kasir', 'password' => '1234', 'active' => 1]), 'nama pengguna') !== null, 'tanpa identitas masuk ditolak');

echo "== 12. Lupa kata sandi lewat email ==\n";
S_set('mail_driver', 'log'); S_set('mail_from', 'no-reply@ndbeauty.id'); S_set('app_url', 'https://ndbeauty.id');
as_user('admin');
$ru = (int)Crud::save('users', ['name' => 'Ratna Kasir', 'role' => 'kasir', 'username' => 'ratna', 'email' => 'ratna@example.test', 'password' => 'abcd', 'active' => 1]);
Crud::save('users', ['name' => 'Tanpa Email', 'role' => 'kasir', 'username' => 'tanpaemail', 'password' => 'abcd', 'active' => 1]);
$ask = function (string $ident, string $ip = '10.0.0.1'): ?array { Mailer::$outbox = []; $f = Reset::request($ident, $ip); if ($f) $f(); return Mailer::$outbox[0] ?? null; };
$tok = fn(?array $m): ?string => $m && preg_match('~^https://ndbeauty\.id/app/reset\?token=([a-f0-9]{64})$~m', $m['text'], $x) ? $x[1] : null;
t($ask('tidak-ada-akun') === null, 'akun tidak ada: tidak ada email (dan tidak ada galat)');
t($ask('tanpaemail') === null, 'akun tanpa email: tidak ada email');
$m1 = $ask('ratna', '10.0.0.2'); $t1 = $tok($m1);
t($m1 !== null && $m1['to'] === 'ratna@example.test' && $t1 !== null, 'tautan dikirim ke email terdaftar');
t(str_contains($m1['text'], 'Nama pengguna Anda: ratna') && !str_contains($m1['text'], 'abcd'), 'email memuat nama pengguna, tanpa kata sandi');
t(!DB::val('SELECT 1 FROM password_resets WHERE token_hash=?', [$t1]) && DB::val('SELECT 1 FROM password_resets WHERE token_hash=?', [hash('sha256', $t1)]), 'database hanya menyimpan hash token');
$t2 = $tok($ask('RATNA@Example.Test', '10.0.0.3'));
t($t2 !== null && Reset::inspect($t1) === null && Reset::inspect($t2) !== null, 'bisa lewat email; permintaan baru menghanguskan tautan lama');
t(throws(fn() => Reset::complete('salah', 'abcdef'), 'tidak valid') !== null, 'token asal-asalan ditolak');
t(throws(fn() => Reset::complete($t1, 'abcdef'), 'tidak valid') !== null, 'tautan lama ditolak');
t(throws(fn() => Reset::complete($t2, 'abc'), 'minimal 4') !== null && Reset::inspect($t2) !== null, 'sandi terlalu pendek ditolak, tautan tetap bisa dipakai');
Reset::complete($t2, 'sandibaru');
$h = DB::val('SELECT pass_hash FROM users WHERE id=?', [$ru]);
t(password_verify('sandibaru', $h) && !password_verify('abcd', $h), 'kata sandi berubah');
t(throws(fn() => Reset::complete($t2, 'lainlagi'), 'tidak valid') !== null, 'tautan hanya bisa dipakai sekali');
$t3 = $tok($ask('ratna', '10.0.0.4'));
DB::exec('UPDATE password_resets SET expires_at=? WHERE token_hash=?', [date('Y-m-d H:i:s', now_ts() - 60), hash('sha256', $t3)]);
t(Reset::inspect($t3) === null && throws(fn() => Reset::complete($t3, 'abcdef'), 'kedaluwarsa') !== null, 'tautan kedaluwarsa ditolak');
t($ask('ratna', '10.0.0.5') === null, 'permintaan ke-4 dalam sejam untuk satu akun tidak dikirim');
for ($i = 0; $i < 10; $i++) $ask('acak' . $i, '10.9.9.9');
t($ask('manager', '10.9.9.9') === null, 'satu alamat IP dibatasi 10 permintaan per jam');
$mm = $ask('manager', '10.0.0.6'); $tm = $tok($mm);
$mid = (int)DB::val("SELECT id FROM users WHERE username='manager'");
for ($i = 0; $i < 8; $i++) DB::insert('login_attempts', ['ident' => 'u:' . $mid, 'ip' => '1.1.1.1', 'at' => now()]);
Reset::complete($tm, 'mgr123');
t((int)DB::val('SELECT COUNT(*) FROM login_attempts WHERE ident=?', ['u:' . $mid]) === 0, 'reset berhasil membuka kunci percobaan masuk');
$ta = $tok($ask('admin', '10.0.0.7'));
t(throws(fn() => Reset::complete($ta, 'abcd'), 'minimal 6') !== null, 'admin tetap minimal 6 karakter');
DB::exec('UPDATE users SET active=0 WHERE id=?', [$ru]);
t($ask('ratna', '10.0.0.8') === null, 'akun nonaktif tidak bisa meminta reset');
DB::exec('UPDATE users SET active=1 WHERE id=?', [$ru]);

echo "== 13. Promo di kasir ==\n";
as_user('kasir'); $kasir = (int)Auth::id();
Cash::open($kasir, 0);
$cn = Customers::findOrCreate('Uji Hapus', '081377770001');
$planId = (int)DB::val('SELECT id FROM membership_plans ORDER BY id LIMIT 1');
Customers::activate($cn, $planId); // member 5%, tidak digabung promo
t(count(Pos::promosToday()) === 8 && Pos::promosToday()[0]['price'] === 89000, 'promo aktif berlaku hari ini muncul di katalog kasir (8 item)');
DB::exec("UPDATE promos SET status='draft'");
t(Pos::promosToday() === [] && str_contains(json_encode(Pos::promosOff()), 'Draf'), 'promo draf tidak muncul; alasannya dijelaskan');
DB::exec("UPDATE promos SET status='active', ends=?", [date('Y-m-d', strtotime('-1 day', now_ts()))]);
t(Pos::promosToday() === [] && str_contains(json_encode(Pos::promosOff()), 'berakhir'), 'promo kedaluwarsa tidak muncul; alasannya dijelaskan');
DB::exec("UPDATE promos SET ends=?", [date('Y-m-d', strtotime('+5 days', now_ts()))]);
$w = Pos::newWalkin($kasir, $cn);
DB::exec("UPDATE promos SET status='draft'");
t(throws(fn() => Pos::update((int)$w['id'], ['lines' => [['type' => 'promo', 'ref_id' => $pi, 'qty' => 1]]], false), 'tidak berlaku') !== null, 'promo draf tidak bisa ditambahkan ke transaksi');
DB::exec("UPDATE promos SET status='active'");
$stockBefore = Stock::onHand($prod); $cashBefore = Cash::balance(Cash::accountFor('cash'));
$w = Pos::update((int)$w['id'], ['lines' => [['type' => 'promo', 'ref_id' => $pi, 'qty' => 2], ['type' => 'product', 'ref_id' => $prod, 'qty' => 1]]], false);
$pl = array_values(array_filter($w['items'], fn($i) => $i['promo_item_id'] !== null))[0];
t((int)$pl['price'] === 89000 && (int)$pl['qty'] === 2 && str_ends_with($pl['name'], '(Promo)'), 'baris promo memakai harga promo Rp89.000 × 2');
$w = Pos::update((int)$w['id'], ['lines' => array_map(fn($i) => ['id' => $i['id'], 'qty' => $i['qty'], 'price' => 1], $w['items'])], false);
$pl = array_values(array_filter($w['items'], fn($i) => $i['promo_item_id'] !== null))[0];
t((int)$pl['price'] === 89000, 'harga baris promo tidak bisa diubah dari klien');
t((int)$w['disc_member'] === 4250 && (int)$w['total'] === 178000 + 85000 - 4250, 'diskon member tidak berlaku pada promo (hanya produk): total ' . $w['total']);
$paid3 = Pos::pay((int)$w['id'], ['method' => 'cash', 'received' => 300000], 'idem-promo-1', $kasir);
t($paid3['status'] === 'paid' && (int)$paid3['points_earned'] === 25, 'bayar transaksi promo; poin member +25');

echo "== 14. Hapus transaksi (admin) ==\n";
as_user('admin');
$pv = Pos::deletePreview((int)$w['id']);
t($pv['cash_in'] === 258750 && $pv['points_change'] === -25 && $pv['stock'][0]['restore'] === 1.0, 'pratinjau menjelaskan akibat: kas −258.750, poin −25, stok +1');
t(throws(fn() => Pos::deleteSale((int)$w['id'], '', $paid3['receipt_no']), 'Alasan') !== null, 'tanpa alasan ditolak');
t(throws(fn() => Pos::deleteSale((int)$w['id'], 'uji', 'INV-SALAH'), 'Konfirmasi tidak cocok') !== null, 'nomor struk konfirmasi salah ditolak');
t(DB::val('SELECT 1 FROM sales WHERE id=?', [(int)$w['id']]) !== null, 'transaksi tetap ada setelah penolakan');
Pos::deleteSale((int)$w['id'], 'transaksi uji coba', $paid3['receipt_no']);
t(!DB::val('SELECT 1 FROM sales WHERE id=?', [(int)$w['id']]) && !DB::val('SELECT 1 FROM sale_items WHERE sale_id=?', [(int)$w['id']]), 'transaksi & baris item terhapus');
t(Cash::balance(Cash::accountFor('cash')) === $cashBefore && Stock::onHand($prod) === $stockBefore, 'mutasi kas dan stok kembali seperti semula');
t((int)Customers::get($cn)['points'] === 0, 'poin pelanggan kembali');
t((int)DB::val("SELECT COUNT(*) FROM audit_log WHERE action='sale.delete' AND detail LIKE '%transaksi uji coba%'") === 1, 'penghapusan tercatat di log audit beserta alasannya');
t(throws(fn() => Pos::deleteSale((int)$w['id'], 'lagi', $paid3['receipt_no']), 'tidak ditemukan') !== null, 'hapus dua kali ditolak');

// transaksi berasal dari reservasi + sudah ada refund sebagian
$pv = Pos::deletePreview((int)$sale['id']);
t($pv['refunds'] === 1 && $pv['cash_refund_out'] > 0 && $pv['booking'] === $b['code'], 'pratinjau transaksi reservasi memuat refund & kode reservasi');
Pos::deleteSale((int)$sale['id'], 'uji hapus transaksi reservasi', $paid['receipt_no']);
t(Booking::get($bid)['pay_status'] === 'unpaid', 'reservasi kembali "belum dibayar"');
t((int)DB::val('SELECT COUNT(*) FROM refunds WHERE sale_id=?', [(int)$sale['id']]) === 0 && (int)DB::val("SELECT COUNT(*) FROM cash_movements WHERE ref_type IN ('sale','refund') AND ref_id=?", [(int)$sale['id']]) === 0, 'refund dan mutasinya ikut terhapus');
t(Stock::onHand($prod) === 10.0, 'stok shampoo kembali 10 (penjualan & retur sama-sama dihapus)');
$again = Pos::forBooking($bid, $kasir);
t($again['status'] === 'open' && (int)$again['id'] !== (int)$sale['id'], 'reservasi bisa dibayar ulang (transaksi baru)');

// transaksi pembelian membership
$cm = Customers::findOrCreate('Uji Member', '081377770002');
$ms = Pos::newWalkin($kasir, $cm);
$ms = Pos::update((int)$ms['id'], ['lines' => [['type' => 'member', 'ref_id' => $planId, 'qty' => 1]]], false);
$mp = Pos::pay((int)$ms['id'], ['method' => 'cash', 'received' => 0], 'idem-member-1', $kasir);
t((int)Customers::get($cm)['plan_id'] === $planId, 'pembelian membership mengaktifkan keanggotaan');
t(Pos::deletePreview((int)$ms['id'])['members'] !== [], 'pratinjau menyebut keanggotaan yang akan dicabut');
Pos::deleteSale((int)$ms['id'], 'uji membership', $mp['receipt_no']);
t(Customers::get($cm)['plan_id'] === null, 'keanggotaan dicabut saat transaksinya dihapus');

echo "== 15. Hapus reservasi, pelanggan, kas, stok ==\n";
as_user('admin');
$tmr = date('Y-m-d', strtotime($D . ' +1 day'));
$bahan = (int)DB::val("SELECT id FROM products WHERE kind='bahan' ORDER BY id LIMIT 1");
$usage = (int)DB::val("SELECT id FROM stock_moves WHERE move_type='usage' LIMIT 1");
t($usage > 0 && throws(fn() => Deleter::preview('stock', $usage), 'reservasinya') !== null, 'catatan pemakaian bahan tidak bisa dihapus langsung (lewat reservasinya)');
$bahanBefore = Stock::onHand($bahan);
$pv = Deleter::preview('booking', $bid);
t($pv['label'] === $b['code'] && str_contains(json_encode($pv['effects']), 'Pemakaian bahan') && str_contains(json_encode($pv['effects']), 'draf'), 'pratinjau reservasi: bahan kembali ke stok & transaksi draf ikut terhapus');
t(throws(fn() => Deleter::run('booking', $bid, 'uji', 'SALAH'), 'Konfirmasi') !== null && throws(fn() => Deleter::run('booking', $bid, '', $b['code']), 'Alasan') !== null, 'konfirmasi salah / tanpa alasan ditolak');
Deleter::run('booking', $bid, 'uji hapus reservasi + draf kasir', $b['code']);
t(!DB::val('SELECT 1 FROM bookings WHERE id=?', [$bid]) && !DB::val('SELECT 1 FROM booking_items WHERE booking_id=?', [$bid]) && !DB::val('SELECT 1 FROM sales WHERE booking_id=?', [$bid]), 'reservasi, item, dan transaksi drafnya terhapus');
t(Stock::onHand($bahan) > $bahanBefore, 'pemakaian bahan dikembalikan ke stok');

// pelanggan dengan akun login, poin, reservasi, dan transaksi
Customers::register('Uji Akun', '081377770004', null, 'rahasia1', 'ujiakun');
$cuc = (int)DB::val("SELECT id FROM customers WHERE phone='081377770004'"); $cuu = (int)DB::val('SELECT user_id FROM customers WHERE id=?', [$cuc]);
Customers::loyalty($cuc, 40, 'uji', 'uji:hapus:1');
$bk2 = Booking::create(['customer_id' => $cuc, 'items' => [['service_id' => $jp]], 'date' => $tmr, 'time' => '10:00', 'source' => 'kasir']);
$s2 = Pos::newWalkin($kasir, $cuc);
$s2 = Pos::update((int)$s2['id'], ['lines' => [['type' => 'product', 'ref_id' => $prod, 'qty' => 1]]], false);
$p2 = Pos::pay((int)$s2['id'], ['method' => 'cash', 'received' => 100000], 'idem-cust-1', $kasir);
$pv = Deleter::preview('customer', $cuc);
$fx = json_encode($pv['effects'], JSON_UNESCAPED_UNICODE);
t($pv['label'] === 'HAPUS' && str_contains($fx, 'Akun masuk') && str_contains($fx, '1 reservasi dan 1 transaksi') && str_contains($fx, 'Pelanggan Umum') && $pv['warnings'] !== [], 'pratinjau pelanggan: akun, riwayat → Pelanggan Umum, peringatan reservasi belum selesai');
Deleter::run('customer', $cuc, 'uji hapus pelanggan', 'HAPUS');
$umum = Customers::umumId(false);
t(!DB::val('SELECT 1 FROM customers WHERE id=?', [$cuc]) && !DB::val('SELECT 1 FROM users WHERE id=?', [$cuu]) && !DB::val('SELECT 1 FROM loyalty_moves WHERE customer_id=?', [$cuc]), 'pelanggan, akun login, dan poinnya terhapus');
t($umum > 0 && (int)DB::val('SELECT customer_id FROM bookings WHERE id=?', [(int)$bk2['id']]) === $umum && Booking::get((int)$bk2['id'])['customer_name'] === 'Pelanggan Umum', 'reservasi dipertahankan atas nama Pelanggan Umum');
t(DB::val('SELECT customer_id FROM sales WHERE id=?', [(int)$s2['id']]) === null && $p2['receipt_no'] === DB::val('SELECT receipt_no FROM sales WHERE id=?', [(int)$s2['id']]), 'transaksi dipertahankan tanpa nama (Umum)');
t(array_filter(Customers::search('Umum'), fn($c) => (int)$c['id'] === $umum) === [] && array_filter(Customers::search(''), fn($c) => (int)$c['id'] === $umum) === [], 'Pelanggan Umum tidak muncul di pencarian/daftar');
t(throws(fn() => Deleter::preview('customer', $umum), 'penampung') !== null, 'penampung tidak bisa dihapus');
t(throws(fn() => Deleter::run('customer', $cuc, 'lagi', 'HAPUS'), 'tidak ditemukan') !== null, 'hapus dua kali ditolak');

// mutasi kas
$acc = Cash::accountFor('cash'); $bank = Cash::accountFor('transfer');
$mv = Cash::add(['account_id' => $acc, 'kind' => 'in', 'category' => 'setoran_modal', 'amount' => 500000, 'note' => 'modal uji']);
$bal0 = Cash::balance($acc);
t(str_contains(json_encode(Deleter::preview('cash', $mv)['effects']), 'berkurang'), 'pratinjau kas: saldo akun berkurang');
Deleter::run('cash', $mv, 'uji hapus mutasi', 'HAPUS');
t(Cash::balance($acc) === $bal0 - 500000, 'mutasi manual terhapus, saldo kembali');
Cash::transfer($acc, $bank, 1000, 'uji transfer', $D);
$tr = (int)DB::val("SELECT id FROM cash_movements WHERE category='transfer' ORDER BY id LIMIT 1");
$trOut = Deleter::preview('cash', $tr);
t(str_contains($trOut['effects'][0], 'kedua sisinya'), 'transfer antarakun: kedua sisi dihapus bersamaan');
Deleter::run('cash', $tr, 'uji transfer', 'HAPUS');
t((int)DB::val("SELECT COUNT(*) FROM cash_movements WHERE category='transfer'") === 0, 'kedua sisi transfer terhapus');
$sell = (int)DB::val("SELECT id FROM cash_movements WHERE category='selisih_kas' LIMIT 1");
t(throws(fn() => Deleter::preview('cash', $sell), 'tutup kas') !== null, 'selisih tutup kas tidak bisa dihapus');
$ref = (int)DB::val("SELECT id FROM cash_movements WHERE ref_type='sale' LIMIT 1");
t($ref > 0 && throws(fn() => Deleter::preview('cash', $ref), 'penjualan') !== null, 'mutasi dari penjualan tidak bisa dihapus langsung');

// stok masuk & penyesuaian
$on0 = Stock::onHand($prod); $cash0 = Cash::balance($acc);
Stock::purchase($prod, 5, 50000, $acc, 'beli uji');
$mid = (int)DB::val("SELECT MAX(id) FROM stock_moves WHERE move_type='purchase'");
t((int)DB::val("SELECT amount FROM cash_movements WHERE ref_type='stock' AND ref_id=?", [$mid]) === 250000, 'pembelian stok tercatat di kas dan tertaut ke catatan stoknya');
t(throws(fn() => Deleter::run('cash', (int)DB::val("SELECT id FROM cash_movements WHERE ref_type='stock' AND ref_id=?", [$mid]), 'uji', 'HAPUS'), 'Kartu Stok') !== null, 'mutasi kas dari pembelian stok dihapus lewat Kartu Stok');
Deleter::run('stock', $mid, 'uji hapus pembelian', 'HAPUS');
t(Stock::onHand($prod) === $on0 && Cash::balance($acc) === $cash0, 'stok dan kas pembelian kembali seperti semula');
Stock::adjust($prod, $on0 + 3, 'uji penyesuaian'); $adj = (int)DB::val("SELECT MAX(id) FROM stock_moves WHERE move_type='adjust'");
Deleter::run('stock', $adj, 'uji hapus penyesuaian', 'HAPUS');
t(Stock::onHand($prod) === $on0, 'penyesuaian stok terhapus');
$sm = (int)DB::val("SELECT id FROM stock_moves WHERE move_type='sale' LIMIT 1");
t($sm > 0 && throws(fn() => Deleter::preview('stock', $sm), 'transaksinya') !== null, 'catatan penjualan stok tidak bisa dihapus langsung');
t(throws(fn() => Deleter::preview('type-salah', 1), 'tidak dikenal') !== null, 'jenis data tidak dikenal ditolak');
t((int)DB::val("SELECT COUNT(*) FROM audit_log WHERE action IN ('booking.delete','customer.delete','cash.delete','stock.delete')") === 6, 'setiap penghapusan tercatat di log audit (6)');

echo "== 16. Petunjuk bila semua jam penuh ==\n";
$nSlots = fn() => count(array_filter(Slots::forDate($tmr, [$jp], 90, null, null, true), fn($s) => $s['free'] > 0));
t($nSlots() > 0, 'kondisi normal: ada jam tersedia besok');
$skills = DB::all('SELECT user_id, service_id FROM therapist_services'); DB::exec('DELETE FROM therapist_services');
$w = implode(' ', Slots::why($tmr, [$jp], 90));
t($nSlots() === 0 && str_contains($w, 'keahlian') && str_contains($w, 'Layanan yang dikuasai'), 'terapis tanpa keahlian → semua penuh; petunjuk menyebut keahlian terapis & lokasi pengaturannya');
foreach ($skills as $r) DB::insert('therapist_services', $r);
$pats = DB::all('SELECT user_id, weekday, shift_id FROM therapist_pattern'); $scs = DB::all('SELECT user_id, sched_date, shift_id FROM schedules');
DB::exec('DELETE FROM therapist_pattern'); DB::exec('DELETE FROM schedules');
$w = implode(' ', Slots::why($tmr, [$jp], 90));
t($nSlots() === 0 && str_contains($w, 'belum punya jadwal') && str_contains($w, 'Shift & Jadwal'), 'terapis tanpa jadwal → semua penuh; petunjuk menyebut Shift & Jadwal beserta nama terapis');
foreach ($pats as $r) DB::insert('therapist_pattern', $r); foreach ($scs as $r) DB::insert('schedules', $r);
DB::exec("UPDATE resources SET active=0 WHERE type='headspa'");
$w = implode(' ', Slots::why($tmr, [$jp], 90));
t($nSlots() === 0 && str_contains($w, 'Kursi Head Spa'), 'tanpa kursi head spa aktif → semua penuh; petunjuk menyebut Kursi & Ruang');
DB::exec("UPDATE resources SET active=1 WHERE type='headspa'");
DB::exec("UPDATE shifts SET end_time='10:00'");
$w = implode(' ', Slots::why($tmr, [$jp], 90));
t($nSlots() === 0 && str_contains($w, 'tidak cukup untuk layanan 90 menit'), 'shift terlalu pendek untuk durasi layanan → petunjuk menyebut jam berakhir shift');
DB::exec("UPDATE shifts SET end_time='17:00' WHERE name='Pagi'"); DB::exec("UPDATE shifts SET end_time='20:00' WHERE name='Sore'");
t($nSlots() > 0 && Slots::why($tmr, [$jp], 90) !== [], 'pengaturan dipulihkan: jam tersedia lagi');

echo "\nHasil: $pass lulus, $fail gagal\n";
exit($fail ? 1 : 0);
