# ExcelImport

Aksi "Impor Excel" untuk halaman Filament. Kodenya disalin dari paket
`eightynine/filament-excel-import` (cabang 4.x, commit `aa5fa7e`, lisensi MIT,
lihat `LICENSE.md`) dan disesuaikan untuk `maatwebsite/excel` 4, karena paket
aslinya hanya mendukung excel 3.1.

Yang dibawa hanya yang dipakai GAIS: `ExcelImportAction`, `DefaultImport`,
`ValidationImport`, `SampleExcelExport`, `ImportStoppedException` dan trait di
`Concerns/`. Teksnya ada di `lang/vendor/excel-import`, didaftarkan di
`AppServiceProvider` dengan namespace `excel-import`.
