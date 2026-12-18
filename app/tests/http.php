<?php
// Uji kewenangan lewat HTTP.  Jalankan server dev dulu:  php -S localhost:8080 -t <repo> app/tools/dev-router.php
declare(strict_types=1);
$BASE = $argv[1] ?? 'http://localhost:8080/app';
$pass = 0; $fail = 0;
function t(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m\n"; } }

class Client {
    public string $jar; public ?string $csrf = null;
    function __construct(public string $base) { $this->jar = tempnam(sys_get_temp_dir(), 'ck'); }
    function req(string $method, string $path, ?array $data = null, bool $csrf = true): array {
        $ch = curl_init($this->base . $path);
        $h = ['Accept: application/json'];
        if ($method === 'POST') { $h[] = 'Content-Type: application/json'; if ($csrf && $this->csrf) $h[] = 'X-CSRF: ' . $this->csrf; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data ?? [])); }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$code, json_decode((string)$body, true) ?? ['_raw' => $body]];
    }
    function page(string $path): array { return $this->req('GET', $path); }
    function csrfFromPage(): void { $ch = curl_init($this->base . '/login'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar]); $h = curl_exec($ch); curl_close($ch); preg_match('/name="csrf" content="([a-f0-9]+)"/', $h, $m); $this->csrf = $m[1] ?? null; }
    function login(string $ident, string $pw = 'ND-Demo2026'): array { $this->csrfFromPage(); return $this->req('POST', '/api/auth.login', ['ident' => $ident, 'password' => $pw]); }
}

echo "== Tanpa login ==\n";
$g = new Client($BASE);
[$c] = $g->req('GET', '/api/queue'); t($c === 401, 'antrean ditolak 401');
[$c] = $g->req('GET', '/api/dash'); t($c === 401, 'dashboard ditolak 401');
[$c, $j] = $g->req('GET', '/api/slots'); t($c === 200, 'katalog/slot publik boleh dilihat');
[$c] = $g->req('GET', '/api/report'); t($c === 401, 'laporan ditolak');

echo "== CSRF & login ==\n";
$p = new Client($BASE); $p->csrfFromPage();
[$c] = $p->req('POST', '/api/auth.login', ['ident' => 'pelanggan@ndbeauty.id', 'password' => 'ND-Demo2026'], false); t($c === 419, 'POST tanpa token CSRF ditolak (419)');
[$c, $j] = $p->login('pelanggan@ndbeauty.id', 'salah'); t($c === 422, 'kata sandi salah ditolak');
[$c, $j] = $p->login('081200000099'); t($c === 200 && $j['user']['role'] === 'pelanggan', 'pelanggan masuk dengan nomor HP');

echo "== Pelanggan ==\n";
foreach (['queue', 'dash', 'cash.status', 'stock.list', 'sched.get', 'crud.list?e=users', 'cust.search', 'pos.catalog', 'att.list', 'corr.list'] as $ep) { [$c] = $p->req('GET', '/api/' . $ep); t($c === 403, "pelanggan tidak boleh /$ep (403)"); }
[$c, $j] = $p->req('GET', '/api/booking.mine'); t($c === 200 && is_array($j['bookings']), 'pelanggan melihat reservasinya sendiri');

// siapkan reservasi milik pelanggan lain (via CLI/DB) untuk uji isolasi
require __DIR__ . '/../src/bootstrap.php'; app_boot();
$other = Customers::findOrCreate('Orang Lain', '081399999999');
$jp = (int)DB::val("SELECT id FROM services WHERE name='Japanese Head Spa'");
$GLOBALS['__cli_uid'] = 1; $GLOBALS['__cli_role'] = 'admin';
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$ob = Booking::create(['customer_id' => $other, 'items' => [['service_id' => $jp]], 'date' => $tomorrow, 'time' => '10:00', 'source' => 'kasir']);
[$c] = $p->req('POST', '/api/booking.cancel', ['id' => $ob['id']]); t($c === 404, 'pelanggan tidak bisa membatalkan reservasi orang lain');
[$c, $j] = $p->req('GET', '/api/booking.mine'); t(!in_array($ob['code'], array_column($j['bookings'], 'code'), true), 'reservasi orang lain tidak muncul di daftar');
[$c, $j] = $p->req('GET', '/api/slots?' . http_build_query(['booking' => $ob['id'], 'date' => $tomorrow])); t($c === 404, 'pelanggan tidak bisa mengintip slot jadwal-ulang milik orang lain');
$pubSlots = $p->req('GET', '/api/slots?' . http_build_query(['items' => json_encode([['service_id' => $jp]]), 'date' => $tomorrow]))[1];
t(!str_contains(json_encode($pubSlots), 'Orang Lain'), 'slot publik tidak membocorkan identitas pemesan lain');
[$c, $j] = $p->req('POST', '/api/booking.create', ['items' => [['service_id' => $jp]], 'date' => $tomorrow, 'time' => '14:00']);
t($c === 200 && $j['booking']['arrive_by'] === '13:50', 'pelanggan booking 14.00 → tiba 13.50 (' . ($j['booking']['code'] ?? $j['error'] ?? '') . ')');
$mine = $j['booking'] ?? null;

