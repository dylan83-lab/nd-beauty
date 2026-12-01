<?php
declare(strict_types=1);

/**
 * Atur ulang kata sandi lewat tautan email.
 * Token acak 256-bit; yang disimpan hanya hash-nya. Sekali pakai, berlaku 60 menit, permintaan dibatasi,
 * dan jawaban untuk pengguna tidak membedakan akun yang ada/tidak ada.
 */
final class Reset
{
    public const TTL_MIN = 60;
    public const PER_USER_HOUR = 3;
    public const PER_IP_HOUR = 10;

    /**
     * Catat permintaan. Mengembalikan fungsi pengirim email (dijalankan setelah respons dikirim) atau null bila
     * tidak ada yang perlu dikirim (akun tidak ada, tanpa email, atau terlalu sering) — pemanggil tidak boleh membedakannya.
     */
    public static function request(string $ident, string $ip): ?callable
    {
        $ident = mb_strtolower(trim($ident));
        if ($ident === '' || mb_strlen($ident) > 160) return null;
        $since = date('Y-m-d H:i:s', now_ts() - 3600);
        $ipKey = 'rst:' . substr($ip, 0, 40);
        if ((int)DB::val('SELECT COUNT(*) FROM login_attempts WHERE ident=? AND at>=?', [$ipKey, $since]) >= self::PER_IP_HOUR) return null;
        DB::insert('login_attempts', ['ident' => $ipKey, 'ip' => '', 'at' => now()]); // ip kosong: tidak ikut batas percobaan masuk

        $u = Auth::findByIdent($ident);
        if (!$u || !Mailer::validEmail((string)$u['email'])) return null;
        if ((int)DB::val('SELECT COUNT(*) FROM password_resets WHERE user_id=? AND created_at>=?', [$u['id'], $since]) >= self::PER_USER_HOUR) return null;

        $token = bin2hex(random_bytes(32));
        DB::tx(function () use ($u, $token, $ip) {
            DB::exec('UPDATE password_resets SET used_at=? WHERE user_id=? AND used_at IS NULL', [now(), $u['id']]); // tautan lama hangus
            DB::insert('password_resets', ['user_id' => (int)$u['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', now_ts() + self::TTL_MIN * 60), 'created_at' => now(), 'ip' => substr($ip, 0, 45)]);
        });
        audit('password.request', 'user', (int)$u['id'], '');

        $link = self::link($token);
        $biz = (string)S('biz_name', 'ND Japanese Head Spa');
        $name = (string)$u['name'];
        $user = (string)($u['username'] ?? '');
        $to = (string)$u['email'];
        return function () use ($to, $biz, $name, $user, $link) {
            try { Mailer::send($to, 'Atur ulang kata sandi — ' . $biz, self::text($biz, $name, $user, $link), self::html($biz, $name, $user, $link)); }
            catch (Throwable $e) { @file_put_contents(APP_ROOT . '/storage/error.log', '[' . now() . '] email reset gagal: ' . $e->getMessage() . "\n", FILE_APPEND); }
        };
    }

    /** Tautan memakai alamat situs yang diatur admin (bukan header Host, agar tidak bisa dibelokkan). */
    public static function link(string $token): string
    {
        $site = rtrim((string)S('app_url', ''), '/') ?: 'https://' . preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return $site . base_url('reset') . '?token=' . $token;
    }

    /** Data tautan bila masih berlaku (belum dipakai, belum kedaluwarsa, akun aktif); selain itu null. */
    public static function inspect(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        return DB::one('SELECT r.id, r.user_id, u.name, u.username, u.role FROM password_resets r JOIN users u ON u.id=r.user_id
            WHERE r.token_hash=? AND r.used_at IS NULL AND r.expires_at>? AND u.active=1', [hash('sha256', $token), now()]);
    }

    public static function complete(string $token, string $password): void
    {
        $r = self::inspect($token);
        if (!$r) throw new UserError('Tautan tidak valid atau sudah kedaluwarsa. Minta tautan baru.');
        Auth::checkPassword($password, (string)$r['role']);
        DB::tx(function () use ($r, $password) {
            // Penanda "dipakai" bersifat atomik: dua permintaan bersamaan, hanya satu yang berhasil.
            if (DB::exec('UPDATE password_resets SET used_at=? WHERE id=? AND used_at IS NULL', [now(), $r['id']]) !== 1) throw new UserError('Tautan ini sudah dipakai. Minta tautan baru bila perlu.');
            DB::exec('UPDATE password_resets SET used_at=? WHERE user_id=? AND used_at IS NULL', [now(), $r['user_id']]);
            DB::update('users', ['pass_hash' => Auth::hash($password)], 'id=?', [$r['user_id']]);
            DB::exec('DELETE FROM login_attempts WHERE ident=?', ['u:' . $r['user_id']]);
            audit('password.reset', 'user', (int)$r['user_id'], '');
        });
    }

    private static function text(string $biz, string $name, string $user, string $link): string
    {
        return "Halo $name,\n\nKami menerima permintaan untuk mengatur ulang kata sandi akun Anda di $biz."
            . ($user !== '' ? "\nNama pengguna Anda: $user" : '')
            . "\n\nBuka tautan berikut untuk membuat kata sandi baru (berlaku " . self::TTL_MIN . " menit, hanya sekali pakai):\n$link"
            . "\n\nJika Anda tidak meminta ini, abaikan email ini. Kata sandi Anda tidak berubah.\n\n$biz";
    }

    private static function html(string $biz, string $name, string $user, string $link): string
    {
        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;color:#33191f;line-height:1.55">'
            . '<h2 style="color:#7a1230;margin:0 0 12px">' . $e($biz) . '</h2>'
            . '<p>Halo ' . $e($name) . ',</p><p>Kami menerima permintaan untuk mengatur ulang kata sandi akun Anda.'
            . ($user !== '' ? '<br>Nama pengguna Anda: <b>' . $e($user) . '</b>' : '') . '</p>'
            . '<p style="margin:22px 0"><a href="' . $e($link) . '" style="background:#7a1230;color:#fff;text-decoration:none;padding:12px 22px;border-radius:999px;display:inline-block">Buat Kata Sandi Baru</a></p>'
            . '<p style="font-size:13px;color:#7d6169">Tautan berlaku ' . self::TTL_MIN . ' menit dan hanya sekali pakai. Jika tombol tidak berfungsi, salin alamat ini ke browser:<br><span style="word-break:break-all">' . $e($link) . '</span></p>'
            . '<p style="font-size:13px;color:#7d6169">Jika Anda tidak meminta ini, abaikan email ini. Kata sandi Anda tidak berubah.</p></div>';
    }
}
