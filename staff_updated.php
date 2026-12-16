<?php
require 'config.php';
login_required();

$isMainAdmin = is_main_admin();
$isBranchAdmin = (($_SESSION['role'] ?? '') === 'branch_admin');
if (!$isMainAdmin && !$isBranchAdmin) {
    http_response_code(403);
    exit('Admin access required.');
}
$myBranchId = current_branch_id();
if ($isBranchAdmin && $myBranchId < 1) {
    http_response_code(403);
    exit('Your account has no branch assigned. Ask Main Admin to assign a branch.');
}

$msg = '';
$editId = (int)($_GET['edit'] ?? 0);
$edit = null;

if ($isMainAdmin) {
    $branches = $pdo->query('SELECT * FROM branches ORDER BY active DESC, branch_name')->fetchAll();
} else {
    $s = $pdo->prepare('SELECT * FROM branches WHERE id=? AND active=1');
    $s->execute([$myBranchId]);
    $branches = $s->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? 'save';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $role = $isMainAdmin && ($_POST['role'] ?? 'staff') === 'branch_admin' ? 'branch_admin' : 'staff';
        $branchId = $isMainAdmin ? (int)($_POST['branch_id'] ?? 0) : $myBranchId;
        $active = isset($_POST['active']) ? 1 : 0;
        $position = trim($_POST['position'] ?? '');
        $allowedPositions = ['SO','OA','ABM','BM','GM','RM','CMO','Director'];
        if (!in_array($position, $allowedPositions, true)) $position = '';
        $reportingAbmId = $position === 'SO' ? (int)($_POST['reporting_abm_user_id'] ?? 0) : 0;

        if (!$name || !$username || !$branchId || ($position === 'SO' && !$reportingAbmId) ||
            ($id === 0 && strlen($password) < 10) ||
            ($password !== '' && strlen($password) < 10)) {
            $msg = 'Enter name, username, branch, position, an ABM for SO staff, and a password of at least 10 characters when creating/changing password.';
        } else {
            try {
                $check = $pdo->prepare('SELECT id FROM branches WHERE id=?' . ($isBranchAdmin ? ' AND active=1' : ''));
                $check->execute([$branchId]);
                if (!$check->fetch()) {
                    $msg = 'Selected branch was not found or is inactive.';
                } elseif ($position === 'SO' && (function() use ($pdo, $reportingAbmId, $branchId, $isBranchAdmin) {
                    $abmCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND position='ABM' AND role NOT IN ('admin','main_admin')" . ($isBranchAdmin ? ' AND branch_id=?' : ''));
                    $params = [$reportingAbmId]; if ($isBranchAdmin) $params[] = $branchId;
                    $abmCheck->execute($params); return !$abmCheck->fetchColumn();
                })()) {
                    $msg = 'Select an active ABM account' . ($isBranchAdmin ? ' from your branch.' : '.') ;
                } else {
                    if ($id) {
                        $owner = $pdo->prepare('SELECT id, role, branch_id FROM users WHERE id=?');
                        $owner->execute([$id]);
                        $target = $owner->fetch();
                        if (!$target ||
                            in_array(($target['role'] ?? ''), ['admin', 'main_admin'], true) ||
                            ($isBranchAdmin && ((int)$target['branch_id'] !== $myBranchId || ($target['role'] ?? '') !== 'staff'))) {
                            $msg = 'You do not have permission to edit this account.';
                        } else {
                            if ($password !== '') {
                                $stmt = $pdo->prepare('UPDATE users SET full_name=?, username=?, password_hash=?, role=?, branch_id=?, active=?, position=?, reporting_abm_user_id=? WHERE id=?');
                                $stmt->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role, $branchId, $active, $position ?: null, $reportingAbmId ?: null, $id]);
                            } else {
                                $stmt = $pdo->prepare('UPDATE users SET full_name=?, username=?, role=?, branch_id=?, active=?, position=?, reporting_abm_user_id=? WHERE id=?');
                                $stmt->execute([$name, $username, $role, $branchId, $active, $position ?: null, $reportingAbmId ?: null, $id]);
                            }
                            $msg = 'User details updated.';
                        }
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO users(username,password_hash,full_name,role,branch_id,active,position,reporting_abm_user_id) VALUES(?,?,?,?,?,?,?,?)');
                        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $name, $role, $branchId, $active, $position ?: null, $reportingAbmId ?: null]);
                        $msg = 'User created successfully for ' . ($branches[0]['branch_name'] ?? 'selected branch') . '.';
                    }
                }
            } catch (Throwable $e) {
                $msg = 'Could not save user. Username may already exist or the database migration may be incomplete.';
            }
        }
    }

    if ($action === 'assign_team') {
        $teamBranchId = $isMainAdmin ? (int)($_POST['team_branch_id'] ?? 0) : $myBranchId;
        $abmId = (int)($_POST['team_abm_id'] ?? 0);
        $soIds = array_values(array_unique(array_filter(array_map('intval', $_POST['so_ids'] ?? []))));
        try {
            $branchCheck = $pdo->prepare('SELECT id FROM branches WHERE id=? AND active=1');
            $branchCheck->execute([$teamBranchId]);
            $abmCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND position='ABM' AND branch_id=? AND role NOT IN ('admin','main_admin')");
            $abmCheck->execute([$abmId, $teamBranchId]);
            if (!$branchCheck->fetchColumn() || !$abmCheck->fetchColumn()) {
                $msg = 'Select an active ABM from the selected branch.';
            } else {
                $pdo->beginTransaction();
                // Remove this ABM's previous assignments in this branch, then save the checked SO team.
                $clear = $pdo->prepare("UPDATE users SET reporting_abm_user_id=NULL WHERE position='SO' AND branch_id=? AND reporting_abm_user_id=?");
                $clear->execute([$teamBranchId, $abmId]);
                $validSo = $pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND position='SO' AND branch_id=? AND role NOT IN ('admin','main_admin')");
                $assign = $pdo->prepare("UPDATE users SET reporting_abm_user_id=? WHERE id=? AND position='SO' AND branch_id=?");
                foreach ($soIds as $soId) {
                    $validSo->execute([$soId, $teamBranchId]);
                    if ($validSo->fetchColumn()) $assign->execute([$abmId, $soId, $teamBranchId]);
                }
                $pdo->commit();
                $msg = 'ABM team assignments saved successfully.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = 'Could not save ABM team. Check the database migration and try again.';
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, role, branch_id, full_name FROM users WHERE id=?');
        $stmt->execute([$id]);
        $target = $stmt->fetch();

        if (!$target ||
            $id === (int)($_SESSION['uid'] ?? 0) ||
            in_array(($target['role'] ?? ''), ['admin', 'main_admin'], true) ||
            ($isBranchAdmin && ((int)$target['branch_id'] !== $myBranchId || ($target['role'] ?? '') !== 'staff'))) {
            $msg = 'You do not have permission to delete this account.';
        } else {
            try {
                // Keep billing history intact: do not permanently delete a user referenced by a payment.
                $paymentCheck = $pdo->prepare(
                    'SELECT COUNT(*) FROM payments
                     WHERE received_by=? OR collection_person_id=? OR reporting_abm_user_id=?'
                );
                $paymentCheck->execute([$id, $id, $id]);
                $hasPayments = (int)$paymentCheck->fetchColumn() > 0;

                $teamCheck = $pdo->prepare(
                    "SELECT COUNT(*) FROM users WHERE reporting_abm_user_id=? AND id<>?"
                );
                $teamCheck->execute([$id, $id]);
                $hasReports = (int)$teamCheck->fetchColumn() > 0;

                if ($hasPayments) {
                    $msg = 'Cannot permanently delete ' . $target['full_name'] . ' because billing history refers to this account. Use Deactivate to preserve old receipts and reports.';
                } elseif ($hasReports) {
                    $msg = 'Cannot delete this account while SO employees report to it. Reassign those employees first.';
                } else {
                    $delete = $pdo->prepare('DELETE FROM users WHERE id=?');
                    $delete->execute([$id]);
                    $msg = $delete->rowCount() ? 'Staff account permanently deleted.' : 'Staff account was not deleted.';
                }
            } catch (Throwable $e) {
                $msg = 'Could not delete this account. If it has billing history, use Deactivate to preserve receipts and reports.';
            }
        }
    }

    if ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, role, branch_id FROM users WHERE id=?');
        $stmt->execute([$id]);
        $target = $stmt->fetch();
        if (!$target ||
            $id === (int)($_SESSION['uid'] ?? 0) ||
            in_array(($target['role'] ?? ''), ['admin', 'main_admin'], true) ||
            ($isBranchAdmin && ((int)$target['branch_id'] !== $myBranchId || ($target['role'] ?? '') !== 'staff'))) {
            $msg = 'You do not have permission to change this account status.';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET active=IF(active=1,0,1) WHERE id=?');
            $stmt->execute([$id]);
            $msg = 'User status updated.';
        }
    }
}