echo "== Terapis ==\n";
$t = new Client($BASE); [$c, $j] = $t->login('terapis1@ndbeauty.id'); t($c === 200, 'terapis masuk');
foreach (['queue', 'dash', 'cash.status', 'cust.search', 'pos.catalog', 'stock.list', 'report?type=penjualan', 'crud.list?e=users'] as $ep) { [$c] = $t->req('GET', '/api/' . $ep); t($c === 403, "terapis tidak boleh /$ep"); }
[$c, $j] = $t->req('GET', '/api/work.list'); t($c === 200, 'terapis melihat penugasannya');
$all = json_encode($j);
t(!str_contains($all, 'phone') && !str_contains($all, '0813'), 'rincian penugasan terapis tanpa kontak pelanggan');
foreach ($j['bookings'] as $b) t(true, 'penugasan: ' . $b['customer'] . ' ' . $b['start']);
$foreign = (int)DB::val('SELECT id FROM bookings WHERE therapist_id<>? AND status=\'booked\' LIMIT 1', [(int)DB::val("SELECT id FROM users WHERE email='terapis1@ndbeauty.id'")]);
if ($foreign) { [$c, $j] = $t->req('GET', '/api/work.materials?id=' . $foreign); t($c === 422, 'terapis tidak bisa membuka penugasan terapis lain'); [$c] = $t->req('POST', '/api/work.start', ['id' => $foreign]); t($c === 422, 'terapis tidak bisa memulai pelanggan terapis lain'); }

echo "== Kasir ==\n";
$k = new Client($BASE); $k->login('kasir@ndbeauty.id');
[$c] = $k->req('GET', '/api/queue'); t($c === 200, 'kasir melihat antrean');
[$c] = $k->req('GET', '/api/pos.catalog'); t($c === 200, 'kasir membuka katalog kasir');
foreach (['dash', 'crud.list?e=users', 'report?type=penjualan', 'sched.get', 'cash.accounts', 'cash.sessions'] as $ep) { [$c] = $k->req('GET', '/api/' . $ep); t($c === 403, "kasir tidak boleh /$ep"); }
[$c] = $k->req('POST', '/api/settings.save', ['s' => ['biz_name' => 'x']]); t($c === 403, 'kasir tidak boleh mengubah pengaturan');
[$c] = $k->req('POST', '/api/pos.refund_now', ['sale_id' => 1, 'lines' => [], 'reason' => 'x']); t($c === 403, 'kasir tidak boleh refund langsung (butuh manager)');
[$c, $j] = $k->req('GET', '/api/queue?date=' . $tomorrow); t($c === 200 && in_array($ob['code'], array_column($j['bookings'], 'code'), true), 'kasir melihat reservasi semua pelanggan');

echo "== Manager ==\n";
$m = new Client($BASE); $m->login('manager@ndbeauty.id');
foreach (['dash', 'cash.accounts', 'stock.list', 'sched.get', 'corr.list', 'att.list'] as $ep) { [$c] = $m->req('GET', '/api/' . $ep); t($c === 200, "manager boleh /$ep"); }
[$c] = $m->req('GET', '/api/report?type=penjualan'); t($c === 200, 'manager boleh laporan');
[$c] = $m->req('GET', '/api/crud.list?e=users'); t($c === 403, 'manager tidak boleh kelola pengguna');
[$c] = $m->req('GET', '/api/pos.catalog'); t($c === 403, 'manager tidak membuka layar kasir');

echo "== Admin & ekspor ==\n";
$a = new Client($BASE); $a->login('admin@ndbeauty.id', 'ND-Demo2026');
[$c, $j] = $a->req('GET', '/api/crud.list?e=users'); t($c === 200 && count($j['rows']) >= 6, 'admin kelola pengguna');
t(!str_contains(json_encode($j), 'pass_hash'), 'hash kata sandi tidak dikirim ke klien');
[$c, $j] = $a->req('GET', '/api/promo.list'); t($c === 200 && $j['promos'][0]['status'] === 'draft', 'promo launching tersimpan sebagai draf');
[$c, $j] = $a->req('POST', '/api/promo.status', ['id' => $j['promos'][0]['id'], 'status' => 'active']); t($c === 422, 'promo draf tidak bisa diaktifkan sebelum varian/durasi ditetapkan');
foreach (['xlsx' => 'PK', 'pdf' => '%PDF'] as $fmt => $magic) {
    $ch = curl_init($BASE . '/api/report?type=penjualan&format=' . $fmt . '&from=2026-01-01&to=2026-12-31');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $a->jar]); $b = curl_exec($ch); curl_close($ch);
    t(str_starts_with((string)$b, $magic) && strlen((string)$b) > 300, "ekspor $fmt valid (" . strlen((string)$b) . ' byte)');
}
[$c] = $a->req('GET', '/api/att.config'); // metode salah
t($c === 405, 'metode HTTP salah ditolak (405)');
[$c, $j] = $a->req('POST', '/api/crud.save', ['e' => 'users', 'data' => ['id' => 1, 'name' => 'Admin ND', 'role' => 'kasir', 'email' => 'admin@ndbeauty.id', 'active' => 1]]); t($c === 422, 'admin tidak bisa menurunkan perannya sendiri');

