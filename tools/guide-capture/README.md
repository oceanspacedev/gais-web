# guide-capture

Merekam **video panduan per menu** dan **screenshot per langkah**, otomatis, dengan Playwright. Hasilnya:

- `public/videos/panduan/{bagian}.mp4` + `{bagian}.jpg` (sampul) + `manifest.json` (judul, durasi, dan langkah berdetik tiap video). Dipakai halaman Panduan (`/admin/panduan`): satu menu per kartu, klik langkah = video lompat ke detik itu. Menu, aturan, tips, dan masalah umum ditulis di `app/Support/UserGuide.php`; menu tampil bila semua videonya ada.
- `public/images/guide/{bagian}-NN-*.png`: screenshot per langkah, dipakai `docs/cara-kerja-custom-attribute-pengingat-dokumen.md`.

## Pakai

```bash
cd tools/guide-capture
npm install
npx playwright install chromium
npm run setup-db     # sekali: buat DB db_gais_capture (struktur dari DB utama + seed minimum)
npm run capture      # semua bagian, diawali reset data contoh
node capture.mjs setup                                   # satu bagian
node capture.mjs --reset pengajuan-buat,pengajuan-proses # beberapa bagian + reset data dulu
```

Skrip menyalakan `php artisan serve` sementara di port 8099 dengan `DB_DATABASE=db_gais_capture`, lalu menjalankan tiap bagian di `sections.mjs`. DB utama tidak disentuh; `lib.mjs` menolak nama DB yang tidak mengandung `capture`.

Akun contoh dari `GuideCaptureSeeder` (semua kata sandi `password`). Bagian memilih akun lewat `user: '...'`, default `admin`:

| Akun | Role | Dipakai di |
|---|---|---|
| `admin` | super_admin | aset, BA, servis, OB (menugaskan), pertanyaan Security Checksheet, kendaraan, pengguna, audit kendaraan dan CSA, asuransi, sewa, Notifikasi WA, Pekerjaan Vendor, semua data master, Peran, Impor Data Sumo |
| `pemohon` | requester | membuat pengajuan (ATK dan ASSET/NONASSET) dan laporan gangguan, konfirmasi |
| `karyawan` | (tanpa role, tanpa divisi) | memilih divisi sendiri di Pengajuan Barang; divisinya dikosongkan lagi sebelum direkam |
| `accounting` | accounting | status PO lewat tahap Accounting terpisah |
| `executor` | executor | setujui jumlah, proses pengajuan dan gangguan |
| `ob` | office_boy | foto sebelum dan sesudah |
| `ga`, `budi` | general_affair, requester | pihak BA (serah terima, pengalihan, pengembalian); `ga` juga memproses pengajuan ASSET/NONASSET sambil mengisi status PO, dan merekam Division (super_admin belum punya izin Division) |
| `satpam` | security | mengisi Security Checksheet |

Reset (`resetData`) menghapus pengajuan, laporan, BA, servis, checksheet, dan data buatan bagian `setup`/`isi-aset`/`user-baru`, lalu menjalankan ulang seeder sehingga aset stok kembali Tersedia.

Override lewat env: `CAPTURE_DB`, `PHP_BIN` (PHP 8.4), `MYSQL_BIN` (folder `mysql.exe`/`mysqldump.exe`).

## Menambah bagian baru

Tambah objek di `sections.mjs`:

```js
{
  id: 'nama-bagian',            // jadi nama-bagian.mp4, nama-bagian.jpg, dan nama-bagian-01-*.png
  title: 'Judul video',         // tampil di atas video pada halaman Panduan
  async run(page, r) {
    await page.goto(`${BASE}/admin/...`);
    await r.step('Isi nama');                // teks "Langkah N" di bawah layar + penanda bab (klik = lompat ke sini)
    await r.fill('Nama', 'contoh');          // ketik per huruf, kursor merah bergerak
    await r.select('Kategori', 'MOBIL');     // select Filament (native maupun searchable)
    await r.date('Tanggal Pembelian', '2026-10-13');
    await r.click(page.locator('button[type=submit]:visible').first());
    await r.shot('hasil', page.locator('.fi-section').first()); // elemen kedua = diberi bingkai merah
    // Lainnya: r.action('Label tombol header') membuka modal, r.radio('Selesai'), r.submitModal(),
    // r.upload('Label', file), r.camera('Label', file) untuk komponen kamera, r.sampleImage(nama, html),
    // r.toggle('Label') untuk tombol geser, r.time('Label', '13:00') untuk jam.
  },
}
```

Data master yang dibuat lewat modal (Kategori, Merek, Lokasi, dan sejenisnya) cukup memakai `master({ id, title, menu, slug, model, value, fillStep, fill, saveStep })`: buka menu, Buat, isi, simpan, lalu cari datanya di tabel. Bagian boleh punya `before()` yang dijalankan sebelum perekaman (tidak terekam), mis. `master` menghapus data contoh yang sama lewat `forget(model, kolom, nilai)` sehingga bisa direkam ulang tanpa reset.

