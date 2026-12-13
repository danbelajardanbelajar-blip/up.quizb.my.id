# Backup otomatis database QuizB

Sistem ini berjalan di VPS produksi (`43.173.50.61`). Berkasnya ada di `bin/db-backup/`. Isinya skrip bash dan timer systemd, tanpa layanan pihak ketiga.

## Aturan yang dipakai

| Lapisan | Jadwal (WIB) | Isi | Disimpan |
|---|---|---|---|
| Per jam | menit ke-17 tiap jam | database QuizB (`quic1934_upgrade`) | 48 set terakhir |
| Harian | 02.30 | semua database aplikasi (`DATABASES=auto`) | 14 hari |
| Mingguan | hasil harian hari Minggu | hardlink, tanpa salinan baru | 8 minggu |
| Bulanan | hasil harian pertama tiap bulan | hardlink | 12 bulan |
| Binary log | terus-menerus, diarsipkan tiap malam | semua perubahan per transaksi | 15 hari |
| Uji pulih | 05.10 | dump harian terbaru dipulihkan ke database sementara, lalu dihapus | — |

- **Pemulihan ke titik waktu (PITR):** dump harian/per jam mencatat posisi binary log. Dari situ, perubahan bisa diputar ulang sampai detik tertentu. Kejadian seperti kelas yang terhapus 11 Des 2026 bisa dipulihkan persis sampai sebelum penghapusan, tanpa kehilangan data sesudahnya.
- **Tidak pernah setengah jadi:** dump ditulis ke folder `.tmp-*`, lalu diuji (`zstd -t`, baris penutup `-- Dump completed`, SHA-256). Folder baru dipindahkan ke tempatnya setelah lulus.
- **Konsisten tanpa mengunci situs:** `--single-transaction` (snapshot InnoDB). Proses berjalan dengan prioritas CPU/IO rendah (`Nice=10`, `IOSchedulingClass=idle`).
- **Penjaga ruang disk:** backup menolak jalan bila sisa ruang di bawah `MIN_FREE_MB` (5 GB).
- **Peringatan:** bila salah satu unit gagal, atau backup terbaru terlalu tua (harian > 26 jam, per jam > 2 jam), setiap admin mendapat notifikasi di aplikasi QuizB. Kegagalan juga dicatat di syslog.
- **Akses:** folder backup `0700` milik root, di luar web root. Konfigurasi ada di `/etc/quizb-db-backup.conf`.

## Pemasangan / pembaruan

```bash
scp -r bin/db-backup ubuntu@43.173.50.61:quizb-db-backup-src
ssh ubuntu@43.173.50.61 'sudo bash quizb-db-backup-src/install.sh --enable-binlog'
```

`--enable-binlog` memasang `60-quizb-binlog.cnf` dan me-restart MariaDB **satu kali** (beberapa detik; semua situs di VPS ikut terputus sebentar). Installer tidak menimpa `/etc/quizb-db-backup.conf` yang sudah ada.

## Pemeriksaan sehari-hari

Paling mudah lewat **VPS Mini cPanel → tab Backup → "Backup Otomatis Database"**:

- status dan jadwal backup per jam, harian, uji pulih, dan Maktabah;
- progres baca/unggah Maktabah saat berjalan (diperbarui tiap 30 detik);
- tombol **"Cek isi Google Drive"**: set per lapisan di Drive, set lokal yang belum terunggah, snapshot restic Maktabah, ukuran, dan kuota Drive.

Dari terminal (keluaran JSON, baca-saja): `sudo quizb-db-backup drive`, `sudo maktabah-backup progress`, `sudo maktabah-backup drive`.

```bash
sudo quizb-db-backup status                     # hasil terakhir hourly/daily/verify
systemctl list-timers 'quizb-db-backup-*'       # jadwal berikutnya
journalctl -u 'quizb-db-backup@*' --since today # log
sudo quizb-db-restore list quic1934_upgrade     # daftar backup yang tersedia
sudo systemctl start quizb-db-backup@daily      # backup manual sekarang
```

