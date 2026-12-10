import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { execFileSync } from 'node:child_process';
import { BASE, PHP, ROOT } from './lib.mjs';

export default [
  {
    id: 'login',
    title: 'Masuk dengan username dan kata sandi',
    anonymous: true, // tanpa sesi login tersimpan
    async run(page, r) {
      await page.goto(`${BASE}/admin/login`);
      await r.pause(600);
      await r.step('Buka halaman login aplikasi');
      await r.shot('halaman-login');
      await r.step('Isi username (atau email) dan kata sandi');
      await r.type(page.locator('input[type=text]').first(), 'admin');
      await r.type(page.locator('input[type=password]'), 'password');
      await r.shot('form-terisi');
      await r.step('Klik Masuk, dasbor langsung terbuka');
      await r.click(page.locator('button[type=submit]:visible').first());
      await page.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 60000 });
      await r.pause(1500);
      await r.shot('dasbor');
      await r.pause(800);
    },
  },
  {
    id: 'dasbor',
    title: 'Dasbor dan menu samping',
    async run(page, r) {
      await page.goto(`${BASE}/admin`);
      await r.pause(1000);
      await r.step('Dasbor merangkum antrean yang perlu ditindaklanjuti hari ini');
      await r.shot('dasbor');
      // Buka-tutup grup menu di sidebar.
      const group = page.locator('button.mky-sidebar-group-label:visible', { hasText: 'Master Aset' }).first();
      await r.step('Klik judul grup menu untuk menutup atau membukanya');
      await r.click(group);
      await r.shot('grup-menu-tertutup', group);
      await r.click(group);
      await r.step('Menu Panduan selalu ada untuk semua pengguna');
      await r.click(page.getByRole('link', { name: 'Panduan' }).first());
      await page.waitForURL(/panduan/);
      await r.pause(1500);
      await r.shot('menu-panduan');
      await r.pause(800);
    },
  },
  {
    id: 'setup',
    title: 'Membuat atribut dokumen dengan pengingat (contoh: STNK)',
    async run(page, r) {
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Buka menu Custom Aset Attribute, lalu klik Buat');
      await r.click(page.getByRole('link', { name: 'Custom Aset Attribute' }).first());
      await page.waitForURL(/custom-asset-attributes/);
      await r.shot('menu-custom-attribute');
      await r.click(page.getByRole('link', { name: /Buat|Baru/ }).first());
      await page.waitForURL(/create/);
      await r.step('Isi nama atribut dan pilih tipe Dokumen / Masa Berlaku');
      await r.fill('Nama Atribut', 'Dokumen STNK Mobil');
      await r.select('Tipe Input', 'Dokumen / Masa Berlaku');
      await r.shot('nama-dan-tipe');
      await r.step('Aktifkan pengingat: harian, mulai H-30 sebelum habis');
      await r.toggle('Aktifkan Pengingat');
      await r.select('Pola Pengingat', 'Harian sebelum');
      await r.fill('Mulai Pengingat H-', '30');
      await r.shot('pengaturan-pengingat');
      await r.step('Pilih penerima pengingat dan kategori aset yang memakai atribut ini');
      await r.select('Penerima Internal', 'Super Admin');
      await r.select('Kategori', 'MOBIL');
      await r.toggle('Wajib Diisi');
      await r.shot('penerima-dan-kategori');
      await r.step('Klik Buat untuk menyimpan atribut');
      await r.click(page.locator('button[type=submit]:visible').first());
      await page.waitForURL((u) => !u.pathname.endsWith('/create'));
      await r.pause(1200);
      await r.shot('atribut-tersimpan');
      await r.pause(1000);
    },
  },
  {
    id: 'isi-aset',
    title: 'Menambah aset beserta dokumennya',
    async run(page, r) {
      // Contoh dokumen untuk diunggah (dibuat on-the-fly, tidak disimpan di repo).
      const sample = join(mkdtempSync(join(tmpdir(), 'stnk-')), 'stnk-contoh.png');
      const p2 = await page.context().newPage();
      await p2.setContent('<body style="margin:0;width:640px;height:400px;font:28px sans-serif;background:#fffbe6;padding:24px"><b>STNK (CONTOH)</b><br>No: STNK-12345<br>Berlaku s/d 31-12-2026</body>');
      await p2.screenshot({ path: sample, clip: { x: 0, y: 0, width: 640, height: 400 } });
      await p2.close();

      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Buka menu Aset, lalu klik Buat');
      await r.click(page.getByRole('link', { name: 'Aset', exact: true }).first());
      await page.waitForURL(/\/admin\/assets/);
      await r.click(page.getByRole('link', { name: /Buat|Baru/ }).first());
      await page.waitForURL(/create/);
      await r.step('Pilih kategori, isi nama, dan pilih merek');
      await r.select('Kategori', 'MOBIL');
      // Kategori 'live': atribut dokumen dimuat ulang; tunggu selesai supaya ketikan nama tidak terpotong.
      await page.waitForLoadState('networkidle');
      await r.pause(1000);
      await r.fill('Nama', 'Toyota Avanza B 1234 CD');
      const nama = r.field('Nama').locator('input').first();
      if (await nama.inputValue() !== 'Toyota Avanza B 1234 CD') await nama.fill('Toyota Avanza B 1234 CD');
      await r.select('Merek', 'TOYOTA');
      await r.shot('info-aset');

      // Atribut STNK otomatis muncul karena kategori MOBIL cocok dengan atribut yang dibuat tadi.
      const attr = page.locator('.fi-fo-repeater-item').first();
      await attr.scrollIntoViewIfNeeded();
      await r.pause(500);
      await r.step('Atribut dokumen untuk kategori ini muncul sendiri');
      await r.shot('atribut-otomatis-muncul', attr);
      await r.step('Isi nomor dokumen, tanggal berlaku, dan unggah lampirannya');
      await r.fill('Nomor Dokumen', 'STNK-12345');
      await r.date('Berlaku Sampai', '2026-12-31');
      await r.upload('Lampiran Dokumen', sample);
      await r.shot('dokumen-terisi', attr);

      await page.evaluate(() => window.scrollTo(0, 0));
      await r.step('Isi tanggal pembelian dan badan usaha pemilik');
      await r.date('Tanggal Pembelian', '2026-10-13');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.shot('detail-pembelian');
      await r.step('Klik Buat untuk menyimpan aset');
      await r.click(page.locator('button[type=submit]:visible').first());
      await page.waitForURL((u) => !u.pathname.endsWith('/create'), { timeout: 60000 });
      await r.pause(1500);
      await r.shot('aset-tersimpan');
      await r.pause(1000);
    },
  },
  {
    id: 'aset-daftar', // butuh aset dari bagian isi-aset
    title: 'Mencari aset dan melihat detailnya',
    async run(page, r) {
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Buka menu Aset');
      await r.click(page.getByRole('link', { name: 'Aset', exact: true }).first());
      await page.waitForURL(/\/admin\/assets/);
      await r.pause(1200);
      await r.shot('daftar-aset');
      await r.step('Ketik nama, plat nomor, serial number, atau IMEI di kotak cari tabel');
      await r.type(tableSearch(page), 'Avanza');
      await r.pause(1500);
      await r.shot('hasil-pencarian');
      await r.step('Klik baris aset untuk membuka detailnya');
      await r.click(page.getByText('Toyota Avanza B 1234 CD').first());
      await page.waitForURL(/\/assets\/\d+/);
      await r.pause(1500);
      await r.shot('detail-aset');
      await r.step('Gulir ke bawah: atribut khusus, pemegang, dan QR code');
      await page.mouse.wheel(0, 500);
      await r.pause(1500);
      await r.shot('detail-atribut-dan-qr');
      await r.pause(800);
    },
  },

  // ---- Pengajuan Barang: ATK (pemohon -> executor -> pemohon), lalu ASSET/NONASSET (pemohon -> staf GA / Accounting) ----
  {
    id: 'pengajuan-pilih-divisi',
    title: 'Karyawan baru memilih divisinya',
    user: 'karyawan',
    // Akun contoh dikembalikan ke "belum punya divisi" supaya bisa direkam ulang.
    before() { tinker(String.raw`App\Models\User::where('username', 'karyawan')->update(['division_id' => null]);`); },
    async run(page, r) {
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Karyawan tanpa divisi membuka menu Pengajuan Barang');
      await r.click(page.locator('aside').first().getByRole('link', { name: 'Pengajuan Barang' }).first());
      await page.waitForURL(/item-requests/);
      await r.modal().waitFor();
      await r.pause(1200);
      await r.step('GAIS meminta divisi dulu: pilih divisi atau toko tempat Anda bekerja');
      await r.select('Divisi / toko', 'SALES (JAKARTA)');
      await r.shot('pilih-divisi', r.modal());
      await r.step('Klik Simpan; pilihan ini hanya sekali, bila keliru hubungi admin GA');
      await r.submitModal();
      await page.waitForLoadState('networkidle');
      await r.pause(1200);
      await r.step('Tombol Buat Pengajuan sekarang muncul');
      await page.getByRole('link', { name: 'Buat Pengajuan' }).first().hover();
      await r.pause(1200);
      await r.shot('divisi-tersimpan');
      await r.pause(800);
    },
  },
  {
    id: 'pengajuan-buat',
    title: 'Pemohon membuat pengajuan ATK',
    user: 'pemohon',
    async run(page, r) {
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Buka menu Pengajuan Barang, lalu klik Buat Pengajuan');
      await r.click(page.locator('aside').first().getByRole('link', { name: 'Pengajuan Barang' }).first());
      await page.waitForURL(/item-requests/);
      await r.pause(800);
      await r.shot('daftar-pengajuan');
      await r.click(page.getByRole('link', { name: 'Buat Pengajuan' }).first());
      await page.waitForURL(/create/);
      await r.step('Pilih tipe pengajuan ATK');
      await r.select('Tipe Pengajuan', 'ATK');
      await r.pause(800);
      await r.step('Pilih barang, isi jumlah dan keterangan');
      await r.select('Barang', 'KERTAS A4 80GR');
      await r.fill('Jumlah', '5');
      await r.fill('Keterangan', 'Untuk printer ruang sales');
      await r.shot('isi-barang');
      await r.step('Klik Tambah barang untuk barang berikutnya');
      await r.click(page.getByRole('button', { name: 'Tambah barang' }).first());
      await page.locator('.fi-fo-repeater-item').nth(1).waitFor();
      await r.pause(800);
      await r.select('Barang', 'PULPEN HITAM');
      await r.fill('Jumlah', '10');
      const rows = await page.locator('.fi-fo-repeater-item .fi-select-input-btn').allInnerTexts();
      if (!rows[0].includes('KERTAS') || !rows[1].includes('PULPEN')) throw new Error(`Isi baris barang salah: ${rows}`);
      await r.shot('dua-barang', page.locator('.fi-fo-repeater').first());
      await r.step('Klik Buat untuk mengirim pengajuan');
      await r.click(page.locator('button[type=submit]:visible').first());
      await page.waitForURL(/item-requests\/\d+$/, { timeout: 60000 });
      await r.pause(1500);
      await r.shot('pengajuan-terkirim');
      await r.step('Pengajuan terkirim; riwayat persetujuan ada di bawah');
      await page.mouse.wheel(0, 500);
      await r.pause(1200);
      await r.shot('riwayat-approval');
      await r.pause(800);
    },
  },
  {
    id: 'pengajuan-proses',
    title: 'Manager menyetujui, executor memproses',
    user: 'executor',
    async run(page, r) {
      await r.step('Buka pengajuan yang menunggu persetujuan');
      await openFirst(page, r, 'item-requests', 'Pengajuan Barang');
      await r.shot('pengajuan-masuk');
      await r.step('Klik Setujui Jumlah (Manager), periksa jumlah tiap barang');
      await r.action('Setujui Jumlah (Manager)');
      await r.shot('setujui-jumlah', r.modal());
      await r.submitModal();
      await r.shot('disetujui-manager');
      await r.step('Klik Proses (Executor), pilih keputusan dan isi catatan');
      await r.action('Proses (Executor)');
      await r.radio('Selesai');
      await r.fill('Catatan', 'Barang sudah diserahkan ke pemohon');
      await r.shot('keputusan-selesai', r.modal());
      await r.step('Klik Kirim; pemohon tinggal mengonfirmasi');
      await r.submitModal();
      await r.shot('status-selesai');
      await r.pause(800);
    },
  },
  {
    id: 'pengajuan-konfirmasi',
    title: 'Pemohon mengonfirmasi barang diterima',
    user: 'pemohon',
    async run(page, r) {
      await r.step('Buka pengajuan yang sudah selesai diproses');
      await openFirst(page, r, 'item-requests', 'Pengajuan Barang');
      await r.shot('menunggu-konfirmasi');
      await r.step('Klik Konfirmasi Penerimaan (pemohon atau rekan satu divisinya)');
      await r.action('Konfirmasi Penerimaan');
      await r.fill('Catatan', 'Sudah diterima lengkap');
      await r.shot('form-konfirmasi', r.modal());
      await r.step('Klik Kirim; status menjadi Diterima');
      await r.submitModal();
      await r.shot('diterima');
      await r.pause(800);
    },
  },
  {
    id: 'pengajuan-aset',
    title: 'Pemohon membuat pengajuan ASSET/NONASSET',
    user: 'pemohon',
    async run(page, r) {
      const pdf = await r.samplePdf('persetujuan-atasan.pdf', '<h2>FORM PERSETUJUAN ATASAN</h2><p>Pengadaan: Laptop untuk staf sales baru</p><p>Disetujui: Eko Executor</p>');
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Buka menu Pengajuan Barang, lalu klik Buat Pengajuan');
      await r.click(page.locator('aside').first().getByRole('link', { name: 'Pengajuan Barang' }).first());
      await page.waitForURL(/item-requests/);
      await r.pause(800);
      await r.click(page.getByRole('link', { name: 'Buat Pengajuan' }).first());
      await page.waitForURL(/create/);
      await r.step('Pilih tipe pengajuan ASSET/NONASSET');
      await r.select('Tipe Pengajuan', 'ASSET/NONASSET');
      await r.pause(800);
      await r.step('Klik Unduh Template (DOCX), isi, lalu minta tanda tangan atasan');
      await page.getByText('Unduh Template (DOCX)').first().hover();
      await r.pause(1500);
      await r.shot('unduh-template', r.field('File Persetujuan Atasan'));
      await r.step('Unggah form yang sudah ditandatangani dalam bentuk PDF');
      await r.upload('File Persetujuan Atasan', pdf);
      await r.shot('file-persetujuan');
      await r.step('Klik Buat; pengajuan masuk ke staf GA');
      await r.click(page.locator('button[type=submit]:visible').first());
      await page.waitForURL(/item-requests\/\d+$/, { timeout: 60000 });
      await r.pause(1500);
      await r.shot('pengajuan-aset-terkirim');
      await r.pause(800);
    },
  },
  {
    id: 'pengajuan-proses-ga',
    title: 'Staf GA memproses dan mengisi status PO',
    user: 'ga',
    async run(page, r) {
      await r.step('Staf GA membuka pengajuan ASSET/NONASSET yang masuk');
      await openFirst(page, r, 'item-requests', 'Pengajuan Barang');
      await r.shot('pengajuan-aset-masuk');
      await r.step('Klik Proses (Executor); Status PO diisi di form yang sama');
      await r.action('Proses (Executor)');
      await r.radio('Diproses');
      await r.toggle('PO sudah diterbitkan');
      await r.fill('Nomor PO', 'PO-2026-0142');
      await r.fill('Catatan', 'Laptop sudah dipesan ke vendor');
      await r.shot('proses-dengan-po', r.modal());
      await r.step('Klik Kirim; tahap Accounting ikut tercatat selesai');
      await r.submitModal();
      await page.mouse.wheel(0, 500);
      await r.pause(1500);
      await r.shot('po-dan-proses-tersimpan');
      await r.pause(800);
    },
  },
  {
    id: 'pengajuan-accounting',
    title: 'Accounting mengisi status PO',
    user: 'accounting',
    // Pengajuan ASSET/NONASSET kedua yang belum ber-PO (yang pertama sudah diproses staf GA).
    before() {
      tinker(String.raw`$u = App\Models\User::where('username', 'pemohon')->first(); auth()->login($u);`
        + String.raw` app(App\Services\ItemRequestWorkflow::class)->create($u, ['item_request_type_id' => App\Models\ItemRequestType::where('name', 'ASSET/NONASSET')->value('id'), 'request_file' => 'persetujuan-atasan.pdf']);`);
    },
    async run(page, r) {
      await r.step('Akun Accounting: buka pengajuan yang menunggu PO');
      await openFirst(page, r, 'item-requests', 'Pengajuan Barang');
      await r.shot('pengajuan-masuk');
      await r.step('Klik Status PO (Accounting), isi nomor PO');
      await r.action('Status PO (Accounting)');
      await r.toggle('PO sudah diterbitkan');
      await r.fill('Nomor PO', 'PO-2026-0143');
      await r.shot('isi-status-po', r.modal());
      await r.step('Klik Kirim; pengajuan lanjut ke executor');
      await r.submitModal();
      await r.shot('po-tersimpan');
      await r.pause(800);
    },
  },

  // ---- Lapor Gangguan: pelapor -> GA -> pelapor ----
  {
    id: 'gangguan-lapor',
    title: 'Pelapor membuat laporan gangguan',
    user: 'pemohon',
    async run(page, r) {
      const foto = await r.sampleImage('ac-bocor.png', '<div style="background:#e0f2fe;height:352px;padding:24px;box-sizing:border-box"><b>FOTO CONTOH</b><br>AC ruang rapat lantai 2 meneteskan air</div>');
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      await r.step('Buka menu Laporan Gangguan, lalu klik Lapor Gangguan');
      await r.click(page.locator('aside').first().getByRole('link', { name: 'Laporan Gangguan' }).first());
      await page.waitForURL(/problem-reports/);
      await r.pause(800);
      await r.shot('daftar-laporan');
      await r.click(page.locator('.fi-header').getByRole('link', { name: 'Lapor Gangguan' }).first());
      await page.waitForURL(/create/);
      await r.step('Pilih lokasi/cakupan gangguan, isi judul dan keterangannya');
      await r.select('Lokasi / Cakupan', 'HEAD OFFICE');
      await r.fill('Judul (opsional)', 'AC ruang rapat bocor');
      await r.fill('Keterangan Gangguan', 'AC di ruang rapat lantai 2 meneteskan air sejak pagi.');
      await r.step('Unggah foto kerusakan (wajib)');
      await r.upload('Foto Gangguan / Kerusakan', foto);
      await r.shot('form-terisi');
      await r.step('Klik Buat untuk mengirim laporan');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await page.waitForURL(/problem-reports\/\d+$/, { timeout: 60000, waitUntil: 'commit' });
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      await r.shot('laporan-terkirim');
      await r.pause(800);
    },
  },
  {
    id: 'gangguan-proses',
    title: 'GA memproses laporan',
    user: 'ga',
    async run(page, r) {
      const foto = await r.sampleImage('ac-beres.png', '<div style="background:#dcfce7;height:352px;padding:24px;box-sizing:border-box"><b>FOTO CONTOH</b><br>Selang pembuangan AC sudah diganti</div>');
      await r.step('Buka laporan yang masuk dari menu Laporan Gangguan');
      await openFirst(page, r, 'problem-reports', 'Laporan Gangguan');
      await r.shot('laporan-masuk');
      await r.step('Klik Proses (GA), pilih status Selesai');
      await r.action('Proses (GA)');
      await r.radio('Selesai');
      await r.step('Unggah foto hasil dan tulis hasil pengerjaan');
      await r.upload('Foto Hasil', foto);
      await r.fill('Hasil Pengerjaan', 'Selang pembuangan diganti, AC normal kembali.');
      await r.shot('form-proses', r.modal());
      await r.step('Klik Kirim; pelapor tinggal mengonfirmasi');
      await r.submitModal();
      await r.shot('laporan-selesai');
      await r.step('Foto sebelum dan sesudah tersimpan di laporan');
      await page.mouse.wheel(0, 600);
      await r.pause(1200);
      await r.shot('foto-sebelum-sesudah');
      await r.pause(800);
    },
  },
  {
    id: 'gangguan-konfirmasi',
    title: 'Pelapor mengonfirmasi hasil',
    user: 'pemohon',
    async run(page, r) {
      await r.step('Buka laporan yang sudah selesai dikerjakan');
      await openFirst(page, r, 'problem-reports', 'Laporan Gangguan');
      await r.shot('menunggu-konfirmasi');
      await r.step('Klik Konfirmasi Selesai dan tulis ulasan');
      await r.action('Konfirmasi Selesai');
      await r.fill('Ulasan (opsional)', 'Terima kasih, sudah tidak bocor.');
      await r.shot('form-konfirmasi', r.modal());
      await r.step('Klik Konfirmasi; laporan tertutup');
      await r.submitModal();
      await r.shot('terkonfirmasi');
      await r.pause(800);
    },
  },
  // ---- Aset: BA serah terima, servis ----
  {
    id: 'ba-serah-terima',
    title: 'Serah terima: aset keluar dari stok',
    async run(page, r) {
      await r.step('Buka menu Aset Transfer, lalu klik Buat');
      await openMenu(page, r, 'Aset Transfer', 'asset-transfers');
      await r.shot('daftar-ba');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat/ }).first());
      await waitPage(page, /create$/);
      await r.step('Pilih jenis Serah Terima, badan usaha, staf GA, dan penerima');
      await r.select('Jenis Berita Acara', 'BERITA ACARA SERAH TERIMA');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.select('Staf GA yang Menyerahkan', 'Gita General Affair');
      await r.select('Ke Penerima', 'Budi Santoso');
      await r.date('Transfer date', today());
      await r.shot('informasi-ba');
      await r.step('Pilih aset yang diserahkan dan tulis perlengkapannya');
      await page.waitForLoadState('networkidle');
      await r.pause(800);
      await r.select('Aset', 'Laptop Lenovo ThinkPad E14');
      await r.fill('Perlengkapan', 'Charger dan tas laptop');
      await r.shot('aset-diserahkan', page.locator('.fi-fo-repeater').first());
      await r.step('Klik Buat; aset menjadi Digunakan oleh penerima');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('ba-tersimpan');
      await r.pause(800);
    },
  },
  {
    id: 'ba-pengalihan', // butuh laptop yang dipegang Budi dari bagian ba-serah-terima
    title: 'Pengalihan: aset pindah ke pemegang lain',
    async run(page, r) {
      await r.step('Buka menu Aset Transfer, lalu klik Buat');
      await openMenu(page, r, 'Aset Transfer', 'asset-transfers');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat/ }).first());
      await waitPage(page, /create$/);
      await r.step('Pilih jenis Pengalihan, pemegang lama, dan penerima baru');
      await r.select('Jenis Berita Acara', 'BERITA ACARA PENGALIHAN BARANG');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.select('Dari Pemegang', 'Budi Santoso');
      await r.select('Ke Penerima', 'Putri Pemohon');
      await r.date('Transfer date', today());
      // Yang digulir panel konten, bukan window: gulir ke judul halaman.
      await page.locator('.fi-header').first().evaluate((e) => e.scrollIntoView({ block: 'start' }));
      await r.pause(800);
      await r.step('Aset yang dipegang pemegang lama terisi otomatis');
      await r.shot('aset-pemegang-terisi', page.locator('.fi-fo-repeater').first());
      await r.step('Klik Buat; pemegang aset berganti');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('ba-tersimpan');
      await r.pause(800);
    },
  },
  {
    id: 'ba-pengembalian', // butuh laptop yang dipegang Putri dari bagian ba-pengalihan
    title: 'Pengembalian: aset kembali ke stok',
    async run(page, r) {
      await r.step('Buka menu Aset Transfer, lalu klik Buat');
      await openMenu(page, r, 'Aset Transfer', 'asset-transfers');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat/ }).first());
      await waitPage(page, /create$/);
      await r.step('Pilih jenis Pengembalian, pemegang, dan staf GA yang menerima');
      await r.select('Jenis Berita Acara', 'BERITA ACARA PENGEMBALIAN BARANG');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.select('Dari Pemegang', 'Putri Pemohon');
      await r.select('Staf GA yang Menerima', 'Gita General Affair');
      await r.date('Transfer date', today());
      await r.pause(800);
      await r.shot('form-pengembalian');
      await r.step('Klik Buat untuk menyimpan BA');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('ba-tersimpan');
      // Aset kembali ke stok: Tersedia, tanpa pemegang.
      await r.step('Di menu Aset, laptop kembali Tersedia tanpa pemegang');
      await openMenu(page, r, 'Aset', 'assets');
      await r.type(tableSearch(page), 'Laptop');
      await page.waitForLoadState('networkidle');
      await r.pause(1200);
      await r.shot('laptop-kembali-tersedia', page.locator('.fi-ta-row', { hasText: 'Laptop Lenovo' }).first());
      await r.pause(800);
    },
  },
  {
    id: 'jual-badan-usaha', // printer stok CV BERSAMA CS dijual ke CV COMPLETE SELULAR; seeder mengembalikannya saat reset
    title: 'Menjual aset ke badan usaha lain',
    // Seeder mengembalikan printer ke CV BERSAMA CS, jadi bagian ini bisa diulang tanpa reset penuh.
    before: () => reseed(),
    async run(page, r) {
      await r.step('Cari aset yang akan dijual di menu Aset');
      await openMenu(page, r, 'Aset', 'assets');
      await r.type(tableSearch(page), 'Printer Epson');
      await r.pause(1500);
      await r.click(page.getByText('Printer Epson L3210').first());
      await page.waitForURL(/\/assets\/\d+/);
      await r.pause(1500);
      // Aksi jual ada di grup "Pilihan" pada header detail aset.
      await r.step('Di detail aset, klik Pilihan lalu Jual ke Badan Usaha Lain');
      await r.click(page.locator('.fi-header').getByRole('button', { name: 'Pilihan', exact: true }).first());
      await r.pause(600);
      await r.click(page.getByText('Jual ke Badan Usaha Lain', { exact: true }).first());
      await r.modal().waitFor();
      await r.pause(800);
      await r.step('Pilih badan usaha pembeli, isi harga jual dan catatan');
      await r.select('Badan Usaha Pembeli', 'CV COMPLETE SELULAR');
      await r.field('Harga Jual').locator('input').first().fill('');
      await r.fill('Harga Jual', '2500000');
      await r.fill('Catatan', 'BAST-2026-001, printer dipakai kantor CS');
      await r.shot('form-jual', r.modal());
      const modal = r.modal();
      await r.step('Klik Catat Penjualan; aset pindah ke stok pembeli');
      await r.click(modal.getByRole('button', { name: 'Catat Penjualan', exact: true }).last());
      await modal.waitFor({ state: 'hidden', timeout: 30000 });
      await r.pause(1500);
      const history = page.locator('.fi-section', { hasText: 'Riwayat Kepemilikan' }).first();
      await history.scrollIntoViewIfNeeded();
      await r.pause(800);
      await r.step('Perpindahan tercatat di Riwayat Kepemilikan');
      await r.shot('riwayat-kepemilikan', history);
      await r.step('Banyak aset sekaligus: menu Penjualan Aset, Ekspor / Impor, lalu Impor Excel');
      await openMenu(page, r, 'Penjualan Aset', 'asset-sales');
      await r.shot('daftar-penjualan');
      await r.click(page.locator('.fi-header').getByRole('button', { name: 'Ekspor / Impor' }).first());
      await r.pause(600);
      await r.click(page.locator('.fi-dropdown-panel:visible').getByText('Impor Excel', { exact: true }).first());
      await r.modal().waitFor();
      await r.pause(600);
      await r.shot('impor-excel', r.modal());
      await r.pause(800);
    },
  },
  {
    id: 'servis',
    title: 'Mencatat dan menyelesaikan servis aset',
    async run(page, r) {
      await r.step('Buka menu Servis Aset, lalu klik Tambah Servis Aset');
      await openMenu(page, r, 'Servis Aset', 'asset-services');
      await r.click(page.locator('.fi-header').getByRole('link', { name: 'Tambah Servis Aset' }).first());
      await waitPage(page, /create$/);
      await r.step('Pilih aset, teknisi, dan tulis kendala atau kerusakannya');
      await r.select('Aset yang Diservis', 'Honda Vario B 4321 KLM');
      await r.select('Teknisi Internal', 'Eko Executor');
      await r.fill('Kendala / Kerusakan', 'Rem belakang blong, perlu ganti kampas.');
      await r.shot('form-servis');
      await r.step('Klik Buat; servis tercatat dan sedang berjalan');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, /asset-services$/);
      await r.pause(1500);
      await r.shot('servis-tercatat');
      await r.step('Setelah selesai, klik Selesaikan di baris servis');
      await r.click(page.locator('.fi-ta-row').first().getByRole('button', { name: 'Selesaikan' }));
      await r.modal().waitFor();
      await r.pause(600);
      await r.step('Isi tanggal selesai, biaya, dan tindakan perbaikan');
      await r.date('Tanggal Selesai', today());
      await r.fill('Total Biaya (Rp)', '150000');
      await r.fill('Tindakan Perbaikan', 'Ganti kampas rem belakang');
      await r.shot('form-selesaikan', r.modal());
      await r.submitModal();
      await r.shot('servis-selesai');
      await r.pause(800);
    },
  },

  // ---- Organisasi: user baru + role ----
  {
    id: 'user-baru',
    title: 'Menambah pengguna dan memberi role',
    async run(page, r) {
      await r.step('Buka menu Pengguna, lalu klik Buat Pengguna');
      await openMenu(page, r, 'Pengguna', 'users');
      await r.shot('daftar-pengguna');
      await r.click(page.locator('.fi-header').getByRole('link', { name: 'Buat Pengguna' }).first());
      await waitPage(page, /create$/);
      await r.step('Isi nama, badan usaha, dan divisi');
      await r.fill('Name', 'Rina Wulandari');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.select('Divisi', 'SALES');
      await r.shot('informasi-pengguna');
      await r.step('Isi username, email, dan kata sandi');
      await r.fill('Username', 'rina');
      await r.fill('Email', 'rina@contoh.test');
      await r.fill('Password', 'password');
      await r.step('Karyawan biasa tidak perlu role: divisi sudah memberi akses pengajuan barang');
      await r.field('Roles').scrollIntoViewIfNeeded();
      await r.field('Roles').hover();
      await r.pause(1400);
      await r.shot('akses-dan-role');
      await r.step('Role hanya untuk tugas khusus (GA, executor, OB, satpam). Klik Buat');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('pengguna-tersimpan');
      await r.pause(800);
    },
  },

  {
    id: 'badan-usaha-kop', // mengisi ulang kop CV BERSAMA CS dengan nilai yang sama, aman diulang
    title: 'Melengkapi kop surat badan usaha',
    async run(page, r) {
      await r.step('Buka menu Badan Usaha; kolom Kop Surat menunjukkan yang belum lengkap');
      await openMenu(page, r, 'Badan Usaha', 'business-entities');
      await r.shot('daftar-badan-usaha');
      await r.step('Klik Ubah pada badan usaha, lalu buka tab Kop Surat');
      await r.click(page.locator('.fi-ta-row', { hasText: 'CV BERSAMA CS' }).first().getByRole('button', { name: 'Ubah' }));
      await r.modal().waitFor();
      await r.pause(800);
      await r.click(r.modal().getByRole('tab', { name: /Kop Surat/ }));
      await r.pause(800);
      await r.step('Isi nama sesuai akta, alamat, telepon, dan email; pratinjau ikut berubah');
      const refill = async (label, text) => {
        await r.field(label).locator('input,textarea').first().fill('');
        await r.fill(label, text);
      };
      await refill('Nama di Kop', 'CV BERSAMA CS');
      await refill('Alamat', 'Jl. Tuparev No. 109F, Kedawung, Cirebon 45153');
      await refill('Telepon', '0231-8332833');
      await refill('Email', 'info@bersamacs.co.id');
      await r.pause(1200);
      await r.shot('form-kop', r.modal());
      await r.step('Klik Simpan; kop ini dipakai di PDF BA dan berita acara');
      await r.submitModal();
      await r.shot('kop-lengkap', page.locator('.fi-ta-row', { hasText: 'CV BERSAMA CS' }).first());
      await r.pause(800);
    },
  },

  // ---- OB: atasan menugaskan per shift, OB memotret sebelum dan sesudah ----
  {
    id: 'ob-tugaskan',
    title: 'Atasan menugaskan OB per shift',
    async run(page, r) {
      await r.step('Buka menu OB Checksheets');
      await openMenu(page, r, 'OB Checksheets', 'ob-checksheets');
      await r.shot('daftar-tugas');
      await r.step('Klik Tugaskan per Shift, pilih shift');
      await r.action('Tugaskan per Shift');
      await r.select('Shift', 'Shift Pagi');
      await r.pause(800);
      await r.step('Pilih petugas OB (kosongkan untuk kolam bersama)');
      await r.select('Petugas OB', 'Oki Office Boy');
      await r.shot('form-tugaskan', r.modal());
      await r.step('Klik Tugaskan; semua pekerjaan shift itu dibuat');
      await r.submitModal();
      await r.shot('tugas-dibuat');
      await r.pause(800);
    },
  },
  {
    id: 'ob-kerja',
    title: 'OB memotret sebelum dan sesudah',
    user: 'ob',
    async run(page, r) {
      const before = await r.sampleImage('ruang-sebelum.png', '<div style="background:#fee2e2;height:352px;padding:24px;box-sizing:border-box"><b>FOTO CONTOH</b><br>Ruang Meeting Finance, sebelum dibersihkan</div>');
      const after = await r.sampleImage('ruang-sesudah.png', '<div style="background:#dcfce7;height:352px;padding:24px;box-sizing:border-box"><b>FOTO CONTOH</b><br>Ruang Meeting Finance, sudah bersih</div>');
      // Field kamera baris pertama (bukan field repeater yang membungkusnya).
      const cameraIn = () => r.modal().locator('.fi-fo-field:visible').filter({ has: page.locator('.fi-fo-camera-capture') }).filter({ hasNot: page.locator('.fi-fo-repeater') }).first();
      await r.step('Buka menu OB Checksheets: tugas hari ini tampil');
      await openMenu(page, r, 'OB Checksheets', 'ob-checksheets');
      await r.shot('tugas-hari-ini');
      await r.step('Klik Mulai Semua & Foto Sebelum, ambil foto ruangan');
      await r.action('Mulai Semua & Foto Sebelum');
      await r.camera('Foto Sebelum Pembersihan', before, cameraIn());
      await r.shot('foto-sebelum', r.modal());
      await r.submitModal();
      await r.shot('sedang-dikerjakan');
      await r.step('Selesai membersihkan: klik Selesaikan Semua & Foto Sesudah');
      await r.action('Selesaikan Semua & Foto Sesudah');
      await r.camera('Foto Sesudah Pembersihan', after, cameraIn());
      await r.shot('foto-sesudah', r.modal());
      await r.step('Kirim; status Completed dan durasi dihitung otomatis');
      await r.submitModal();
      await r.shot('selesai');
      await r.pause(800);
    },
  },

  // ---- Security: atasan mengatur pertanyaan, petugas mengisi laporan ----
  {
    id: 'security-pertanyaan',
    title: 'Atasan menyiapkan pertanyaan checksheet',
    async run(page, r) {
      await r.step('Buka menu Pertanyaan Checksheet, lalu klik Tambah');
      await openMenu(page, r, 'Pertanyaan Checksheet', 'security-checklist-items');
      await r.shot('daftar-pertanyaan');
      await r.action('Tambah');
      const modal = r.modal();
      await r.step('Tulis pertanyaan dan pilih tipe jawaban');
      await r.fill('Pertanyaan', 'APAR lobi');
      await r.click(modal.getByText('Pilih beberapa', { exact: true }));
      await r.pause(1200);
      // Footer slide-over menempel di bawah: geser elemen ke tengah dulu supaya klik tidak kena tombol footer.
      const center = async (loc) => { await loc.evaluate((e) => e.scrollIntoView({ block: 'center' })); await r.pause(300); return loc; };
      await r.step('Tulis pilihan jawaban; Tambah pilihan untuk menambah baris');
      await r.type(await center(modal.getByPlaceholder('Pilihan').nth(0)), 'Tersegel');
      await r.type(await center(modal.getByPlaceholder('Pilihan').nth(1)), 'Tekanan normal');
      await r.click(await center(modal.getByRole('button', { name: 'Tambah pilihan' })));
      await r.pause(1200);
      await r.type(await center(modal.getByPlaceholder('Pilihan').nth(2)), 'Kedaluwarsa');
      await r.step('Centang Benar pada jawaban yang normal (kunci jawaban)');
      await r.click(await center(modal.locator('.fi-fo-repeater input[type=checkbox]').nth(0)));
      await r.click(await center(modal.locator('.fi-fo-repeater input[type=checkbox]').nth(1)));
      await center(r.field('Kelompok'));
      await r.fill('Kelompok', 'Kondisi Aset');
      await r.shot('form-pertanyaan', modal);
      await r.step('Klik Buat; pertanyaan langsung dipakai di laporan');
      await r.click(modal.getByRole('button', { name: 'Buat', exact: true }));
      await modal.waitFor({ state: 'hidden', timeout: 30000 });
      await r.pause(1500);
      await r.shot('pertanyaan-tersimpan', page.locator('.fi-ta-row').filter({ hasText: 'APAR lobi' }).first());
      await r.step('Klik Pratinjau untuk melihat form seperti yang dilihat petugas');
      await r.action('Pratinjau');
      await r.shot('pratinjau', r.modal());
      await page.keyboard.press('Escape');
      await r.pause(800);
    },
  },
  {
    id: 'security-laporan', // butuh pertanyaan "APAR lobi" dari bagian security-pertanyaan
    title: 'Petugas security mengisi laporan jaga',
    user: 'satpam',
    async run(page, r) {
      const photo = await r.sampleImage('pos-jaga.png', '<div style="background:#e0f2fe;height:352px;padding:24px;box-sizing:border-box"><b>FOTO CONTOH</b><br>Lampu parkir sisi timur mati</div>');
      await r.step('Buka menu Security Checksheet, lalu klik Buat');
      await openMenu(page, r, 'Security Checksheet', 'security-checksheets');
      await r.shot('daftar-laporan');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat|Baru|Tambah/ }).first());
      await waitPage(page, /create$/);
      await r.pause(1000);
      await r.step('Isi lokasi, lalu pilih jawaban tiap pertanyaan');
      await r.fill('Lokasi Kerja', 'Kantor Pusat');
      const answer = async (question, option) => r.click(r.field(question).getByText(option, { exact: true }).first());
      await answer('Pintu gerbang depan', 'Terkunci');
      await answer('Ada tamu menginap?', 'Tidak');
      await answer('Lampu area parkir', 'Ada yang mati');
      await answer('AC ruangan sudah dimatikan?', 'Ya');
      await answer('Halaman parkir', 'Bersih');
      await answer('APAR lobi', 'Tersegel');
      await answer('APAR lobi', 'Tekanan normal');
      await r.shot('checklist-dicentang');
      await r.step('Tulis temuan bila ada, lalu lampirkan foto atau video');
      await r.type(page.locator('textarea:visible').first(), 'Lampu parkir sisi timur mati 1, sudah dilaporkan ke GA.');
      const upload = page.locator('.fi-section').filter({ hasText: 'Lampiran Foto / Video' }).first();
      await upload.scrollIntoViewIfNeeded();
      await upload.locator('input[type=file]').setInputFiles(photo);
      await upload.locator('.filepond--item[data-filepond-item-state*="complete"]').waitFor({ timeout: 30000 });
      await r.pause(1500);
      await r.shot('temuan-dan-lampiran');
      await r.step('Klik Kirim Laporan; nama petugas dan waktu tercatat otomatis');
      await r.click(page.getByRole('button', { name: 'Kirim Laporan' }));
      await waitPage(page, /security-checksheets$/);
      await r.pause(1500);
      await r.shot('laporan-terkirim', page.locator('.fi-ta-record').first());
      await r.step('Buka laporannya: jawaban yang beda dari kunci ditandai Tidak Sesuai');
      await r.click(page.locator('.fi-ta-record').first());
      await waitPage(page, /security-checksheets\/[0-9]+$/);
      await r.pause(1500);
      await r.shot('detail-tidak-sesuai', page.locator('.fi-section').filter({ hasText: 'Checklist' }).first());
      await r.pause(800);
    },
  },

  // ---- Kendaraan: checksheet berangkat lalu kembali ----
  {
    id: 'kendaraan',
    title: 'Checksheet kendaraan: berangkat lalu kembali',
    async run(page, r) {
      const foto = await r.sampleImage('motor.png', '<div style="background:#f1f5f9;height:352px;padding:24px;box-sizing:border-box"><b>FOTO CONTOH</b><br>Honda Vario B 4321 KLM</div>');
      await r.step('Buka menu Vehicle Checksheet, lalu klik Buat');
      await openMenu(page, r, 'Vehicle Checksheet', 'vehicle-checksheets');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat/ }).first());
      await waitPage(page, /create$/);
      await r.step('Pilih plat nomor, isi PIC, lokasi, dan tujuan');
      await r.select('Plat Nomor', 'B 4321 KLM');
      await r.fill('PIC (Penanggung Jawab)', 'Budi Santoso');
      await r.fill('Lokasi Kendaraan', 'Parkiran kantor pusat');
      await r.fill('Tujuan', 'Kirim dokumen ke cabang Bekasi');
      await r.shot('informasi-kendaraan');
      await r.step('Isi kilometer awal, waktu berangkat, dan foto keberangkatan');
      await r.fill('Kilometer Awal', '12500');
      await r.date('Waktu Keberangkatan', `${today()}T08:00`);
      await r.upload('Foto Keberangkatan', foto);
      await r.upload('Laporan Kerusakan Saat Keberangkatan', foto);
      await r.shot('keberangkatan');
      await r.step('Klik Buat; kendaraan tercatat sedang dipakai');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('berangkat-tersimpan');
      // Saat kendaraan kembali: ubah checksheet yang sama dan isi bagian pengembalian.
      await r.step('Saat kembali, ubah checksheet yang sama');
      if (!/\/edit$/.test(page.url())) {
        await r.click(page.locator('.fi-ta-row').first().getByRole('link', { name: 'Ubah' }));
        await waitPage(page, /edit$/);
      }
      await r.step('Isi kilometer akhir, waktu kembali, dan foto pengembalian');
      await r.fill('Kilometer Akhir', '12538');
      await r.date('Waktu Pengembalian', `${today()}T11:30`);
      await r.upload('Foto Pengembalian', foto);
      await r.upload('Laporan Kerusakan Saat Pengembalian', foto);
      await r.shot('pengembalian', page.locator('.fi-section', { hasText: 'Informasi Pengembalian' }).first());
      await r.step('Klik Simpan; jarak tempuh dihitung otomatis');
      await r.click(page.getByRole('button', { name: /^Simpan/ }).first());
      await r.pause(2000);
      await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
      await r.pause(800);
      await r.shot('kembali-tersimpan', page.locator('.fi-section', { hasText: 'Informasi Tambahan' }).first());
      await r.pause(800);
    },
  },

  // ---- Asuransi & Sewa, pengingat WhatsApp ----
  {
    id: 'asuransi',
    title: 'Mencatat polis asuransi bangunan',
    async run(page, r) {
      await r.step('Buka menu Asuransi Bangunan, lalu klik Buat');
      await openMenu(page, r, 'Asuransi Bangunan', 'insurances');
      await r.shot('daftar-asuransi');
      await r.click(page.locator('.fi-header').getByRole('link', { name: 'Buat Asuransi' }).first());
      await waitPage(page, /create$/);
      await r.step('Isi nomor polis, tertanggung, kategori, cakupan, badan usaha, nilai dan premi');
      await r.fill('Nomor Polis', 'POL-2025-00871');
      await r.fill('Nama Tertanggung', 'CV BERSAMA CS - GUDANG PUSAT');
      await r.select('Kategori', 'ASURANSI');
      await r.select('Cakupan', 'PAR');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.select('Provider Asuransi Stok', 'ACA');
      await r.fill('Nilai Stok', '750000000');
      await r.fill('Premi Stok', '3250000');
      await r.shot('polis-dan-nilai');
      const period = page.locator('.fi-section', { hasText: 'Periode dan Status' }).first();
      await period.scrollIntoViewIfNeeded();
      await r.step('Isi periode polis dan nomor WhatsApp penerima pengingat');
      await r.date('Tanggal Mulai', shiftDays(-340));
      await r.date('Tanggal Berakhir', shiftDays(25));
      await r.fill('Nomor WA Pengingat', '081234567890');
      await r.shot('periode-dan-pengingat', period);
      await r.step('Klik Buat untuk menyimpan polis');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('asuransi-tersimpan');
      await r.pause(800);
    },
  },
  {
    id: 'asuransi-kendaraan',
    title: 'Mencatat polis asuransi kendaraan',
    async run(page, r) {
      await r.step('Buka menu Asuransi Kendaraan, lalu klik Buat');
      await openMenu(page, r, 'Asuransi Kendaraan', 'vehicle-insurances');
      await r.shot('daftar-asuransi-kendaraan');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat/ }).first());
      await waitPage(page, /create$/);
      await r.step('Pilih kendaraan (bisa dicari dengan plat nomor)');
      await r.select('Kendaraan', 'Honda Vario');
      await r.step('Isi nomor polis, tertanggung, badan usaha, dan jenis pertanggungan');
      await r.fill('Nomor Polis', 'POL-KND-2026-014');
      await r.fill('Nama Tertanggung', 'CV BERSAMA CS');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.fill('Perluasan / Jenis Pertanggungan', 'ALL RISK');
      await r.fill('Nilai Pertanggungan', '18000000');
      await r.fill('Premi', '650000');
      await r.shot('polis-kendaraan');
      await r.step('Isi periode polis; pengingat WA memakai pengaturan asuransi');
      await r.date('Tanggal Mulai', shiftDays(-350));
      await r.date('Tanggal Berakhir', shiftDays(15));
      await r.shot('periode-polis');
      await r.step('Klik Buat untuk menyimpan polis');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('polis-tersimpan');
      await r.step('Saat diperpanjang, catat lewat Tambah Pembaharuan di detail polis');
      await r.pause(800);
    },
  },
  {
    id: 'sewa',
    title: 'Mencatat perjanjian sewa',
    before: () => forget('Rent', 'rent_code', 'SW-BKS-2026'),
    async run(page, r) {
      await r.step('Buka menu Perjanjian Sewa, lalu klik Buat Perjanjian Sewa');
      await openMenu(page, r, 'Perjanjian Sewa', 'rents');
      await r.click(page.locator('.fi-header').getByRole('link', { name: 'Buat Perjanjian Sewa' }).first());
      await waitPage(page, /create$/);
      await r.step('Isi kode, objek sewa, para pihak, periode, dan pengingat');
      await r.fill('Kode Sewa', 'SW-BKS-2026');
      await r.select('Badan Usaha', 'CV BERSAMA CS');
      await r.fill('Objek Sewa', 'Ruko 2 lantai cabang Bekasi');
      await r.fill('Alamat', 'Jl. Ahmad Yani No. 12, Bekasi');
      await r.fill('Pihak Pertama', 'Bapak Hendra (pemilik)');
      await r.fill('Pihak Kedua', 'CV BERSAMA CS');
      await r.date('Tanggal Mulai', shiftDays(-320));
      await r.date('Tanggal Berakhir', shiftDays(45));
      await r.fill('Pengingat (bulan sebelum)', '2');
      await r.shot('data-kontrak');
      await r.step('Isi biaya sewa dan status dokumen perjanjian');
      await r.fill('Sewa per Tahun', '120000000');
      await r.select('Dokumen Perjanjian', 'ADA (SCAN)');
      await r.shot('pembayaran-dan-dokumen', page.locator('.fi-section', { hasText: 'Dokumen' }).last());
      await r.step('Klik Buat untuk menyimpan kontrak');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, (u) => !u.pathname.endsWith('/create'));
      await r.pause(1500);
      await r.shot('sewa-tersimpan');
      // Kontrak yang hampir habis muncul di dasbor.
      await r.step('Di Dasbor, bagian Asuransi & Sewa menghitung kontrak yang masuk masa pengingat');
      await page.goto(`${BASE}/admin`);
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      // Widget dasbor dimuat malas (lazy) saat terlihat: gulir pelan sampai tabel jatuh tempo muncul.
      const expiring = page.getByText('Sewa Masa Pengingat').first();
      for (let i = 0; i < 15 && !(await expiring.isVisible()); i++) {
        await page.mouse.wheel(0, 500);
        await r.pause(700);
      }
      await expiring.evaluate((e) => e.scrollIntoView({ block: 'center', behavior: 'smooth' }));
      await r.pause(1500);
      await r.shot('dasbor-kontrak-berakhir');
      await r.pause(800);
    },
  },
  {
    id: 'wa-pengaturan',
    title: 'Mengatur pengingat WhatsApp',
    async run(page, r) {
      await page.goto(`${BASE}/admin`);
      await r.pause(800);
      const link = page.locator('aside a[href$="/wa-notification-settings"]').first();
      // Grup Pengaturan tertutup secara default: buka dulu.
      await r.step('Buka grup Pengaturan, lalu menu Notifikasi WA');
      if (!(await link.isVisible())) await r.click(page.locator('button.mky-sidebar-group-label', { hasText: 'Pengaturan' }).first());
      await r.click(link);
      await waitPage(page, /wa-notification-settings$/);
      await r.pause(1000);
      await r.step('Atur jam kirim dan nomor penerima global');
      await r.shot('pengaturan-umum');
      await r.step('Nyalakan jenis pengingat dan atur H- pengirimannya');
      await page.mouse.wheel(0, 400);
      await r.pause(1000);
      await r.shot('jenis-pengingat');
      await r.step('Saklar Laporan gangguan baru: WhatsApp ke PIC lokasi dan pelapor saat laporan masuk');
      const reportSwitch = page.locator('.fi-fo-field', { hasText: 'Laporan gangguan baru' }).last();
      await reportSwitch.evaluate((e) => e.scrollIntoView({ block: 'center' }));
      await r.pause(1200);
      await r.shot('laporan-gangguan', reportSwitch);
      await r.pause(800);
    },
  },
  // ---- Import & Laporan Audit (kendaraan): export format -> isi -> import -> laporan -> terapkan ----
  {
    id: 'audit-kendaraan',
    title: 'Audit kendaraan: import Excel, laporan, terapkan koreksi',
    async run(page, r) {
      const workbook = vehicleAuditWorkbook();
      await r.step('Buka menu Import & Laporan Audit, lalu klik Import Audit');
      await openMenu(page, r, 'Import & Laporan Audit', 'asset-reconciliations');
      await r.shot('daftar-audit');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Import Audit/ }).first());
      await waitPage(page, /create$/);
      await r.pause(800);
      await r.step('Unduh format lewat Export Format Audit Kendaraan, isi hasil audit di Excel');
      await r.shot('tombol-export-format', page.locator('.fi-header').getByRole('button', { name: /Export Format Audit Kendaraan/ }).first());
      await r.step('Pilih jenis audit Kendaraan dan badan usaha, unggah file Excel');
      await r.select('Jenis Audit', 'Kendaraan (Monitoring Asset / LHP)');
      await r.select('Badan Usaha Default', 'CV BERSAMA CS');
      await r.upload('File Excel Audit', workbook);
      await r.toggle('Buat aset/lokasi baru dari audit (opt-in)');
      await r.shot('form-import');
      await r.step('Klik Buat; GAIS membandingkan isi Excel dengan data aset');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, /asset-reconciliations\/[0-9]+$/);
      await r.pause(2000);
      await r.shot('laporan-hasil-banding');
      await r.step('Periksa hasil per kendaraan: cocok, beda, atau belum tercatat');
      // Tabel per kendaraan (relation manager) dimuat saat terlihat: gulir sampai barisnya muncul.
      const items = page.locator('.fi-ta').last();
      for (let i = 0; i < 12 && !(await page.locator('.fi-ta-row').first().isVisible()); i++) {
        await page.mouse.wheel(0, 500);
        await r.pause(700);
      }
      await items.evaluate((e) => e.scrollIntoView({ block: 'start', behavior: 'smooth' }));
      await r.pause(1500);
      await r.shot('laporan-per-kendaraan', items);
      await page.locator('.fi-header').first().evaluate((e) => e.scrollIntoView({ block: 'start' }));
      await r.pause(600);
      await r.step('Klik 3. Terapkan Koreksi untuk memperbarui data aset');
      await r.action('3. Terapkan Koreksi');
      await r.shot('konfirmasi-terapkan', r.modal());
      await r.submitModal();
      await r.pause(1000);
      await r.shot('koreksi-diterapkan');
      await r.step('Kendaraan yang belum tercatat kini ada di menu Aset');
      await openMenu(page, r, 'Aset', 'assets');
      await r.shot('aset-baru-dari-audit', page.locator('.fi-ta-row', { hasText: 'GRAN MAX' }).first());
      await r.pause(800);
    },
  },
  {
    id: 'audit-csa',
    title: 'Audit stok (CSA): import Excel, laporan, terapkan koreksi',
    async run(page, r) {
      const workbook = csaAuditWorkbook();
      await r.step('Buka menu Import & Laporan Audit, lalu klik Import Audit');
      await openMenu(page, r, 'Import & Laporan Audit', 'asset-reconciliations');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Import Audit/ }).first());
      await waitPage(page, /create$/);
      await r.pause(800);
      await r.step('Unduh format lewat Export Format CSA, isi jumlah fisik di Excel');
      await r.shot('tombol-export-format', page.locator('.fi-header').getByRole('button', { name: /Export Format CSA/ }).first());
      await r.step('Pilih jenis audit CSA dan badan usaha, unggah file Excel');
      await r.select('Jenis Audit', 'CSA (stok ritel / inventori)');
      await r.select('Badan Usaha Default', 'CV BERSAMA CS');
      await r.upload('File Excel Audit', workbook);
      await r.shot('form-import');
      await r.step('Klik Buat; GAIS membandingkan stok fisik dengan catatan');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, /asset-reconciliations\/[0-9]+$/);
      await r.pause(2000);
      await r.shot('laporan-hasil-banding');
      await r.step('Periksa selisih per barang');
      const items = page.locator('.fi-ta').last();
      for (let i = 0; i < 12 && !(await page.locator('.fi-ta-row').first().isVisible()); i++) {
        await page.mouse.wheel(0, 500);
        await r.pause(700);
      }
      await items.evaluate((e) => e.scrollIntoView({ block: 'start', behavior: 'smooth' }));
      await r.pause(1500);
      await r.shot('laporan-per-barang', items);
      await page.locator('.fi-header').first().evaluate((e) => e.scrollIntoView({ block: 'start' }));
      await r.pause(600);
      await r.step('Klik 3. Terapkan Koreksi untuk menyesuaikan stok');
      await r.action('3. Terapkan Koreksi');
      await r.shot('konfirmasi-terapkan', r.modal());
      await r.submitModal();
      await r.pause(1000);
      await r.shot('koreksi-diterapkan');
      await r.pause(800);
    },
  },

  // ---- Pekerjaan Vendor ----
  {
    id: 'vendor-tugas',
    title: 'Mencatat pekerjaan vendor sampai selesai',
    async run(page, r) {
      await r.step('Buka menu Task di grup Pekerjaan Vendor, lalu klik Buat');
      await openMenu(page, r, 'Task', 'tasks');
      await r.shot('daftar-tugas');
      await r.click(page.locator('.fi-header').getByRole('link', { name: /Buat|Baru|Tambah/ }).first());
      await waitPage(page, /create$/);
      await r.step('Isi nama pekerjaan, biaya, deskripsi, lokasi, dan badan usaha');
      await r.fill('Nama Pekerjaan', 'Servis AC Ruang Meeting');
      await r.fill('Biaya', '750000');
      await r.fill('Deskripsi', 'Cuci dan isi freon 2 unit AC split.');
      await r.fill('Lokasi', 'Kantor Pusat Lt. 2');
      await r.select('Entitas Bisnis', 'CV BERSAMA CS');
      await r.shot('informasi-umum');
      await r.step('Pilih vendor yang mengerjakan');
      await r.select('Vendor', 'CV Sumber Teknik');
      await r.shot('pilih-vendor', r.field('Vendor'));
      await r.step('Klik Buat; PIC otomatis Anda sebagai pembuat');
      await r.click(page.locator('button[type=submit]').getByText('Buat', { exact: true }));
      await waitPage(page, /tasks\/[0-9]+$/);
      await r.pause(1500);
      await r.shot('tugas-tersimpan');

      // Open -> In Progress -> Completed lewat menu aksi di baris tabel.
      await r.step('Vendor mulai bekerja: menu aksi di baris, pilih Process');
      await openMenu(page, r, 'Task', 'tasks');
      await rowAction(page, r, 'Process');
      await r.pause(1500);
      await r.shot('status-in-progress', page.locator('.fi-ta-row').first());
      await r.step('Pekerjaan selesai: pilih Complete dan unggah lampiran hasil');
      await rowAction(page, r, 'Complete');
      await r.modal().waitFor();
      await r.pause(600);
      const photo = await r.sampleImage('ac-selesai.png', '<b>FOTO HASIL (CONTOH)</b><br>AC Ruang Meeting<br>sudah dicuci dan diisi freon');
      await r.upload('Upload Lampiran', photo);
      await r.shot('form-selesai', r.modal());
      await r.submitModal();
      await r.shot('status-completed', page.locator('.fi-ta-row').first());
      await r.step('Unduh atau unggah dokumen lewat menu aksi yang sama');
      await r.click(page.locator('.fi-ta-row').first().locator('.fi-dropdown-trigger').first());
      await r.pause(600);
      await r.shot('aksi-download-upload', page.locator('.fi-dropdown-panel:visible').first());
      await page.keyboard.press('Escape');
      await r.pause(800);
    },
  },
  // ---- Aset: label QR ----
  {
    id: 'aset-label-qr', // butuh mobil dari bagian isi-aset
    title: 'Mencetak label QR dan melihat riwayatnya',
    async run(page, r) {
      await r.step('Buka detail aset dari menu Aset');
      await openMenu(page, r, 'Aset', 'assets');
      await r.type(tableSearch(page), 'Avanza');
      await r.pause(1500);
      await r.click(page.getByText('Toyota Avanza B 1234 CD').first());
      await page.waitForURL(/\/assets\/\d+/);
      await page.waitForLoadState('networkidle');
      await r.pause(1200);
      await r.step('Klik Label QR, lalu Download Label QR (PDF) untuk dicetak dan ditempel');
      await r.click(page.locator('.fi-header').getByRole('button', { name: 'Label QR', exact: true }).first());
      await r.pause(600);
      await r.shot('menu-label-qr');
      const download = page.waitForEvent('download', { timeout: 60000 });
      await r.click(page.locator('.fi-dropdown-panel:visible').getByText('Download Label QR (PDF)', { exact: true }).first());
      await download;
      await r.pause(1200);
      await r.step('Banyak aset sekaligus: centang di daftar Aset, lalu aksi massal Download Label QR');
      await r.pause(1200);
      await r.step('Buka menu History Label QR: siapa yang membuat, kapan, dan berapa aset');
      await openMenu(page, r, 'History Label QR', 'asset-qr-label-histories');
      await r.shot('riwayat-label', page.locator('.fi-ta-row').first());
      await r.step('Klik Lihat untuk melihat daftar asetnya dan mengunduh ulang PDF-nya');
      await r.click(page.locator('.fi-ta-row').first().getByRole('link', { name: 'Lihat' }));
      await page.waitForURL(/asset-qr-label-histories\/\d+/, { waitUntil: 'commit' });
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      await r.shot('detail-riwayat');
      await r.pause(800);
    },
  },

  // ---- Master Aset ----
  master({
    id: 'kategori-aset', title: 'Menambah kategori aset', menu: 'Kategori', slug: 'categories',
    model: 'Category', value: 'PROYEKTOR',
    fillStep: 'Isi nama kategori dan pilih kelompok induknya',
    async fill(r) {
      await r.fill('Nama', 'PROYEKTOR');
      await r.select('Kategori', 'KENDARAAN');
    },
    saveStep: 'Klik Buat; kategori langsung bisa dipilih saat membuat aset',
  }),
  master({
    id: 'merek', title: 'Menambah merek', menu: 'Merek', slug: 'brands',
    model: 'Brand', value: 'EPSON',
    fillStep: 'Isi nama merek',
    fill: (r) => r.fill('Name', 'EPSON'),
    saveStep: 'Klik Buat; merek muncul di pilihan Merek pada form aset',
  }),
  master({
    id: 'vendor', title: 'Menambah vendor', menu: 'Vendor', slug: 'vendors',
    model: 'Vendor', value: 'CV Sejuk Abadi',
    fillStep: 'Isi nama vendor, kontak, lokasi, dan harga terakhir',
    async fill(r) {
      await r.fill('Name', 'CV Sejuk Abadi');
      await r.fill('Contact Person (CP)', 'Hendra 0812-2233-4455');
      await r.fill('Lokasi', 'Cirebon');
      await r.fill('Harga Terakhir (Rp)', '350000');
    },
    saveStep: 'Klik Buat; vendor bisa dipilih di Servis Aset dan Pekerjaan Vendor',
  }),

  // ---- OB / Kebersihan ----
  master({
    id: 'pekerjaan-ob', title: 'Menambah pekerjaan OB', menu: 'Pekerjaan OB', slug: 'ob-rooms',
    model: 'ObRoom', value: 'Ruang Server',
    fillStep: 'Isi nama pekerjaan; kosongkan Lokasi agar berlaku di semua lokasi',
    fill: (r) => r.fill('Nama Pekerjaan', 'Ruang Server'),
    saveStep: 'Klik Buat; masukkan pekerjaan ini ke shift lewat menu Shift OB',
  }),
  master({
    id: 'shift-ob', title: 'Membuat shift OB dan daftar pekerjaannya', menu: 'Shift OB', slug: 'ob-shifts',
    model: 'ObShift', value: 'Shift Sore',
    fillStep: 'Isi nama shift dan jamnya',
    async fill(r) {
      await r.fill('Nama Shift', 'Shift Sore');
      await r.time('Jam Mulai', '13:00');
      await r.time('Jam Selesai', '19:00');
      await r.step('Pilih pekerjaan yang dikerjakan di shift ini');
      await r.select('Daftar Pekerjaan', 'Pantry');
    },
    saveStep: 'Klik Buat; saat atasan menugaskan shift ini, semua pekerjaannya ikut dibuat',
  }),

  // ---- Pengajuan Barang: master dan alat bantu ----
  master({
    id: 'barang', title: 'Menambah barang', menu: 'Barang', slug: 'products',
    model: 'Product', value: 'SPIDOL WHITEBOARD',
    fillStep: 'Isi nama, kode, harga, kategori, dan satuan barang',
    async fill(r) {
      await r.fill('Nama Barang', 'SPIDOL WHITEBOARD');
      await r.fill('Kode Barang', 'ATK-021');
      await r.fill('Harga', '12000');
      await r.select('Kategori', 'ATK');
      await r.select('Satuan', 'PCS');
      await r.fill('Stok', '24');
    },
    saveStep: 'Klik Buat; barang bisa dipilih pemohon saat membuat pengajuan',
  }),
  master({
    id: 'kategori-barang', title: 'Menambah kategori barang', menu: 'Kategori Barang', slug: 'product-categories',
    model: 'ProductCategory', value: 'KEBERSIHAN',
    fillStep: 'Isi nama kategori barang',
    fill: (r) => r.fill('Nama', 'KEBERSIHAN'),
    saveStep: 'Klik Buat; kategori dipakai saat menambah barang',
  }),
  master({
    id: 'satuan-barang', title: 'Menambah satuan barang', menu: 'Tipe Unit Barang', slug: 'unit-types',
    model: 'UnitType', value: 'LUSIN',
    fillStep: 'Isi nama satuan, mis. PCS, RIM, LUSIN',
    fill: (r) => r.fill('Nama', 'LUSIN'),
    saveStep: 'Klik Buat; satuan dipilih saat menambah barang',
  }),
  master({
    id: 'tipe-pengajuan', title: 'Mengatur tipe pengajuan', menu: 'Tipe Pengajuan', slug: 'item-request-types',
    model: 'ItemRequestType', value: 'PERLENGKAPAN KEBERSIHAN',
    fillStep: 'Isi nama tipe dan divisi yang memproses (executor)',
    async fill(r) {
      await r.fill('Nama Tipe', 'PERLENGKAPAN KEBERSIHAN');
      await r.select('Divisi PIC (executor)', 'GENERAL AFFAIR');
      await r.step('Atur syaratnya: lampiran persetujuan, daftar barang, tahap Accounting');
      await r.toggle('Wajib daftar barang');
    },
    saveStep: 'Klik Buat; tipe aktif langsung muncul di form pengajuan',
  }),
  master({
    id: 'periode-pengajuan', title: 'Membuka periode pengajuan bulanan', menu: 'Periode Pengajuan', slug: 'item-request-settings',
    model: 'ItemRequestSetting', column: 'request_detail', value: 'Pengajuan ATK bulanan',
    fillStep: 'Pilih bulan pengajuan, lalu tanggal buka dan tutupnya',
    async fill(r) {
      await r.date('Bulan Pengajuan', nextMonth());
      await r.date('Tanggal Buka', monthDay(25));
      await r.date('Tanggal Tutup', monthDay(28));
      await r.step('Tulis keterangan yang dibaca pemohon');
      await r.fill('Keterangan', 'Pengajuan ATK bulanan');
    },
    saveStep: 'Klik Buat; periode tampil di dasbor dan pengingat dikirim menjelang tutup',
  }),
  {
    id: 'log-pengajuan', // butuh pengajuan dari bagian pengajuan-*
    title: 'Melihat riwayat aktivitas pengajuan',
    async run(page, r) {
      await r.step('Buka menu Log Pengajuan: setiap perubahan pengajuan tercatat');
      await openMenu(page, r, 'Log Pengajuan', 'item-request-logs');
      await r.shot('daftar-log');
      await r.step('Cari aktivitas, mis. Selesai, untuk melihat siapa dan kapan');
      await r.type(tableSearch(page), 'Selesai');
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      await r.shot('hasil-cari-log');
      await r.step('Klik nomor pengajuan untuk membuka pengajuannya');
      await r.pause(1200);
    },
  },
  {
    id: 'scan-qr-pengajuan', // butuh pengajuan dari bagian pengajuan-*
    title: 'Memindai QR pengajuan',
    before() { this.code = tinker(String.raw`echo App\Models\ItemRequestDetail::query()->latest('id')->value('id');`); },
    async run(page, r) {
      await r.step('Buka menu Scan QR Pengajuan');
      await openMenu(page, r, 'Scan QR Pengajuan', 'scan-item-request-qr');
      await r.shot('halaman-scan');
      await r.step('Arahkan kamera ke QR di lembar pengajuan, atau ketik kodenya');
      await r.type(page.getByPlaceholder('Kode QR / nomor'), this.code);
      await r.step('Tekan Enter: barang, jumlah, dan status pengajuan tampil');
      await page.keyboard.press('Enter');
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      await page.mouse.wheel(0, 400);
      await r.pause(1200);
      await r.shot('hasil-scan');
      await r.pause(800);
    },
  },
  {
    id: 'scan-qr-barang',
    title: 'Memindai QR barang',
    before() { this.code = tinker(String.raw`echo App\Models\Product::query()->where('name', 'KERTAS A4 80GR')->value('id');`); },
    async run(page, r) {
      await r.step('Buka menu Scan QR Barang');
      await openMenu(page, r, 'Scan QR Barang', 'scan-product-qr');
      await r.step('Arahkan kamera ke label QR barang, atau ketik kodenya');
      await r.type(page.getByPlaceholder('Kode QR / nomor'), this.code);
      await r.step('Tekan Enter: harga, stok, dan satuan barang tampil');
      await page.keyboard.press('Enter');
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      await page.mouse.wheel(0, 400);
      await r.pause(1200);
      await r.shot('hasil-scan');
      await r.pause(800);
    },
  },

  // ---- Lapor Gangguan ----
  // Id video tetap 'jenis-gangguan' (nama menu sebelumnya), dipakai app/Support/UserGuide.php.
  master({
    id: 'jenis-gangguan', title: 'Menambah lokasi / cakupan gangguan', menu: 'Lokasi / Cakupan', slug: 'problem-report-categories',
    model: 'ProblemReportCategory', value: 'MESS KARYAWAN',
    fillStep: 'Isi nama lokasi/cakupan dan pilih PIC GA-nya',
    fill: async (r) => {
      await r.fill('Nama lokasi / cakupan', 'MESS KARYAWAN');
      await r.select('PIC (GA)', 'Gita General Affair');
    },
    saveStep: 'Klik Buat; pelapor bisa memilihnya dan PIC dikabari tiap ada laporan baru',
  }),

  // ---- Asuransi & Sewa: data master polis ----
  master({
    id: 'provider-asuransi', title: 'Menambah provider asuransi', menu: 'Provider Asuransi', slug: 'insurance-providers',
    model: 'InsuranceProvider', value: 'ASURANSI RAKSA',
    fillStep: 'Isi nama perusahaan asuransi',
    fill: (r) => r.fill('Nama', 'ASURANSI RAKSA'),
    saveStep: 'Klik Buat; provider dipilih di form polis asuransi',
  }),
  master({
    id: 'kategori-asuransi', title: 'Menambah kategori asuransi', menu: 'Kategori Asuransi', slug: 'insurance-categories',
    model: 'InsuranceCategory', value: 'GUDANG',
    fillStep: 'Isi nama kategori polis',
    fill: (r) => r.fill('Nama', 'GUDANG'),
    saveStep: 'Klik Buat; kategori dipilih di form polis asuransi',
  }),
  master({
    id: 'cakupan-asuransi', title: 'Menambah cakupan asuransi', menu: 'Cakupan Asuransi', slug: 'insurance-scopes',
    model: 'InsuranceScope', value: 'FLEXAS',
    fillStep: 'Isi nama cakupan, mis. PAR, EQ, FLEXAS',
    fill: (r) => r.fill('Nama', 'FLEXAS'),
    saveStep: 'Klik Buat; cakupan dipilih di form polis asuransi',
  }),

  // ---- Organisasi ----
  master({
    id: 'divisi', title: 'Menambah divisi dan alur persetujuannya', menu: 'Division', slug: 'divisions',
    user: 'ga', // role super_admin belum punya izin Division; general_affair punya
    model: 'Division', value: 'MARKETING',
    fillStep: 'Isi nama divisi dan areanya',
    async fill(r) {
      await r.fill('Nama Divisi', 'MARKETING');
      await r.select('Area', 'JAKARTA');
      await r.step('Pilih atasan penyetuju pengajuan (urut dari level 1)');
      await r.select('Approver', 'Eko Executor');
    },
    saveStep: 'Klik Buat; pengajuan anggota divisi ini menunggu persetujuan atasan tersebut',
  }),
  master({
    id: 'area', title: 'Menambah area', menu: 'Area', slug: 'areas',
    model: 'Area', value: 'BANDUNG',
    fillStep: 'Isi nama area',
    fill: (r) => r.fill('Nama', 'BANDUNG'),
    saveStep: 'Klik Buat; area dipilih saat membuat divisi',
  }),
  master({
    id: 'jabatan', title: 'Menambah jabatan', menu: 'Jabatan', slug: 'job-titles',
    model: 'JobTitle', column: 'title', value: 'STAF MARKETING',
    fillStep: 'Isi nama jabatan',
    fill: (r) => r.fill('Title', 'STAF MARKETING'),
    saveStep: 'Klik Buat; jabatan tampil di nama pengguna dan berita acara',
  }),
  master({
    id: 'lokasi', title: 'Menambah lokasi', menu: 'Lokasi', slug: 'asset-locations',
    model: 'AssetLocation', value: 'GUDANG CIREBON',
    fillStep: 'Isi nama lokasi dan alamatnya',
    async fill(r) {
      await r.fill('Name', 'GUDANG CIREBON');
      await r.fill('Address', 'Jl. Tuparev No. 109F, Kedawung, Cirebon');
    },
    saveStep: 'Klik Buat; lokasi dipakai di aset, OB, dan audit',
  }),

  // ---- Pengaturan ----
  {
    id: 'peran',
    title: 'Mengatur izin per role',
    async run(page, r) {
      await r.step('Buka grup Pengaturan, lalu menu Peran: tiap role menampilkan jumlah izinnya');
      await openMenu(page, r, 'Peran', 'shield/roles');
      await r.shot('daftar-peran');
      await r.step('Klik Ubah pada role yang ingin diatur');
      await r.click(page.locator('.fi-ta-row', { hasText: 'Requester' }).first().getByRole('link', { name: 'Ubah' }));
      await page.waitForURL(/shield\/roles\/\d+\/edit/, { waitUntil: 'commit' });
      await page.waitForLoadState('networkidle');
      await r.pause(1500);
      await r.step('Centang izin per menu: Lihat, Tambah, Ubah, Hapus, atau Pilih semua');
      await page.mouse.wheel(0, 500);
      await r.pause(1500);
      await r.shot('izin-per-menu');
      // Tidak disimpan: cukup tunjukkan tombolnya supaya izin role contoh tidak berubah.
      await r.step('Klik Simpan perubahan; semua pengguna dengan role ini ikut berubah aksesnya');
      const save = page.getByRole('button', { name: /^Simpan/ }).last();
      await save.scrollIntoViewIfNeeded();
      const b = await save.boundingBox();
      await page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 18 });
      await r.pause(1500);
    },
  },
  {
    id: 'impor-sumo',
    title: 'Mengimpor data dari sumo',
    async run(page, r) {
      await r.step('Buka grup Pengaturan, lalu menu Impor Data Sumo; alurnya tertulis di atas tabel');
      await openMenu(page, r, 'Impor Data Sumo', 'impor-sumo');
      await r.shot('daftar-impor');
      await r.step('Klik Unggah dump, lalu pilih file dump database sumo');
      await r.click(page.locator('.fi-header').getByRole('link', { name: 'Unggah dump' }).first());
      await page.getByText('Unggah dump sumo').first().waitFor({ timeout: 60000 });
      await page.waitForLoadState('networkidle');
      await r.pause(1200);
      await r.shot('form-unggah');
      await r.step('Sistem memuatnya ke staging dan menjalankan uji coba; periksa laporannya');
      await r.pause(1200);
      // Tidak diunggah: kembali ke daftar lewat Batal.
      await r.step('Kalau laporan sudah benar, klik Impor; baris yang sudah ada tidak ditimpa');
      await r.click(page.locator('.fi-form-actions, .fi-ac').getByText('Batal', { exact: true }).first());
      await page.locator('.fi-ta').first().waitFor({ timeout: 60000 });
      await r.pause(1200);
    },
  },
];

