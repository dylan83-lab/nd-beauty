/* Kondisi terapis secara langsung untuk pelanggan (tanpa identitas pelanggan lain): berdasarkan perawatan yang benar-benar berjalan. */
const LV = { data: null, t0: 0 };
const lhm = ts => new Date(ts * 1000).toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).replace('.', ':');

function drawLive() {
  const el = $('#live'); if (!el || !LV.data) return;
  const d = LV.data, now = d.now + (Date.now() - LV.t0) / 1000;
  const rows = d.therapists.filter(t => !['libur', 'selesai'].includes(t.state)).map(t => {
    let tag, detail, cls;
    if (t.state === 'melayani') {
      const rem = Math.max(0, Math.ceil((t.est_end_ts - now) / 60));
      tag = 'Melayani'; cls = 'inservice'; detail = t.overdue_min > 0 ? 'hampir selesai' : `selesai ±${lhm(t.est_end_ts)} · sisa ±${rem} menit`;
    } else if (t.state === 'siap') { tag = t.queue ? 'Ada antrean' : 'Siap'; cls = t.queue ? 'terbatas' : 'active'; detail = t.queue ? 'pelanggan menunggu dilayani' : 'bisa dilayani sekarang'; }
    else if (t.state === 'istirahat') { tag = 'Istirahat'; cls = 'terbatas'; detail = t.label; }
    else { tag = 'Belum mulai'; cls = 'ended'; detail = t.label; }
    return `<div class="row sp lrow"><b>${esc(t.name)}</b><span style="text-align:right">${badge(cls, tag)}<br><small class="mut">${esc(detail)}</small></span></div>`;
  }).join('');
  el.innerHTML = `<h3 style="margin:0 0 8px">Kondisi terapis sekarang <small class="mut" style="font-weight:400">· langsung, ${esc(lhm(now))} WIB</small></h3>
    <div class="note ${d.summary.ready ? 'ok' : 'warn'}">${esc(d.summary.headline)}${d.summary.waiting ? ` ${d.summary.waiting} pelanggan sedang menunggu giliran.` : ''}</div>
    <div class="list" style="margin-top:8px">${rows || '<small class="mut">Belum ada terapis yang bertugas saat ini.</small>'}</div>
    <small class="mut">Dihitung dari perawatan yang benar-benar sedang berjalan, bukan hanya jadwal reservasi. Perkiraan dapat berubah.</small>`;
}
async function loadLive() {
  try { LV.data = (await api('live.public')).live; LV.t0 = Date.now(); drawLive(); } catch (e) { /* info tambahan */ }
}
if ($('#live')) { loadLive(); setInterval(loadLive, 30000); setInterval(drawLive, 20000); }
