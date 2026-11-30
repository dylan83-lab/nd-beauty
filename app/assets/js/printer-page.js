/* Menu Printer Thermal: pilih jalur, pasangkan, tes cetak. */
const GUIDE = {
  serial: '<b>Android (Chrome terbaru):</b> nyalakan printer → buka Pengaturan Bluetooth HP → pasangkan printer (PIN bila diminta biasanya 0000 atau 1234) → kembali ke sini → <b>Pasangkan printer</b> → pilih printernya → <b>Tes cetak</b>.<br><b>MacBook (Chrome atau Firefox):</b> pasangkan di System Settings → Bluetooth, tekan <b>Pasangkan printer</b>, lalu <b>ubah pilihan</b> dari "Bluetooth-Incoming-Port" ke <b>nama printer</b> (mis. RPP02N-AC25) sebelum menekan Izinkan.<br><b>Windows:</b> pasangkan dulu di Pengaturan Bluetooth, lalu pilih port printer yang muncul.',
  ble: 'Nyalakan printer, tekan <b>Pasangkan printer</b>, pilih nama printer. Jika printer tidak muncul atau gagal, pakai jalur <b>Bluetooth terpasang</b>. Setelah halaman dimuat ulang, browser bisa meminta Anda memilih printer lagi.',
  rawbt: 'Pasang aplikasi <b>RawBT</b> dari Play Store, buka aplikasinya, sambungkan ke printer Bluetooth di sana (ukuran kertas 58 mm). Lalu tekan <b>Tes cetak</b> di sini dan izinkan membuka RawBT.',
  usb: 'Sambungkan kabel USB (di MacBook bisa dicoba langsung), tekan <b>Pasangkan printer</b>. Di Windows yang sudah memasang driver printer, jalur ini biasanya ditolak; pakai <b>Dialog cetak browser</b>.',
  browser: 'Struk dicetak lewat dialog cetak. Pilih printer 58 mm, ukuran kertas 58 mm, margin <b>Tidak ada</b>, dan matikan header/footer.',
};
const P = NDPrinter;
const say = (m, k) => { const el = $('#pmsg'); el.textContent = m || ''; el.className = 'pmsg ' + (k || ''); };
// Langkah lanjutan bila data terkirim tetapi printer diam.
const SILENT = {
  ble: 'Jika kertas tidak keluar: tekan "Coba saluran lain" lalu Tes cetak lagi. Jika semua saluran diam, ganti jalur ke "Bluetooth terpasang".',
  serial: 'Jika kertas tidak keluar: tekan "Ganti printer", pasangkan lagi dan pilih nama printer (bukan "Bluetooth-Incoming-Port"). Bisa juga matikan opsi "Putuskan printer setelah mencetak". Di Android tersedia jalur "Aplikasi RawBT".',
  usb: 'Jika kertas tidak keluar, pakai "Dialog cetak browser".',
};
let test = null;

function render() {
  const t = P.transport, pair = ['serial', 'ble', 'usb'].includes(t), on = P.connected(), has = P.hasDevice();
  $('#dot').className = on || t === 'rawbt' || t === 'browser' ? 'on' : has ? 'idle' : '';
  $('#stateText').textContent = t === 'browser' ? 'Memakai dialog cetak browser' : t === 'rawbt' ? 'Dicetak lewat aplikasi RawBT'
    : on ? 'Tersambung: ' + P.deviceName() : has ? 'Terpasang: ' + P.deviceName() + ' (tersambung saat mencetak)' : 'Belum ada printer terpasang';
  $('#btnConnect').hidden = !pair; $('#btnConnect').disabled = has;
  $('#btnDisconnect').hidden = !pair; $('#btnDisconnect').disabled = !on;
  $('#btnForget').hidden = !(pair && has);
  $('#transport').value = t;
  $('#guide').innerHTML = GUIDE[t] || '';
  $('#btnChannel').hidden = !(t === 'ble' && P._bleChars.length > 1);
  $('#diag').textContent = P.diagnostics();
}
async function run(fn, ok) { say('Memproses…'); try { await fn(); say(ok, 'ok'); } catch (e) { say(P.friendly(e), 'bad'); } render(); }

P.onchange = render;
const sup = P.support(), ya = v => v ? 'ya' : 'tidak';
$('#support').textContent = (sup.secure ? '' : 'Halaman ini belum memakai HTTPS, jadi Bluetooth/USB tidak tersedia. ') + `Dukungan browser ini — Bluetooth terpasang/serial: ${ya(sup.serial)}, Bluetooth BLE: ${ya(sup.ble)}, USB: ${ya(sup.usb)}. iPhone/iPad hanya bisa memakai dialog cetak.`;
$('#autoPrint').checked = P.autoPrint; $('#autoDisc').checked = P.autoDisconnect;
$('#transport').onchange = async e => {
  const baru = e.target.value; // baca lebih dulu: disconnect() memicu render() yang mengisi ulang pilihan lama
  await P.disconnect(); P.setTransport(baru); say(''); P.ready = P.restore(); render();
};
$('#autoPrint').onchange = e => { P.setAutoPrint(e.target.checked); toast(e.target.checked ? 'Cetak otomatis aktif' : 'Cetak otomatis dimatikan', 'ok'); };
$('#autoDisc').onchange = e => P.setAutoDisconnect(e.target.checked);
$('#btnConnect').onclick = () => run(() => P.connect(), 'Printer terpasang. Tekan Tes cetak untuk mencoba.');
$('#btnDisconnect').onclick = () => run(() => P.disconnect(), 'Sambungan diputus.');
$('#btnForget').onclick = () => run(() => P.forget(), 'Printer dilepas. Tekan "Pasangkan printer" untuk memilih yang lain.');
$('#btnTest').onclick = ev => busy(ev.target, async () => { if (test && await NDReceipt.print(test, say) && SILENT[P.transport]) say('Data terkirim ke printer. ' + SILENT[P.transport], 'ok'); render(); });
$('#btnChannel').onclick = () => { const n = P.nextChannel(); say('Memakai saluran ' + n + ' dari ' + P._bleChars.length + '. Tekan Tes cetak.', 'ok'); render(); };

(async () => {
  try { test = (await api('receipt.test')).receipt; $('#paper').innerHTML = NDReceipt.paper(test.blocks); } catch (e) { fail(e); }
  await P.ready; render();
})();
render();