if ($editId) {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id=?');
    $stmt->execute([$editId]);
    $edit = $stmt->fetch();
    if (!$edit ||
        in_array(($edit['role'] ?? ''), ['admin', 'main_admin'], true) ||
        ($isBranchAdmin && ((int)$edit['branch_id'] !== $myBranchId || ($edit['role'] ?? '') !== 'staff'))) {
        $msg = 'User not found or you do not have permission to edit this account.';
        $edit = null;
    }
}

if ($isMainAdmin) {
    $users = $pdo->query('SELECT u.id,u.full_name,u.username,u.role,u.position,u.reporting_abm_user_id,u.active,u.branch_id,b.branch_name,b.branch_code,abm.full_name AS abm_name FROM users u LEFT JOIN branches b ON b.id=u.branch_id LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id ORDER BY u.id DESC')->fetchAll();
} else {
    $stmt = $pdo->prepare("SELECT u.id,u.full_name,u.username,u.role,u.position,u.reporting_abm_user_id,u.active,u.branch_id,b.branch_name,b.branch_code,abm.full_name AS abm_name FROM users u LEFT JOIN branches b ON b.id=u.branch_id LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id WHERE u.branch_id=? AND u.role NOT IN ('admin','main_admin') ORDER BY u.id DESC");
    $stmt->execute([$myBranchId]);
    $users = $stmt->fetchAll();
}

