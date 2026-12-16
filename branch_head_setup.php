<?php
require_once __DIR__.'/config.php'; login_required();
$isMainAdmin = is_main_admin();
$isDirector = is_director();
$directorBranchIds = $isDirector ? director_assigned_branch_ids() : [];
if (!$isMainAdmin && !$isDirector) { http_response_code(403); exit('Main Admin or Director access required.'); }
if ($isDirector && !$directorBranchIds) { http_response_code(403); exit('No branches are assigned to this Director. Ask Main Admin.'); }
$pdo->exec("CREATE TABLE IF NOT EXISTS branch_head_assignments (user_id INT NOT NULL, branch_id INT NOT NULL, assigned_by INT NULL, assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id,branch_id), KEY idx_bha_branch(branch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$msg=''; $err='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  check_csrf();
  $uid=(int)($_POST['user_id']??0);
  $ids=array_values(array_unique(array_filter(array_map('intval',$_POST['branch_ids']??[]), static fn($id)=>$id>0)));
  $u=$pdo->prepare("SELECT id,role,branch_id FROM users WHERE id=? AND active=1");
  $u->execute([$uid]);
  $user=$u->fetch();
  $directorOwnsUser = $isMainAdmin || ($isDirector && (in_array((int)($user['branch_id'] ?? 0), $directorBranchIds, true) || (function() use ($pdo,$uid,$directorBranchIds) {
      if (!$directorBranchIds) return false;
      $marks=implode(',',array_fill(0,count($directorBranchIds),'?'));
      $q=$pdo->prepare("SELECT COUNT(*) FROM branch_head_assignments WHERE user_id=? AND branch_id IN ($marks)");
      $q->execute(array_merge([$uid],$directorBranchIds));
      return (int)$q->fetchColumn()>0;
    })()));
  if (!$user || $user['role']!=='branch_head' || !$directorOwnsUser) {
    $err='Select an active Branch Head who belongs to one of your assigned branches.';
  } else {
    // Reject any branch already assigned to a different Branch Head.
    $conflicts=[];
    if ($ids) {
      $marks=implode(',', array_fill(0,count($ids),'?'));
      $check=$pdo->prepare("SELECT b.branch_name,b.branch_code,u.full_name,u.username
        FROM branch_head_assignments a
        JOIN branches b ON b.id=a.branch_id
        JOIN users u ON u.id=a.user_id
        WHERE a.user_id<>? AND a.branch_id IN ($marks) ORDER BY b.branch_name");
      $check->execute(array_merge([$uid],$ids));
      $conflicts=$check->fetchAll();
    }
    if ($conflicts) {
      $labels=array_map(static fn($r)=>$r['branch_name'].' ('.$r['branch_code'].') — '.$r['full_name'], $conflicts);
      $err='These branches are already assigned to another Branch Head and cannot be assigned again: '.implode(', ',$labels).'. Uncheck them or remove the assignment from the other Head first.';
    } else {
      $pdo->beginTransaction();
      try {
        if ($isMainAdmin) {
          $pdo->prepare('DELETE FROM branch_head_assignments WHERE user_id=?')->execute([$uid]);
        } else {
          $marks2=implode(',',array_fill(0,count($directorBranchIds),'?'));
          $pdo->prepare("DELETE FROM branch_head_assignments WHERE user_id=? AND branch_id IN ($marks2)")->execute(array_merge([$uid],$directorBranchIds));
        }
        $ins=$pdo->prepare('INSERT INTO branch_head_assignments(user_id,branch_id,assigned_by) SELECT ?,id,? FROM branches WHERE id=? AND active=1');
        foreach($ids as $bid) $ins->execute([$uid,(int)$_SESSION['uid'],$bid]);
        $pdo->commit();
        $msg='Branch Head assignments saved. Each branch is assigned to only one Branch Head.';
      } catch(Throwable $e) {
        $pdo->rollBack();
        $err='Could not save assignments. Please refresh and check whether any selected branch has already been assigned.';
      }
    }
  }
}
if ($isMainAdmin) {
  $heads=$pdo->query("SELECT id,full_name,username,branch_id FROM users WHERE role='branch_head' AND active=1 ORDER BY full_name")->fetchAll();
} else {
  $marks=implode(',',array_fill(0,count($directorBranchIds),'?'));
  /* Director may select only Branch Heads whose home branch is one of the Director's assigned branches. */
  $q=$pdo->prepare("SELECT u.id,u.full_name,u.username,u.branch_id FROM users u WHERE u.role='branch_head' AND u.active=1 AND u.branch_id IN ($marks) ORDER BY u.full_name");
  $q->execute($directorBranchIds);
  $heads=$q->fetchAll();
}
if ($isMainAdmin) {
  $branches=$pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();
} else {
  $marks=implode(',',array_fill(0,count($directorBranchIds),'?'));
  $q=$pdo->prepare("SELECT id,branch_name,branch_code FROM branches WHERE active=1 AND id IN ($marks) ORDER BY branch_name");
  $q->execute($directorBranchIds);
  $branches=$q->fetchAll();
}
$selected=(int)($_GET['user_id']??($_POST['user_id']??0));
if ($selected > 0 && !in_array($selected, array_map('intval', array_column($heads, 'id')), true)) { $selected=0; }
$q=$pdo->prepare('SELECT branch_id FROM branch_head_assignments WHERE user_id=?');
$q->execute([$selected]);
$assigned=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
// Branches assigned to other Heads are locked in this Head's checklist.
if ($isMainAdmin) {
  $occupiedStmt=$pdo->prepare("SELECT a.branch_id,u.full_name,u.username FROM branch_head_assignments a JOIN users u ON u.id=a.user_id WHERE a.user_id<>?");
  $occupiedStmt->execute([$selected]);
} else {
  $marks=implode(',',array_fill(0,count($directorBranchIds),'?'));
  $occupiedStmt=$pdo->prepare("SELECT a.branch_id,u.full_name,u.username FROM branch_head_assignments a JOIN users u ON u.id=a.user_id WHERE a.user_id<>? AND a.branch_id IN ($marks)");
  $occupiedStmt->execute(array_merge([$selected],$directorBranchIds));
}
$occupied=[];
foreach($occupiedStmt->fetchAll() as $row) $occupied[(int)$row['branch_id']]=$row['full_name'].' ('.$row['username'].')';
$title='Branch Head Setup'; require 'header.php'; ?>
<style>
/* Styles are scoped to this page so the shared site grid cannot distort branch rows. */
.branch-head-setup .branch-head-picker { max-width: 100%; }
.branch-head-setup .branch-assignment-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
  margin: 12px 0 20px;
  align-items: stretch;
}
.branch-head-setup .branch-option {
  display: flex !important;
  flex-direction: row !important;
  align-items: center !important;
  justify-content: flex-start !important;
  gap: 12px !important;
  width: 100%;
  min-width: 0;
  box-sizing: border-box;
  margin: 0;
  padding: 14px 16px;
  border: 1px solid #dbe5f2;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
  line-height: 1.4;
}
.branch-head-setup .branch-option:hover { background: #f4f8ff; border-color: #9bbdf2; }
.branch-head-setup .branch-option-locked { background: #f1f5f9; color: #64748b; cursor: not-allowed; }
.branch-head-setup .branch-option-locked input { cursor: not-allowed; }
.branch-head-setup .branch-locked-note { display: block; margin-top: 4px; color: #b45309; font-size: 12px; font-weight: 500; }
.branch-head-setup .branch-option input[type="checkbox"] {
  flex: 0 0 18px;
  width: 18px;
  height: 18px;
  margin: 0;
  accent-color: #0875e1;
}
.branch-head-setup .branch-option span { display: block; min-width: 0; overflow-wrap: anywhere; }
.branch-head-setup .branch-save-row { margin-top: 18px; }
@media (max-width: 1000px) {
  .branch-head-setup .branch-assignment-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 600px) {
  .branch-head-setup .branch-assignment-grid { grid-template-columns: minmax(0, 1fr); gap: 9px; }
  .branch-head-setup .branch-option { padding: 12px; }
}
</style>
<section class="card branch-head-setup">
<h1>Branch Head — Assigned Branches</h1>
<p class="hint"><?= $isDirector ? 'Director access. You can manage Branch Heads only for your assigned branches. Each branch can be assigned to one Branch Head.' : 'Main Admin only. Each branch can be assigned to one Branch Head only.' ?> Branches assigned to another Head are locked. Reports, wallets, SO commission and cash approvals remain limited to assigned branches.</p>
<?php if($msg):?><p class="success"><?=e($msg)?></p><?php endif;?>
<?php if($err):?><p class="error"><?=e($err)?></p><?php endif;?>
<?php if(!$heads):?>
  <p>Create an active user in Staff Management and set Access type to <b>Branch Head</b> first.</p>
<?php else:?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <label class="branch-head-picker">Branch Head
      <select name="user_id" required onchange="location.href='branch_head_setup.php?user_id='+this.value">
        <option value="" <?=$selected===0?'selected':''?> disabled>Select Branch Head</option>
        <?php foreach($heads as $h):?><option value="<?=$h['id']?>" <?=$selected===(int)$h['id']?'selected':''?>><?=e($h['full_name'].' ('.$h['username'].')')?></option><?php endforeach;?>
      </select>
    </label>
    <h3>Assign branches</h3>
    <?php if(!$branches):?><p>No active branches found.</p><?php else:?>
      <div class="branch-assignment-grid">
        <?php foreach($branches as $b):?>
          <?php $branchId=(int)$b['id']; $isAssigned=in_array($branchId,$assigned,true); $isOccupied=isset($occupied[$branchId]); ?>
          <label class="branch-option <?=$isOccupied?'branch-option-locked':''?>">
            <input type="checkbox" name="branch_ids[]" value="<?=$branchId?>" <?=$isAssigned?'checked':''?> <?=$isOccupied || $selected===0?'disabled':''?>>
            <span><?=e($b['branch_name'].' ('.$b['branch_code'].')')?><?php if($isOccupied):?><small class="branch-locked-note">Already assigned to <?=e($occupied[$branchId])?></small><?php endif;?></span>
          </label>
        <?php endforeach;?>
      </div>
    <?php endif;?>
    <p class="branch-save-row"><button type="submit" <?=$selected===0?'disabled':''?>>Save Branch Assignments</button></p>
  </form>
<?php endif;?>
</section>
<?php require 'footer.php'; ?>