echo "== Nama pengguna ==\n";
foreach (['kasir', 'KASIR', '081200000003', '+62 812-0000-0003', 'kasir@ndbeauty.id'] as $ident) { $x = new Client($BASE); [$c, $j] = $x->login($ident); t($c === 200 && $j['user']['role'] === 'kasir', "masuk dengan \"$ident\""); }
$uname = 'uji' . random_int(1000, 9999);
[$c] = $a->req('POST', '/api/crud.save', ['e' => 'users', 'data' => ['name' => 'Uji Nama', 'role' => 'kasir', 'username' => $uname, 'password' => 'abcd', 'active' => 1]]); t($c === 200, 'admin membuat pegawai tanpa email');
$x = new Client($BASE); [$c] = $x->login($uname, 'abcd'); t($c === 200, 'pegawai baru masuk dengan sandi pendek');
$hp = '08' . random_int(1000000000, 1999999999);
$x = new Client($BASE); $x->csrfFromPage(); [$c] = $x->req('POST', '/api/auth.register', ['name' => 'Tamu Uji', 'phone' => $hp, 'username' => 't' . $uname, 'password' => 'rahasia1']); t($c === 200, 'pelanggan daftar dengan nama pengguna');
$x = new Client($BASE); [$c] = $x->login('t' . $uname, 'rahasia1'); t($c === 200, 'pelanggan masuk dengan nama pengguna');

echo "== Struk & printer ==\n";
foreach (['receipt.list', 'receipt.test', 'receipt.get?id=1'] as $ep) { [$c] = $t->req('GET', '/api/' . $ep); t($c === 403, "terapis tidak boleh /$ep"); [$c] = $p->req('GET', '/api/' . $ep); t($c === 403, "pelanggan tidak boleh /$ep"); }
[$c, $j] = $k->req('GET', '/api/receipt.test'); t($c === 200 && str_starts_with(base64_decode($j['receipt']['data']), "\x1B@"), 'kasir mengambil data tes cetak ESC/POS');
[$c, $j] = $k->req('GET', '/api/receipt.list'); t($c === 200 && is_array($j['rows']), 'kasir melihat daftar struk');
[$c] = $k->req('GET', '/api/receipt.get?no=TIDAK-ADA'); t($c === 422, 'struk tak dikenal ditolak');
[$c] = $k->req('GET', '/api/receipt.sample'); t($c === 403, 'pratinjau pengaturan struk khusus admin');
[$c, $j] = $a->req('GET', '/api/receipt.sample'); t($c === 200 && count($j['receipt']['blocks']) > 15, 'admin melihat pratinjau struk');
foreach (['/s/struk', '/s/printer', '/s/kasir', '/s/'] as $pg) { [$c, $j] = $k->page($pg); t($c === 200 && !preg_match('/(Warning|Fatal error|Notice|Deprecated):/', $j['_raw'] ?? ''), "halaman kasir $pg tampil"); }
foreach (['/s/struk', '/s/printer'] as $pg) { [$c] = $t->page($pg); t($c === 403, "terapis tidak boleh membuka $pg"); }

echo "== Pembatasan percobaan masuk ==\n";
$x = new Client($BASE); for ($i = 0; $i < 8; $i++) $x->login($uname, 'salah');
[$c, $j] = $x->login('uji-lain-' . $uname, 'abcd'); t($c === 422, 'akun lain tetap diproses');
[$c, $j] = $x->login($uname, 'abcd'); t($c === 422 && str_contains($j['error'], 'Terlalu banyak'), '8 kali salah → akun ditahan 15 menit');

