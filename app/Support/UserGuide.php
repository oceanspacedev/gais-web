<?php

namespace App\Support;

/**
 * Isi halaman Panduan, disusun per menu seperti menu samping: tiap menu punya satu atau lebih video (direkam ulang
 * dengan tools/guide-capture), kata kunci untuk pencarian, sampai tiga aturan penting, dan satu tips. Judul, durasi,
 * dan langkah tiap video dibaca dari manifest yang ditulis perekam.
 */
class UserGuide
{
    public const VIDEO_DIR = 'videos/panduan';

    /** Kelompok sama dengan judul grup di menu samping, berurutan seperti di sana. */
    public const GROUPS = [
        'mulai' => 'Mulai',
        'aset' => 'Aset',
        'master-aset' => 'Master Aset',
        'ob' => 'OB / Kebersihan',
        'security' => 'Security',
        'kendaraan' => 'Kendaraan',
        'vendor' => 'Pekerjaan Vendor',
        'pengajuan' => 'Pengajuan Barang',
        'gangguan' => 'Lapor Gangguan',
        'asuransi-sewa' => 'Asuransi & Sewa',
        'organisasi' => 'Organisasi',
        'pengaturan' => 'Pengaturan',
    ];

    /** Menu yang dibuka saat halaman Panduan pertama kali dibuka. */
    public const DEFAULT_MENU = 'masuk';

    /**
     * Menu yang sudah punya video, berurutan seperti menu samping, lengkap dengan durasi dan langkah tiap video.
     *
     * @return list<array{id: string, group: string, label: string, icon: string, keywords: string, rules: list<string>, tip: string, duration: int, videos: list<array{id: string, title: string, duration: int, chapters: list<array{t: float, label: string}>}>}>
     */
    public static function menus(): array
    {
        $manifest = self::manifest();
        $menus = [];

        foreach (self::catalog() as $menu) {
            $videos = [];
            foreach ($menu['videos'] as $id) {
                if (! isset($manifest[$id]) || ! is_file(public_path(self::VIDEO_DIR.'/'.$id.'.mp4'))) {
                    continue;
                }
                $videos[] = [
                    'id' => $id,
                    'title' => (string) $manifest[$id]['title'],
                    'duration' => (int) $manifest[$id]['duration'],
                    'chapters' => $manifest[$id]['chapters'] ?? [],
                ];
            }
            if ($videos !== []) {
                $menus[] = [...$menu, 'videos' => $videos, 'duration' => array_sum(array_column($videos, 'duration'))];
            }
        }

        return $menus;
    }

    public static function videoUrl(string $id, string $extension): string
    {
        $path = self::VIDEO_DIR.'/'.$id.'.'.$extension;

        return asset($path).'?v='.@filemtime(public_path($path));
    }

    public static function clock(float $seconds): string
    {
        return sprintf('%d:%02d', intdiv((int) $seconds, 60), (int) $seconds % 60);
    }

    /**
     * @return array<string, array{title: string, duration: int, chapters: list<array{t: float, label: string}>}>
     */
    private static function manifest(): array
    {
        return json_decode((string) @file_get_contents(public_path(self::VIDEO_DIR.'/manifest.json')), true) ?: [];
    }