// Kotak cari milik tabel (bukan pencarian global di bilah atas).
function tableSearch(page) {
  return page.locator('.fi-ta-search-field input:visible, .fi-ta input[type=search]:visible').first();
}

// Buka menu aksi (ActionGroup) di baris teratas lalu pilih salah satu aksinya.
async function rowAction(page, r, label) {
  const item = page.locator('.fi-dropdown-panel:visible').getByText(label, { exact: true }).first();
  // Setelah aksi sebelumnya, Livewire me-render ulang baris: klik pemicu bisa hilang, jadi ulangi.
  for (let attempt = 0; attempt < 3 && !(await item.isVisible()); attempt++) {
    await page.waitForLoadState('networkidle');
    await r.click(page.locator('.fi-ta-row').first().locator('.fi-dropdown-trigger').first());
    await item.waitFor({ timeout: 3000 }).catch(() => {});
  }
  await r.click(item);
}

// File audit CSA contoh: hasil "Export Format CSA" dengan fisik kertas thermal 8 (GAIS 10) dan satu barang
// yang ditemukan di gudang tapi belum tercatat.
function csaAuditWorkbook() {
  const file = join(mkdtempSync(join(tmpdir(), 'audit-')), 'audit-csa-contoh.xlsx').replace(/\\/g, '/');
  const code = String.raw`$s = app(App\Services\CsaAssetAuditWorkbookExporter::class)->build(); $sh = $s->getSheetByName('ASET');`
    + String.raw` foreach ($sh->getRowIterator() as $row) { $r = $row->getRowIndex(); if ($sh->getCell('C'.$r)->getValue() === 'KERTAS THERMAL 80MM') {`
    + String.raw` $sh->setCellValue('F'.$r, 8); $sh->setCellValue('G'.$r, -2); $sh->setCellValue('H'.$r, '2 rol rusak');`
    + String.raw` $sh->insertNewRowBefore($r + 1); $sh->fromArray(['GDG-PST', 'ATK-002', 'TINTA PRINTER EPSON 003', null, 0, 6, 6, 'Belum tercatat'], null, 'A'.($r + 1)); break; } }`
    + ` (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($s))->save('${file}');`;
  execFileSync(PHP, ['artisan', 'tinker', '--execute', code], {
    cwd: ROOT,
    env: { ...process.env, DB_DATABASE: process.env.CAPTURE_DB || 'db_gais_capture' },
    stdio: 'pipe',
  });
  return file;
}

