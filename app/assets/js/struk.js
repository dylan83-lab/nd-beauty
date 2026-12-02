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
  const d = $('#btnDel'); if (d) { d.hidden = false; d.onclick = () => hapusData('sale', r.id, () => { location.href = url('s/struk'); }); }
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
    $$('[data-del]').forEach(b => b.onclick = () => hapusData('sale', +b.dataset.del, load));
  };
  $('#rdate').onchange = () => { $('#rq').value = ''; load(); };
  $('#rq').oninput = () => { clearTimeout(tm); tm = setTimeout(load, 250); };
  load();
  livePoll(load, 8000);
}

RECEIPT_NO ? detail() : list();