## Memulihkan

Pemulihan **selalu ke database baru**. Database produksi tidak pernah ditimpa otomatis.

```bash
# 1. Pulihkan dump tertentu ke database baru
sudo quizb-db-restore restore /var/backups/quizb-db/daily/2026-12-14/quic1934_upgrade.sql.zst backup_restore_x

# 2. Atau pulihkan sampai detik tertentu (waktu server, WIB); perubahan tepat di detik itu tidak ikut
sudo quizb-db-restore restore /var/backups/quizb-db/daily/2026-12-14/quic1934_upgrade.sql.zst backup_restore_x \
     --until "2026-12-14 09:15:00"
```

Lalu salin baris yang dibutuhkan dari `backup_restore_x` ke produksi dengan `INSERT ... SELECT` di dalam transaksi, setelah membuat backup manual. Setelah selesai, hapus database pemulihan dengan `DROP DATABASE backup_restore_x`.

## Salinan off-site di Google Drive (aturan 3-2-1)

Aktif sejak 13 Des 2026. Setiap selesai backup, set terbaru disalin ke folder `QuizB-DB-Backup` di Google Drive milik admin, lewat remote rclone `quizb-crypt:`.

- **Terenkripsi sebelum keluar dari VPS** (rclone crypt, nama file dan folder juga dienkripsi). Password crypt tersimpan di `/etc/quizb-db-backup/offsite-recovery.txt` (root, 0600). **Salinannya wajib ada di password manager**: tanpa password itu, backup di Drive tidak bisa dibuka.
- **Akses minimal:** OAuth client Desktop sendiri di project Google Cloud "QuizB" (status *In production*, supaya token tidak kedaluwarsa tiap 7 hari), dengan scope `drive.file`, sehingga rclone hanya bisa melihat file yang ia buat sendiri.
- **`rclone copy`, bukan `sync`:** penghapusan atau enkripsi oleh ransomware di VPS tidak ikut menghapus salinan di Drive.
- **Retensi di Drive** (`OFFSITE_KEEP_*_DAYS`): per jam 2 hari, harian dan binlog 30 hari, mingguan 60 hari, bulanan 400 hari. Kapasitas Drive besar (5 TiB), jadi angka ini bisa dinaikkan kapan saja.
- **Pemantauan:** verifikasi harian gagal (dan admin mendapat notifikasi) bila set harian terbaru belum ada di Drive.

### Memulihkan dari Drive bila VPS hilang

1. Di mesin baru: pasang `rclone`, `zstd`, dan MariaDB.
2. `rclone config`: buat remote `gdrive` (type `drive`, scope `drive.file`, client ID/secret dari project QuizB), lalu remote `dr` (type `crypt`, remote `gdrive:QuizB-DB-Backup`, filename/directory encryption standard/true, password dan password2 dari password manager).
3. `rclone lsf dr:daily/`, lalu `rclone copy dr:daily/<tanggal> ./pulih`.
4. `cd pulih && sha256sum -c SHA256SUMS`, lalu `zstd -dc quic1934_upgrade.sql.zst | mariadb quic1934_upgrade`.
5. Untuk pemulihan ke titik waktu, unduh juga `dr:binlog/` lalu putar ulang dengan `mariadb-binlog` mulai dari posisi `CHANGE MASTER TO` di kepala dump.

### Mengganti akun atau token Google

```bash
sudo rclone config reconnect gdrive: --config /etc/quizb-db-backup/rclone.conf   # jawab n, lalu jalankan rclone authorize di PC
```
Untuk mematikan off-site sementara, kosongkan `OFFSITE_REMOTE=` di `/etc/quizb-db-backup.conf`.

## Backup Maktabah (SQLite 63 GB, maktab.my.id)

