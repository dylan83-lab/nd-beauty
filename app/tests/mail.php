<?php
// Uji klien SMTP (Mailer) dengan server SMTP tiruan lokal.  php app/tests/mail.php
declare(strict_types=1);

if (($argv[1] ?? '') === 'server') { // ---- mode server tiruan: php mail.php server PORT BERKAS_LOG [ok|reject]
    [, , $port, $out, $mode] = $argv + [4 => 'ok'];
    $srv = stream_socket_server('tcp://127.0.0.1:' . $port, $en, $es);
    file_put_contents($out . '.ready', '1'); // penanda: sudah mendengarkan (jangan disambungi sekadar untuk mengecek)
    $conn = stream_socket_accept($srv, 20);
    $w = fn(string $s) => fwrite($conn, $s . "\r\n");
    $log = ''; $data = false; $auth = 0;
    $w('220 fake ESMTP');
    while (($line = fgets($conn)) !== false) {
        $log .= $line;
        if ($data) { if (rtrim($line) === '.') { $data = false; $w('250 queued'); } continue; }
        if ($auth === 1) { $auth = 2; $w('334 UGFzc3dvcmQ6'); continue; }
        if ($auth === 2) { $auth = 0; $w($mode === 'reject' ? '535 5.7.8 Authentication failed' : '235 ok'); continue; }
        $cmd = strtoupper(substr($line, 0, 4));
        if ($cmd === 'EHLO') { fwrite($conn, "250-fake\r\n250 AUTH LOGIN\r\n"); }
        elseif ($cmd === 'AUTH') { $auth = 1; $w('334 VXNlcm5hbWU6'); }
        elseif ($cmd === 'MAIL' || $cmd === 'RCPT') $w('250 ok');
        elseif ($cmd === 'DATA') { $data = true; $w('354 go'); }
        elseif ($cmd === 'QUIT') { $w('221 bye'); break; }
        else $w('500 ?');
    }
    file_put_contents($out, $log);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';
app_boot();
$pass = 0; $fail = 0;
function t(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m\n"; } }
function server(string $mode): array
{
    $port = random_int(26000, 29000);
    $out = tempnam(sys_get_temp_dir(), 'smtp'); @unlink($out . '.ready');
    $p = proc_open([PHP_BINARY, __FILE__, 'server', (string)$port, $out, $mode], [], $pipes);
    for ($i = 0; $i < 50 && !is_file($out . '.ready'); $i++) usleep(100000);
    return [$port, $out, $p];
}
function done($p, string $out): string { if (is_resource($p)) proc_close($p); return (string)@file_get_contents($out); }

S_set('mail_driver', 'smtp'); S_set('mail_from', 'no-reply@ndbeauty.id'); S_set('mail_from_name', 'ND Japanese Head Spa'); S_set('smtp_host', '127.0.0.1');
S_set('smtp_enc', 'none'); S_set('smtp_user', 'no-reply@ndbeauty.id'); S_set('smtp_pass', 'pa:ss wd');

echo "== SMTP ==\n";
[$port, $out, $p] = server('ok'); S_set('smtp_port', (string)$port);
Mailer::send('tamu@example.test', 'Atur ulang — ND', "Halo\n.titik di awal baris\nTautan: https://ndbeauty.id/app/reset?token=abc", '<p>Halo <b>Tamu</b></p>');
$log = done($p, $out);
t(str_contains($log, 'EHLO ndbeauty.id'), 'EHLO memakai domain pengirim');
t(str_contains($log, "AUTH LOGIN\r\n" . base64_encode('no-reply@ndbeauty.id') . "\r\n" . base64_encode('pa:ss wd') . "\r\n"), 'AUTH LOGIN dengan nama pengguna & kata sandi');
t(str_contains($log, 'MAIL FROM:<no-reply@ndbeauty.id>') && str_contains($log, 'RCPT TO:<tamu@example.test>'), 'pengirim & penerima benar');
t(str_contains($log, 'Subject: =?UTF-8?B?' . base64_encode('Atur ulang — ND') . '?='), 'subjek berkode UTF-8');
t(str_contains($log, 'multipart/alternative') && str_contains($log, 'Content-Type: text/html; charset=UTF-8'), 'email teks + HTML');
preg_match('/Content-Type: text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n(.*?)--nd_/s', $log, $m);
t(isset($m[1]) && str_contains(base64_decode(str_replace("\r\n", '', $m[1])), 'https://ndbeauty.id/app/reset?token=abc'), 'isi teks memuat tautan');

echo "== Kesalahan ==\n";
[$port, $out, $p] = server('reject'); S_set('smtp_port', (string)$port);
try { Mailer::send('tamu@example.test', 'x', 'y'); t(false, 'kata sandi SMTP salah harus gagal'); } catch (RuntimeException $e) { t(str_contains($e->getMessage(), '535'), 'kata sandi SMTP salah → pesan galat dari server: ' . $e->getMessage()); }
done($p, $out);
S_set('smtp_port', '1');
try { Mailer::send('tamu@example.test', 'x', 'y'); t(false, 'port tertutup harus gagal'); } catch (RuntimeException $e) { t(str_contains($e->getMessage(), 'Tidak dapat terhubung'), 'server tidak terjangkau → pesan jelas'); }
try { Mailer::send("a@example.test\r\nBcc: x@evil.test", 'x', 'y'); t(false, 'penerima berisi baris baru harus ditolak'); } catch (RuntimeException $e) { t(true, 'penyisipan header lewat alamat tujuan ditolak'); }
S_set('mail_from', 'bukan-email');
try { Mailer::send('tamu@example.test', 'x', 'y'); t(false, 'pengirim tidak valid harus gagal'); } catch (RuntimeException $e) { t(str_contains($e->getMessage(), 'pengirim'), 'pengirim belum diatur → pesan jelas'); }

echo "\nHasil: $pass lulus, $fail gagal\n";
exit($fail ? 1 : 0);
