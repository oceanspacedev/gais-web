// Merekam video panduan per menu (MP4 + langkah berdetik di manifest.json) dan screenshot per langkah untuk
// halaman Panduan (/admin/panduan) dan docs/.
// Jalankan: npm run capture   (DB: db_gais_capture, lihat README.md di folder ini)
import { chromium } from 'playwright';
import { mkdtempSync, mkdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, BASE, CURSOR_JS, Recorder, startServer, resetData, resetPermissionCache, toVideo, videoDuration, writeManifest, cleanOld, VIDEO_OUT } from './lib.mjs';

const DB = process.env.CAPTURE_DB || 'db_gais_capture';
const VIEW = { width: 1366, height: 768 };
// Contoh: node capture.mjs setup   atau   node capture.mjs --reset pengajuan-buat,pengajuan-proses
const args = process.argv.slice(2);
const only = args.find((a) => !a.startsWith('--'))?.split(',');
const sections = (await import('./sections.mjs')).default;

if (!only || args.includes('--reset')) resetData(DB);
const srv = await startServer(DB);
const browser = await chromium.launch();
const tmp = mkdtempSync(join(tmpdir(), 'gais-capture-'));
mkdirSync(VIDEO_OUT, { recursive: true });
try {
  // Login sekali per akun, simpan sesinya (tidak direkam). Bagian memilih akun lewat `user` (default admin).
  const states = {};
  const sessionFor = async (username) => {
    if (states[username]) return states[username];
    const login = await browser.newContext({ viewport: VIEW });
    const lp = await login.newPage();
    await lp.goto(`${BASE}/admin/login`);
    await lp.fill('input[type=text]', username);
    await lp.fill('input[type=password]', 'password');
    await lp.keyboard.press('Enter');
    await lp.waitForURL((u) => !u.pathname.includes('/login'));
    states[username] = await login.storageState();
    await login.close();
    return states[username];
  };

  for (const s of sections) {
    if (only && !only.includes(s.id)) continue;
    console.log(`> ${s.id}`);
    cleanOld(s.id);
    if (s.before) await s.before(); // mis. hapus data contoh agar bagian bisa direkam ulang (tidak ikut terekam)
    const ctx = await browser.newContext({ viewport: VIEW, ...(s.anonymous ? {} : { storageState: await sessionFor(s.user || 'admin') }), recordVideo: { dir: tmp, size: VIEW } });
    await ctx.addInitScript(CURSOR_JS);
    const t0 = Date.now();
    const page = await ctx.newPage();
    const rec = new Recorder(page, s.id, t0);
    let loadedAt = 0; // detik sejak video mulai sampai halaman pertama termuat
    page.once('load', () => { loadedAt = (Date.now() - t0) / 1000; });
    // Halaman yang dimuat penuh (bukan wire:navigate) membuat dokumen baru: pasang lagi teks langkahnya.
    page.on('load', () => rec.refreshCaption());
    const video = page.video();
    let ok = false;
    try {
      await s.run(page, rec);
      await rec.pause(600);
      await rec.poster(join(VIDEO_OUT, `${s.id}.jpg`));
      ok = true;
    } catch (e) {
      const fail = join(import.meta.dirname, 'fail.png');
      await page.screenshot({ path: fail });
      console.error('GAGAL, screenshot:', fail);
      console.error(await page.locator('.fi-fo-field').evaluateAll((x) => x.map((e) => e.innerText.split('\n')[0] + ' :: ' + e.querySelector('button,input,select')?.outerHTML.slice(0, 160))));
      throw e;
    } finally {
      await ctx.close();
      if (ok) {
        const start = Math.max(0, loadedAt - 0.2);
        const out = join(VIDEO_OUT, `${s.id}.mp4`);
        toVideo(await video.path(), out, start);
        const round = (t) => Math.round(Math.max(0, t - start) * 10) / 10;
        writeManifest({
          id: s.id,
          title: s.title,
          duration: Math.round(videoDuration(out)),
          chapters: rec.chapters.map((c) => ({ t: round(c.t), label: c.label })),
        });
      }
    }
    console.log(`  ${rec.chapters.length} langkah, ${rec.shots.length} screenshot, ${s.id}.mp4`);
  }
} finally {
  await browser.close();
  srv.kill();
  resetPermissionCache(DB);
  if (!process.exitCode) rmSync(tmp, { recursive: true, force: true });
}
