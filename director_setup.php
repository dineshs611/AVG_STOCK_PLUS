<?php
require_once __DIR__.'/config.php'; admin_required();
$pdo->exec("CREATE TABLE IF NOT EXISTS director_branch_assignments (user_id INT NOT NULL, branch_id INT NOT NULL, assigned_by INT NULL, assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id,branch_id), KEY idx_dba_branch(branch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$msg=''; $err='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $uid=(int)($_POST['user_id']??0);
  $ids=array_values(array_unique(array_filter(array_map('intval',$_POST['branch_ids']??[]),static fn($id)=>$id>0)));
  $u=$pdo->prepare("SELECT id,role FROM users WHERE id=? AND active=1"); $u->execute([$uid]); $user=$u->fetch();
  if (!$user || $user['role']!=='director') $err='Select an active user whose Access type is Director.';
  else {
    $pdo->beginTransaction();
    try {
      $pdo->prepare('DELETE FROM director_branch_assignments WHERE user_id=?')->execute([$uid]);
      $ins=$pdo->prepare('INSERT INTO director_branch_assignments(user_id,branch_id,assigned_by) SELECT ?,id,? FROM branches WHERE id=? AND active=1');
      foreach($ids as $bid) $ins->execute([$uid,(int)$_SESSION['uid'],$bid]);
      $pdo->commit(); $msg='Director branch assignments saved successfully.';
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); $err='Could not save Director assignments.'; }
  }
}
$directors=$pdo->query("SELECT id,full_name,username FROM users WHERE role='director' AND active=1 ORDER BY full_name")->fetchAll();
$branches=$pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();
$selected=(int)($_GET['user_id']??($_POST['user_id']??0));
if ($selected>0 && !in_array($selected,array_map('intval',array_column($directors,'id')),true))$selected=0;
$q=$pdo->prepare('SELECT branch_id FROM director_branch_assignments WHERE user_id=?');$q->execute([$selected]);$assigned=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
$title='Director Setup'; require 'header.php'; ?>
<style>
/* Director Setup: keep every branch card aligned consistently with Branch Head Setup. */
.director-setup .director-picker { max-width: 100%; }
.director-setup .assignment-toolbar { display:flex; align-items:center; justify-content:space-between; gap:16px; margin:18px 0 8px; flex-wrap:wrap; }
.director-setup .assignment-toolbar h3 { margin:0; }
.director-setup .assignment-count { font-size:13px; font-weight:700; color:#475569; background:#eef5ff; border:1px solid #dbeafe; padding:7px 11px; border-radius:999px; }
.director-setup .branch-assignment-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin:12px 0 20px; align-items:stretch; }
.director-setup .branch-option { display:flex !important; flex-direction:row !important; align-items:center !important; justify-content:flex-start !important; gap:12px !important; width:100%; min-width:0; box-sizing:border-box; margin:0; padding:14px 16px; border:1px solid #dbe5f2; border-radius:10px; background:#fff; cursor:pointer; line-height:1.4; }
.director-setup .branch-option:hover { background:#f4f8ff; border-color:#9bbdf2; }
.director-setup .branch-option input[type=checkbox] { flex:0 0 18px; width:18px; height:18px; margin:0; accent-color:#0875e1; }
.director-setup .branch-option span { display:block; min-width:0; overflow-wrap:anywhere; text-align:left; }
.director-setup .branch-help { margin:0 0 12px; color:#64748b; font-size:13px; }
.director-setup .branch-head-note { margin-top:18px; padding:12px 14px; border:1px solid #dbe5f2; border-radius:10px; background:#f8fbff; color:#334155; }
.director-setup .branch-head-note a { font-weight:700; }
@media (max-width:1000px){ .director-setup .branch-assignment-grid{grid-template-columns:repeat(2,minmax(0,1fr));} }
@media (max-width:600px){ .director-setup .branch-assignment-grid{grid-template-columns:minmax(0,1fr);gap:9px;} .director-setup .branch-option{padding:12px;} }
</style>
<section class="card director-setup">
<h1>Director — Assigned Branches</h1>
<p class="hint">Main Admin only. Create the Director login in Staff Management, then assign only the branches this Director is allowed to access. Branch Head management is handled separately from <b>Branch Head Setup</b>.</p>
<?php if($msg):?><p class="success"><?=e($msg)?></p><?php endif;?>
<?php if($err):?><p class="error"><?=e($err)?></p><?php endif;?>
<?php if(!$directors):?><p>Create an active user in Staff Management and set Access type to <b>Director</b> first.</p><?php else:?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>">
<label class="director-picker">Director<select name="user_id" required onchange="location.href='director_setup.php?user_id='+this.value"><option value="" disabled <?=$selected===0?'selected':''?>>Select Director</option><?php foreach($directors as $d):?><option value="<?=$d['id']?>" <?=$selected===(int)$d['id']?'selected':''?>><?=e($d['full_name'].' ('.$d['username'].')')?></option><?php endforeach;?></select></label>
<div class="assignment-toolbar"><h3>Assign branches</h3><span class="assignment-count"><?=count($assigned)?> branch<?=count($assigned)===1?'':'es'?> assigned</span></div>
<p class="branch-help">Select the branches this Director can access. The Director will not be able to view or manage branches outside this selection.</p>
<div class="branch-assignment-grid">
<?php foreach($branches as $b):?><label class="branch-option"><input type="checkbox" name="branch_ids[]" value="<?=$b['id']?>" <?=$selected && in_array((int)$b['id'],$assigned,true)?'checked':''?> <?=$selected===0?'disabled':''?>><span><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></span></label><?php endforeach;?>
</div>
<p><button type="submit" <?=$selected===0?'disabled':''?>>Save Director Assignments</button></p>
<div class="branch-head-note"><b>Branch Head assignment:</b> After assigning branches to this Director, open <a href="branch_head_setup.php">Branch Head Setup</a>. The Director can select a Branch Head from their assigned branches only and assign branches to that Branch Head.</div>
</form>
<?php endif;?>
</section><?php require 'footer.php'; ?>