// File audit kendaraan contoh: hasil "Export Format Audit Kendaraan" ditambah satu mobil yang ditemukan auditor
// tapi belum tercatat di GAIS (seperti yang diisi orang di Excel sebelum diimpor).
function vehicleAuditWorkbook() {
  const file = join(mkdtempSync(join(tmpdir(), 'audit-')), 'audit-kendaraan-contoh.xlsx').replace(/\\/g, '/');
  const code = String.raw`$s = app(App\Services\VehicleAssetAuditWorkbookExporter::class)->build();`
    + String.raw` $sh = $s->getSheetByName('Monitoring Asset'); $r = $sh->getHighestRow() + 1;`
    + String.raw` $sh->fromArray([$r - 2, 'B 1717 KJT', 'CV BERSAMA CS', null, null, null, 'KANTOR PUSAT', 'DAIHATSU', 'GRAN MAX', 'MOBIL', 'PUTIH', '2022', 'MHKV1BA2JNK012345', 'Budi Santoso', 'ADA'], null, 'A'.$r);`
    + ` (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($s))->save('${file}');`;
  execFileSync(PHP, ['artisan', 'tinker', '--execute', code], {
    cwd: ROOT,
    env: { ...process.env, DB_DATABASE: process.env.CAPTURE_DB || 'db_gais_capture' },
    stdio: 'pipe',
  });
  return file;
}

