# Instruksi kerja QuizB

## Privasi desktop

Jangan melihat, merekam, atau mengendalikan desktop maupun jendela aplikasi pengguna. Gunakan terminal, berkas, log, atau API layanan yang tidak mengakses UI desktop.

## Verifikasi, audit, dan Git

Untuk setiap paket perubahan yang selesai, jalankan pemeriksaan sintaks untuk berkas yang berubah dan tes untuk alur yang terdampak. Jalankan `git diff --check` dan perbaiki kegagalan sebelum push.

Perbarui `CHANGELOG_AUDIT.md` dan simpan manifest perubahan di `docs/change-audit/`. Gunakan `bin/record-change-audit.py` untuk mencatat waktu pencatatan WIB hingga detik, waktu tulis terakhir, berkas, bagian, rentang baris sebelum dan sesudah, serta SHA-256 dari konten yang di-stage. Catat hasil verifikasi. Bedakan waktu tulis terakhir dari waktu edit individual yang tidak terekam.

Commit hanya perubahan dalam lingkup tugas. Jalankan `git pull --rebase` ke upstream branch terkait lalu push. Bila pull mengubah basis atau konten yang akan dipush, periksa ulang manifest dan jalankan kembali verifikasi yang terdampak. Setelah push, pastikan commit lokal dan remote cocok.