`maktabah.db` terlalu besar untuk disalin ke disk VPS (sisa ±18 GB), jadi backupnya dikirim langsung ke Google Drive dengan **restic** (`bin/db-backup/maktabah-backup` dan `maktabah-sqlite-helper.py`).

| Hal | Aturan |
|---|---|
| Jadwal | Setiap malam 00.30 WIB, berhenti paling lambat 05.30 (`WINDOW_END`) |
| Kecepatan | Dibatasi `LIMIT_UPLOAD_KIB=1250` (±10 Mbit/s) lewat `rclone --bwlimit`. Uplink VPS terukur ±25 Mbit/s. |
| Bertahap | Jika jendela habis, proses berhenti (status *Bertahap*); malam berikutnya potongan yang sudah terunggah dipakai ulang |
| Deduplikasi | Hanya potongan yang berubah yang diunggah; kompresi zstd; pack 64 MiB |
| Konsisten | Helper (user `ubuntu`) mengunci snapshot baca SQLite setelah WAL tercheckpoint penuh (`PASSIVE`). Selama itu file utama tidak berubah, sementara web tetap baca/tulis lewat WAL. Ukuran dan mtime file dicek sebelum dan sesudah; jika berubah, snapshot dibuang. |
| Pengaman web | `nice`, `ionice idle`, `CPUWeight=20`; berhenti dini bila WAL > `MAX_WAL_MB` (2 GB) atau disk < 5 GB |
| Ikut serta | `tafsir_relasi.db`, `nu-khutbah.db`, `maktabah_tambahan.db` (salinan konsisten via SQLite backup API) |
| Retensi | `restic forget` 7 harian, 4 mingguan, 6 bulanan; `prune --max-unused 10%` tiap Minggu |
| Pemeriksaan | Minggu 06.00: `restic check --read-data-subset 2%` |
| Peringatan | Notifikasi admin QuizB bila gagal, bila snapshot lengkap terakhir > 3 hari, atau unggahan pertama belum selesai setelah 6 hari |
| Repositori | `rclone:gdrive:Maktabah-Backup` (dienkripsi restic). Password: `/etc/maktabah-backup/restic-password`, salinan pemulihan: `/etc/maktabah-backup/recovery.txt` (simpan di password manager) |

Pemeriksaan dan pemulihan:

```bash
sudo maktabah-backup status
systemctl list-timers 'maktabah-backup-*'
journalctl -u maktabah-backup@run --since yesterday
# daftar snapshot / pulihkan ke folder lain (butuh ±70 GB ruang kosong di tujuan)
sudo env RCLONE_CONFIG=/etc/quizb-db-backup/rclone.conf RESTIC_PASSWORD_FILE=/etc/maktabah-backup/restic-password \
     restic -r rclone:gdrive:Maktabah-Backup snapshots
sudo env RCLONE_CONFIG=/etc/quizb-db-backup/rclone.conf RESTIC_PASSWORD_FILE=/etc/maktabah-backup/restic-password \
     restic -r rclone:gdrive:Maktabah-Backup restore latest --target /mnt/tujuan
```

Database hasil restore adalah file SQLite biasa. Periksa dengan `PRAGMA integrity_check` sebelum dipakai. Dari mesin lain cukup memasang `rclone` + `restic`, membuat remote `gdrive` (lihat bagian Google Drive di atas), lalu memakai password restic dari password manager.

Uji sebelum dipasang (13 Des 2026, database uji WAL 300 MB–1 GB dengan penulis aktif selama backup):

- backup lengkap → restore lulus `integrity_check`, baris berurutan tepat di titik snapshot;
- batas waktu 1 menit pada 512 KiB/s → status *Bertahap*, 29 MiB terunggah, lalu run berikutnya melanjutkan dan selesai;
- batas WAL → berhenti dini;
- snapshot lengkap terakhir lebih tua dari 3 hari → keluar gagal (memicu notifikasi);
- `restic check` lolos.
