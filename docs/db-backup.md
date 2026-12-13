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

## Salinan off-site (aturan 3-2-1)

Saat ini semua backup masih berada di disk VPS yang sama. Kalau VPS rusak atau hilang, backup ikut hilang. Untuk mengaktifkan salinan di luar VPS:

1. `sudo apt-get install rclone`
2. Buat `/etc/quizb-db-backup/rclone.conf` (mode 0600) berisi remote penyimpanan (Google Drive, Cloudflare R2, Backblaze B2, dsb.), ditambah remote `crypt` di atasnya agar file terenkripsi sebelum keluar dari VPS. Simpan password crypt di tempat lain juga; tanpa password itu backup off-site tidak bisa dibuka.
3. Isi `OFFSITE_REMOTE=nama-remote-crypt:` di `/etc/quizb-db-backup.conf`.

Off-site memakai `rclone copy` (bukan `sync`), jadi penghapusan di VPS tidak ikut menghapus salinan off-site. Salinan off-site dibersihkan setelah `OFFSITE_KEEP_DAYS` (400 hari).