echo "== Promo di kasir & hapus transaksi (HTTP) ==\n";
DB::exec("UPDATE promos SET status='active', starts=?, ends=?", [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('+10 days'))]);
[$c, $cat] = $k->req('GET', '/api/pos.catalog'); t($c === 200 && count($cat['promos']) === 8 && $cat['promos'][0]['price'] === 89000, 'katalog kasir memuat promo yang berlaku');
$k->req('POST', '/api/cash.open', ['opening_cash' => 0]);
[$c, $j] = $k->req('POST', '/api/pos.open', ['walkin' => true]); $sid = (int)$j['sale']['id'];
[$c, $j] = $k->req('POST', '/api/pos.update', ['id' => $sid, 'lines' => [['type' => 'promo', 'ref_id' => 999999, 'qty' => 1]]]); t($c === 422, 'promo tidak dikenal ditolak');
$promoId = (int)$cat['promos'][0]['id'];
$pmId = (int)DB::val('SELECT promo_id FROM promo_items WHERE id=?', [$promoId]); $pm = DB::one('SELECT * FROM promos WHERE id=?', [$pmId]);
DB::exec('UPDATE promos SET ends=? WHERE id=?', [date('Y-m-d', strtotime('-1 day')), $pmId]);
[$c, $j] = $a->req('POST', '/api/promo.status', ['id' => $pmId, 'status' => 'active']); t($c === 422, 'promo yang masa berlakunya habis tidak bisa diaktifkan');
[$c, $j] = $a->req('POST', '/api/promo.status', ['id' => $pmId, 'status' => 'ended']); [$c2, $cat2] = $k->req('GET', '/api/pos.catalog'); t($c === 200 && $cat2['promos'] === [] && $cat2['promos_off'] === [], 'Selesaikan Promo: hilang dari kasir tanpa sisa pemberitahuan');
DB::update('promos', ['status' => 'active', 'ends' => $pm['ends']], 'id=?', [$pmId]);
[$c, $j] = $k->req('POST', '/api/pos.update', ['id' => $sid, 'lines' => [['type' => 'promo', 'ref_id' => $promoId, 'qty' => 1]]]); t($c === 200 && (int)$j['sale']['total'] === 89000 && (int)$j['sale']['items'][0]['promo_item_id'] === $promoId, 'kasir menambah promo → total memakai harga promo');
[$c, $j] = $k->req('POST', '/api/pos.pay', ['id' => $sid, 'method' => 'cash', 'received' => 100000, 'idem_key' => 'http-promo-1']); $rno = (string)($j['sale']['receipt_no'] ?? ''); t($c === 200 && $rno !== '', 'transaksi promo dibayar: ' . $rno);
[$c] = $k->req('GET', '/api/data.delete_preview?type=sale&id=' . $sid); t($c === 403, 'kasir tidak boleh melihat pratinjau hapus');
[$c] = $k->req('POST', '/api/data.delete', ['type' => 'sale', 'id' => $sid, 'reason' => 'uji', 'confirm' => $rno]); t($c === 403, 'kasir tidak boleh menghapus transaksi');
[$c] = $m->req('POST', '/api/data.delete', ['type' => 'sale', 'id' => $sid, 'reason' => 'uji', 'confirm' => $rno]); t($c === 403, 'manager tidak boleh menghapus transaksi');
[$c, $j] = $a->req('GET', '/api/data.delete_preview?type=sale&id=' . $sid); t($c === 200 && str_contains(json_encode($j['preview']['effects']), 'Rp89.000') && $j['preview']['label'] === $rno, 'admin melihat pratinjau akibat penghapusan');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'sale', 'id' => $sid, 'reason' => '', 'confirm' => $rno]); t($c === 422, 'hapus tanpa alasan ditolak');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'sale', 'id' => $sid, 'reason' => 'transaksi uji', 'confirm' => 'SALAH']); t($c === 422, 'hapus dengan konfirmasi salah ditolak');
[$c, $j] = $a->req('GET', '/api/receipt.list'); t(in_array($rno, array_column($j['rows'], 'receipt_no'), true), 'transaksi masih ada setelah penolakan');
foreach ([['/s/struk', 'true', $a], ['/s/struk', 'false', $k]] as [$pg, $want, $cl]) { [$c, $j] = $cl->page($pg); t($c === 200 && str_contains($j['_raw'] ?? '', 'CAN_DELETE=' . $want), "tombol hapus di halaman struk: " . ($want === 'true' ? 'admin ada' : 'kasir tidak ada')); }
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'sale', 'id' => $sid, 'reason' => 'transaksi uji', 'confirm' => $rno]); t($c === 200, 'admin menghapus transaksi');
[$c, $j] = $a->req('GET', '/api/receipt.list'); t(!in_array($rno, array_column($j['rows'], 'receipt_no'), true), 'transaksi hilang dari daftar struk');
[$c] = $a->req('GET', '/api/receipt.get?no=' . $rno); t($c === 422, 'struk yang dihapus tidak bisa dibuka lagi');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'sale', 'id' => $sid, 'reason' => 'lagi', 'confirm' => $rno]); t($c === 422, 'menghapus dua kali ditolak');
t((int)DB::val("SELECT COUNT(*) FROM audit_log WHERE action='sale.delete' AND detail LIKE '%transaksi uji%'") === 1, 'tercatat di log audit');

