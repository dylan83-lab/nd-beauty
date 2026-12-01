<?php
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
$token = (string)($_GET['token'] ?? '');
$r = Reset::inspect($token);
page_start(['title' => 'Kata Sandi Baru', 'area' => 'customer', 'active' => 'akun']); ?>
<div class="login card">
<?php if (!$r): ?>
  <h2>Tautan Tidak Berlaku</h2>
  <p class="mut" style="margin:6px 0 14px">Tautan ini tidak valid, sudah dipakai, atau sudah kedaluwarsa (berlaku <?= (int)Reset::TTL_MIN ?> menit). Minta tautan baru.</p>
  <a class="btn block" href="<?= e(base_url('lupa')) ?>">Minta Tautan Baru</a>
<?php else: $min = Auth::passMin((string)$r['role']); ?>
  <h2>Buat Kata Sandi Baru</h2>
  <p class="mut" style="margin:6px 0 14px">Akun: <b><?= e($r['name']) ?></b><?= $r['username'] ? ' (' . e($r['username']) . ')' : '' ?></p>
  <form id="f" class="stack">
    <div><label class="f">Kata sandi baru (min. <?= (int)$min ?> karakter)</label><input class="in" name="password" id="p1" type="password" required minlength="<?= (int)$min ?>" autocomplete="new-password"></div>
    <div><label class="f">Ulangi kata sandi baru</label><input class="in" id="p2" type="password" required minlength="<?= (int)$min ?>" autocomplete="new-password"></div>
    <label class="chk"><input type="checkbox" id="show"> Tampilkan kata sandi</label>
    <div class="err" id="err" role="alert"></div>
    <button class="btn block" id="go">Simpan Kata Sandi</button>
  </form>
  <div id="done" class="stack" hidden>
    <div class="note ok"><b>Kata sandi berhasil diubah.</b><br>Silakan masuk dengan kata sandi baru.</div>
    <a class="btn block" href="<?= e(base_url('login')) ?>">Ke Halaman Masuk</a>
  </div>
<?php endif; ?>
</div>
<?php page_end(['inline' => $r ? "const TOKEN=" . json_encode($token) . ";
$('#show').onchange=e=>{\$('#p1').type=\$('#p2').type=e.target.checked?'text':'password'};
$('#f').addEventListener('submit',async e=>{e.preventDefault();const err=$('#err');err.textContent='';
 if($('#p1').value!==$('#p2').value){err.textContent='Kedua kata sandi tidak sama.';return}
 await busy($('#go'),async()=>{try{await api('auth.reset',{token:TOKEN,password:$('#p1').value});history.replaceState(null,'',ND.base+'/reset');$('#f').hidden=true;$('#done').hidden=false;}catch(x){err.textContent=x.message}})});
" : '']); ?>
