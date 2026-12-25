# SecDevLab (UKK RPL Competency Project)

Platform akademi keamanan web & eksplorasi CVE berbasis **Laravel 12 + MySQL (Laragon)** dengan prinsip **100% Zero-JS** (Blade + Pure CSS, tanpa JavaScript di frontend maupun aset publik).

## Fitur Utama

1. **Zero-JS Cyber Security Academy UI/UX**:
   - Tema **Dark / Light** berbasis CSS murni + session Laravel (`POST /preferences/theme`).
   - Dukungan **Bilingual (`EN` / `ID`)** via session (`POST /preferences/locale`).
   - Mempertahankan 189 halaman materi pembelajaran `/web-security/*` dengan layout baru dan menghapus halaman korporat lama.
   - Simulasi environment target `/lab-env/{labId}` mempertahankan tampilan shop/blog klasik dengan validasi eksploit yang diperketat (tanpa shortcut `solve=1`).
2. **2 Role Akun (`owner` dan `user`)**:
   - Registrasi publik (`/users/register`) otomatis terkunci ke role `user`.
   - Seeder demo (lokal):
     - **Owner**: `owner@secdevlab.local` / `owner12345`
     - **User**: `user@secdevlab.local` / `user12345`
   - Di produksi, akun **User** demo tidak dibuat. Password owner mengikuti `OWNER_PASSWORD` setiap kali nilai variabel itu berubah; password yang diganti lewat panel tidak ditimpa selama nilainya tetap. Lupa password: ganti nilai `OWNER_PASSWORD`, lalu deploy ulang.
3. **Ensiklopedia CVE Langsung dari API Publik**:
   - Katalog `/cve` dan detail `/cve/{CVE-ID}` terhubung ke kategori & lab latihan lewat pemetaan CWE (`App\Services\PublicCveService`).
   - Sumber: NVD API v2 (daftar, cache 6 jam), CIRCL (detail, cache 24 jam, cadangan NVD), dan CISA KEV (CVE yang aktif dieksploitasi, cache 12 jam).
   - Opsional: isi `NVD_API_KEY` di `.env` agar batas NVD naik dari 5 menjadi 50 permintaan per 30 detik.
4. **Standar UKK RPL (Panel Owner `/owner`)**:
   - CRUD Kategori & Lab Interaktif.
   - Kelola User & Reset Progres Belajar.
   - **Leaderboard Dinamis** (`/web-security/hall-of-fame` & `/leaderboard`).
   - **Cetak Sertifikat & Laporan Progres** (`/certificate`) siap cetak via `@media print` (`Ctrl+P`).

## Menjalankan dengan Toolchain Laragon

Pastikan layanan **MySQL** di Laragon aktif dan gunakan PHP & MySQL dari instalasi Laragon:

```powershell
# 1. Buat database MySQL Laragon (portswigger_labs)
C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin\mysql.exe -h 127.0.0.1 -u root -e "CREATE DATABASE IF NOT EXISTS portswigger_labs CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 2. Migrasi & Seed Data Awal (Owner, User Demo, 31 Kategori, 273 Lab)
C:\laragon\bin\php\php-8.3.26-nts-Win32-vs16-x64\php.exe artisan migrate --seed

# 3. Jalankan server lokal
C:\laragon\bin\php\php-8.3.26-nts-Win32-vs16-x64\php.exe artisan serve --port=4173

# 4. Jalankan test suite PHPUnit
C:\laragon\bin\php\php-8.3.26-nts-Win32-vs16-x64\php.exe artisan test
```