echo "== Hapus reservasi, pelanggan, kas, stok (HTTP) ==\n";
$cuH = Customers::findOrCreate('Uji Hapus HTTP', '081366660001');
$bkH = Booking::create(['customer_id' => $cuH, 'items' => [['service_id' => $jp]], 'date' => $tomorrow, 'time' => '13:30', 'source' => 'kasir']);
[$c] = $k->req('POST', '/api/data.delete', ['type' => 'booking', 'id' => $bkH['id'], 'reason' => 'uji', 'confirm' => $bkH['code']]); t($c === 403, 'kasir tidak boleh menghapus reservasi');
[$c] = $m->req('GET', '/api/data.delete_preview?type=customer&id=' . $cuH); t($c === 403, 'manager tidak boleh menghapus pelanggan');
[$c, $j] = $a->req('GET', '/api/data.delete_preview?type=booking&id=' . $bkH['id']); t($c === 200 && $j['preview']['label'] === $bkH['code'], 'admin melihat pratinjau hapus reservasi');
[$c] = $a->req('GET', '/api/data.delete_preview?type=ngawur&id=1'); t($c === 422, 'jenis data tidak dikenal ditolak');
[$c, $j] = $a->req('GET', '/api/data.delete_preview?type=customer&id=' . $cuH); t($c === 200 && $j['preview']['label'] === 'HAPUS' && str_contains(json_encode($j['preview']['effects']), 'Pelanggan Umum'), 'pratinjau hapus pelanggan: riwayat menjadi Pelanggan Umum');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'customer', 'id' => $cuH, 'reason' => 'uji hapus pelanggan', 'confirm' => 'hapus']); t($c === 200 || $c === 422, 'konfirmasi dicek persis (huruf kecil ditolak atau diterima sesuai aturan)');
t(DB::val('SELECT 1 FROM customers WHERE id=?', [$cuH]) !== null, 'konfirmasi huruf kecil "hapus" tidak cukup: pelanggan masih ada');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'customer', 'id' => $cuH, 'reason' => 'uji hapus pelanggan', 'confirm' => 'HAPUS']); t($c === 200 && !DB::val('SELECT 1 FROM customers WHERE id=?', [$cuH]), 'admin menghapus pelanggan');
[$c, $j] = $k->req('GET', '/api/queue?date=' . $tomorrow); $row = array_values(array_filter($j['bookings'], fn($x) => $x['code'] === $bkH['code']))[0] ?? null;
t($c === 200 && $row && $row['customer'] === 'Pelanggan Umum', 'reservasi pelanggan yang dihapus tetap ada, atas nama Pelanggan Umum');
[$c, $j] = $k->req('GET', '/api/cust.search?q=Umum'); t($c === 200 && !str_contains(json_encode($j), 'Pelanggan Umum'), 'Pelanggan Umum tidak muncul di pencarian');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'booking', 'id' => $bkH['id'], 'reason' => 'uji hapus reservasi', 'confirm' => $bkH['code']]); t($c === 200 && !DB::val('SELECT 1 FROM bookings WHERE id=?', [(int)$bkH['id']]), 'admin menghapus reservasi');
[$c, $j] = $a->req('POST', '/api/cash.move', ['kind' => 'in', 'account_id' => (int)DB::val("SELECT id FROM accounts WHERE type='cash'"), 'category' => 'setoran_modal', 'amount' => 123000, 'note' => 'modal uji HTTP']);
$cmid = (int)$j['id'];
[$c, $j] = $a->req('GET', '/api/cash.list?from=' . date('Y-m-d') . '&to=' . date('Y-m-d')); $mine = array_values(array_filter($j['rows'], fn($x) => (int)$x['id'] === $cmid))[0] ?? [];
t(($mine['can_delete'] ?? false) === true, 'admin melihat tombol hapus pada mutasi manual');
[$c, $j] = $m->req('GET', '/api/cash.list?from=' . date('Y-m-d') . '&to=' . date('Y-m-d')); t($c === 200 && !array_key_exists('can_delete', $j['rows'][0] ?? []), 'manager tidak mendapat tombol hapus mutasi');
[$c, $j] = $k->req('POST', '/api/pos.open', ['walkin' => true]); $sid2 = (int)$j['sale']['id'];
$k->req('POST', '/api/pos.update', ['id' => $sid2, 'lines' => [['type' => 'promo', 'ref_id' => $promoId, 'qty' => 1]]]);
$k->req('POST', '/api/pos.pay', ['id' => $sid2, 'method' => 'cash', 'received' => 100000, 'idem_key' => 'http-promo-2']);
[$c, $j] = $a->req('GET', '/api/data.delete_preview?type=cash&id=' . (int)DB::val("SELECT id FROM cash_movements WHERE ref_type='sale' AND ref_id=?", [$sid2])); t($c === 422 && str_contains($j['error'], 'penjualan'), 'mutasi dari penjualan tidak bisa dihapus langsung');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'cash', 'id' => $cmid, 'reason' => 'uji', 'confirm' => 'HAPUS']); t($c === 200 && !DB::val('SELECT 1 FROM cash_movements WHERE id=?', [$cmid]), 'admin menghapus mutasi kas manual');
$shamp = (int)DB::val("SELECT id FROM products WHERE name='Shampoo ND 250 ml'"); $on0 = Stock::onHand($shamp);
[$c] = $a->req('POST', '/api/stock.purchase', ['product_id' => $shamp, 'qty' => 4, 'unit_cost' => 40000, 'account_id' => (int)DB::val("SELECT id FROM accounts WHERE type='cash'"), 'note' => 'beli uji HTTP']); t($c === 200 && Stock::onHand($shamp) === $on0 + 4, 'pembelian stok dicatat');
[$c, $j] = $a->req('GET', '/api/stock.card?id=' . $shamp); $buy = array_values(array_filter($j['rows'], fn($x) => $x['move_type'] === 'purchase'))[0];
t($buy['can_delete'] === true, 'admin melihat tombol hapus pada catatan pembelian');
[$c, $j] = $m->req('GET', '/api/stock.card?id=' . $shamp); t($c === 200 && !array_key_exists('can_delete', $j['rows'][0]), 'manager tidak mendapat tombol hapus stok');
[$c] = $a->req('POST', '/api/data.delete', ['type' => 'stock', 'id' => (int)$buy['id'], 'reason' => 'uji hapus stok', 'confirm' => 'HAPUS']); t($c === 200 && Stock::onHand($shamp) === $on0 && !DB::val("SELECT 1 FROM cash_movements WHERE ref_type='stock' AND ref_id=?", [(int)$buy['id']]), 'stok kembali & pencatatan kas pembelian ikut terhapus');
t((int)DB::val("SELECT COUNT(*) FROM audit_log WHERE action IN ('booking.delete','customer.delete','cash.delete','stock.delete')") === 4, 'keempat penghapusan tercatat di log audit');

