<?php
declare(strict_types=1);

/** Mesin ketersediaan: jam operasional, hari libur, shift & keahlian terapis, istirahat, reservasi aktif, kapasitas kursi/ruang. */
final class Slots
{
    public const ACTIVE = "('booked','checkin','inservice')";

    public static function isOpenDay(string $date): bool
    {
        $wd = (string)date('N', strtotime($date));
        if (!in_array($wd, explode(',', S('open_days', '1,2,3,4,5,6,7')), true)) return false;
        return !DB::val('SELECT 1 FROM holidays WHERE hdate=?', [$date]);
    }

    public static function shiftFor(int $uid, string $date): ?array
    {
        $ov = DB::one('SELECT shift_id FROM schedules WHERE user_id=? AND sched_date=?', [$uid, $date]);
        if ($ov) $sid = (int)$ov['shift_id'];
        else {
            $p = DB::one('SELECT shift_id FROM therapist_pattern WHERE user_id=? AND weekday=?', [$uid, (int)date('N', strtotime($date))]);
            $sid = $p ? (int)$p['shift_id'] : 0;
        }
        return $sid > 0 ? DB::one('SELECT * FROM shifts WHERE id=?', [$sid]) : null;
    }

    /** Toleransi booking di luar jam operasional (menit): [sebelum jam buka, setelah jam tutup]. */
    public static function extra(): array
    {
        return [max(0, min(360, (int)S('book_before_open', '120'))), max(0, min(360, (int)S('book_after_close', '60')))];
    }

    /** Rentang jam MULAI perawatan yang boleh dipesan pada satu tanggal: [paling awal, paling lambat] (timestamp). */
    public static function window(string $date): array
    {
        [$before, $after] = self::extra();
        return [
            max(strtotime($date . ' 00:00:00'), strtotime($date . ' ' . S('open_time', '09:00') . ':00') - $before * 60),
            min(strtotime($date . ' 23:45:00'), strtotime($date . ' ' . S('close_time', '20:00') . ':00') + $after * 60),
        ];
    }

    public static function windowText(): string
    {
        [$a, $b] = self::window(today());
        return date('H:i', $a) . '–' . date('H:i', $b);
    }

    /**
     * Jam mulai yang bisa dilayani satu shift untuk perawatan berdurasi $durSec: [paling awal, paling lambat].
     * Shift pembuka (mulai bersamaan dengan jam buka) ikut melayani toleransi sebelum buka; shift penutup (selesai bersamaan
     * dengan jam tutup) ikut melayani toleransi setelah tutup. Shift lain tetap sebatas jamnya sendiri.
     */
    public static function shiftRange(string $date, array $sh, int $durSec): array
    {
        $open = S('open_time', '09:00'); $close = S('close_time', '20:00');
        $e = DB::one('SELECT MIN(start_time) AS a, MAX(end_time) AS b FROM shifts WHERE active=1');
        // Jam shift boleh selisih sampai 1 jam dari jam operasional (mis. shift berakhir 20:00, toko tutup 21:00).
        $hm = fn(string $t, int $min) => date('H:i', strtotime($t) + $min * 60);
        $opening = $sh['start_time'] <= min($hm($open, 60), max($open, (string)($e['a'] ?? $open)));
        $closing = $sh['end_time'] >= max($hm($close, -60), min($close, (string)($e['b'] ?? $close)));
        [$first, $last] = self::window($date);
        $from = strtotime($date . ' ' . $sh['start_time'] . ':00');
        $to = strtotime($date . ' ' . $sh['end_time'] . ':00') - $durSec;
        return [$opening ? min($from, $first) : $from, $closing ? max($to, $last) : $to];
    }

    public static function shiftCovers(string $date, array $sh, string $start, string $end): bool
    {
        $s = strtotime($start);
        [$from, $to] = self::shiftRange($date, $sh, strtotime($end) - $s);
        return $s >= $from && $s <= $to;
    }

