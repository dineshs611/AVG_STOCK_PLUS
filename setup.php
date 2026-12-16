<?php
require_once __DIR__ . '/config.php';
$count=(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(); $msg='';
if($_SERVER['REQUEST_METHOD']==='POST' && $count===0){
 check_csrf(); $name=trim($_POST['name']??''); $username=trim($_POST['username']??'admin'); $password=$_POST['password']??'';
 $branchName=trim($_POST['branch_name']??'Head Office'); $branchCode=strtoupper(preg_replace('/[^A-Z0-9]/','',$_POST['branch_code']??'HO'));
 if(strlen($password)<6 || !$name || !$branchName || !$branchCode) $msg='Enter all details. Password must be at least 6 characters.';
 else try {
  $pdo->beginTransaction();
  $s=$pdo->prepare('INSERT INTO branches(branch_name,branch_code) VALUES(?,?)'); $s->execute([$branchName,$branchCode]); $branchId=(int)$pdo->lastInsertId();
  $s=$pdo->prepare("INSERT INTO users(username,password_hash,full_name,role,branch_id) VALUES(?,?,?,'main_admin',?)");
  $s->execute([$username,password_hash($password,PASSWORD_DEFAULT),$name,$branchId]); $pdo->commit(); $count=1; $msg='Setup complete. Delete setup.php after logging in.';
 } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); $msg='Setup failed. Username or branch code may already exist.'; }
}
$title='Initial Setup'; require 'header.php'; ?>
<section class="card narrow"><h1>Initial Setup</h1><p><?=e($msg)?></p>
<?php if($count): ?><a class="button" href="login.php">Go to Login</a><?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<label>Main Admin name<input name="name" required></label><label>Username<input name="username" value="admin" required></label><label>Password (6+ characters)<input type="password" name="password" minlength="6" required></label>
<hr><h2>First branch</h2><label>Branch name<input name="branch_name" value="Head Office" required></label><label>New branch code<input name="branch_code" value="HO" maxlength="12" required></label><button>Create Main Admin</button></form><?php endif; ?></section>
<?php require 'footer.php'; ?>
