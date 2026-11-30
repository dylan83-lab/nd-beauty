/* Pratinjau, cetak, dan kirim WhatsApp struk (dipakai Kasir, Cetak Struk, Printer, Pengaturan). */
const NDReceipt = {
  paper(blocks) {
    return '<pre class="paper">' + blocks.map(b => {
      const t = esc(b.t);
      if (b.s === 'l') return `<span class="l">${t || ' '}</span>`;
      return (b.s === 'b' ? `<span class="b">${t}</span>` : t) + '\n';
    }).join('') + '</pre>';
  },
  get: async params => (await api('receipt.get', params)).receipt,
  waLink(r) { return 'https://wa.me/' + (r.phone || '') + '?text=' + encodeURIComponent('```\n' + r.text + '\n```'); },
  browserPrint(blocks) {
    let root = $('#print-root');
    if (!root) { root = document.createElement('div'); root.id = 'print-root'; document.body.appendChild(root); }
    root.innerHTML = this.paper(blocks);
    const page = document.createElement('style'); page.textContent = '@page{size:58mm auto;margin:0}'; document.head.appendChild(page);
    document.body.classList.add('print-receipt');
    const done = () => { document.body.classList.remove('print-receipt'); page.remove(); window.removeEventListener('afterprint', done); };
    window.addEventListener('afterprint', done);
    window.print();
  },
  /* source: paket struk atau fungsi async; say(teks, jenis) menampilkan status. */
  async print(source, say) {
    say = say || ((m, k) => toast(m, k));
    try {
      if (NDPrinter.transport === 'browser') {
        this.browserPrint((typeof source === 'function' ? await source() : source).blocks);
        say('Dialog cetak dibuka.', 'ok');
      } else {
        say('Mencetak…');
        await NDPrinter.print(source);
        say(NDPrinter.transport === 'rawbt' ? 'Struk dikirim ke aplikasi RawBT.' : 'Struk terkirim ke printer ✔', 'ok');
      }
      return true;
    } catch (e) { say(NDPrinter.friendly(e), 'bad'); return false; }
  },
};