    /**
     * Nama menu dan ikon sama dengan menu samping. Teks sengaja singkat: video sudah menunjukkan langkahnya; aturan dan
     * tips hanya hal penting yang tidak terlihat di video.
     *
     * @return list<array{id: string, group: string, label: string, icon: string, keywords: string, rules: list<string>, tip: string, videos: list<string>}>
     */
    public static function catalog(): array
    {
        return [
            [
                'id' => 'masuk', 'group' => 'mulai', 'label' => 'Masuk & keluar', 'icon' => 'heroicon-o-arrow-right-end-on-rectangle',
                'keywords' => 'login logout keluar kata sandi password otp whatsapp email lupa akun',
                'rules' => [
                    'Akun dibuat admin; tidak ada daftar sendiri.',
                    'Akun yang login-nya dinonaktifkan admin tidak bisa masuk.',
                    'Masuk lewat WhatsApp memakai <b>Nomor WhatsApp login</b> di data pengguna, bukan nomor kontak biasa.',
                ],
                'tip' => 'Lupa kata sandi? Masuk dengan kode OTP lewat <b>WhatsApp</b> atau <b>Email</b>, atau minta admin mengubahnya.',
                'videos' => ['login'],
            ],
            [
                'id' => 'dasbor', 'group' => 'mulai', 'label' => 'Dasbor & menu', 'icon' => 'heroicon-o-home',
                'keywords' => 'beranda ringkasan perlu tindakan sidebar menu samping sampah hapus pulihkan',
                'rules' => [
                    'Menu yang tampil mengikuti role Anda.',
                    'Data dibatasi per badan usaha Anda, kecuali akun dengan akses semua badan usaha.',
                    'Data yang dihapus masuk <b>Sampah</b>: buka filter Sampah di daftar untuk memulihkannya.',
                ],
                'tip' => 'Klik kartu <b>Perlu Tindakan</b> di Dasbor untuk langsung membuka daftar yang menunggu Anda.',
                'videos' => ['dasbor'],
            ],
            [
                'id' => 'aset', 'group' => 'aset', 'label' => 'Aset', 'icon' => 'heroicon-o-archive-box',
                'keywords' => 'inventaris cari plat nomor serial number imei qr label detail atribut dokumen stnk tambah aset',
                'rules' => [
                    'Aset <b>Tersedia</b> selalu tanpa pemegang; pemegang berganti lewat Aset Transfer.',
                    'Model, serial number, dan IMEI diisi di bagian <b>Attributes</b>.',
                    'Atribut dokumen (STNK, KIR) muncul sendiri sesuai kategori aset.',
                ],
                'tip' => 'Cari <b>B1234XYZ</b> tetap menemukan <b>B 1234 XYZ</b>: spasi, strip, titik, dan garis miring diabaikan.',
                'videos' => ['aset-daftar', 'isi-aset'],
            ],
            [
                'id' => 'aset-transfer', 'group' => 'aset', 'label' => 'Aset Transfer', 'icon' => 'heroicon-o-arrows-right-left',
                'keywords' => 'berita acara ba serah terima pengalihan pengembalian bapab bapeb pemegang stok pdf',
                'rules' => [
                    '<b>Serah Terima</b>: dari stok (hanya aset Tersedia). <b>Pengalihan</b>: antar pemegang. <b>Pengembalian</b>: kembali ke stok.',
                    'Pihak GA harus pengguna dengan role <b>general_affair</b>.',
                    'Nomor surat terisi otomatis setelah badan usaha dipilih.',
                ],
                'tip' => 'Klik <b>Download PDF</b> untuk dicetak dan ditandatangani, lalu unggah scan-nya lewat <b>Ubah</b>.',
                'videos' => ['ba-serah-terima', 'ba-pengalihan', 'ba-pengembalian'],
            ],
            [
                'id' => 'penjualan-aset', 'group' => 'aset', 'label' => 'Penjualan Aset', 'icon' => 'heroicon-o-building-office-2',
                'keywords' => 'jual badan usaha lain pindah kepemilikan riwayat impor excel bast',
                'rules' => [
                    'Pembeli harus badan usaha lain, dan Anda perlu akses ke badan usaha penjual dan pembeli.',
                    'Impor Excel: satu baris salah membatalkan seluruh file.',
                    'Menghapus baris penjualan tidak membalik kepemilikan.',
                ],
                'tip' => '<b>Tandai Dijual</b> untuk aset yang keluar dari grup; <b>Jual ke Badan Usaha Lain</b> untuk pindah antar badan usaha.',
                'videos' => ['jual-badan-usaha'],
            ],
            [
                'id' => 'servis-aset', 'group' => 'aset', 'label' => 'Servis Aset', 'icon' => 'heroicon-o-wrench-screwdriver',
                'keywords' => 'perbaikan teknisi vendor biaya suku cadang nota selesaikan',
                'rules' => [
                    'Pelaksana bisa teknisi internal atau vendor.',
                    'Riwayat servis tampil di detail aset.',
                ],
                'tip' => 'Rincian suku cadang dan foto nota bisa dicatat sekalian saat <b>Selesaikan</b>.',
                'videos' => ['servis'],
            ],
            [
                'id' => 'audit', 'group' => 'aset', 'label' => 'Import & Laporan Audit', 'icon' => 'heroicon-o-arrows-right-left',
                'keywords' => 'audit rekonsiliasi kendaraan csa stok opname excel import koreksi gap inline terblokir',
                'rules' => [
                    'Status baris: <b>Inline</b> (sudah sama), <b>Gap</b> (akan dikoreksi), <b>Terblokir</b> (cek manual).',
                    '<b>Terapkan Koreksi</b> hanya bisa bila tidak ada baris Terblokir.',
                    'Aset tidak pernah dihapus; duplikat dinonaktifkan.',
                ],
                'tip' => 'Data aset baru berubah setelah <b>3. Terapkan Koreksi</b>, jadi laporan aman ditinjau dulu.',
                'videos' => ['audit-kendaraan', 'audit-csa'],
            ],
            [
                'id' => 'label-qr', 'group' => 'aset', 'label' => 'History Label QR', 'icon' => 'heroicon-o-clock',
                'keywords' => 'label qr cetak print stiker pdf download riwayat history regenerate',
                'rules' => [
                    'Setiap <b>Download Label QR (PDF)</b> tercatat di sini, baik satu aset maupun massal.',
                    '<b>Regenerate QR</b> membuat stiker lama tidak berlaku; cetak dan tempel ulang labelnya.',
                ],
                'tip' => 'Centang beberapa aset di daftar Aset, lalu pakai aksi massal untuk mencetak labelnya sekaligus.',
                'videos' => ['aset-label-qr'],
            ],
            [
                'id' => 'kategori-aset', 'group' => 'master-aset', 'label' => 'Kategori', 'icon' => 'heroicon-o-tag',
                'keywords' => 'kategori aset jenis mobil motor laptop master',
                'rules' => [
                    'Nama kategori tidak boleh sama dengan yang sudah ada.',
                    'Kategori menentukan atribut khusus yang muncul di form aset.',
                ],
                'tip' => 'Atur atribut per kategori (mis. STNK untuk MOBIL) di menu <b>Custom Aset Attribute</b>.',
                'videos' => ['kategori-aset'],
            ],
            [
                'id' => 'merek', 'group' => 'master-aset', 'label' => 'Merek', 'icon' => 'heroicon-o-flag',
                'keywords' => 'merek brand pabrikan master aset',
                'rules' => [
                    'Merek dipilih di form aset.',
                ],
                'tip' => 'Merek belum ada? Tambahkan di sini dulu, lalu pilih di form aset.',
                'videos' => ['merek'],
            ],
            [
                'id' => 'vendor', 'group' => 'master-aset', 'label' => 'Vendor', 'icon' => 'heroicon-o-building-storefront',
                'keywords' => 'vendor supplier bengkel kontak harga terakhir rekanan',
                'rules' => [
                    'Vendor dipakai di <b>Servis Aset</b> dan <b>Pekerjaan Vendor</b>.',
                    '<b>Harga Terakhir</b> wajib diisi; isi 0 bila belum ada.',
                ],
                'tip' => 'Di form Task, tekan <b>+</b> di samping pilihan Vendor untuk menambah vendor tanpa pindah menu.',
                'videos' => ['vendor'],
            ],
            [
                'id' => 'custom-atribut', 'group' => 'master-aset', 'label' => 'Custom Aset Attribute', 'icon' => 'heroicon-o-adjustments-horizontal',
                'keywords' => 'atribut dokumen masa berlaku pengingat stnk kir kategori wajib',
                'rules' => [
                    'Atribut otomatis muncul di aset dengan kategori yang dipilih.',
                    '<b>Wajib Diisi</b> membuat dokumen tidak boleh kosong.',
                ],
                'tip' => 'Pengingat dikirim setiap hari selama dokumen belum diperbarui.',
                'videos' => ['setup'],
            ],
            [
                'id' => 'ob-checksheets', 'group' => 'ob', 'label' => 'OB Checksheets', 'icon' => 'heroicon-o-clipboard-document-check',
                'keywords' => 'office boy kebersihan shift tugas foto sebelum sesudah kamera kolam bersama',
                'rules' => [
                    'Pekerjaan dan shift diatur di menu <b>Pekerjaan OB</b> dan <b>Shift OB</b>.',
                    'Kosongkan Petugas OB agar tugas bisa diambil OB mana pun.',
                    'OB hanya melihat tugasnya sendiri dan kolam bersama.',
                ],
                'tip' => 'Di HP, <b>Buka Kamera</b> memotret langsung; tunggu tanda <b>Tersimpan</b> sebelum mengirim.',
                'videos' => ['ob-tugaskan', 'ob-kerja'],
            ],
            [
                'id' => 'pekerjaan-ob', 'group' => 'ob', 'label' => 'Pekerjaan OB', 'icon' => 'heroicon-o-list-bullet',
                'keywords' => 'pekerjaan ruangan area kebersihan ob lokasi aktif',
                'rules' => [
                    'Kosongkan <b>Lokasi</b> bila pekerjaan tidak terikat lokasi tertentu.',
                    'Pekerjaan nonaktif tidak muncul saat menugaskan OB.',
                ],
                'tip' => 'Setelah dibuat, masukkan pekerjaan ke shift lewat menu <b>Shift OB</b>.',
                'videos' => ['pekerjaan-ob'],
            ],
            [
                'id' => 'shift-ob', 'group' => 'ob', 'label' => 'Shift OB', 'icon' => 'heroicon-o-clock',
                'keywords' => 'shift jadwal jam pagi sore ob daftar pekerjaan',
                'rules' => [
                    'Pekerjaan di shift otomatis muncul saat shift dipilih di OB Checksheet.',
                    'Nama shift yang sama boleh ada di beberapa lokasi, masing-masing dengan daftar pekerjaannya.',
                ],
                'tip' => 'Seret baris di <b>Daftar Pekerjaan</b> untuk mengubah urutannya.',
                'videos' => ['shift-ob'],
            ],
            [
                'id' => 'security-checksheet', 'group' => 'security', 'label' => 'Security Checksheet', 'icon' => 'heroicon-o-shield-check',
                'keywords' => 'satpam laporan jaga checklist temuan foto video tidak sesuai export',
                'rules' => [
                    'Semua pertanyaan wajib dijawab; lampiran maksimal 10 file, 50 MB per file.',
                    'Petugas hanya melihat laporannya sendiri.',
                    '<b>Export Dipilih</b>: satu kolom per pertanyaan.',
                ],
                'tip' => 'Filter <b>Ada jawaban tidak sesuai</b> untuk menemukan laporan yang perlu ditindaklanjuti.',
                'videos' => ['security-laporan'],
            ],
            [
                'id' => 'pertanyaan-checksheet', 'group' => 'security', 'label' => 'Pertanyaan Checksheet', 'icon' => 'heroicon-o-queue-list',
                'keywords' => 'pertanyaan kunci jawaban benar google form pratinjau kelompok urutan',
                'rules' => [
                    'Seret baris untuk mengubah urutan; matikan <b>Aktif</b> untuk menyembunyikan pertanyaan.',
                    'Mengubah pertanyaan tidak mengubah laporan yang sudah terkirim.',
                ],
                'tip' => 'Tanpa centang <b>Benar</b>, pertanyaan tidak dinilai.',
                'videos' => ['security-pertanyaan'],
            ],
            [
                'id' => 'vehicle-checksheet', 'group' => 'kendaraan', 'label' => 'Vehicle Checksheet', 'icon' => 'heroicon-o-truck',
                'keywords' => 'kendaraan mobil motor berangkat kembali kilometer km plat nomor tujuan',
                'rules' => [
                    'Saat kendaraan kembali, ubah checksheet yang sama; jangan buat baru.',
                    'Durasi dan jarak tempuh dihitung otomatis.',
                ],
                'tip' => 'Plat belum muncul di pilihan? Isi atribut <b>Plat Nomor</b> di aset kendaraannya.',
                'videos' => ['kendaraan'],
            ],
            [
                'id' => 'task', 'group' => 'vendor', 'label' => 'Task', 'icon' => 'heroicon-o-clipboard-document-check',
                'keywords' => 'pekerjaan vendor tugas process complete berita acara upload download',
                'rules' => [
                    'Task hanya bisa diubah selama masih <b>open</b>.',
                    '<b>Complete</b>: 1 sampai 5 foto hasil, maksimal 2 MB per foto.',
                    '<b>Download</b> mencetak berita acara; unggah scan bertanda tangan lewat <b>Upload</b>.',
                ],
                'tip' => 'Vendor belum ada? Tekan <b>+</b> di samping pilihan Vendor untuk membuatnya langsung.',
                'videos' => ['vendor-tugas'],
            ],
            [
                'id' => 'pengajuan-barang', 'group' => 'pengajuan', 'label' => 'Pengajuan Barang', 'icon' => 'heroicon-o-shopping-cart',
                'keywords' => 'pengajuan barang req pemohon accounting po manager executor ga konfirmasi kuota atk asset nonaset divisi toko template docx pdf persetujuan atasan retail',
                'rules' => [
                    'Karyawan tanpa divisi memilih divisinya sekali saat pertama membuka menu ini.',
                    'Maksimal 2 pengajuan terbuka per tipe untuk satu divisi.',
                    'Urutan: Accounting (tipe ber-PO), Manager (bila wajib, mis. toko Retail oleh Indah), Executor, lalu konfirmasi oleh pemohon atau rekan satu divisinya.',
                    'Staf GA mengisi Status PO sekalian di form <b>Proses</b>, tanpa menunggu Accounting.',
                ],
                'tip' => 'Tipe ASSET/NONASSET: unduh template persetujuan atasan (DOCX) di form, lalu unggah hasil tanda tangannya sebagai PDF.',
                'videos' => ['pengajuan-pilih-divisi', 'pengajuan-buat', 'pengajuan-proses', 'pengajuan-konfirmasi', 'pengajuan-aset', 'pengajuan-proses-ga', 'pengajuan-accounting'],
            ],
            [
                'id' => 'scan-qr-pengajuan', 'group' => 'pengajuan', 'label' => 'Scan QR Pengajuan', 'icon' => 'heroicon-o-qr-code',
                'keywords' => 'scan pindai qr kamera pengajuan barang serah terima gudang',
                'rules' => [
                    'Hanya pengajuan yang boleh Anda lihat yang tampil.',
                    'Tanpa kamera, ketik kode di bawah QR lalu tekan Enter.',
                ],
                'tip' => 'Di HP, klik <b>Request Camera Permissions</b> sekali agar kamera bisa dipakai.',
                'videos' => ['scan-qr-pengajuan'],
            ],
            [
                'id' => 'barang', 'group' => 'pengajuan', 'label' => 'Barang', 'icon' => 'heroicon-o-cube',
                'keywords' => 'barang produk atk katalog harga stok satuan kode impor excel',
                'rules' => [
                    'Nama barang tidak boleh kembar.',
                    'Kategori dan satuan wajib dipilih.',
                    'Banyak barang sekaligus bisa lewat <b>Impor Excel</b>.',
                ],
                'tip' => 'Klik <b>QR</b> di baris barang untuk mencetak label QR-nya.',
                'videos' => ['barang'],
            ],
            [
                'id' => 'kategori-barang', 'group' => 'pengajuan', 'label' => 'Kategori Barang', 'icon' => 'heroicon-o-tag',
                'keywords' => 'kategori barang atk inventaris master',
                'rules' => [
                    'Nama kategori tidak boleh sama dengan yang sudah ada.',
                ],
                'tip' => 'Kolom <b>Barang</b> menunjukkan jumlah barang di tiap kategori.',
                'videos' => ['kategori-barang'],
            ],
            [
                'id' => 'satuan-barang', 'group' => 'pengajuan', 'label' => 'Tipe Unit Barang', 'icon' => 'heroicon-o-scale',
                'keywords' => 'satuan unit pcs rim dus pack lusin',
                'rules' => [
                    'Satuan dipilih saat menambah barang.',
                ],
                'tip' => 'Pakai nama satuan yang sama dengan di nota agar mudah dicocokkan.',
                'videos' => ['satuan-barang'],
            ],
            [
                'id' => 'tipe-pengajuan', 'group' => 'pengajuan', 'label' => 'Tipe Pengajuan', 'icon' => 'heroicon-o-rectangle-stack',
                'keywords' => 'tipe jenis pengajuan divisi pic executor lampiran accounting po aktif',
                'rules' => [
                    '<b>Divisi PIC</b> adalah divisi executor yang memproses pengajuan tipe ini.',
                    '<b>Wajib daftar barang</b>: pemohon memilih barang dan jumlahnya.',
                    '<b>Lewat tahap Accounting</b>: status PO diisi Accounting, atau staf GA sekalian saat memproses.',
                ],
                'tip' => 'Matikan <b>Aktif</b> untuk menyembunyikan tipe dari form pengajuan tanpa menghapusnya.',
                'videos' => ['tipe-pengajuan'],
            ],
            [
                'id' => 'periode-pengajuan', 'group' => 'pengajuan', 'label' => 'Periode Pengajuan', 'icon' => 'heroicon-o-calendar-days',
                'keywords' => 'periode bulan buka tutup jadwal atk bulanan',
                'rules' => [
                    'Tanggal berapa pun di <b>Bulan Pengajuan</b> disimpan sebagai tanggal 1 bulan itu.',
                    'Tanggal tutup tidak boleh sebelum tanggal buka.',
                ],
                'tip' => 'Tulis keterangan yang jelas: pemohon membacanya sebagai pengumuman periode.',
                'videos' => ['periode-pengajuan'],
            ],
            [
                'id' => 'log-pengajuan', 'group' => 'pengajuan', 'label' => 'Log Pengajuan', 'icon' => 'heroicon-o-clock',
                'keywords' => 'log riwayat aktivitas jejak audit trail pengajuan',
                'rules' => [
                    'Log hanya dibaca; terisi otomatis setiap ada perubahan pengajuan.',
                ],
                'tip' => 'Cari nomor <b>REQ…</b> untuk melihat urutan lengkap satu pengajuan.',
                'videos' => ['log-pengajuan'],
            ],
            [
                'id' => 'scan-qr-barang', 'group' => 'pengajuan', 'label' => 'Scan QR Barang', 'icon' => 'heroicon-o-qr-code',
                'keywords' => 'scan pindai qr barang kamera harga stok label',
                'rules' => [
                    'Tanpa kamera, ketik kode di bawah QR lalu tekan Enter.',
                ],
                'tip' => 'Dari hasil pindai, klik <b>Cetak QR</b> untuk mencetak ulang label barang.',
                'videos' => ['scan-qr-barang'],
            ],
            [
                'id' => 'laporan-gangguan', 'group' => 'gangguan', 'label' => 'Laporan Gangguan', 'icon' => 'heroicon-o-chat-bubble-left-ellipsis',
                'keywords' => 'lapor gangguan kerusakan ac listrik pr ga proses foto konfirmasi ulasan lokasi cakupan pic notifikasi whatsapp',
                'rules' => [
                    'Karyawan tanpa divisi memilih divisinya dulu (sekali saja) sebelum bisa melapor.',
                    'Lokasi/cakupan, keterangan, dan foto gangguan wajib diisi. Tulis keterangan selengkap contohnya supaya GA tidak perlu bertanya ulang.',
                    'Laporan baru dikabarkan ke <b>PIC GA</b> lokasi/cakupan itu dan ke pelapor, lewat lonceng aplikasi dan WhatsApp.',
                    'Satu pelapor hanya boleh punya satu laporan yang belum dikonfirmasi.',
                    'Status <b>Dibatalkan</b> langsung menutup laporan.',
                ],
                'tip' => 'Pelapor tidak mengonfirmasi? Laporan dikonfirmasi otomatis 24 jam setelah ditutup.',
                'videos' => ['gangguan-lapor', 'gangguan-proses', 'gangguan-konfirmasi'],
            ],
            [
                // Id dan nama video tetap memakai nama menu sebelumnya supaya video dan tautan lama tetap cocok.
                'id' => 'jenis-gangguan', 'group' => 'gangguan', 'label' => 'Lokasi / Cakupan', 'icon' => 'heroicon-o-map-pin',
                'keywords' => 'lokasi cakupan gangguan pic ga toko kantor gudang jenis kategori',
                'rules' => [
                    'Nama lokasi/cakupan tidak boleh sama dengan yang sudah ada.',
                    '<b>PIC (GA)</b> dikabari setiap ada laporan baru di lokasi itu, sebatas badan usaha yang bisa ia akses. Tanpa PIC, laporan dialihkan ke PIC lokasi lain.',
                ],
                'tip' => 'Matikan <b>Aktif</b> untuk lokasi yang tidak dipakai lagi: tidak muncul di form laporan, tetapi laporan lamanya tetap menampilkan namanya.',
                'videos' => ['jenis-gangguan'],
            ],
            [
                'id' => 'asuransi-bangunan', 'group' => 'asuransi-sewa', 'label' => 'Asuransi Bangunan', 'icon' => 'heroicon-o-building-office-2',
                'keywords' => 'asuransi polis gudang stok bangunan premi jatuh tempo pembaharuan pengingat',
                'rules' => [
                    'Perpanjangan dicatat lewat <b>Tambah Pembaharuan</b> di detail polis.',
                    'Data lama bisa diimpor sekaligus lewat <b>Impor Excel</b>.',
                ],
                'tip' => 'Nomor WA Pengingat kosong? Pengingat dikirim ke nomor global di <b>Notifikasi WA</b>.',
                'videos' => ['asuransi'],
            ],
            [
                'id' => 'asuransi-kendaraan', 'group' => 'asuransi-sewa', 'label' => 'Asuransi Kendaraan', 'icon' => 'heroicon-o-truck',
                'keywords' => 'asuransi kendaraan mobil motor polis all risk tlo premi plat pembaharuan',
                'rules' => [
                    'Kendaraan dicari dengan plat nomor.',
                    'Perpanjangan dicatat lewat <b>Tambah Pembaharuan</b>, sama seperti asuransi bangunan.',
                ],
                'tip' => 'Asuransi kendaraan tidak lagi dicatat di atribut aset; semuanya ada di menu ini.',
                'videos' => ['asuransi-kendaraan'],
            ],
            [
                'id' => 'perjanjian-sewa', 'group' => 'asuransi-sewa', 'label' => 'Perjanjian Sewa', 'icon' => 'heroicon-o-home',
                'keywords' => 'sewa kontrak ruko gedung perpanjangan jatuh tempo dokumen',
                'rules' => [
                    'Perpanjangan dicatat lewat <b>Tambah Perpanjangan</b> di detail sewa.',
                ],
                'tip' => 'Kontrak yang mendekati jatuh tempo tampil di Dasbor.',
                'videos' => ['sewa'],
            ],
            [
                'id' => 'provider-asuransi', 'group' => 'asuransi-sewa', 'label' => 'Provider Asuransi', 'icon' => 'heroicon-o-building-office-2',
                'keywords' => 'provider perusahaan asuransi penanggung master',
                'rules' => [
                    'Nama provider tidak boleh sama dengan yang sudah ada.',
                ],
                'tip' => 'Kolom <b>Polis</b> menunjukkan jumlah polis per provider.',
                'videos' => ['provider-asuransi'],
            ],
            [
                'id' => 'kategori-asuransi', 'group' => 'asuransi-sewa', 'label' => 'Kategori Asuransi', 'icon' => 'heroicon-o-tag',
                'keywords' => 'kategori asuransi polis agunan gudang master',
                'rules' => [
                    'Nama kategori tidak boleh sama dengan yang sudah ada.',
                ],
                'tip' => 'Kolom <b>Polis</b> menunjukkan jumlah polis per kategori.',
                'videos' => ['kategori-asuransi'],
            ],
            [
                'id' => 'cakupan-asuransi', 'group' => 'asuransi-sewa', 'label' => 'Cakupan Asuransi', 'icon' => 'heroicon-o-shield-check',
                'keywords' => 'cakupan coverage par eq flexas polis',
                'rules' => [
                    'Nama cakupan tidak boleh sama dengan yang sudah ada.',
                ],
                'tip' => 'Kolom <b>Polis</b> menunjukkan jumlah polis per cakupan.',
                'videos' => ['cakupan-asuransi'],
            ],
            [
                'id' => 'pengguna', 'group' => 'organisasi', 'label' => 'Pengguna', 'icon' => 'heroicon-o-users',
                'keywords' => 'user karyawan tambah role akses talenta impor json divisi atasan nomor whatsapp nonaktifkan login akun toko',
                'rules' => [
                    'Karyawan yang punya <b>Divisi</b> otomatis bisa membuat pengajuan barang; role hanya untuk tugas khusus (GA, executor, OB, satpam).',
                    'Data karyawan masuk lewat <b>Impor JSON (Talenta)</b>; isian dari Talenta terkunci di form.',
                    'Akun bersama toko yang sudah diganti akun pribadi: nyalakan <b>Nonaktifkan login</b>.',
                ],
                'tip' => 'Isi <b>Nomor WhatsApp login</b> agar pengguna bisa masuk dengan kode OTP WhatsApp.',
                'videos' => ['user-baru'],
            ],
            [
                'id' => 'badan-usaha', 'group' => 'organisasi', 'label' => 'Badan Usaha', 'icon' => 'heroicon-o-building-office-2',
                'keywords' => 'badan usaha pt cv kop surat logo alamat outlet npwp nib',
                'rules' => [
                    'Outlet memakai kop PT/CV pemiliknya.',
                    'Tanpa logo, teks kop otomatis di tengah.',
                ],
                'tip' => 'Nyalakan filter <b>Kop belum lengkap</b> untuk melihat badan usaha yang kopnya belum diisi.',
                'videos' => ['badan-usaha-kop'],
            ],
            [
                'id' => 'divisi', 'group' => 'organisasi', 'label' => 'Division', 'icon' => 'heroicon-o-building-office',
                'keywords' => 'divisi departemen approver atasan persetujuan alur talenta cakupan',
                'rules' => [
                    '<b>Alur Persetujuan</b> menentukan siapa yang menyetujui pengajuan anggota divisi, urut dari level 1.',
                    '<b>Organisasi di Talenta</b> dipakai impor Talenta untuk mengisi divisi karyawan.',
                    '<b>Cakupan Pengajuan Barang</b> menentukan pengajuan yang dilihat dan diproses divisi ini.',
                ],
                'tip' => 'Menu Division tidak muncul? Minta admin memberi izin Division di <b>Peran</b>.',
                'videos' => ['divisi'],
            ],
            [
                'id' => 'area', 'group' => 'organisasi', 'label' => 'Area', 'icon' => 'heroicon-o-map',
                'keywords' => 'area wilayah kelompok divisi',
                'rules' => [
                    'Area mengelompokkan divisi dan dipakai cakupan pengajuan barang.',
                ],
                'tip' => 'Kolom <b>Divisi</b> menunjukkan jumlah divisi di tiap area.',
                'videos' => ['area'],
            ],
            [
                'id' => 'jabatan', 'group' => 'organisasi', 'label' => 'Jabatan', 'icon' => 'heroicon-o-briefcase',
                'keywords' => 'jabatan posisi title karyawan',
                'rules' => [
                    'Jabatan tampil di samping nama pengguna dan di berita acara.',
                ],
                'tip' => 'Impor Talenta mengisi jabatan karyawan secara otomatis.',
                'videos' => ['jabatan'],
            ],
            [
                'id' => 'lokasi', 'group' => 'organisasi', 'label' => 'Lokasi', 'icon' => 'heroicon-o-map-pin',
                'keywords' => 'lokasi gudang kantor toko alamat kode gudang csa',
                'rules' => [
                    '<b>Kode Gudang CSA</b> memetakan kolom Gudang di file audit ke lokasi ini.',
                    'Lokasi dipakai di aset, OB, dan audit.',
                ],
                'tip' => 'Lokasi yang dipakai OB bisa dipilih di menu Pekerjaan OB dan Shift OB.',
                'videos' => ['lokasi'],
            ],
            [
                'id' => 'peran', 'group' => 'pengaturan', 'label' => 'Peran', 'icon' => 'heroicon-o-shield-check',
                'keywords' => 'peran role izin permission akses menu shield',
                'rules' => [
                    'Perubahan izin berlaku untuk semua pengguna dengan role itu.',
                    'Menu tanpa izin lihat tidak muncul di menu samping.',
                ],
                'tip' => 'Uji perubahan izin dengan akun yang memakai role tersebut sebelum memberi tahu pengguna.',
                'videos' => ['peran'],
            ],
            [
                'id' => 'notifikasi-wa', 'group' => 'pengaturan', 'label' => 'Notifikasi WA', 'icon' => 'heroicon-o-chat-bubble-left-right',
                'keywords' => 'whatsapp wa pengingat reminder jam kirim nomor global cutoff h- laporan gangguan pic',
                'rules' => [
                    'Pengingat dikirim sekali sehari setelah jam kirim.',
                    '<b>Ganti Nomor</b> mengganti satu nomor di semua kontrak sekaligus.',
                    'Saklar <b>Laporan gangguan baru</b> mengatur WhatsApp ke PIC dan pelapor; notifikasi lonceng tetap dikirim.',
                ],
                'tip' => 'Klik <b>Kirim Uji Coba</b> untuk mengetes koneksi WhatsApp.',
                'videos' => ['wa-pengaturan'],
            ],
            [
                'id' => 'impor-sumo', 'group' => 'pengaturan', 'label' => 'Impor Data Sumo', 'icon' => 'heroicon-o-circle-stack',
                'keywords' => 'impor import sumo dump database migrasi staging uji coba',
                'rules' => [
                    'Alur: unggah dump, dimuat ke staging dan diuji coba, periksa laporan, lalu impor sungguhan.',
                    'Impor bisa diulang; baris yang sudah ada tidak ditimpa.',
                ],
                'tip' => 'Uji coba tidak menyimpan apa pun: periksa pemetaan dan peringatannya dulu sebelum impor sungguhan.',
                'videos' => ['impor-sumo'],
            ],
        ];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function faq(): array
    {
        return [
            ['Tidak bisa masuk', 'Cek username dan kata sandi, atau masuk dengan kode OTP lewat WhatsApp atau email. Bila tetap gagal, mungkin login akun Anda dinonaktifkan; hubungi admin.'],
            ['Menu tidak muncul', 'Role Anda belum punya izinnya. Minta admin mengatur di Pengaturan, Peran.'],
            ['Data badan usaha lain tidak terlihat', 'Data dibatasi per badan usaha. Admin bisa memberi akses semua badan usaha di data pengguna.'],
            ['Data yang dihapus hilang', 'Data yang dihapus masuk Sampah. Buka filter Sampah di daftar, lalu Pulihkan.'],
            ['Tipe pengajuan tidak muncul', 'Kuota 2 pengajuan terbuka untuk tipe itu di divisi Anda sudah penuh, atau tipenya nonaktif. Selesaikan atau konfirmasi pengajuan lama dulu.'],
            ['Pengingat WhatsApp tidak terkirim', 'Nomor penerima kosong atau salah. Periksa di Pengaturan, Notifikasi WA, lalu klik Kirim Uji Coba.'],
        ];
    }
}