echo "== Petunjuk jam penuh (HTTP) ==\n";
$q = http_build_query(['items' => json_encode([['service_id' => $jp]]), 'date' => $tomorrow, 'staff' => 1]);
[$c, $j] = $k->req('GET', '/api/slots?' . $q); t($c === 200 && !array_key_exists('why', $j), 'kondisi normal: tidak ada petunjuk (ada jam tersedia)');
DB::exec("UPDATE resources SET active=0 WHERE type='headspa'");
[$c, $j] = $k->req('GET', '/api/slots?' . $q); t($c === 200 && isset($j['why']) && str_contains(implode(' ', $j['why']), 'Kursi Head Spa'), 'petugas mendapat petunjuk penyebab semua jam penuh');
[$c, $j] = $p->req('GET', '/api/slots?' . http_build_query(['items' => json_encode([['service_id' => $jp]]), 'date' => $tomorrow])); t($c === 200 && !array_key_exists('why', $j) && array_filter($j['slots'], fn($s) => $s['free'] > 0) === [], 'pelanggan tetap melihat jam penuh tanpa petunjuk internal');
DB::exec("UPDATE resources SET active=1 WHERE type='headspa'");

echo "== Booking bebas & laporan (HTTP) ==\n";
$d4 = date('Y-m-d', strtotime('+4 days')); $cuB = Customers::findOrCreate('Uji Bebas HTTP', '081366660002');
$q4 = http_build_query(['items' => json_encode([['service_id' => $jp]]), 'date' => $d4, 'time' => '06:00']);
[$c, $j] = $k->req('GET', '/api/booking.check?' . $q4); t($c === 200 && str_contains(implode(' ', $j['warnings']), 'jam booking') && $j['end'] === '07:30', 'pratinjau booking bebas memberi peringatan jam operasional');
[$c] = $p->req('GET', '/api/booking.check?' . $q4); t($c === 403, 'pelanggan tidak boleh memakai pratinjau booking petugas');
$bodyB = ['customer_id' => $cuB, 'items' => [['service_id' => $jp]], 'date' => $d4, 'time' => '06:00', 'source' => 'kasir'];
[$c] = $k->req('POST', '/api/sbooking.create', $bodyB); t($c === 422 || $c === 409, 'booking biasa di luar jam operasional ditolak');
[$c] = $p->req('POST', '/api/sbooking.create', $bodyB + ['free' => true]); t($c === 403, 'pelanggan tidak bisa membuat booking bebas');
[$c, $j] = $k->req('POST', '/api/sbooking.create', $bodyB + ['free' => true]); t($c === 200 && $j['booking']['therapist_id'] === null && $j['booking']['start'] === '06:00', 'petugas membuat booking bebas tanpa terapis');
[$c, $j] = $k->req('GET', '/api/queue?date=' . $d4); t($c === 200 && count(array_filter($j['bookings'], fn($x) => $x['therapist_id'] === null)) === 1, 'booking bebas tampil di antrean');
$rq = '/api/report?type=penjualan&from=' . date('Y-m-d') . '&to=' . date('Y-m-d');
[$c, $j] = $a->req('GET', $rq); t($c === 200 && ($j['report']['del']['type'] ?? '') === 'sale' && $j['report']['del']['ids'] !== [], 'admin mendapat id transaksi di laporan penjualan');
[$c, $j] = $m->req('GET', $rq); t($c === 200 && !isset($j['report']['del']), 'manager tidak mendapat tombol hapus di laporan');

echo "== Kondisi terapis langsung (HTTP) ==\n";
[$c, $j] = (new Client($BASE))->req('GET', '/api/live.public'); t($c === 200 && isset($j['live']['summary']['headline']) && is_array($j['live']['therapists']), 'kondisi terapis dapat dilihat tanpa login');
t(!str_contains(json_encode($j), '"customer"') && !str_contains(json_encode($j), '"code"'), 'info publik tidak memuat data pelanggan atau kode reservasi');
[$c] = $p->req('GET', '/api/live.board'); t($c === 403, 'pelanggan tidak boleh melihat papan kasir');
[$c, $j] = $k->req('GET', '/api/live.board'); t($c === 200 && isset($j['live']['therapists']), 'kasir melihat papan terapis');
$cuL = Customers::findOrCreate('Uji Timer HTTP', '081366660003');
$t1h = (int)DB::val("SELECT id FROM users WHERE username='terapis1'");
$bL = Booking::createFree(['customer_id' => $cuL, 'items' => [['service_id' => $jp]], 'date' => date('Y-m-d'), 'time' => '12:00', 'therapist_id' => $t1h, 'source' => 'walkin']);
Booking::checkin((int)$bL['id'], null);
[$c] = $p->req('POST', '/api/booking.start', ['id' => $bL['id']]); t($c === 403, 'pelanggan tidak boleh memulai perawatan');
[$c, $j] = $k->req('POST', '/api/booking.start', ['id' => $bL['id'], 'ago' => 10]); t($c === 200 && $j['booking']['status'] === 'inservice' && $j['booking']['started_ts'] > 0 && $j['booking']['duration'] === 90, 'kasir memulai perawatan lewat API; timer tercatat');
[$c, $j] = $k->req('GET', '/api/queue?date=' . date('Y-m-d')); $qb = array_values(array_filter($j['bookings'], fn($x) => $x['code'] === $bL['code']))[0] ?? null;
t($qb && $qb['status'] === 'inservice' && $qb['started_ts'] > 0 && isset($j['now_ts']), 'antrean memuat waktu mulai dan jam server untuk pewaktu');
[$c, $j] = $k->req('GET', '/api/live.board'); $mel = array_values(array_filter($j['live']['therapists'], fn($x) => $x['state'] === 'melayani'))[0] ?? null;
t($mel && $mel['customer'] === 'Uji Timer HTTP' && $mel['remaining_min'] > 0, 'papan kasir menampilkan perawatan berjalan beserta sisa waktu');
[$c, $j] = (new Client($BASE))->req('GET', '/api/live.public'); t(str_contains(json_encode($j['live']['summary']), 'Terapis kosong paling cepat') || $j['live']['summary']['ready'] > 0, 'info publik ikut berubah mengikuti perawatan yang berjalan');
[$c, $j] = $k->req('POST', '/api/booking.finish', ['id' => $bL['id']]); t($c === 200 && $j['booking']['status'] === 'done', 'kasir menyelesaikan perawatan lewat API');

