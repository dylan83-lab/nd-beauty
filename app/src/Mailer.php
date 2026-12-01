<?php
declare(strict_types=1);

/**
 * Pengiriman email. Cara kirim (Pengaturan → Email):
 *   mail — fungsi mail() bawaan server (tanpa pengaturan; di cPanel berjalan, tetapi lebih sering masuk spam)
 *   smtp — akun email domain (mis. no-reply@ndbeauty.id), disarankan
 *   log  — hanya untuk uji/pengembangan lokal: ditulis ke app/storage/mail.log, tidak dikirim
 */
final class Mailer
{
    /** Email yang "terkirim" lewat driver log (untuk pengujian). */
    public static array $outbox = [];

    public static function config(): array
    {
        return [
            'driver' => (string)S('mail_driver', 'mail'), 'from' => trim((string)S('mail_from', '')),
            'name' => trim((string)S('mail_from_name', '')) ?: (string)S('biz_name', ''),
            'host' => trim((string)S('smtp_host', '')), 'port' => (int)S('smtp_port', '465'), 'enc' => (string)S('smtp_enc', 'ssl'),
            'user' => (string)S('smtp_user', ''), 'pass' => (string)S('smtp_pass', ''),
        ];
    }

    public static function validEmail(string $e): bool
    {
        return strlen($e) <= 160 && (bool)preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}$/D', $e);
    }

    /** Kirim email teks + HTML. Melempar RuntimeException dengan alasan yang dapat dibaca. */
    public static function send(string $to, string $subject, string $text, string $html = ''): void
    {
        $c = self::config();
        $to = trim($to);
        if (!self::validEmail($to)) throw new RuntimeException('Alamat tujuan tidak valid.');
        if (!self::validEmail($c['from'])) throw new RuntimeException('Alamat pengirim belum diatur (Pengaturan → Email).');
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
        $name = trim(preg_replace('/[\r\n"<>]+/', ' ', $c['name']) ?? '');
        $domain = substr(strrchr($c['from'], '@'), 1);
        $boundary = 'nd_' . bin2hex(random_bytes(8));
        $b64 = fn(string $s) => chunk_split(base64_encode($s), 76, "\r\n");
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';

        $head = ['From: ' . ($name !== '' ? $enc($name) . ' ' : '') . '<' . $c['from'] . '>', 'MIME-Version: 1.0'];
        $body = '';
        if ($html !== '') {
            $head[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($text)
                . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($html) . "--$boundary--\r\n";
        } else {
            $head[] = 'Content-Type: text/plain; charset=UTF-8';
            $head[] = 'Content-Transfer-Encoding: base64';
            $body = $b64($text);
        }

        if ($c['driver'] === 'log') {
            self::$outbox[] = ['to' => $to, 'subject' => $subject, 'text' => $text];
            @file_put_contents(APP_ROOT . '/storage/mail.log', '---- ' . now() . "\nTo: $to\nSubject: $subject\n\n$text\n\n", FILE_APPEND);
            return;
        }
        if ($c['driver'] === 'smtp') {
            $full = implode("\r\n", array_merge($head, ['To: <' . $to . '>', 'Subject: ' . $enc($subject), 'Date: ' . date('r'), 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>'])) . "\r\n\r\n" . $body;
            self::smtp($c, $domain, $to, $full);
            return;
        }
        if (!@mail($to, $enc($subject), $body, implode("\r\n", $head), '-f' . $c['from'])) throw new RuntimeException('Server menolak mengirim email (fungsi mail). Coba cara SMTP di Pengaturan → Email.');
    }

    /** Klien SMTP sederhana: SSL (465), STARTTLS (587), atau tanpa enkripsi; AUTH LOGIN. */
    private static function smtp(array $c, string $domain, string $to, string $message): void
    {
        if ($c['host'] === '') throw new RuntimeException('Host SMTP belum diisi (Pengaturan → Email).');
        $remote = ($c['enc'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $c['host']]]);
        $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) throw new RuntimeException('Tidak dapat terhubung ke ' . $c['host'] . ':' . $c['port'] . ($errstr !== '' ? ' (' . $errstr . ')' : '') . '. Periksa host, port, dan jenis enkripsi.');
        stream_set_timeout($fp, 15);
        $read = function () use ($fp): string {
            $out = '';
            while (($line = fgets($fp, 1024)) !== false) { $out .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
            return $out;
        };
        $cmd = function (string $line, array $ok) use ($fp, $read): string {
            if ($line !== '') fwrite($fp, $line . "\r\n");
            $r = $read();
            if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('Server email menjawab: ' . trim(substr($r, 0, 200) ?: 'tidak ada jawaban (waktu habis)'));
            return $r;
        };
        try {
            $cmd('', [220]);
            $cmd('EHLO ' . $domain, [250]);
            if ($c['enc'] === 'tls') {
                $cmd('STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('Gagal memulai koneksi aman (STARTTLS). Periksa host dan port.');
                $cmd('EHLO ' . $domain, [250]);
            }
            if ($c['user'] !== '') {
                $cmd('AUTH LOGIN', [334]);
                $cmd(base64_encode($c['user']), [334]);
                $cmd(base64_encode($c['pass']), [235]);
            }
            $cmd('MAIL FROM:<' . $c['from'] . '>', [250]);
            $cmd('RCPT TO:<' . $to . '>', [250, 251]);
            $cmd('DATA', [354]);
            fwrite($fp, preg_replace('/^\./m', '..', $message) . "\r\n.\r\n");
            $cmd('', [250]);
            @fwrite($fp, "QUIT\r\n");
        } finally { @fclose($fp); }
    }
}
