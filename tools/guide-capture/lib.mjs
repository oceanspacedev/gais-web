import { spawn, execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, readdirSync, renameSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import ffmpeg from 'ffmpeg-static';

export const ROOT = resolve(import.meta.dirname, '../..');
export const OUT = join(ROOT, 'public/images/guide');
// Video panduan per menu (MP4 + poster JPG + manifest.json berisi judul, durasi, dan langkah berdetik).
export const VIDEO_OUT = join(ROOT, 'public/videos/panduan');
export const PORT = Number(process.env.CAPTURE_PORT || 8099);
export const BASE = `http://127.0.0.1:${PORT}`;
export const PHP = process.env.PHP_BIN || 'C:/laragon/bin/php/php-8.4.25-Win32-vs17-x64/php.exe';

// Server Laravel khusus capture: DB terpisah, queue sync, tidak menyentuh DB utama.
export async function startServer(db) {
  if (!db.includes('capture')) throw new Error(`DB "${db}" bukan DB capture; nama harus mengandung "capture".`);
  resetPermissionCache(db);
  const srv = spawn(PHP, ['artisan', 'serve', `--port=${PORT}`, '--no-reload'], {
    cwd: ROOT,
    env: { ...process.env, DB_DATABASE: db, APP_URL: BASE, QUEUE_CONNECTION: 'sync', SEED_SUPER_ADMIN_PASSWORD: '' },
    stdio: 'ignore',
  });
  for (let i = 0; i < 40; i++) {
    try { if ((await fetch(`${BASE}/up`)).ok) return srv; } catch {}
    await new Promise((r) => setTimeout(r, 500));
  }
  srv.kill();
  throw new Error('Server artisan tidak mau start');
}

// Cache permission (Spatie) dipakai bersama DB utama: kosongkan sebelum dan sesudah capture.
export function resetPermissionCache(db) {
  execFileSync(PHP, ['artisan', 'permission:cache-reset'], { cwd: ROOT, env: { ...process.env, DB_DATABASE: db }, stdio: 'pipe' });
}

// Kursor + efek klik palsu (video Playwright tidak merekam kursor asli) dan teks langkah di bawah layar.
// Teks langkah disimpan di sessionStorage supaya tetap tampil setelah pindah halaman.
export const CURSOR_JS = `
(() => {
  if (window.__cur) return; window.__cur = 1;
  const add = () => {
    const c = document.createElement('div');
    c.style.cssText = 'position:fixed;z-index:2147483647;pointer-events:none;width:22px;height:22px;border-radius:50%;background:rgba(239,68,68,.35);border:2px solid #ef4444;transform:translate(-50%,-50%);transition:left .12s,top .12s;left:-50px;top:-50px';
    document.documentElement.appendChild(c);
    const cap = document.createElement('div');
    cap.id = '__cap';
    cap.style.cssText = 'position:fixed;left:50%;bottom:22px;transform:translateX(-50%);z-index:2147483646;pointer-events:none;max-width:82%;padding:10px 18px;border-radius:10px;background:rgba(9,9,11,.86);color:#fff;font:600 17px/1.4 Inter,"Segoe UI",system-ui,sans-serif;text-align:center;box-shadow:0 6px 20px rgba(0,0,0,.25)';
    document.documentElement.appendChild(cap);
    window.__setCap = (step, text) => {
      try { sessionStorage.setItem('__cap', JSON.stringify([step, text])); } catch (e) {}
      cap.style.display = text ? 'block' : 'none';
      cap.innerHTML = text ? (step ? '<small style="display:block;font-weight:500;font-size:13px;color:#fca5a5;margin-bottom:2px">' + step + '</small>' : '') + text : '';
    };
    let saved = ['', ''];
    try { saved = JSON.parse(sessionStorage.getItem('__cap') || '["",""]'); } catch (e) {}
    window.__setCap(saved[0], saved[1]);
    addEventListener('mousemove', e => { c.style.left = e.clientX + 'px'; c.style.top = e.clientY + 'px'; }, true);
    addEventListener('mousedown', e => {
      const r = document.createElement('div');
      r.style.cssText = 'position:fixed;z-index:2147483647;pointer-events:none;border-radius:50%;border:3px solid #ef4444;width:10px;height:10px;transform:translate(-50%,-50%);transition:all .45s ease-out;opacity:1;left:' + e.clientX + 'px;top:' + e.clientY + 'px';
      document.documentElement.appendChild(r);
      requestAnimationFrame(() => { r.style.width = '56px'; r.style.height = '56px'; r.style.opacity = '0'; });
      setTimeout(() => r.remove(), 600);
    }, true);
  };
  document.documentElement ? add() : addEventListener('DOMContentLoaded', add);
})();`;

// Hapus data contoh hasil capture sebelumnya supaya hasilnya selalu bisa diulang.
export function resetData(db) {
  if (!db.includes('capture')) throw new Error(`DB "${db}" bukan DB capture.`);
  // Hapus data buatan bagian-bagian capture, lalu seed ulang: aset stok kembali Tersedia, akun contoh lengkap lagi.
  const tables = ['item_request_logs', 'item_request_approvals', 'item_request_details', 'item_requests', 'problem_reports',
    'asset_transfer_details', 'asset_transfers', 'asset_service_items', 'asset_services', 'ob_checksheets', 'vehicle_checksheets',
    'insurance_updates', 'insurances', 'vehicle_insurance_updates', 'vehicle_insurances', 'rent_updates', 'rents', 'asset_reconciliation_items', 'asset_reconciliations', 'tasks', 'asset_sales', 'security_checksheets'];
  const code = String.raw`App\Models\Asset::withoutGlobalScopes()->where(fn ($q) => $q->where('name', 'like', '%Avanza B 1234 CD')->orWhere('name', 'like', '%GRAN MAX%')->orWhere('name', 'TINTA PRINTER EPSON 003'))->get()->each->forceDelete();`
    + String.raw` App\Models\CustomAssetAttribute::where('name', 'Dokumen STNK Mobil')->delete();`
    + String.raw` App\Models\User::where('email', 'like', '%@contoh.test')->delete();`
    + String.raw` App\Models\SecurityChecklistItem::withTrashed()->where('question', 'APAR lobi')->forceDelete();`
    + String.raw` App\Models\ItemRequestType::where('name', 'PEMBELIAN INVENTARIS')->delete();` // tipe contoh lama, diganti ASSET/NONASSET
    + ` foreach (['${tables.join("', '")}'] as $t) ` + String.raw`Illuminate\Support\Facades\DB::table($t)->delete();`;
  const env = { ...process.env, DB_DATABASE: db, SEED_SUPER_ADMIN_PASSWORD: '' };
  execFileSync(PHP, ['artisan', 'tinker', '--execute', code], { cwd: ROOT, env, stdio: 'pipe' });
  execFileSync(PHP, ['artisan', 'db:seed', '--class=GuideCaptureSeeder', '--force'], { cwd: ROOT, env, stdio: 'pipe' });
}

export class Recorder {
  // t0: saat video mulai direkam (Date.now()), dasar waktu langkah/bab di video.
  constructor(page, section, t0 = Date.now()) {
    this.page = page; this.section = section; this.n = 0; this.shots = [];
    this.t0 = t0; this.chapters = []; this.stepNumber = 0;
    mkdirSync(OUT, { recursive: true });
  }
  async pause(ms = 700) { await this.page.waitForTimeout(ms); }

  // Detik sejak video mulai direkam.
  now() { return (Date.now() - this.t0) / 1000; }

  // Teks langkah di bawah layar sekaligus penanda bab: di halaman Panduan, klik langkah = lompat ke detik ini.
  async step(text, hold = 1300) {
    this.stepNumber += 1;
    this.chapters.push({ t: this.now(), label: text });
    await this.setCaption(`Langkah ${this.stepNumber}`, text);
    await this.pause(hold);
  }
  async setCaption(step, text) {
    await this.page.evaluate(([s, t]) => window.__setCap?.(s, t), [step, text]).catch(() => {});
  }
  // Pasang ulang teks langkah setelah halaman dimuat penuh (page.goto membuat dokumen baru).
  async refreshCaption() {
    await this.page.evaluate(() => {
      let saved = ['', ''];
      try { saved = JSON.parse(sessionStorage.getItem('__cap') || '["",""]'); } catch (e) {}
      window.__setCap?.(saved[0], saved[1]);
    }).catch(() => {});
  }

  // Gerakkan kursor ke elemen lalu klik (terlihat di video).
  async click(loc) {
    await loc.scrollIntoViewIfNeeded();
    let b = await loc.boundingBox();
    // Bilah atas Filament menempel (sticky): elemen yang baru di-scroll ke tepi atas tertutup olehnya. Taruh di tengah.
    const vh = this.page.viewportSize().height;
    if (b && (b.y < 72 || b.y + b.height > vh - 8)) {
      await loc.evaluate((e) => e.scrollIntoView({ block: 'center' }));
      await this.pause(300);
      b = await loc.boundingBox();
    }
    await this.page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 18 });
    await this.pause(250);
    await this.page.mouse.down(); await this.page.mouse.up();
    await this.pause(500);
  }
  async type(loc, text) {
    await this.click(loc);
    // Kosongkan dulu: pencarian tabel tersimpan di sesi, dan field bisa berisi nilai lama.
    await loc.fill('').catch(() => {});
    await this.page.keyboard.type(text, { delay: 90 });
    await this.pause(400);
  }
  // Field terdalam dengan label persis (repeater membungkus field lain, jadi ambil yang terakhir).
  field(label) {
    const escaped = label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    // Sesudah tanda wajib (*), Filament menaruh teks khusus pembaca layar di dalam label; teks itu ikut terbaca di sini.
    const exact = new RegExp(`^\\s*${escaped}\\s*(\\*[\\s\\S]*)?$`);
    return this.page.locator('.fi-fo-field:visible').filter({ has: this.page.locator('.fi-fo-field-label', { hasText: exact }) }).last();
  }
  async fill(label, text) { await this.type(this.field(label).locator('input,textarea').first(), text); }
  async select(label, option) {
    await this.field(label).locator('select, .fi-select-input-btn').first().waitFor();
    const native = this.field(label).locator('select');
    if (await native.count()) { // <select> biasa: dropdown native tidak terekam, jadi cukup kursor + pilih
      const b = await native.boundingBox();
      await this.page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 18 });
      await this.pause(400);
      await native.selectOption(await native.locator('option', { hasText: option }).first().getAttribute('value'));
      await this.pause(500);
      return;
    }
    // Select Filament kadang menutup sebelum pilihan terekam (re-render Livewire); ulangi sampai nilainya terpasang.
    for (let attempt = 0; attempt < 3; attempt++) {
      await this.click(this.field(label).locator('.fi-select-input-btn').first());
      // Cari pilihan di dalam field ini dulu: di repeater, dropdown baris lain bisa ikut 'visible'.
      const inField = this.field(label).locator('[role=option]:visible', { hasText: option });
      const opt = (await inField.count()) ? inField.first() : this.page.locator('[role=option]:visible', { hasText: option }).first();
      // Select tanpa preload baru memuat pilihan setelah diketik di kotak pencariannya.
      if (!(await opt.waitFor({ timeout: 2500 }).then(() => true, () => false))) {
        // Dropdown bisa tertutup lagi oleh re-render Livewire (mis. setelah field tanggal 'live'): ulangi klik.
        const search = this.field(label).locator('input:visible').first();
        if (await search.waitFor({ timeout: 3000 }).then(() => true, () => false)) await search.pressSequentially(option.slice(0, 8), { delay: 90 });
        if (!(await opt.waitFor({ timeout: 8000 }).then(() => true, () => false))) {
          await this.closeDropdown(label);
          await this.page.waitForLoadState('networkidle');
          await this.pause(800);
          continue;
        }
      }
      await this.pause(600); // tunggu daftar selesai dimuat/diposisikan
      const b = await opt.boundingBox();
      await this.page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 15 });
      await this.pause(250);
      await opt.click();
      await this.pause(1200); // beri waktu roundtrip Livewire sebelum mengetik lagi
      if ((await this.field(label).innerText()).includes(option)) break;
      await this.closeDropdown(label);
    }
    await this.closeDropdown(label);
    await this.pause(300);
    if (!(await this.field(label).innerText()).includes(option)) console.warn(`  peringatan: pilihan "${option}" belum terlihat di field "${label}"`);
  }
  // Escape hanya bila dropdown masih terbuka: di dalam modal, Escape juga menutup modalnya.
  async closeDropdown(label) {
    if (await this.field(label).locator('[aria-expanded=true]').count()) await this.page.keyboard.press('Escape').catch(() => {});
    await this.pause(300);
  }

  // Toggle Filament (tombol geser).
  async toggle(label) {
    await this.click(this.field(label).locator('button[role=switch], button').first());
    await this.pause(600);
  }
  // Jam: TimePicker native (input type=time) diisi langsung.
  async time(label, hhmm) {
    const input = this.field(label).locator('input').first();
    await this.click(input);
    await input.fill(hhmm);
    await this.pause(600);
  }
  // Tanggal: input native (type=date / datetime-local) diisi langsung; picker JS Filament diklik pada angka harinya
  // (hanya untuk tanggal di bulan yang sedang tampil, mis. hari ini).
  async date(label, iso) {
    const native = this.field(label).locator('input[type=date], input[type=datetime-local]');
    if (await native.count()) {
      await this.click(native);
      await native.fill(iso);
    } else {
      await this.click(this.field(label).locator('button:visible, input:visible').first());
      // Pindah bulan/tahun lewat kontrol di kepala kalender bila tanggalnya bukan di bulan yang sedang tampil.
      const month = this.field(label).locator('.fi-fo-date-time-picker-month-select:visible');
      const year = this.field(label).locator('.fi-fo-date-time-picker-year-input:visible');
      if (await year.inputValue() !== iso.slice(0, 4)) {
        await year.fill(iso.slice(0, 4));
        await this.pause(400);
      }
      await month.selectOption(String(Number(iso.slice(5, 7)) - 1));
      await this.pause(400);
      const day = String(Number(iso.slice(8, 10)));
      await this.click(this.field(label).locator('.fi-fo-date-time-picker-calendar:visible').getByText(day, { exact: true }).first());
      const stillOpen = await this.field(label).locator('.fi-fo-date-time-picker-calendar:visible').count();
      if (stillOpen) {
        // Di dalam modal, Escape ikut menutup modal: tutup kalender dengan klik judul modal (klik di luar kalender).
        const heading = this.page.locator('.fi-modal.fi-modal-open .fi-modal-heading').last();
        if (await heading.count()) await heading.click().catch(() => {});
        else await this.page.keyboard.press('Escape').catch(() => {});
      }
    }
    await this.pause(1500); // field tanggal 'live': tunggu roundtrip Livewire
  }
  // Foto lewat komponen kamera (CameraCapture): pakai tombol "Pilih dari Galeri", lalu "Gunakan Foto Ini".
  async camera(label, file, field = this.field(label)) {
    await field.scrollIntoViewIfNeeded();
    const chooser = this.page.waitForEvent('filechooser');
    await this.click(field.getByRole('button', { name: 'Pilih dari Galeri' }));
    await (await chooser).setFiles(file);
    const use = this.page.getByRole('button', { name: 'Gunakan Foto Ini' }).filter({ visible: true }).last();
    await use.waitFor({ timeout: 15000 });
    await this.pause(1200);
    await this.click(use);
    await field.getByText('Tersimpan').first().waitFor({ timeout: 30000 });
    await this.pause(1000);
  }
  async upload(label, file) {
    const f = this.field(label);
    await f.scrollIntoViewIfNeeded();
    await this.pause(400);
    await f.locator('input[type=file]').setInputFiles(file);
    // Tunggu unggahan sementara selesai; re-render Livewire setelahnya bisa memotong ketikan berikutnya.
    await f.locator('.filepond--item[data-filepond-item-state*="complete"]').waitFor({ timeout: 30000 });
    await this.pause(1500);
  }
  // Tombol aksi di header halaman (mis. "Proses (Executor)") lalu tunggu modalnya.
  async action(label) {
    await this.click(this.page.locator('.fi-header').getByRole('button', { name: label, exact: true }).first());
    await this.modal().waitFor();
    await this.pause(600);
  }
  modal() { return this.page.locator('.fi-modal.fi-modal-open .fi-modal-window').last(); }
  async radio(option) {
    const radio = this.modal().getByRole('radio', { name: option, exact: true });
    await this.pause(400); // tunggu animasi modal selesai supaya klik tidak meleset ke opsi lain
    await this.click(radio);
    if (!(await radio.isChecked())) await radio.check();
    await this.pause(400);
  }
  // Tombol kirim modal ("Kirim" untuk form, "Konfirmasi" untuk konfirmasi); tunggu modal tertutup.
  async submitModal() {
    const modal = this.modal();
    await this.click(modal.getByRole('button', { name: /^(Kirim|Konfirmasi|Simpan.*|Tugaskan)$/ }).last());
    await modal.waitFor({ state: 'hidden', timeout: 30000 });
    await this.pause(1500);
  }
  // Gambar contoh untuk diunggah (dibuat on-the-fly, tidak disimpan di repo).
  async sampleImage(name, html) {
    const file = join(mkdtempSync(join(tmpdir(), 'sample-')), name);
    const p2 = await this.page.context().newPage();
    await p2.setContent(`<body style="margin:0;width:640px;height:400px;font:28px sans-serif;padding:24px">${html}</body>`);
    await p2.screenshot({ path: file, clip: { x: 0, y: 0, width: 640, height: 400 } });
    await p2.close();
    return file;
  }
  // PDF contoh satu halaman untuk diunggah (mis. file persetujuan atasan).
  async samplePdf(name, html) {
    const file = join(mkdtempSync(join(tmpdir(), 'sample-')), name);
    const p2 = await this.page.context().newPage();
    await p2.setContent(`<body style="font:16px sans-serif;padding:32px">${html}</body>`);
    await p2.pdf({ path: file, format: 'A4' });
    await p2.close();
    return file;
  }

  // Screenshot bernomor; elemen target diberi bingkai merah supaya jelas.
  // Screenshot bernomor (dipakai docs/); teks langkah disembunyikan sebentar supaya tidak ikut terfoto.
  async shot(slug, target) {
    if (target) await target.evaluate((e) => { e.dataset.o = e.style.outline; e.style.outline = '3px solid #ef4444'; e.style.outlineOffset = '4px'; });
    await this.pause(300);
    const file = `${this.section}-${String(++this.n).padStart(2, '0')}-${slug}.png`;
    await this.page.evaluate(() => { const c = document.getElementById('__cap'); if (c) c.style.visibility = 'hidden'; }).catch(() => {});
    await this.page.screenshot({ path: join(OUT, file) });
    await this.page.evaluate(() => { const c = document.getElementById('__cap'); if (c) c.style.visibility = ''; }).catch(() => {});
    if (target) await target.evaluate((e) => { e.style.outline = e.dataset.o || ''; });
    this.shots.push(file);
    return file;
  }

  // Gambar sampul video: layar terakhir (hasil akhir langkah) tanpa teks langkah.
  async poster(file) {
    await this.setCaption('', '');
    await this.pause(300);
    await this.page.screenshot({ path: file, type: 'jpeg', quality: 72 });
  }
}

