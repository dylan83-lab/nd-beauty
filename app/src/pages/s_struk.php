<?php
Auth::needPage('receipt');
$no = (string)($GLOBALS['route_arg'] ?? '');
page_start(['title' => $no !== '' ? 'Struk' : 'Cetak Struk', 'area' => 'staff', 'active' => 's/struk']);
if ($no !== ''): ?>
<div class="struk-view">
  <div class="card stack">
    <div class="row"><button class="btn gold" id="btnPrint" disabled>🖨 Cetak Struk</button><a class="btn ok" id="btnWa" target="_blank" rel="noopener" hidden>Kirim WhatsApp</a><?php if (Auth::can('sale_delete')): ?><button class="btn bad" id="btnDel" hidden>Hapus Transaksi</button><?php endif; ?></div>
    <div id="pmsg" class="pmsg" role="status"></div>
    <div class="row sp"><a href="<?= e(base_url('s/struk')) ?>">← Daftar struk</a><a href="<?= e(base_url('s/printer')) ?>">Pengaturan printer</a></div>
  </div>
  <div id="paper"><div class="empty">Memuat struk…</div></div>
</div>
<?php else: ?>
<div class="card stack">
  <div class="form-grid">
    <div><label class="f">Tanggal</label><input class="in" type="date" id="rdate" value="<?= e(today()) ?>" max="<?= e(today()) ?>"></div>
    <div><label class="f">Cari (semua tanggal)</label><input class="in" id="rq" placeholder="No. struk atau nama pelanggan" autocomplete="off"></div>
  </div>
  <div class="row sp"><small class="mut" id="rsum"></small><a href="<?= e(base_url('s/printer')) ?>">Pengaturan printer</a></div>
  <div id="pmsg" class="pmsg" role="status"></div>
</div>
<div id="rlist" class="stack" style="margin-top:12px"></div>
<?php endif;
page_end(['area' => 'staff', 'scripts' => ['printer.js', 'receipt.js', 'struk.js'], 'inline' => 'const RECEIPT_NO=' . json_encode($no) . ', CAN_DELETE=' . json_encode(Auth::can('sale_delete')) . ';']); ?>
