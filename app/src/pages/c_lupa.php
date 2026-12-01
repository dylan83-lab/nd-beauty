<?php
if (Auth::user()) { header('Location: ' . base_url(Auth::isStaff() ? 's/' : '')); exit; }
page_start(['title' => 'Lupa Kata Sandi', 'area' => 'customer', 'active' => 'akun']); ?>
<div class="login card">
  <h2>Lupa Kata Sandi</h2>
  <p class="mut" style="margin:6px 0 14px">Masukkan nama pengguna, nomor HP, atau email akun Anda. Tautan untuk membuat kata sandi baru dikirim ke <b>email yang terdaftar</b> pada akun itu.</p>
  <form id="f" class="stack">
    <div><label class="f">Nama pengguna, nomor HP, atau email</label><input class="in" name="ident" required autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="160"></div>
    <div class="err" id="err" role="alert"></div>
    <button class="btn block" id="go">Kirim Tautan</button>
  </form>
  <div id="done" class="stack" hidden>
    <div class="note ok"><b>Permintaan diterima.</b><br>Jika akun Anda memiliki email terdaftar, tautan pengaturan ulang sudah dikirim. Periksa kotak masuk dan folder <b>spam</b>. Tautan berlaku <?= (int)Reset::TTL_MIN ?> menit.</div>
    <small class="mut">Tidak ada email setelah beberapa menit? Akun mungkin belum memiliki email. Hubungi admin untuk mengatur ulang kata sandi.</small>
  </div>
  <p style="margin-top:14px;text-align:center"><a href="<?= e(base_url('login')) ?>">← Kembali ke halaman masuk</a></p>
</div>
<?php page_end(['inline' => "
$('#f').addEventListener('submit',async e=>{e.preventDefault();const err=$('#err');err.textContent='';
 await busy($('#go'),async()=>{try{await api('auth.forgot',Object.fromEntries(new FormData(e.target)));$('#f').hidden=true;$('#done').hidden=false;}catch(x){err.textContent=x.message}})});
"]); ?>