// webm mentah Playwright -> MP4 H.264 (diputar semua peramban, termasuk iPhone). Awal video (layar putih sebelum
// halaman pertama muncul) dipotong mulai detik `start`.
export function toVideo(webm, out, start = 0) {
  execFileSync(ffmpeg, ['-y', '-loglevel', 'error', '-ss', start.toFixed(2), '-i', webm,
    '-c:v', 'libx264', '-preset', 'slow', '-crf', '30', '-tune', 'stillimage', '-r', '25', '-pix_fmt', 'yuv420p',
    '-movflags', '+faststart', '-an', out], { stdio: 'ignore' });
}

// Durasi video dalam detik (dibaca dari keluaran ffmpeg -i).
export function videoDuration(file) {
  let text = '';
  try { execFileSync(ffmpeg, ['-i', file], { stdio: 'pipe' }); } catch (e) { text = String(e.stderr || ''); }
  const m = text.match(/Duration: (\d+):(\d+):(\d+\.\d+)/);
  return m ? Number(m[1]) * 3600 + Number(m[2]) * 60 + Number(m[3]) : 0;
}

// manifest.json: { id: { title, duration, chapters: [{ t, label }] } }. Hanya bagian yang baru direkam yang diganti.
export function writeManifest(entry) {
  mkdirSync(VIDEO_OUT, { recursive: true });
  const file = join(VIDEO_OUT, 'manifest.json');
  const manifest = existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {};
  manifest[entry.id] = { title: entry.title, duration: entry.duration, chapters: entry.chapters };
  const sorted = Object.fromEntries(Object.keys(manifest).sort().map((k) => [k, manifest[k]]));
  writeFileSync(file, JSON.stringify(sorted, null, 2) + '\n');
}

export function cleanOld(section) {
  mkdirSync(OUT, { recursive: true });
  for (const f of readdirSync(OUT)) if (f.startsWith(section + '-') || f === section + '.gif') rmSync(join(OUT, f));
}
export { join, renameSync };
