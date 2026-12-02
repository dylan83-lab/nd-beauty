/* Menu Cetak Struk: daftar transaksi lunas, pratinjau, cetak ulang. */
const say = (m, k) => { const el = $('#pmsg'); el.textContent = m || ''; el.className = 'pmsg ' + (k || ''); };

async function detail() {
  let r;
  try { r = await NDReceipt.get({ no: RECEIPT_NO }); }
  catch (e) { $('#paper').innerHTML = `<div class="empty card">${esc(e.message)}</div>`; return; }
  $('#paper').innerHTML = NDReceipt.paper(r.blocks);
  const b = $('#btnPrint'); b.disabled = false;
  b.onclick = () => busy(b, () => NDReceipt.print(r, say));
  const wa = $('#btnWa'); wa.href = NDReceipt.waLink(r); wa.hidden = false;
  const d = $('#btnDel'); if (d) { d.hidden = false; d.onclick = () => hapus(r.id, () => { location.href = url('s/struk'); }); }
}

function list() {
  let tm, seq = 0;
  const load = async () => {
    const my = ++seq, q = $('#rq').value.trim();
    let r;
    try { r = await api('receipt.list', { date: $('#rdate').value, q }); } catch (e) { return fail(e); }
    if (my !== seq) return;
    $('#rsum').textContent = r.rows.length ? r.rows.length + ' transaksi' : '';
    $('#rlist').innerHTML = r.rows.map(s => `<div class="card flat row sp struk-row">
      <span><b>${esc(s.receipt_no)}</b> ${badge(s.status, s.status_label)}<br><small>${esc(s.paid_at.slice(8, 10) + '/' + s.paid_at.slice(5, 7) + ' ' + s.paid_at.slice(11, 16))} · ${esc(s.customer_name || 'Umum')} · ${esc(s.method_label)}</small></span>
      <span class="row"><b>${rp(s.total)}</b><a class="btn sm ghost" href="${url('s/struk/' + s.receipt_no)}">Lihat</a><button class="btn sm gold" data-print="${s.id}">🖨 Cetak</button>${CAN_DELETE ? `<button class="btn sm bad" data-del="${s.id}">Hapus</button>` : ''}</span></div>`).join('') || '<div class="empty card">Belum ada transaksi lunas.</div>';
    $$('[data-print]').forEach(b => b.onclick = () => busy(b, () => NDReceipt.print(() => NDReceipt.get({ id: b.dataset.print }), say)));
    $$('[data-del]').forEach(b => b.onclick = () => hapus(+b.dataset.del, load));
  };
  $('#rdate').onchange = () => { $('#rq').value = ''; load(); };
  $('#rq').oninput = () => { clearTimeout(tm); tm = setTimeout(load, 250); };
  load();
  livePoll(load, 8000);
}

/* Hapus transaksi (khusus admin): tampilkan akibatnya dulu, wajib alasan dan mengetik nomor struk. */
async function hapus(id, after) {
  let p;
  try { p = (await api('sale.delete_preview', { id })).preview; } catch (e) { return fail(e); }
  const label = p.receipt_no || 'HAPUS';
  const eff = ['Transaksi dan struknya <b>dihapus permanen</b>. Tindakan ini <b>tidak bisa dibatalkan</b>.'];
  if (p.cash_in) eff.push(`Uang masuk <b>${rp(p.cash_in)}</b> (${esc(p.cash_account)}) dihapus dari mutasi kas${p.cash_refund_out ? `, termasuk refund keluar ${rp(p.cash_refund_out)}` : ''}.`);
  p.stock.forEach(s => eff.push(`Stok <b>${esc(s.name)}</b> ${s.restore > 0 ? 'bertambah' : 'berkurang'} ${Math.abs(s.restore)}.`));
  if (p.points_change) eff.push(`Poin pelanggan <b>${p.points_change > 0 ? '+' : ''}${p.points_change}</b>.`);
  p.members.forEach(m => eff.push(`Keanggotaan <b>${esc(m)}</b> pelanggan dicabut.`));
  if (p.booking) eff.push(`Reservasi <b>${esc(p.booking)}</b> kembali berstatus belum dibayar dan muncul lagi di antrean kasir.`);
  if (p.refunds) eff.push(`${p.refunds} refund pada transaksi ini ikut dihapus.`);
  const m = modal(`<h3 style="color:var(--bad)">⚠ Hapus transaksi ${esc(p.receipt_no || '(draf)')}?</h3>
    <div class="card flat stack" style="margin:10px 0"><div class="row sp"><span>${esc(p.customer || 'Umum')}${p.paid_at ? ' · ' + esc(p.paid_at.slice(0, 16)) : ''}</span><b>${rp(p.total)}</b></div>
      <small>${p.items.map(i => `${i.qty}× ${esc(i.name)}`).join(' · ')}${p.method_label ? ' · ' + esc(p.method_label) : ''}</small></div>
    <div class="note bad"><b>Yang akan terjadi:</b><ul style="margin:6px 0 0;padding-left:18px">${eff.map(x => `<li>${x}</li>`).join('')}</ul></div>
    ${p.session_closed ? `<div class="note warn" style="margin-top:8px"><b>Kas sesi #${p.session_id} sudah ditutup.</b> Ringkasan tutup kas yang lama tidak ikut berubah, sehingga selisih kas bisa tampak tidak cocok.</div>` : ''}
    <div class="note" style="margin-top:8px">Uang sudah diterima dan perlu dikembalikan ke pelanggan? Pakai <b>Refund</b> (di Kasir), bukan hapus — refund meninggalkan jejak keuangan. Hapus hanya untuk transaksi uji atau salah catat.</div>
    <div class="stack" style="margin-top:12px"><div><label class="f">Alasan menghapus (wajib)</label><input class="in" id="why" maxlength="150" placeholder="mis. transaksi uji coba / salah input"></div>
      <div><label class="f">Ketik <b>${esc(label)}</b> untuk melanjutkan</label><input class="in" id="cf" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="${esc(label)}"></div><div class="err" id="e"></div></div>
    <div class="acts"><button class="btn ghost" data-x>Batal</button><button class="btn bad" id="ok" disabled>Hapus Permanen</button></div>`, 'lg');
  const ok = $('#ok', m), chk = () => { ok.disabled = !($('#cf', m).value.trim() === label && $('#why', m).value.trim().length >= 3); };
  $('#cf', m).oninput = $('#why', m).oninput = chk;
  $('[data-x]', m).onclick = closeModal;
  ok.onclick = ev => busy(ev.target, async () => {
    try { await api('sale.delete', { id, reason: $('#why', m).value, confirm: $('#cf', m).value }); closeModal(); toast('Transaksi ' + label + ' dihapus', 'ok'); after(); }
    catch (e) { $('#e', m).textContent = e.message; }
  });
}
RECEIPT_NO ? detail() : list();
