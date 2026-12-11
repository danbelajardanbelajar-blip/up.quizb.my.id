<?php
// Salin ke config/app-version.php di server (file itu tidak di-commit).
// Aktifkan HANYA setelah versi minimum benar-benar tersedia di Google Play Store,
// agar pengguna tidak terkunci tanpa versi baru yang bisa dipasang.
// Kosongkan android_min_version untuk menonaktifkan gerbang.
return [
    'android_min_version' => '1.0.11',
    // Opsional: pesan khusus. Kosongkan untuk pesan bawaan yang menyebut versi minimum.
    'android_update_message' => '',
];