    public static function context(string $date, ?int $exclude = null): array
    {
        $shifts = [];
        foreach (DB::all('SELECT * FROM shifts') as $s) $shifts[(int)$s['id']] = $s;
        $ov = [];
        foreach (DB::all('SELECT user_id, shift_id FROM schedules WHERE sched_date=?', [$date]) as $r) $ov[(int)$r['user_id']] = (int)$r['shift_id'];
        $pat = [];
        foreach (DB::all('SELECT user_id, shift_id FROM therapist_pattern WHERE weekday=?', [(int)date('N', strtotime($date))]) as $r) $pat[(int)$r['user_id']] = (int)$r['shift_id'];
        $skills = [];
        foreach (DB::all('SELECT user_id, service_id FROM therapist_services') as $r) $skills[(int)$r['user_id']][(int)$r['service_id']] = true;

        $ther = [];
        foreach (DB::all("SELECT id, name FROM users WHERE role='terapis' AND active=1 ORDER BY id") as $t) {
            $id = (int)$t['id'];
            $sid = $ov[$id] ?? ($pat[$id] ?? 0);
            $ther[$id] = ['id' => $id, 'name' => $t['name'], 'shift' => $sid > 0 ? ($shifts[$sid] ?? null) : null];
        }
        $bk = DB::all('SELECT id, therapist_id, resource_id, start_at, end_at FROM bookings WHERE book_date=? AND status IN ' . self::ACTIVE, [$date]);
        if ($exclude) $bk = array_values(array_filter($bk, fn($b) => (int)$b['id'] !== $exclude));
        // Kuota layanan yang bisa dilakukan bersamaan (0/kosong = tidak berkuota) dan layanan tiap reservasi aktif.
        $quota = [];
        foreach (DB::all('SELECT id, quota FROM services WHERE quota>0') as $r) $quota[(int)$r['id']] = (int)$r['quota'];
        $bsvc = [];
        if ($quota && $bk) {
            $in = implode(',', array_map(fn($b) => (int)$b['id'], $bk));
            foreach (DB::all("SELECT booking_id, svc_ids FROM booking_items WHERE booking_id IN ($in)") as $it) {
                foreach (array_filter(array_map('intval', explode(',', (string)$it['svc_ids']))) as $sid) $bsvc[(int)$it['booking_id']][$sid] = true;
            }
        }
        return [
            'date' => $date, 'ther' => $ther, 'skills' => $skills, 'bookings' => $bk, 'quota' => $quota, 'bsvc' => $bsvc,            'resources' => DB::all('SELECT id, type FROM resources WHERE active=1 ORDER BY id'),
        ];
    }

    public static function resourceType(array $svcIds): string
    {
        if (!$svcIds) return 'general';
        $in = implode(',', array_map('intval', $svcIds));
        foreach (DB::all("SELECT resource_type FROM services WHERE id IN ($in)") as $r) if ($r['resource_type'] === 'headspa') return 'headspa';
        return 'general';
    }

    private static function overlap(string $a1, string $a2, string $b1, string $b2): bool { return $a1 < $b2 && $b1 < $a2; }

    /** Pemakaian kuota tiap layanan berkuota pada rentang waktu: [id layanan => [terpakai, kuota]]. */
    public static function quotaState(array $ctx, string $start, string $end, array $svcIds): array
    {
        $out = [];
        foreach ($svcIds as $sid) {
            $q = (int)($ctx['quota'][(int)$sid] ?? 0);
            if ($q <= 0) continue;
            $used = 0;
            foreach ($ctx['bookings'] as $b) if (isset($ctx['bsvc'][(int)$b['id']][(int)$sid]) && self::overlap($start, $end, $b['start_at'], $b['end_at'])) $used++;
            $out[(int)$sid] = [$used, $q];
        }
        return $out;
    }

    /** Kuota yang terpakai sekarang per layanan: [id layanan => jumlah pelanggan yang sedang/akan dilayani pada saat ini]. */
    public static function quotaInUse(): array
    {
        $now = now();
        $per = [];
        foreach (DB::all("SELECT b.id AS bid, i.svc_ids FROM bookings b JOIN booking_items i ON i.booking_id=b.id WHERE b.status IN " . self::ACTIVE . " AND b.start_at <= ? AND b.end_at > ?", [$now, $now]) as $r) {
            foreach (array_filter(array_map('intval', explode(',', (string)$r['svc_ids']))) as $sid) $per[(int)$r['bid']][$sid] = true;
        }
        $out = [];
        foreach ($per as $set) foreach (array_keys($set) as $sid) $out[$sid] = ($out[$sid] ?? 0) + 1;
        return $out;
    }

