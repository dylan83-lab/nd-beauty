/*
 * Cetak ke printer thermal ESC/POS 58 mm (VSC TM-58V) langsung dari browser. Diadaptasi dari aplikasi DESPIRA Laundry.
 * Jalur:
 *   serial  — Web Serial. Printer Bluetooth yang SUDAH DIPASANGKAN di pengaturan Bluetooth HP/komputer (Chrome Android & desktop), atau port COM.
 *   ble     — Web Bluetooth (Bluetooth LE). Hanya untuk printer yang menyediakan BLE.
 *   rawbt   — Kirim ke aplikasi RawBT di Android (aplikasi itu yang tersambung ke printer).
 *   usb     — WebUSB (komputer).
 *   browser — dialog cetak biasa.
 * Jalur Web* membutuhkan HTTPS (atau localhost). Pengaturan disimpan per perangkat.
 */
(function (w) {
  'use strict';
  const BLE_SERVICES = ['000018f0-0000-1000-8000-00805f9b34fb', '0000ff00-0000-1000-8000-00805f9b34fb', '0000ffe0-0000-1000-8000-00805f9b34fb', '0000fee7-0000-1000-8000-00805f9b34fb', 'e7810a71-73ae-499d-8c15-faa9aef0c3f2', '49535343-fe7d-4ae5-8fa9-9fafd205e455'];
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const b64ToBytes = b64 => Uint8Array.from(atob(b64), c => c.charCodeAt(0));
  const store = (k, v) => { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } };
  const defaultTransport = () => navigator.serial ? 'serial' : navigator.bluetooth ? 'ble' : 'browser';

  const P = {
    transport: 'browser', autoPrint: true, autoDisconnect: true, onchange: null, ready: null,
    _ble: null, _bleChar: null, _port: null, _usb: null, _usbEp: null, _usbIface: null, _busy: false,

    load() {
      this.transport = store('nd.printer') || defaultTransport();
      this.autoPrint = store('nd.autoprint') !== '0';
      this.autoDisconnect = store('nd.autodisc') !== '0'; // putus setelah cetak agar perangkat lain bisa gantian
    },
    _notify() { if (typeof this.onchange === 'function') { try { this.onchange(); } catch (e) { /* abaikan */ } } },
    support() { return { ble: !!navigator.bluetooth, serial: !!navigator.serial, usb: !!navigator.usb, secure: w.isSecureContext, android: /android/i.test(navigator.userAgent) }; },
    setTransport(t) { this.transport = t; store('nd.printer', t); this._notify(); },
    setAutoPrint(on) { this.autoPrint = !!on; store('nd.autoprint', on ? '1' : '0'); },
    setAutoDisconnect(on) { this.autoDisconnect = !!on; store('nd.autodisc', on ? '1' : '0'); },

    /* Pulihkan printer yang pernah diizinkan, agar tidak perlu memilih ulang setelah pindah halaman. */
    async restore() {
      try {
        if (this.transport === 'ble' && !this._ble && navigator.bluetooth?.getDevices) {
          const list = await navigator.bluetooth.getDevices(), id = store('nd.ble.id');
          const dev = id === 'none' ? null : list.find(d => d.id === id) || null;
          if (dev) this._useBle(dev);
        } else if (this.transport === 'serial' && !this._port && navigator.serial?.getPorts) {
          const ports = await navigator.serial.getPorts();
          if (ports.length && store('nd.serial') !== 'none') this._port = ports[ports.length - 1];
        } else if (this.transport === 'usb' && !this._usb && navigator.usb?.getDevices) {
          const devs = await navigator.usb.getDevices();
          if (devs.length) this._usb = devs[0];
        }
      } catch (e) { /* tidak didukung: pengguna memilih lewat tombol */ }
      this._notify();
    },
    connected() {
      if (this.transport === 'ble') return !!(this._ble?.gatt?.connected && this._bleChar);
      if (this.transport === 'serial') return !!this._port?.writable;
      if (this.transport === 'usb') return !!this._usb?.opened;
      return false;
    },
    /* Siap mencetak tanpa dialog pemilihan? */
    hasDevice() {
      if (this.transport === 'ble') return !!this._ble;
      if (this.transport === 'serial') return !!this._port;
      if (this.transport === 'usb') return !!this._usb;
      return this.transport === 'rawbt';
    },
    deviceName() {
      if (this.transport === 'ble') return this._ble ? this._ble.name || 'Printer BLE' : null;
      if (this.transport === 'usb') return this._usb ? this._usb.productName || 'Printer USB' : null;
      if (this.transport === 'serial') return this._port ? 'Printer Bluetooth / port serial' : null;
      return null;
    },

    /* ---------- Bluetooth LE ---------- */
    _useBle(dev) { this._ble = dev; dev.addEventListener('gattserverdisconnected', () => { this._bleChar = null; this._notify(); }); },
    async _bleOpen() {
      const server = await this._ble.gatt.connect();
      for (const s of await server.getPrimaryServices())
        for (const c of await s.getCharacteristics())
          if (c.properties.write || c.properties.writeWithoutResponse) { this._bleChar = c; this._notify(); return; }
      this._ble.gatt.disconnect();
      throw new Error('Printer ini tidak bisa dipakai lewat Bluetooth LE. Ganti jalur ke "Bluetooth terpasang" atau "RawBT".');
    },
    async _connectBle() {
      if (!navigator.bluetooth) throw new Error('Browser ini tidak mendukung Bluetooth web. Gunakan Chrome.');
      const dev = await navigator.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: BLE_SERVICES });
      this._useBle(dev);
      try { await this._bleOpen(); } catch (e) { this._ble = null; throw e; }
      store('nd.ble.id', dev.id);
    },
    async _writeBle(bytes) {
      if (!this._bleChar || !this._ble.gatt.connected) await this._bleOpen();
      const ch = this._bleChar;
      let size = 100;
      for (let i = 0; i < bytes.length;) {
        const part = bytes.slice(i, i + size);
        try {
          if (ch.properties.writeWithoutResponse && ch.writeValueWithoutResponse) await ch.writeValueWithoutResponse(part);
          else await ch.writeValue(part);
          i += part.length;
        } catch (e) { if (size > 20) { size = 20; continue; } throw e; } // MTU kecil: potongan 20 byte
        await sleep(15);
      }
    },

    /* ---------- Serial (Bluetooth terpasang / COM) ---------- */
    async _connectSerial() {
      if (!navigator.serial) throw new Error('Browser ini belum mendukung jalur ini. Perbarui Chrome, atau pakai jalur "RawBT".');
      const port = await navigator.serial.requestPort();
      await port.open({ baudRate: 9600 });
      this._port = port; store('nd.serial', 'ok');
    },
    async _openSerial() {
      if (this._port.writable) return;
      try { await this._port.open({ baudRate: 9600 }); }
      catch (e) { throw new Error('Printer tidak dapat dibuka. Pastikan printer menyala, dekat, dan tidak sedang dipakai perangkat/aplikasi lain.'); }
      this._notify();
    },
    async _writeSerial(bytes) {
      await this._openSerial();
      const writer = this._port.writable.getWriter();
      try { for (let i = 0; i < bytes.length; i += 512) await writer.write(bytes.slice(i, i + 512)); }
      finally { writer.releaseLock(); }
    },

    /* ---------- WebUSB ---------- */
    async _usbOpen(dev) {
      await dev.open();
      if (dev.configuration === null) await dev.selectConfiguration(1);
      let ep = null, iface = null;
      for (const itf of dev.configuration.interfaces)
        for (const alt of itf.alternates)
          for (const e of alt.endpoints) if (ep === null && e.direction === 'out' && e.type === 'bulk') { ep = e.endpointNumber; iface = itf.interfaceNumber; }
      if (ep === null) throw new Error('Tidak menemukan jalur tulis USB pada perangkat ini.');
      try { await dev.claimInterface(iface); }
      catch (e) { throw new Error('Windows memakai driver printer bawaan sehingga browser tidak bisa mengakses USB. Pakai jalur "Dialog cetak browser".'); }
      this._usb = dev; this._usbEp = ep; this._usbIface = iface;
    },
    async _connectUsb() {
      if (!navigator.usb) throw new Error('Browser ini tidak mendukung USB web (gunakan Chrome/Edge di komputer).');
      await this._usbOpen(await navigator.usb.requestDevice({ filters: [] }));
    },
    async _writeUsb(bytes) {
      if (!this._usb.opened) await this._usbOpen(this._usb);
      for (let i = 0; i < bytes.length; i += 4096) await this._usb.transferOut(this._usbEp, bytes.slice(i, i + 4096));
    },

    /* ---------- API umum ---------- */
    async connect() {
      if (this.transport === 'ble') await this._connectBle();
      else if (this.transport === 'serial') await this._connectSerial();
      else if (this.transport === 'usb') await this._connectUsb();
      this._notify();
    },
    /* Pakai printer yang sudah dipilih; bila belum ada, tampilkan dialog pemilihan (harus dari ketukan tombol). */
    async ensureConnected() {
      if (this.ready) await this.ready;
      if (this.transport === 'rawbt' || this.connected()) return;
      if (!this.hasDevice()) return this.connect();
      if (this.transport === 'ble') await this._bleOpen();
      else if (this.transport === 'serial') await this._openSerial();
      else if (this.transport === 'usb') await this._usbOpen(this._usb);
    },
    async disconnect() {
      try {
        if (this.transport === 'ble' && this._ble?.gatt?.connected) this._ble.gatt.disconnect();
        else if (this.transport === 'serial' && this._port?.writable) await this._port.close();
        else if (this.transport === 'usb' && this._usb?.opened) { try { await this._usb.releaseInterface(this._usbIface); } catch (e) { /* abaikan */ } await this._usb.close(); }
      } catch (e) { /* tujuannya melepas printer */ }
      this._bleChar = null;
      this._notify();
    },
    async forget() {
      await this.disconnect();
      for (const d of [this._ble, this._port, this._usb]) { try { await d?.forget?.(); } catch (e) { /* abaikan */ } }
      store('nd.ble.id', 'none'); store('nd.serial', 'none');
      this._ble = this._port = this._usb = this._usbEp = this._usbIface = null;
      this._notify();
    },
    /* source: paket struk {data: base64} atau fungsi async yang mengembalikannya. */
    async print(source) {
      if (this._busy) throw new Error('Masih mencetak, tunggu sebentar.');
      this._busy = true;
      try {
        // Sambungkan dulu: dialog pemilihan printer harus muncul langsung dari ketukan pengguna.
        await this.ensureConnected();
        const r = typeof source === 'function' ? await source() : source;
        if (this.transport === 'rawbt') { w.location.href = 'intent:base64,' + r.data + '#Intent;scheme=rawbt;package=ru.a402d.rawbtprinter;end;'; return; }
        const bytes = b64ToBytes(r.data);
        if (this.transport === 'ble') await this._writeBle(bytes);
        else if (this.transport === 'serial') await this._writeSerial(bytes);
        else if (this.transport === 'usb') await this._writeUsb(bytes);
        else throw new Error('Jalur cetak tidak dikenal. Atur di menu Printer Thermal.');
        if (this.autoDisconnect) { await sleep(800 + Math.round(bytes.length / 2)); await this.disconnect(); } // beri waktu data sampai
      } finally { this._busy = false; }
    },
    friendly(e) {
      const n = e && e.name;
      if (n === 'NotFoundError') return 'Dibatalkan — tidak ada printer dipilih.';
      if (n === 'SecurityError' || n === 'NotAllowedError') return 'Ketuk tombol cetak sekali lagi untuk memilih printer.';
      if (n === 'NetworkError') return 'Printer tidak terjangkau. Pastikan menyala dan dekat, lalu coba lagi.';
      return (e && e.message) || String(e);
    },
  };

  P.load();
  // Lepas printer saat halaman ditutup agar tidak menggantung dan memblokir perangkat lain.
  w.addEventListener('pagehide', () => { try { if (P._ble?.gatt?.connected) P._ble.gatt.disconnect(); } catch (e) { /* abaikan */ } });
  // Pengaturan diubah di tab lain: ikuti.
  w.addEventListener('storage', e => { if (e.key && e.key.startsWith('nd.')) { P.load(); P.ready = P.restore(); } });
  w.NDPrinter = P;
  P.ready = P.restore();
})(window);
