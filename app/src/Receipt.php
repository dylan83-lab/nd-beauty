<?php
declare(strict_types=1);

/**
 * Struk salon/spa untuk kertas thermal 58 mm (VSC TM-58V: area cetak 48 mm = 384 titik).
 * Satu sumber untuk pratinjau layar, cetak browser, teks WhatsApp, dan perintah ESC/POS.
 * Gaya baris: 'n' normal, 'b' tebal (keduanya 32 karakter), 'l' besar 2x (16 karakter).
 */
final class Receipt
{
    public const W = 32;
    public const WL = 16;

    /** @param array $s hasil Pos::view() untuk transaksi yang sudah dibayar. */
    public static function blocks(array $s): array
    {
        $B = [];
        $add = function (string $t, string $st = 'n') use (&$B) { $B[] = ['t' => rtrim($t), 's' => $st]; };
        $mid = function (string $text, string $st = 'n') use ($add) {
            $w = $st === 'l' ? self::WL : self::W;
            foreach (self::wrap($text, $w) as $x) $add(self::center($x, $w), $st);
        };
        $field = function (string $label, string $value) use ($add) {
            $head = str_pad($label, 9) . ' : ';
            foreach (self::wrap($value, self::W - strlen($head)) ?: ['-'] as $i => $x) $add(($i ? str_repeat(' ', strlen($head)) : $head) . $x);
        };
        $row = function (string $l, string $r, string $st = 'n') use ($add) { foreach (self::row($l, $r) as $x) $add($x, $st); };
        $num = fn($n) => number_format((int)$n, 0, ',', '.');
        $date = fn(?string $d) => $d ? date('d/m/Y', strtotime($d)) : '-';
        $rule = str_repeat('-', self::W);

        // ---- Kepala usaha ----
        $title = trim((string)S('receipt_title', '')) ?: (string)S('biz_name', 'ND Japanese Head Spa');
        foreach (self::balance(mb_strtoupper($title), self::WL) as $x) $add(self::center($x, self::WL), 'l');
        $tag = trim((string)S('biz_tagline', ''));
        if ($tag !== '') $mid($tag);
        $mid(trim((string)S('receipt_address', '')) ?: (string)S('biz_address', ''));
        $wa = preg_replace('/\D+/', '', (string)S('biz_wa', ''));
        if ($wa !== '') $mid('WA ' . trim(chunk_split($wa, 4, '-'), '-'));
        foreach (self::lines((string)S('receipt_social', '')) as $x) $mid($x);
        $add(str_repeat('=', self::W));

        // ---- Data transaksi ----
        $field('No', (string)$s['receipt_no']);
        $field('Tanggal', date('d/m/Y H:i', strtotime((string)$s['paid_at'])));
        $field('Kasir', (string)($s['cashier_name'] ?? '-'));
        $c = $s['customer'] ?? null;
        $field('Pelanggan', $c ? (string)$c['name'] : 'Umum');
        $bk = $s['booking'] ?? null;
        if ($bk) {
            if (!empty($bk['therapist_name'])) $field('Terapis', (string)$bk['therapist_name']);
            $field('Reservasi', $bk['code'] . ' (' . $bk['start_hm'] . ')');
        }
        $add($rule);

        // ---- Layanan & produk ----
        $refunded = 0;
        foreach ($s['items'] as $i) {
            foreach (self::wrap((string)$i['name'], self::W) as $x) $add($x);
            $row(' ' . (int)$i['qty'] . ' x ' . $num($i['price']), $num((int)$i['price'] * (int)$i['qty']));
            $refunded += (int)($i['refunded_amt'] ?? 0);
        }
        $add($rule);

        // ---- Total & pembayaran ----
        $row('Subtotal', $num($s['subtotal']));
        if ((int)$s['disc_member'] > 0) $row('Diskon member', '-' . $num($s['disc_member']));
        if ((int)$s['disc_manual'] > 0) $row('Potongan', '-' . $num($s['disc_manual']));
        if ((int)$s['disc_points'] > 0) $row('Tukar ' . (int)($s['points_used'] ?? 0) . ' poin', '-' . $num($s['disc_points']));
        $add($rule);
        $row('TOTAL', 'Rp ' . $num($s['total']), 'b');
        if (($s['method'] ?? '') === 'cash') {
            $row((string)$s['method_label'], $num($s['cash_received'] ?? $s['total']));
            $row('Kembali', $num($s['change_amt'] ?? 0));
        } else {
            $row((string)($s['method_label'] ?: 'Pembayaran'), $num($s['total']));
            if (!empty($s['pay_ref'])) $field('Ref', (string)$s['pay_ref']);
        }
        if ($refunded > 0) {
            $row('Dikembalikan', '-' . $num($refunded));
            $mid($refunded >= (int)$s['total'] ? '*** DIREFUND ***' : '*** SEBAGIAN DIREFUND ***', 'b');
        } else {
            $mid('*** LUNAS ***', 'b');
        }

        // ---- Member & poin ----
        if ($c && S('receipt_show_points', '1') === '1') {
            $m = $c['member'] ?? ['active' => false];
            $earned = (int)($s['points_earned'] ?? 0);
            if ($m['active'] || $earned > 0 || (int)($c['points'] ?? 0) > 0) {
                $add($rule);
                if ($m['active']) { $field('Member', (string)$m['plan']['name']); $field('Berlaku', 's/d ' . $date($m['until'])); }
                if ($earned > 0) $row('Poin transaksi ini', '+' . $num($earned));
                $row('Poin saat ini', $num($c['points'] ?? 0));
            }
        }

        // ---- Penutup ----
        $add($rule);
        foreach (self::lines((string)S('receipt_note', '')) as $x) $mid($x);
        $footer = (string)S('receipt_footer', '');
        if ($tag !== '') $footer = str_replace($tag, '', $footer); // slogan sudah ada di kepala struk
        foreach (self::lines($footer) as $x) $mid($x);

        return $B;
    }