    /**
     * Terapis & sumber daya yang bebas pada rentang waktu; juga kapasitas total untuk menentukan label status.
     * Layanan berkuota dibatasi oleh kuotanya (bukan jumlah terapis/kursi); layanan tanpa kuota dan pilihan terapis tertentu tetap mengikuti
     * jadwal, keahlian, dan kursi/ruang. Campuran: yang paling sempit menentukan.
     */
    public static function free(array $ctx, string $start, string $end, array $svcIds, string $resType, ?int $therapistId = null): array
    {
        $date = $ctx['date'];
        $qs = self::quotaState($ctx, $start, $end, $svcIds);
        $legacySvc = array_values(array_filter($svcIds, fn($s) => !isset($qs[(int)$s])));
        $need = $therapistId ? $svcIds : $legacySvc; // keahlian yang wajib dimiliki terapis
        $free = []; $assign = [];
        $eligible = 0;
        foreach ($ctx['ther'] as $t) {
            if ($therapistId && $t['id'] !== $therapistId) continue;
            $sh = $t['shift'];
            if (!$sh) continue;
            if (!self::shiftCovers($date, $sh, $start, $end)) continue;
            if ($sh['break_start'] && $sh['break_end'] && self::overlap($start, $end, $date . ' ' . $sh['break_start'] . ':00', $date . ' ' . $sh['break_end'] . ':00')) continue;
            $okAll = true; $okNeed = true;
            foreach ($svcIds as $sid) if (empty($ctx['skills'][$t['id']][(int)$sid])) { $okAll = false; if (in_array($sid, $need, true)) $okNeed = false; }
            if (!$okNeed) continue;
            $eligible++;
            $busy = false;
            foreach ($ctx['bookings'] as $b) {
                if ((int)$b['therapist_id'] === $t['id'] && self::overlap($start, $end, $b['start_at'], $b['end_at'])) { $busy = true; break; }
            }
            if (!$busy) { $free[] = $t['id']; if ($okAll) $assign[] = $t['id']; } // yang ditugaskan otomatis hanya terapis berkeahlian
        }
        $resFree = [];
        $resTotal = 0;
        foreach ($ctx['resources'] as $r) {
            if ($r['type'] !== $resType) continue;
            $resTotal++;
            $used = false;
            foreach ($ctx['bookings'] as $b) {
                if ((int)$b['resource_id'] === (int)$r['id'] && self::overlap($start, $end, $b['start_at'], $b['end_at'])) { $used = true; break; }
            }
            if (!$used) $resFree[] = (int)$r['id'];
        }
        $n = min(count($free), count($resFree));
        $cap = max(1, min($eligible ?: 1, $resTotal ?: 1));
        if ($qs) {
            $qFree = min(array_map(fn($x) => $x[1] - $x[0], $qs));
            $qCap = min(array_map(fn($x) => $x[1], $qs));
            if ($legacySvc || $therapistId) { $n = min($n, $qFree); $cap = min($cap, $qCap); }
            else { $n = $qFree; $cap = $qCap; }
        }
        return ['th' => $assign, 'res' => $resFree, 'free' => max(0, $n), 'cap' => $cap, 'quota' => $qs];
    }
    /**
     * Petunjuk untuk petugas bila tidak ada jam yang tersedia: bagian pengaturan mana yang kemungkinan perlu diperbaiki.
     * @return string[]
     */
    public static function why(string $date, array $svcIds, int $duration, ?int $therapistId = null): array
    {
        if (!self::isOpenDay($date)) return ['Tutup pada tanggal ini (hari libur atau bukan hari buka).'];
        $msg = [];
        $ctx = self::context($date);
        $qIds = array_values(array_filter(array_map('intval', $svcIds), fn($s) => ($ctx['quota'][$s] ?? 0) > 0));
        $qTxt = '';
        if ($qIds) {
            $qTxt = implode(', ', array_map(fn($r) => $r['name'] . ' (maks. ' . $ctx['quota'][(int)$r['id']] . ' sekaligus)', DB::all('SELECT id, name FROM services WHERE id IN (' . implode(',', $qIds) . ')')));
            if (count($qIds) === count($svcIds) && !$therapistId) return ['Kuota layanan sudah terpakai penuh pada jam-jam yang tersisa: ' . $qTxt . '. Tambah kuota di Pengaturan → Layanan & Tarif bila memang bisa melayani lebih banyak pelanggan sekaligus.'];
        }
        $names = fn(array $ts) => implode(', ', array_column($ts, 'name'));
        $ther = array_filter($ctx['ther'], fn($t) => !$therapistId || $t['id'] === $therapistId);
        if (!$ther) {
            $msg[] = $therapistId ? 'Terapis yang dipilih sudah tidak aktif.' : 'Belum ada terapis aktif. Tambahkan akun berperan Terapis di Pengaturan → Pegawai & Akses.';
        } else {
            $withShift = array_filter($ther, fn($t) => $t['shift'] !== null);
            $noShift = array_filter($ther, fn($t) => $t['shift'] === null);
            if (!$withShift) {
                $msg[] = 'Terapis (' . $names($ther) . ') belum punya jadwal kerja pada ' . tgl_id($date) . '. Atur di menu Shift & Jadwal.';
            } else {
                $skilled = array_filter($withShift, function ($t) use ($ctx, $svcIds) { foreach ($svcIds as $sid) if (empty($ctx['skills'][$t['id']][(int)$sid])) return false; return true; });
                if (!$skilled) {
                    $msg[] = 'Terapis yang bertugas (' . $names($withShift) . ') belum diberi keahlian untuk layanan ini. Centang layanannya di Pengaturan → Pegawai & Akses → (pilih terapis) → "Layanan yang dikuasai".';
                } else {
                    $fit = array_filter($skilled, function ($t) use ($date, $duration) { [$from, $to] = self::shiftRange($date, $t['shift'], $duration * 60); return $to >= max(now_ts(), $from); });
                    if (!$fit) {
                        $ends = array_map(fn($t) => $t['shift']['end_time'], $skilled); sort($ends);
                        $msg[] = 'Shift terapis yang bisa melayani (' . $names($skilled) . ') berakhir pukul ' . end($ends) . ', tidak cukup untuk layanan ' . $duration . ' menit. Perpanjang shift di Shift & Jadwal atau pilih tanggal lain.';
                    } else {
                        $msg[] = 'Terapis yang bisa melayani (' . $names($fit) . ') sudah terisi reservasi atau sedang istirahat pada jam yang tersisa.';
                    }
                }
                if ($noShift) $msg[] = 'Belum punya jadwal pada hari ini: ' . $names($noShift) . ' (atur di Shift & Jadwal).';
            }
        }
        $rt = self::resourceType($svcIds);
        $label = $rt === 'headspa' ? 'Kursi Head Spa' : 'Meja Perawatan';
        $res = array_filter($ctx['resources'], fn($r) => $r['type'] === $rt);
        if (!$res) $msg[] = 'Tidak ada ' . $label . ' yang aktif. Tambah atau aktifkan di Pengaturan → Kursi & Ruang.';
        if ($date === today() && self::window($date)[1] < now_ts()) {
            $msg[] = 'Jam booking hari ini sudah lewat (mulai paling lambat ' . date('H:i', self::window($date)[1]) . '). Jam tutup dan toleransinya diatur di Pengaturan → Profil & Jam.';
        }
        if ($qTxt) $msg[] = 'Layanan berkuota yang ikut membatasi: ' . $qTxt . '.';
        return $msg ?: ['Semua jam yang tersisa sudah terisi.'];
    }