echo "== Kuota layanan (HTTP) ==\n";
$krS = (int)DB::val("SELECT id FROM services WHERE name='Korean Head Spa'"); $rowK = DB::one('SELECT * FROM services WHERE id=?', [$krS]);
[$c] = $k->req('POST', '/api/crud.save', ['e' => 'services', 'data' => ['quota' => 2] + $rowK]); t($c === 403, 'kasir tidak boleh mengatur kuota layanan');
[$c] = $a->req('POST', '/api/crud.save', ['e' => 'services', 'data' => ['quota' => 2] + $rowK]); t($c === 200, 'admin menetapkan kuota layanan');
[$c, $j] = $a->req('GET', '/api/crud.list?e=services'); $kq = array_values(array_filter($j['rows'], fn($x) => (int)$x['id'] === $krS))[0];
t((int)$kq['quota'] === 2 && array_key_exists('quota_now', $kq), 'katalog admin memuat kuota dan pemakaian saat ini');
[$c] = $a->req('POST', '/api/crud.save', ['e' => 'services', 'data' => ['quota' => 500] + $rowK]); t($c === 422, 'kuota di atas 100 ditolak');
DB::exec('DELETE FROM therapist_services'); DB::exec('UPDATE resources SET active=0');
$d6 = date('Y-m-d', strtotime('+6 days')); $qs6 = http_build_query(['items' => json_encode([['service_id' => $krS]]), 'date' => $d6]);
$slot10 = fn(array $j) => array_values(array_filter($j['slots'], fn($x) => $x['time'] === '10:00'))[0];
[$c, $j] = $p->req('GET', '/api/slots?' . $qs6); t($c === 200 && $slot10($j)['free'] === 2, 'pelanggan melihat 2 tempat tersedia sesuai kuota');
[$c] = $p->req('POST', '/api/booking.create', ['items' => [['service_id' => $krS]], 'date' => $d6, 'time' => '10:00']); t($c === 200, 'pelanggan booking jam itu (kuota 1 dari 2)');
$cq1 = Customers::findOrCreate('Uji Kuota HTTP 1', '081366660011'); $cq2 = Customers::findOrCreate('Uji Kuota HTTP 2', '081366660012');
$bodyQ = fn(int $cid) => ['customer_id' => $cid, 'items' => [['service_id' => $krS]], 'date' => $d6, 'time' => '10:00', 'source' => 'kasir'];
[$c] = $k->req('POST', '/api/sbooking.create', $bodyQ($cq1)); t($c === 200, 'kasir booking jam yang sama (kuota 2 dari 2)');
[$c, $j] = $k->req('POST', '/api/sbooking.create', $bodyQ($cq2)); t($c === 409 && !empty($j['slot_taken']), 'booking ketiga pada jam yang sama ditolak: kuota habis');
[$c, $j] = $p->req('GET', '/api/slots?' . $qs6); t($slot10($j)['status'] === 'penuh', 'jam itu kini tampil penuh bagi pelanggan');
DB::exec('UPDATE resources SET active=1'); DB::exec('UPDATE services SET quota=0');

