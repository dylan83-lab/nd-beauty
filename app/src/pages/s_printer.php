<?php
Auth::needPage('receipt');
page_start(['title' => 'Printer Thermal', 'area' => 'staff', 'active' => 's/printer']); ?>
<p class="mut" style="margin-bottom:12px">Printer <b>VSC TM-58V</b> · kertas <b>58 mm</b> (32 karakter per baris). Atur sekali di setiap HP/komputer kasir; pengaturan tersimpan di perangkat itu.</p>
<div class="grid g2">
  <div class="stack">
    <div class="card stack">
      <h3>Koneksi Printer</h3>
      <div><label class="f" for="transport">Jalur cetak</label>
        <select class="in" id="transport">
          <option value="serial">Bluetooth terpasang (disarankan)</option>
          <option value="ble">Bluetooth langsung (BLE)</option>
          <option value="rawbt">Aplikasi RawBT (Android)</option>
          <option value="usb">Kabel USB (komputer)</option>
          <option value="browser">Dialog cetak browser</option>
        </select></div>
      <div class="pstate"><span id="dot"></span><b id="stateText">Menyiapkan…</b></div>
      <div class="row"><button class="btn sm" id="btnConnect">Pasangkan printer</button><button class="btn sm ghost" id="btnDisconnect" disabled>Putuskan</button><button class="btn sm ghost" id="btnForget" hidden>Ganti printer</button><button class="btn sm gold" id="btnTest">Tes cetak</button><button class="btn sm ghost" id="btnChannel" hidden>Coba saluran lain</button></div>
      <div id="pmsg" class="pmsg" role="status"></div>
      <div class="note" id="guide"></div>
      <small class="mut" id="support"></small>
      <details open><summary style="cursor:pointer;font-weight:500">Info teknis</summary><pre id="diag" class="diag"></pre></details>
    </div>
    <div class="card stack">
      <h3>Perilaku Cetak</h3>
      <label class="chk"><input type="checkbox" id="autoPrint"> <span><b>Cetak struk otomatis</b> setelah pembayaran lunas</span></label>
      <label class="chk"><input type="checkbox" id="autoDisc"> <span><b>Putuskan printer</b> setelah mencetak (agar HP lain bisa gantian)</span></label>
    </div>
  </div>
  <div class="card stack"><h3>Contoh Hasil Tes</h3><div id="paper"></div></div>
</div>
<?php page_end(['area' => 'staff', 'scripts' => ['printer.js', 'receipt.js', 'printer-page.js']]); ?>
