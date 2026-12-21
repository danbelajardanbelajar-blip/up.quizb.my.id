<?php
// CLI only: siapkan skema Mode Learn (aditif, idempoten).
//   - tabel learn_materials, learn_slides, learn_question_drafts
//   - nilai 'learn' pada ENUM attempts.mode dan assignments.mode
//   - folder uploads/learn
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/learn.php';

function migrateLearnEnum(string $table, string $column, string $value): string {
    $row = DB::one(
        'SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE, COLUMN_COMMENT FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column]
    );
    if (!$row) throw new RuntimeException("Kolom $table.$column tidak ditemukan");
    if (!preg_match('/^enum\((.*)\)$/i', $row['COLUMN_TYPE'], $m)) throw new RuntimeException("$table.$column bukan ENUM");
    preg_match_all("/'((?:[^'\\\\]|\\\\.|'')*)'/", $m[1], $vals);
    $values = $vals[1];
    if (in_array($value, $values, true)) return "$table.$column sudah memuat '$value'";
    $values[] = $value;
    $enum = implode(',', array_map(fn($v) => "'" . str_replace("'", "''", $v) . "'", $values));
    $default = $row['COLUMN_DEFAULT'] !== null ? ' DEFAULT ' . (str_starts_with($row['COLUMN_DEFAULT'], "'") ? $row['COLUMN_DEFAULT'] : "'" . $row['COLUMN_DEFAULT'] . "'") : '';
    $null = $row['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL';
    $comment = $row['COLUMN_COMMENT'] !== '' ? ' COMMENT ' . DB::conn()->quote($row['COLUMN_COMMENT']) : '';
    DB::execute("ALTER TABLE `$table` MODIFY `$column` ENUM($enum)$null$default$comment");
    return "$table.$column ditambah '$value'";
}

try {
    learnEnsureTables();
    echo "Tabel learn_* siap.\n";
    echo migrateLearnEnum('attempts', 'mode', 'learn'), "\n";
    echo migrateLearnEnum('assignments', 'mode', 'learn'), "\n";
    $dir = __DIR__ . '/../uploads/learn';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new RuntimeException('Gagal membuat uploads/learn');
    echo "Folder uploads/learn siap.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migrasi Learn gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