    /** Halaman uji cetak: memastikan lebar 32 karakter pas di kertas 58 mm. */
    public static function testBlocks(): array
    {
        $n = fn(string $t, string $s = 'n') => ['t' => rtrim($t), 's' => $s];
        return [
            $n(self::center('TES CETAK', self::WL), 'l'),
            $n(self::center(self::wrap((string)S('biz_name', 'ND Japanese Head Spa'), self::W)[0] ?? '')),
            $n(self::center('Printer thermal 58 mm')),
            $n(str_repeat('=', self::W)),
            $n('12345678901234567890123456789012'),
            $n(self::row('Kiri', 'Kanan')[0]),
            $n(self::row('TOTAL', 'Rp 123.456')[0], 'b'),
            $n(str_repeat('-', self::W)),
            $n(self::center(date('d/m/Y H:i', now_ts()) . ' WIB')),
            $n(self::center('Printer tersambung dengan baik')),
        ];
    }

    /** Contoh transaksi untuk pratinjau di Pengaturan. */
    public static function sampleSale(): array
    {
        return [
            'receipt_no' => 'INV-' . date('Ymd', now_ts()) . '-001', 'paid_at' => now(), 'cashier_name' => 'Kasir ND',
            'customer' => ['name' => 'Pelanggan Contoh', 'points' => 52, 'member' => ['active' => true, 'plan' => ['name' => 'Member Silver'], 'until' => date('Y-m-d', strtotime('+1 year', now_ts()))]],
            'booking' => ['code' => 'ND-CONTOH', 'start_hm' => '13:00', 'therapist_name' => 'Sari'],
            'items' => [['name' => 'Japanese Head Spa', 'qty' => 1, 'price' => 299000], ['name' => 'Hair Tonic', 'qty' => 2, 'price' => 50000]],
            'subtotal' => 399000, 'disc_member' => 19950, 'disc_manual' => 0, 'disc_points' => 0, 'points_used' => 0, 'total' => 379050,
            'method' => 'cash', 'method_label' => 'Tunai', 'cash_received' => 400000, 'change_amt' => 20950, 'points_earned' => 37,
        ];
    }

    /** Paket siap kirim ke browser: blok pratinjau, byte ESC/POS (base64), dan teks biasa. */
    public static function package(array $blocks): array
    {
        return ['blocks' => $blocks, 'data' => base64_encode(self::escpos($blocks)), 'text' => implode("\n", array_column($blocks, 't'))];
    }

    public static function escpos(array $blocks, int $feed = 4): string
    {
        $out = "\x1B@" . "\x1Bt\x00" . "\x1Ba\x00"; // reset, code page PC437, rata kiri
        foreach ($blocks as $b) {
            if ($b['s'] === 'l') $out .= "\x1D!\x11";
            if ($b['s'] !== 'n') $out .= "\x1BE\x01";
            $out .= self::ascii($b['t']) . "\n";
            if ($b['s'] !== 'n') $out .= "\x1BE\x00";
            if ($b['s'] === 'l') $out .= "\x1D!\x00";
        }
        // Umpan kertas agar struk melewati sobekan (TM-58V tanpa pemotong otomatis).
        return $out . "\x1Bd" . chr(max(0, min(255, $feed)));
    }

    /** Hanya ASCII tercetak: aman di semua code page, dan data pelanggan tidak bisa menyisipkan perintah printer. */
    public static function ascii(string $t): string
    {
        $t = strtr($t, [
            '•' => '-', '·' => '-', '–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...', '×' => 'x', '→' => '>', "\t" => ' ',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
        ]);
        $t = preg_replace('/[\x00-\x1F\x7F]/', '', $t) ?? '';
        return preg_replace('/[^\x20-\x7E]/u', '?', $t) ?? '';
    }

    public static function center(string $t, int $width = self::W): string
    {
        return str_repeat(' ', max(0, intdiv($width - strlen($t), 2))) . $t;
    }

    /** @return string[] */
    public static function wrap(string $text, int $width): array
    {
        $text = trim(preg_replace('/ {2,}/', ' ', self::ascii(str_replace(["\r", "\n"], ' ', $text))) ?? '');
        return $text === '' ? [] : explode("\n", wordwrap($text, $width, "\n", true));
    }

    /** Bungkus judul agar panjang barisnya seimbang ("ND JAPANESE" / "HEAD SPA"). */
    public static function balance(string $text, int $width): array
    {
        $best = self::wrap($text, $width);
        for ($w = $width - 1; $w >= 6; $w--) {
            $try = self::wrap($text, $w);
            if (count($try) !== count($best) || str_word_count(implode(' ', $try)) !== str_word_count(implode(' ', $best))) break;
            $best = $try;
        }
        return $best;
    }

    /** Teks multi-baris dari pengaturan: setiap baris berdiri sendiri. */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn($x) => $x !== ''));
    }

    /** Kiri-kanan dalam lebar 32; bila tidak muat, nilai kanan turun ke baris sendiri. @return string[] */
    public static function row(string $left, string $right): array
    {
        $left = rtrim(self::ascii($left));
        $right = substr(self::ascii($right), 0, self::W);
        if (strlen($left) + strlen($right) + 1 <= self::W) return [$left . str_repeat(' ', self::W - strlen($left) - strlen($right)) . $right];
        $out = explode("\n", wordwrap($left, self::W, "\n", true));
        $out[] = str_repeat(' ', self::W - strlen($right)) . $right;
        return $out;
    }
}