echo "== Lupa kata sandi (HTTP) ==\n";
S_set('mail_driver', 'log'); S_set('app_url', 'https://ndbeauty.id');
[$c] = $k->req('POST', '/api/mail.test', ['to' => 'x@example.test']); t($c === 403, 'kasir tidak boleh menguji email');
$logf = APP_ROOT . '/storage/mail.log'; @unlink($logf);
$lastToken = function () use ($logf): ?string { preg_match_all('~token=([a-f0-9]{64})~', (string)@file_get_contents($logf), $mt); return $mt[1] ? end($mt[1]) : null; };
$login = new Client($BASE); [$c] = $login->page('/login'); [$c2, $j2] = $login->page('/login');
t($c === 200 && str_contains($j2['_raw'] ?? '', 'Lupa kata sandi?'), 'halaman masuk punya tautan "Lupa kata sandi?"');
[$c, $j] = $login->page('/lupa'); t($c === 200 && str_contains($j['_raw'] ?? '', 'Kirim Tautan'), 'halaman lupa kata sandi tampil');
$sess = new Client($BASE); $sess->login('kasir'); [$c] = $sess->req('GET', '/api/queue'); t($c === 200, 'kasir sedang masuk di perangkat lain');
$f = new Client($BASE); $f->csrfFromPage();
[$c, $j] = $f->req('POST', '/api/auth.forgot', ['ident' => 'kasir@ndbeauty.id']); $adaBody = json_encode($j);
$t1 = $lastToken();
[$c2, $j2] = $f->req('POST', '/api/auth.forgot', ['ident' => 'tidak-ada-akun-ini']);
t($c === 200 && $c2 === 200 && $adaBody === json_encode($j2), 'jawaban sama untuk akun yang ada dan yang tidak ada');
t($t1 !== null && str_contains((string)file_get_contents($logf), 'To: kasir@ndbeauty.id'), 'email tautan "terkirim" ke kasir');
[$c] = $f->req('POST', '/api/auth.forgot', ['ident' => 'x'], false); t($c === 419, 'permintaan tanpa token CSRF ditolak');
[$c, $j] = $f->page('/reset?token=' . $t1); t($c === 200 && str_contains($j['_raw'] ?? '', 'Buat Kata Sandi Baru'), 'tautan berlaku menampilkan formulir kata sandi baru');
[$c, $j] = $f->page('/reset?token=' . str_repeat('a', 64)); t($c === 200 && str_contains($j['_raw'] ?? '', 'Tautan Tidak Berlaku'), 'tautan palsu ditolak');
$ch = curl_init($BASE . '/reset?token=' . $t1); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]); $raw = (string)curl_exec($ch); curl_close($ch);
t(stripos($raw, 'Referrer-Policy: no-referrer') !== false, 'halaman reset tidak membocorkan token lewat Referer');
[$c, $j] = $f->req('POST', '/api/auth.reset', ['token' => $t1, 'password' => 'abc']); t($c === 422, 'kata sandi terlalu pendek ditolak');
[$c, $j] = $f->req('POST', '/api/auth.reset', ['token' => $t1, 'password' => 'sandi-baru-9']); t($c === 200, 'kata sandi baru tersimpan');
[$c] = $f->req('POST', '/api/auth.reset', ['token' => $t1, 'password' => 'sandi-baru-9']); t($c === 422, 'tautan tidak bisa dipakai dua kali');
$n = new Client($BASE); [$c] = $n->login('kasir', 'sandi-baru-9'); t($c === 200, 'masuk dengan kata sandi baru');
$o = new Client($BASE); [$c] = $o->login('kasir', 'ND-Demo2026'); t($c === 422, 'kata sandi lama tidak berlaku');
[$c] = $sess->req('GET', '/api/queue'); t($c === 401, 'sesi lama di perangkat lain otomatis keluar setelah kata sandi diganti');
[$c] = $n->req('GET', '/api/queue'); t($c === 200, 'sesi baru tetap aktif');
[$c] = $n->req('POST', '/api/me.password', ['old' => 'sandi-baru-9', 'new' => 'sandi-baru-10']); t($c === 200, 'ganti sandi sendiri');
[$c] = $n->req('GET', '/api/queue'); t($c === 200, 'sesi yang mengganti sandi tetap aktif');
[$c, $j] = $a->req('POST', '/api/mail.test', ['to' => 'admin@example.test']); t($c === 200, 'admin menguji pengiriman email');
[$c, $j] = $a->req('GET', '/api/settings.get'); t($c === 200 && !array_key_exists('smtp_pass', $j['s']) && !str_contains(json_encode($j), 'smtp_pass":"'), 'kata sandi SMTP tidak dikirim ke browser');
[$c] = $a->req('POST', '/api/settings.save', ['s' => ['mail_driver' => 'log']]); t($c === 422, 'cara kirim "log" tidak bisa dipilih lewat antarmuka');
[$c] = $a->req('POST', '/api/settings.save', ['s' => ['mail_from' => 'bukan email']]); t($c === 422, 'alamat pengirim tidak valid ditolak');
[$c] = $a->req('POST', '/api/settings.save', ['s' => ['app_url' => 'javascript:alert(1)']]); t($c === 422, 'alamat situs tidak valid ditolak');
[$c] = $a->req('POST', '/api/settings.save', ['s' => ['smtp_pass' => 'rahasia-smtp', 'smtp_host' => 'mail.ndbeauty.id']]); t($c === 200, 'admin menyimpan akun SMTP');
t(S('smtp_pass') === 'rahasia-smtp' || DB::val("SELECT v FROM settings WHERE k='smtp_pass'") === 'rahasia-smtp', 'kata sandi SMTP tersimpan');
[$c, $j] = $a->req('GET', '/api/settings.get'); t(($j['smtp_pass_set'] ?? false) === true, 'antarmuka tahu kata sandi SMTP sudah tersimpan');
[$c] = $a->req('POST', '/api/settings.save', ['s' => ['app_url' => 'https://ndbeauty.id/app/']]); t($c === 200 && DB::val("SELECT v FROM settings WHERE k='app_url'") === 'https://ndbeauty.id', 'alamat situs dirapikan (tanpa /app dan garis miring)');

echo "\nHasil: $pass lulus, $fail gagal\n";
exit($fail ? 1 : 0);