    public static function label(int $free, int $cap): string
    {
        if ($free <= 0) return 'penuh';
        return ($free * 2 > $cap) ? 'tersedia' : 'terbatas';
    }

    /**
     * Daftar jam mulai untuk satu tanggal. $staff=true: langkah 15 menit + opsi "Sekarang" (untuk pelanggan datang langsung).
     * Pelanggan tidak menerima identitas pemesan lain — hanya jumlah dan label.
     */
    public static function forDate(string $date, array $svcIds, int $duration, ?int $therapistId = null, ?int $exclude = null, bool $staff = false): array
    {
        if ($duration <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return [];
        if ($date < today() || !self::isOpenDay($date)) return [];
        if (!$staff && $date > date('Y-m-d', strtotime('+' . (int)S('max_advance_days', '60') . ' days'))) return [];
        [$first, $lastStart] = self::window($date);
        $step = $staff ? 15 : max(5, (int)S('slot_step', '30'));
        $arrive = (int)S('arrive_before', '10');
        $resType = self::resourceType($svcIds);
        $ctx = self::context($date, $exclude);
        $out = [];

        $times = [];
        for ($t = $first; $t <= $lastStart; $t += $step * 60) $times[] = $t;
        if ($staff && $date === today()) {
            $n = (int)ceil(now_ts() / 300) * 300;
            if ($n >= $first && $n <= $lastStart) { $times[] = $n; sort($times); $times = array_values(array_unique($times)); }
        }
        $nowTs = now_ts();
        foreach ($times as $t) {
            if ($t < $nowTs) continue;
            $start = date('Y-m-d H:i:s', $t);
            $end = add_min($start, $duration);
            $f = self::free($ctx, $start, $end, $svcIds, $resType, $therapistId);
            $out[] = [
                'time' => date('H:i', $t), 'end' => date('H:i', strtotime($end)),
                'arrive_by' => date('H:i', $t - $arrive * 60),
                'status' => self::label($f['free'], $f['cap']), 'free' => $f['free'],
                'now' => $staff && $date === today() && $t === (int)ceil($nowTs / 300) * 300,
            ];
        }
        return $out;
    }
}