Lalu tampilkan di panduan: tambahkan id bagian ke `videos` milik menunya di `app/Support/UserGuide.php` (atau buat menu baru di sana, dengan nama dan ikon yang sama seperti di menu samping). Pasang `r.step(...)` sebelum tiap aksi, kalimat perintah singkat; teks langkah tidak ikut terfoto di screenshot.

## Catatan

- Bagian yang saling bergantung harus dijalankan berurutan dalam satu perintah: `setup` → `isi-aset` → `aset-daftar`, dan `pengajuan-buat` → `-proses` → `-konfirmasi` → `-aset` → `-proses-ga` → `-accounting` (begitu juga `gangguan-*`, `ob-*`, dan `ba-serah-terima` → `ba-pengalihan` → `ba-pengembalian`). Kuota pengajuan (2 terbuka per tipe) dan batas satu laporan gangguan terbuka membuat pengulangan tanpa `--reset` bisa gagal.
- Bagian `audit-kendaraan` dan `audit-csa` membuat file Excel contoh lewat `php artisan tinker` (ekspor format audit + baris temuan auditor), jadi tidak ada file .xlsx di repo. Stok contoh CSA (KERTAS THERMAL 80MM, qty 10 di GUDANG PUSAT) dan vendor `CV Sumber Teknik` untuk bagian `vendor-tugas` dibuat oleh seeder.
- Widget dasbor dan tabel relasi dimuat malas (lazy): gulir sampai elemennya terlihat sebelum screenshot.
- Bagian `aset-label-qr`, `log-pengajuan`, dan `scan-qr-pengajuan` butuh data dari `isi-aset` dan `pengajuan-*`, jadi letaknya di akhir daftar. `peran` dan `impor-sumo` hanya menunjukkan form tanpa menyimpan.
- Menu **Pengaturan** (settings hub) tidak direkam: belum ada role yang punya izin `View:SettingsHub`, jadi halamannya 403.
- Bilah atas punya kotak cari global: untuk mencari di tabel pakai `tableSearch(page)`, bukan `input[type=search]` pertama.
- Field `live` (mis. Kategori aset) memuat ulang form: tunggu `networkidle` sebelum mengetik di field berikutnya, atau huruf pertama bisa hilang.
- Video: MP4 H.264 (`-crf 30`), awal yang masih layar putih dipotong. `php artisan serve` tidak melayani Range, jadi halaman Panduan memuat video utuh sekali saat langkah diklik; di Apache/Nginx lompat langsung.
- Navigasi Filament memakai `wire:navigate`, jadi tunggu URL dengan `waitUntil: 'commit'` (helper `waitPage` di `sections.mjs`), bukan event `load`.
- Cache permission Spatie dipakai bersama DB utama; skrip mengosongkannya sebelum dan sesudah capture.
- Jika langkah gagal, screenshot kegagalan disimpan di `fail.png` (di-ignore git).
- Di macOS: `setup-db` belum bisa dipakai (memanggil `mysql.exe`/`mysqldump.exe`), jadi perbarui DB capture dengan `DB_DATABASE=db_gais_capture php artisan migrate --force` lalu `permission:cache-reset`; jalankan capture dengan `PHP_BIN="$(which php)" node capture.mjs ...` karena default `PHP_BIN` adalah path Laragon Windows.
- `migrate:fresh` pada DB kosong gagal karena dua migrasi tabel `settings`, itu sebabnya `setup-db` menyalin struktur dari DB utama.

## Video demo (MP4)

`demo-video.mjs` merekam video demo utuh dari sudut pandang **pemohon/karyawan**: login lewat **WhatsApp OTP** dan **Email**, Pengajuan Barang → Konfirmasi Penerimaan, Lapor Gangguan → Konfirmasi Selesai. Ada kartu judul, teks keterangan, dan **musik latar instrumental orisinal** dari `music.mjs` (dibuat dari nol, bebas hak cipta). Langkah executor dikerjakan di luar kamera. Hasil: `video-out/demo-pemohon.mp4` (di-ignore git).

- Login WA/Email memakai server tiruan lokal (WA di port 8097, SMTP di port 2526) yang menangkap kode OTP, jadi tidak ada pesan yang benar-benar terkirim. Nomor login akun `pemohon` diisi oleh `GuideCaptureSeeder`.
- `DEMO=ga` membuat video sisi **Tim GA** (akun `executor`): Dasbor Perlu Tindakan, Proses pengajuan (Diproses → Selesai), Lapor Gangguan (Jadwal Pengerjaan → Selesai + Foto Hasil), pemantauan setelah pemohon konfirmasi. Hasil: `video-out/demo-ga.mp4`.
- `MUSIC_FILE=lagu.mp3` untuk lagu sendiri (diulang kalau kurang panjang), `MUSIC_VOLUME` (default 0.6).
- `NARRATION=1` mengganti musik dengan narasi suara `say -v Damayanti` (opsional, kaku).

```bash
CAPTURE_PORT=8098 PHP_BIN="$(which php)" node demo-video.mjs
```

`CAPTURE_PORT` dipakai kalau port 8099 sedang dipakai server lain (mis. preview `gais-test`). Foto unggahan butuh `php artisan storage:link`.