// Bagian data master: buka menu, klik Buat (modal), isi, simpan, lalu cari datanya di tabel.
// `before` menghapus data contoh yang sama supaya bagian bisa direkam ulang.
function master({ id, title, menu, slug, user, model, column = 'name', value, fillStep, fill, saveStep }) {
  return {
    id, title, user,
    before: () => forget(model, column, value),
    async run(page, r) {
      await r.step(`Buka menu ${menu}, lalu klik tombol Buat`);
      await openMenu(page, r, menu, slug);
      await r.shot('daftar');
      await r.click(page.locator('.fi-header').getByRole('button', { name: /^Buat/ }).first());
      await r.modal().waitFor();
      await r.pause(800);
      await r.step(fillStep);
      await fill(r, page);
      await r.shot('form', r.modal());
      await r.step(saveStep);
      // Tombol Buat di kaki modal (form bisa punya tombol lain bernama sama, mis. buat pilihan baru).
      const modal = r.modal();
      await r.click(modal.locator('.fi-modal-footer').getByRole('button', { name: 'Buat', exact: true }).first());
      await modal.waitFor({ state: 'hidden', timeout: 30000 });
      await page.waitForLoadState('networkidle');
      await r.pause(1200);
      const search = tableSearch(page);
      if (await search.count()) {
        await r.type(search, value);
        await page.waitForLoadState('networkidle');
        await r.pause(1200);
      }
      await r.shot('tersimpan', page.locator('.fi-ta-row', { hasText: value }).first());
      await r.pause(800);
    },
  };
}

