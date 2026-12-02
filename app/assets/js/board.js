/* Papan terapis (kasir/manager/admin): siapa yang sedang melayani, sudah berjalan berapa lama, dan perkiraan selesai — dari perawatan yang benar-benar berjalan. */
const B = { data: null, t0: 0 };
const bnow = () => B.data.now + (Date.now() - B.t0) / 1000;
const bhm = ts => new Date(ts * 1000).toLocaleTimeString('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', hour12: false }).replace('.', ':');
const STB = { melayani: 'inservice', siap: 'active', istirahat: 'terbatas', belum: 'ended', selesai: 'ended', libur: 'ended' };

function drawBoard() {
  const el = $('#board'); if (!el || !B.data) return;
  const d = B.data, now = bnow();
  const cards = d.therapists.map(t => {
    let body = '';
    if (t.state === 'melayani') {
      const el_ = Math.max(0, Math.floor((now - t.started_ts) / 60)), pct = Math.min(100, Math.round((now - t.started_ts) / (t.planned_min * 60) * 100));
      const over = now > t.started_ts + t.planned_min * 60, rem = Math.max(0, Math.ceil((t.est_end_ts - now) / 60));
      body = `<div><b>${esc(t.customer)}</b><br><small>${esc(t.services)}</small></div><div class="prog ${over ? 'over' : ''}"><i style="width:${pct}%"></i></div>
        <small>Mulai ${bhm(t.started_ts)} · berjalan ${el_} dari ${t.planned_min} mnt</small>
        <b class="${over ? 'err' : ''}" style="margin:0">${over ? 'Melebihi perkiraan ' + Math.floor((now - t.started_ts) / 60 - t.planned_min) + ' mnt' : 'Selesai ±' + bhm(t.est_end_ts) + ' · sisa ' + rem + ' mnt'}</b>`;
    } else body = `<small class="mut">${esc(t.label)}</small>`;
    return `<div class="tcard ${t.state === 'melayani' ? 'busy' : ''}"><div class="row sp"><b>${esc(t.name)}</b>${badge(STB[t.state] || 'ended', t.state === 'melayani' ? 'Melayani' : t.state === 'siap' ? 'Siap' : t.state === 'istirahat' ? 'Istirahat' : t.state === 'belum' ? 'Belum mulai' : 'Tidak bertugas')}</div>${body}${t.queue ? (t.state === 'siap' ? `<small>kosong ±${esc(t.free_hm)}</small>` : `<small><b>${t.queue}</b> menunggu setelah ini · kosong ±${esc(t.free_hm)}</small>`) : ''}</div>`;
  }).join('');
  el.innerHTML = `<div class="note ${d.summary.ready ? 'ok' : 'warn'}" style="margin-bottom:10px"><b>Terapis sekarang:</b> ${esc(d.summary.headline)}${d.summary.waiting ? ` · ${d.summary.waiting} pelanggan sudah check-in menunggu` : ''}</div><div class="board">${cards || '<div class="empty card">Belum ada terapis aktif.</div>'}</div>`;
}
async function loadBoard() {
  try { B.data = (await api('live.board')).live; B.t0 = Date.now(); drawBoard(); } catch (e) { /* papan tidak wajib */ }
}
if ($('#board')) { loadBoard(); setInterval(loadBoard, 20000); setInterval(drawBoard, 15000); livePoll(loadBoard, 5000); }