$abmStmt = $pdo->prepare("SELECT id,full_name,username FROM users WHERE active=1 AND position='ABM' AND role NOT IN ('admin','main_admin') AND (?=1 OR branch_id=?) ORDER BY full_name");
$abmStmt->execute([$isMainAdmin ? 1 : 0, $myBranchId]);
$abmUsers = $abmStmt->fetchAll();
$teamBranchId = $isMainAdmin ? (int)($_GET['team_branch_id'] ?? ($branches[0]['id'] ?? 0)) : $myBranchId;
$teamBranchId = $isMainAdmin ? $teamBranchId : $myBranchId;
$teamAbmStmt = $pdo->prepare("SELECT id,full_name,username FROM users WHERE active=1 AND position='ABM' AND branch_id=? AND role NOT IN ('admin','main_admin') ORDER BY full_name");
$teamAbmStmt->execute([$teamBranchId]);
$teamAbms = $teamAbmStmt->fetchAll();
$teamSoStmt = $pdo->prepare("SELECT id,full_name,username,reporting_abm_user_id FROM users WHERE active=1 AND position='SO' AND branch_id=? AND role NOT IN ('admin','main_admin') ORDER BY full_name");
$teamSoStmt->execute([$teamBranchId]);
$teamSos = $teamSoStmt->fetchAll();
$title = $isBranchAdmin ? 'Branch Staff' : 'Branch Users';
require 'header.php';
?>
<style>.inline-form{display:inline-block;margin:0 0 0 4px}.inline-form button.danger{background:#c62828;color:#fff;border:0;border-radius:5px;padding:6px 9px;cursor:pointer}.inline-form button.danger:hover{background:#9f1d1d}</style>
<div class="grid">
<section class="card">
<h1><?=$edit ? 'Edit Staff User' : ($isBranchAdmin ? 'Create Staff User' : 'Create Branch User')?></h1>
<p><?=e($msg)?></p>
<?php if ($isBranchAdmin): ?><p class="hint">Branch: <?=e($_SESSION['branch_name'] ?? 'Your Branch')?> (<?=e($_SESSION['branch_code'] ?? '')?>). New staff will be assigned to this branch automatically.</p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?=e($edit['id'] ?? 0)?>">
<label>Employee / user name<input name="name" value="<?=e($edit['full_name'] ?? '')?>" required></label>
<label>Username (unique)<input name="username" value="<?=e($edit['username'] ?? '')?>" required autocomplete="off"></label>
<label>Password <?=$edit ? '(leave blank to keep current password)' : '(minimum 10 characters)'?><input type="password" name="password" <?=$edit ? '' : 'required minlength="10"'?> minlength="10" autocomplete="new-password"></label>
<?php if ($isMainAdmin): ?>
<label>Assign branch<select name="branch_id" required><option value="">Select branch</option><?php foreach ($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)($edit['branch_id'] ?? ($_GET['branch_id'] ?? 0))===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')'.(!$b['active']?' - Inactive':''))?></option><?php endforeach; ?></select></label>
<label>Access type<select name="role"><option value="staff" <?=($edit['role'] ?? 'staff')==='staff'?'selected':''?>>Branch Staff — billing only</option><option value="branch_admin" <?=($edit['role'] ?? '')==='branch_admin'?'selected':''?>>Branch Admin — branch operations</option></select></label>
<?php else: ?>
<input type="hidden" name="branch_id" value="<?=$myBranchId?>">
<input type="hidden" name="role" value="staff">
<p><b>Access type:</b> Branch Staff — billing only</p>
<?php endif; ?>
<label>Position<select name="position" id="position" required><option value="">Select position</option><?php foreach (['SO','OA','ABM','BM','GM','RM','CMO','Director'] as $pos): ?><option value="<?=e($pos)?>" <?=($edit['position'] ?? '')===$pos?'selected':''?>><?=e($pos)?></option><?php endforeach; ?></select></label>
<label id="abm-assignment">Reporting ABM (required for SO)<select name="reporting_abm_user_id" id="reporting_abm_user_id"><option value="">Select ABM</option><?php foreach ($abmUsers as $abm): ?><option value="<?=$abm['id']?>" <?=((int)($edit['reporting_abm_user_id'] ?? 0)===(int)$abm['id'])?'selected':''?>><?=e($abm['full_name'].' ('.$abm['username'].')')?></option><?php endforeach; ?></select></label>
<label class="checkbox-label"><input type="checkbox" name="active" value="1" <?=!$edit || !empty($edit['active']) ? 'checked' : ''?>> Account active</label>
<button type="submit"><?=$edit ? 'Update User' : ($isBranchAdmin ? 'Create Staff User' : 'Create Branch User')?></button>
<?php if ($edit): ?> <a class="button" href="staff.php">Cancel</a><?php endif; ?>
</form>
</section>
<section class="card">
<h2>ABM Team Assignment</h2>
<p class="hint">Choose an ABM and manually tick the SO employees reporting to that ABM. Main Admin can manage any active branch; Branch Admin can manage only their own branch.</p>
<form method="get" class="inline-form" style="margin-bottom:12px">
<?php if ($isMainAdmin): ?><label>Branch<select name="team_branch_id" onchange="this.form.submit()" required><?php foreach ($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)$teamBranchId===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label><?php endif; ?>
</form>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="assign_team">
<input type="hidden" name="team_branch_id" value="<?=$teamBranchId?>">
<label>ABM<select name="team_abm_id" required><option value="">Select ABM</option><?php foreach ($teamAbms as $abm): ?><option value="<?=$abm['id']?>"><?=e($abm['full_name'].' ('.$abm['username'].')')?></option><?php endforeach; ?></select></label>
<p><b>SO employees</b></p>
<?php if (!$teamAbms): ?><p class="error">No active ABM found in this branch. Create an ABM account first and set Position = ABM.</p><?php elseif (!$teamSos): ?><p class="hint">No active SO accounts in this branch yet. Create SO accounts first.</p><?php else: ?>
<div class="scroll"><table><tr><th>Select</th><th>SO Name</th><th>Username</th><th>Currently assigned ABM</th></tr>
<?php foreach ($teamSos as $so): ?><tr><td><input type="checkbox" class="team-so-check" name="so_ids[]" value="<?=$so['id']?>" data-current-abm="<?=e($so['reporting_abm_user_id'] ?? 0)?>"></td><td><?=e($so['full_name'])?></td><td><?=e($so['username'])?></td><td><?php $currentAbm = ''; foreach ($teamAbms as $a) { if ((int)$a['id']===(int)($so['reporting_abm_user_id'] ?? 0)) { $currentAbm=$a['full_name']; break; } } ?><?=e($currentAbm ?: 'Not assigned / another ABM')?></td></tr><?php endforeach; ?></table></div>
<p class="hint">Saving replaces the selected ABM's current SO list in this branch with the checked employees. SOs assigned to another ABM are moved only when checked here.</p>
<?php endif; ?>
<button type="submit" <?=!$teamAbms || !$teamSos ? 'disabled' : ''?>>Save ABM Team</button>
</form>
<script>const teamAbmSelect=document.querySelector('select[name=team_abm_id]');function syncTeamChecks(){if(!teamAbmSelect)return;document.querySelectorAll('.team-so-check').forEach(cb=>{cb.checked=cb.dataset.currentAbm===teamAbmSelect.value&&teamAbmSelect.value!=='';});}if(teamAbmSelect){teamAbmSelect.addEventListener('change',syncTeamChecks);syncTeamChecks();}</script>
</section>
<section class="card">
<h2><?=$isBranchAdmin ? 'Staff in my branch' : 'All branch accounts'?></h2>
<div class="scroll"><table><tr><th>Name</th><th>Username</th><th>Position</th><th>Reporting ABM</th><th>Role</th><th>Branch</th><th>Status</th><th>Actions</th></tr>
<?php foreach ($users as $u): ?><tr>
<td><?=e($u['full_name'] ?? '')?></td><td><?=e($u['username'])?></td><td><?=e($u['position'] ?? '-')?></td><td><?=e($u['abm_name'] ?? '-')?></td><td><?=e($u['role'])?></td>
<td><?=in_array(($u['role'] ?? ''), ['admin','main_admin'], true) ? 'All Branches' : e(($u['branch_name'] ?? 'Unassigned').' ('.($u['branch_code'] ?? '-').')')?></td>
<td><?=!empty($u['active']) ? 'Active' : 'Inactive'?></td><td>
<?php if (!in_array($u['role'], ['admin','main_admin'], true) && (!$isBranchAdmin || (($u['role'] ?? '') === 'staff' && (int)$u['branch_id'] === $myBranchId))): ?>
<a href="staff.php?edit=<?=$u['id']?>">Edit</a>
<form method="post" class="inline-form" onsubmit="return confirm('Change account active status?')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$u['id']?>"><button type="submit"><?=!empty($u['active']) ? 'Deactivate' : 'Activate'?></button></form>
<form method="post" class="inline-form" onsubmit="return confirm('Permanently delete this staff account? Accounts linked to bills or reporting teams cannot be deleted, to protect billing history.')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$u['id']?>"><button type="submit" class="danger">Delete</button></form>
<?php else: ?>Main Admin<?php endif; ?>
</td></tr><?php endforeach; ?>
</table></div>
</section>
</div>
<script>function toggleAbm(){const isSO=document.getElementById('position').value==='SO';const wrap=document.getElementById('abm-assignment');const sel=document.getElementById('reporting_abm_user_id');wrap.style.display=isSO?'block':'none';sel.required=isSO;if(!isSO)sel.value='';}document.getElementById('position').addEventListener('change',toggleAbm);toggleAbm();</script>
<?php require 'footer.php'; ?>