// Jalankan PHP di DB capture lewat tinker; mengembalikan output-nya.
function tinker(code) {
  return execFileSync(PHP, ['artisan', 'tinker', '--execute', code], {
    cwd: ROOT,
    env: { ...process.env, DB_DATABASE: process.env.CAPTURE_DB || 'db_gais_capture' },
    stdio: 'pipe',
  }).toString().trim();
}

// Jalankan ulang seeder capture (mengembalikan aset stok contoh ke badan usaha dan status awalnya).
function reseed() {
  execFileSync(PHP, ['artisan', 'db:seed', '--class=GuideCaptureSeeder', '--force'], {
    cwd: ROOT,
    env: { ...process.env, DB_DATABASE: process.env.CAPTURE_DB || 'db_gais_capture', SEED_SUPER_ADMIN_PASSWORD: '' },
    stdio: 'pipe',
  });
}

// Hapus data contoh beserta baris anak yang ikut dibuat form (mis. approver divisi, pekerjaan shift).
function forget(model, column, value) {
  const v = value.replace(/'/g, "\\'");
  tinker(`App\\Models\\${model}` + String.raw`::withoutGlobalScopes()->where('${column}', '${v}')->get()->each(function ($m) {`
    + String.raw` foreach (['approvers', 'itemRequestScopes', 'shiftRooms'] as $rel) { if (method_exists($m, $rel)) { $m->{$rel}()->delete(); } }`
    + String.raw` method_exists($m, 'forceDelete') ? $m->forceDelete() : $m->delete(); });`);
}

// Tanggal 1 bulan depan, dan tanggal tertentu di bulan ini (ISO).
function nextMonth() {
  const d = new Date();
  const n = new Date(d.getFullYear(), d.getMonth() + 1, 1);
  return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-01`;
}
function monthDay(day) {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function today() {
  return shiftDays(0);
}

// Tanggal ISO relatif terhadap hari ini (mis. -30 = 30 hari lalu).
function shiftDays(n) {
  const d = new Date();
  d.setDate(d.getDate() + n);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

// Navigasi Filament memakai wire:navigate (tanpa event 'load'): tunggu URL berubah lalu jaringan tenang.
async function waitPage(page, url) {
  await page.waitForURL(url, { timeout: 60000, waitUntil: 'commit' });
  await page.waitForLoadState('networkidle');
}

// Buka menu lewat sidebar.
async function openMenu(page, r, menu, slug) {
  await page.goto(`${BASE}/admin`);
  await r.pause(800);
  const link = page.locator('aside').first().getByRole('link', { name: menu, exact: true }).first();
  // Grup Pengaturan tertutup secara default: buka dulu bila menunya belum terlihat.
  if (!(await link.isVisible())) {
    await r.click(page.locator('button.mky-sidebar-group-label', { hasText: 'Pengaturan' }).first());
    await r.pause(600);
  }
  await r.click(link);
  await waitPage(page, new RegExp(`${slug}$`));
  await r.pause(1000);
}


// Buka menu lewat sidebar lalu buka baris teratas di tabel (data terbaru).
async function openFirst(page, r, slug, menu) {
  await page.goto(`${BASE}/admin`);
  await r.pause(800);
  await r.click(page.locator('aside').first().getByRole('link', { name: menu }).first());
  await page.waitForURL(new RegExp(`${slug}$`), { waitUntil: 'commit' });
  await page.waitForLoadState('networkidle');
  await r.pause(1000);
  await r.click(page.locator('.fi-ta-row').first().getByRole('link', { name: 'Lihat' }));
  await page.waitForURL(new RegExp(`${slug}/[0-9]+$`), { waitUntil: 'commit' });
  await page.waitForLoadState('networkidle');
  await r.pause(1500);
}
