<?php
// Hapus akun oleh admin harus ikut menghapus foto acuan wajah. Database tiruan, tanpa data produksi.
if (PHP_SAPI !== 'cli') exit;
define('APP_INIT',true);
session_start();
class DeleteReply extends RuntimeException {public function __construct(public int $status) {parent::__construct('test reply');}}
function jsonError($message,$status=400) {throw new DeleteReply($status);}
function jsonSuccess($data,$message='') {throw new DeleteReply(200);}
class DB {
    static array $log=[];
    static function conn(): self {return new self();}
    function inTransaction(): bool {return false;}
    function prepare($sql) {return new class($sql) {
        function __construct(private string $sql) {}
        function execute($params=[]) {
            if (str_starts_with($this->sql,'DELETE FROM users')) DB::$log[]='user:'.$params[0].':photo='.(is_file($GLOBALS['file'])?'ada':'hilang');
            return true;
        }
    };}
    static function one($sql,$params=[]) {
        if (str_contains($sql,'is_active FROM users')) return $GLOBALS['actor'];
        if (str_starts_with($sql,'SHOW COLUMNS')) return ['Field'=>'existing'];
        if (str_starts_with($sql,'SELECT id FROM users')) return $params[0]===7 ? ['id'=>7] : null;
        if (str_contains($sql,'exam_reference_photo') && str_starts_with($sql,'SELECT')) return $params[0]===7 ? ['exam_reference_photo'=>$GLOBALS['path']] : null;
        return null;
    }
    static function execute($sql,$params=[]) {return 1;}
}
require __DIR__.'/../includes/auth.php';
require __DIR__.'/../api/admin.php';
$dir=__DIR__.'/../uploads/test-delete-'.bin2hex(random_bytes(6));
mkdir($dir,0775,true);
$file=$dir.'/ref.jpg';
$photo='uploads/'.basename($dir).'/ref.jpg';
function runDelete(string $label,string $role,int $target,?string $path,int $status,array $log,bool $remains): void {
    global $file;
    file_put_contents($file,'x');
    $GLOBALS['path']=$path;DB::$log=[];
    $GLOBALS['actor']=['id'=>8,'role'=>$role,'name'=>'Test','is_active'=>1];
    $_SESSION=['user_id'=>8,'user_role'=>$role];$_SERVER['REQUEST_METHOD']='DELETE';$_GET['id']=(string)$target;
    try {admin_user_delete();throw new RuntimeException('No response');}
    catch (DeleteReply $r) {if ($r->status!==$status) throw new RuntimeException($label.': status '.$r->status);}
    if (DB::$log!==$log) throw new RuntimeException($label.': '.json_encode(DB::$log));
    clearstatcache();
    if (is_file($file)!==$remains) throw new RuntimeException($label.': keadaan file salah');
    echo 'PASS '.$label.PHP_EOL;
}
try {
    runDelete('foto terhapus sebelum akun','admin',7,$photo,200,['user:7:photo=hilang'],false);
    runDelete('akun tanpa foto tetap terhapus','admin',7,null,200,['user:7:photo=ada'],true);
    runDelete('akun tidak ada tidak error','admin',99,$photo,200,['user:99:photo=ada'],true);
    runDelete('akun sendiri ditolak','admin',8,$photo,400,[],true);
    runDelete('bukan admin ditolak','pengajar',7,$photo,403,[],true);
    if (DIRECTORY_SEPARATOR==='/' && posix_geteuid()!==0) {
        chmod($dir,0555);
        // file sudah ada; isi ulang tidak butuh izin folder
        runDelete('foto gagal dihapus, akun dipertahankan','admin',7,$photo,500,[],true);
    }
} finally {
    chmod($dir,0775);@unlink($file);rmdir($dir);
}
