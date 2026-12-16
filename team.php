<?php
require_once __DIR__ . '/config.php';
login_required();

$isMainAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$assignedIds = $isBranchHead ? assigned_branch_ids() : [];
// Resolve the current user's role/position from the database as well as the session.
// Some existing branch managers are configured with Position = BM and Role = staff.
$currentUserStmt = $pdo->prepare('SELECT role, position, branch_id FROM users WHERE id=? LIMIT 1');
$currentUserStmt->execute([(int)($_SESSION['uid'] ?? 0)]);
$currentUser = $currentUserStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$currentRole = strtolower(trim((string)($currentUser['role'] ?? ($_SESSION['role'] ?? ''))));
$currentPosition = strtoupper(trim((string)($currentUser['position'] ?? ($_SESSION['position'] ?? ''))));
$isBranchAdmin = ($currentRole === 'branch_admin') || ($currentPosition === 'BM');
if (!$isMainAdmin && !$isBranchAdmin && !$isBranchHead) {
    http_response_code(403);
    exit('Admin access required.');
}
$myBranchId = (int)($currentUser['branch_id'] ?? current_branch_id());
if ($isBranchHead) { $requestedBranch=(int)($_GET['branch_id']??($_POST['branch_id']??0)); $myBranchId=($requestedBranch && in_array($requestedBranch,$assignedIds,true))?$requestedBranch:(int)($assignedIds[0]??0); }
if (($isBranchAdmin || $isBranchHead) && $myBranchId < 1) {
    http_response_code(403);
    exit('Your account has no branch assigned. Ask Main Admin to assign a branch.');
}

/* A separate directory for collection staff; these entries do not need login accounts. */
$pdo->exec("CREATE TABLE IF NOT EXISTS collection_team (
    id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    position VARCHAR(20) NOT NULL,
    reporting_abm_id INT NULL,
    bank_name VARCHAR(150) NOT NULL DEFAULT '',
    account_holder VARCHAR(150) NOT NULL DEFAULT '',
    account_number VARCHAR(50) NOT NULL DEFAULT '',
    ifsc_code VARCHAR(20) NOT NULL DEFAULT '',
    bank_branch VARCHAR(150) NOT NULL DEFAULT '',
    active TINYINT NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_team_branch (branch_id),
    INDEX idx_team_position (position),
    INDEX idx_team_abm (reporting_abm_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/* Add bank fields safely to existing installations; existing records remain intact. */
$teamBankColumns = [
    'bank_name' => "VARCHAR(150) NOT NULL DEFAULT ''",
    'account_holder' => "VARCHAR(150) NOT NULL DEFAULT ''",
    'account_number' => "VARCHAR(50) NOT NULL DEFAULT ''",
    'ifsc_code' => "VARCHAR(20) NOT NULL DEFAULT ''",
    'bank_branch' => "VARCHAR(150) NOT NULL DEFAULT ''",
];
$existingTeamColumns = [];
foreach ($pdo->query("SHOW COLUMNS FROM collection_team")->fetchAll(PDO::FETCH_ASSOC) as $column) {
    $existingTeamColumns[$column['Field']] = true;
}
foreach ($teamBankColumns as $columnName => $columnDefinition) {
    if (!isset($existingTeamColumns[$columnName])) {
        $pdo->exec("ALTER TABLE collection_team ADD COLUMN `$columnName` $columnDefinition");
    }
}

/* Branch Admin changes to existing ABM/SO records require Main Admin approval. */
$pdo->exec("CREATE TABLE IF NOT EXISTS team_change_requests (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    target_team_id INT NULL,
    branch_id INT NOT NULL,
    request_type ENUM('create','edit','delete','toggle') NOT NULL,
    requested_by INT NOT NULL,
    payload_json JSON NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    INDEX idx_team_requests_status (status, requested_at),
    INDEX idx_team_requests_branch (branch_id),
    INDEX idx_team_requests_target (target_team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// Upgrade the request table created by older versions.
try { $pdo->exec("ALTER TABLE team_change_requests MODIFY target_team_id INT NULL"); } catch (Throwable $ignored) {}
try { $pdo->exec("ALTER TABLE team_change_requests MODIFY request_type ENUM('create','edit','delete','toggle') NOT NULL"); } catch (Throwable $ignored) {}

if ($isMainAdmin || $isBranchHead) {
    // This is a direct query with no placeholders, so do not call execute() with parameters.
    $branchesStmt = $pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name");
    $branches = $branchesStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($isBranchHead) {
        $branches = array_values(array_filter($branches, fn($b) => in_array((int)$b['id'], $assignedIds, true)));
    }
} else {
    // Branch Admin / BM sees only their assigned branch.
    $branchesStmt = $pdo->prepare("SELECT id,branch_name,branch_code FROM branches WHERE id=? AND active=1");
    $branchesStmt->execute([$myBranchId]);
    $branches = $branchesStmt->fetchAll(PDO::FETCH_ASSOC);
}

$msg = '';
$editId = (int)($_GET['edit_team'] ?? 0);
$editTeam = null;
$positions = ['SO','ABM','Admin','OA','BM','GM','RM','CMO','Director'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['team_action'] ?? '';
    if (in_array($action, ['save','delete','toggle'], true)) {
        $id = (int)($_POST['id'] ?? 0);
        $branchId = $isMainAdmin ? (int)($_POST['branch_id'] ?? 0) : $myBranchId;
        if ($isBranchHead && !in_array($branchId,$assignedIds,true)) throw new RuntimeException('Branch is not assigned to this Branch Head.');
        $name = trim($_POST['full_name'] ?? '');
        $position = trim($_POST['position'] ?? '');
        $abmId = $position === 'SO' ? (int)($_POST['reporting_abm_id'] ?? 0) : 0;
        $bankName = trim($_POST['bank_name'] ?? '');
        $accountHolder = trim($_POST['account_holder'] ?? '');
        $accountNumber = trim($_POST['account_number'] ?? '');
        $ifscCode = strtoupper(trim($_POST['ifsc_code'] ?? ''));
        $bankBranch = trim($_POST['bank_branch'] ?? '');

        if ($action === 'save') {
            if ($name === '' || !in_array($position, $positions, true) || !$branchId ||
                $bankName === '' || $accountHolder === '' || $accountNumber === '' || $ifscCode === '' || $bankBranch === '') {
                $msg = 'Name, branch, position and all bank account details are compulsory.';
            } else {
                $bq = $pdo->prepare('SELECT id FROM branches WHERE id=? AND active=1');
                $bq->execute([$branchId]);
                if (!$bq->fetchColumn()) {
                    $msg = 'Select an active branch.';
                } elseif ($position === 'SO' && !$abmId) {
                    $msg = 'Select the ABM responsible for this SO.';
                } else {
                    if ($position === 'SO') {
                        $aq = $pdo->prepare("SELECT id FROM collection_team WHERE id=? AND branch_id=? AND position='ABM' AND active=1");
                        $aq->execute([$abmId, $branchId]);
                        if (!$aq->fetchColumn()) $msg = 'Select an active ABM from the same branch.';
                    }
                    if ($msg === '') {
                        try {
                            if ($id) {
                                $q = $pdo->prepare('SELECT id,branch_id FROM collection_team WHERE id=?');
                                $q->execute([$id]); $old = $q->fetch();
                                if (!$old || (!$isMainAdmin && (int)$old['branch_id'] !== $myBranchId)) {
                                    $msg = 'You cannot edit this entry.';
                                } elseif (!$isMainAdmin) {
                                    $pending = $pdo->prepare("SELECT id FROM team_change_requests WHERE target_team_id=? AND status='pending' LIMIT 1");
                                    $pending->execute([$id]);
                                    if ($pending->fetchColumn()) {
                                        $msg = 'An approval request for this employee is already pending.';
                                    } else {
                                        $payload = json_encode(['branch_id'=>$branchId,'full_name'=>$name,'position'=>$position,'reporting_abm_id'=>$abmId ?: null,'bank_name'=>$bankName,'account_holder'=>$accountHolder,'account_number'=>$accountNumber,'ifsc_code'=>$ifscCode,'bank_branch'=>$bankBranch], JSON_UNESCAPED_UNICODE);
                                        $rq = $pdo->prepare("INSERT INTO team_change_requests(target_team_id,branch_id,request_type,requested_by,payload_json) VALUES(?,?,'edit',?,?)");
                                        $rq->execute([$id,$myBranchId,(int)$_SESSION['uid'],$payload]);
                                        agilavetri_notify_main_admins($pdo, 'New Approval Request', 'Employee edit request: '.($name ?: 'Collection team member').' ('.$position.')', 'approval_requests.php');
                                        $msg = 'Edit request sent to Main Admin for approval. Current details remain unchanged until approval.';
                                        $editId = 0;
                                        $editTeam = null;
                                    }
                                } else {
                                    $q = $pdo->prepare('UPDATE collection_team SET branch_id=?,full_name=?,position=?,reporting_abm_id=?,bank_name=?,account_holder=?,account_number=?,ifsc_code=?,bank_branch=? WHERE id=?');
                                    $q->execute([$branchId,$name,$position,$abmId ?: null,$bankName,$accountHolder,$accountNumber,$ifscCode,$bankBranch,$id]);
                                    $msg = 'Collection team member updated.';
                                    $editId = 0;
                                    $editTeam = null;
                                }
                            } else {
                                if (!$isMainAdmin) {
                                    $duplicate = $pdo->prepare("SELECT id FROM team_change_requests WHERE branch_id=? AND request_type='create' AND status='pending' AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.full_name'))=? AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.position'))=? LIMIT 1");
                                    $duplicate->execute([$branchId,$name,$position]);
                                    if ($duplicate->fetchColumn()) {
                                        $msg = 'This employee is already waiting for Main Admin approval.';
                                    } else {
                                        $payload = json_encode(['branch_id'=>$branchId,'full_name'=>$name,'position'=>$position,'reporting_abm_id'=>$abmId ?: null,'bank_name'=>$bankName,'account_holder'=>$accountHolder,'account_number'=>$accountNumber,'ifsc_code'=>$ifscCode,'bank_branch'=>$bankBranch], JSON_UNESCAPED_UNICODE);
                                        $rq = $pdo->prepare("INSERT INTO team_change_requests(target_team_id,branch_id,request_type,requested_by,payload_json) VALUES(NULL,?,'create',?,?)");
                                        $rq->execute([$branchId,(int)$_SESSION['uid'],$payload]);
                                        $msg = 'New ABM / SO request sent to Main Admin. It will become selectable only after approval.';
                                    }
                                } else {
                                    $q = $pdo->prepare('INSERT INTO collection_team(branch_id,full_name,position,reporting_abm_id,bank_name,account_holder,account_number,ifsc_code,bank_branch) VALUES(?,?,?,?,?,?,?,?,?)');
                                    $q->execute([$branchId,$name,$position,$abmId ?: null,$bankName,$accountHolder,$accountNumber,$ifscCode,$bankBranch]);
                                    $msg = 'Collection team member added and is active.';
                                }
                            }
                        } catch (Throwable $e) {
                            $msg = 'Could not save this collection team member.';
                        }
                    }
                }
            }
        } elseif ($action === 'toggle') {
            $q = $pdo->prepare('SELECT id,branch_id FROM collection_team WHERE id=?');
            $q->execute([$id]); $target = $q->fetch();
            if (!$target || (!$isMainAdmin && (int)$target['branch_id'] !== $myBranchId)) {
                $msg = 'You cannot change this entry.';
            } elseif (!$isMainAdmin) {
                $pending = $pdo->prepare("SELECT id FROM team_change_requests WHERE target_team_id=? AND status='pending' LIMIT 1");
                $pending->execute([$id]);
                if ($pending->fetchColumn()) $msg = 'An approval request for this employee is already pending.';
                else {
                    $rq = $pdo->prepare("INSERT INTO team_change_requests(target_team_id,branch_id,request_type,requested_by) VALUES(?,?,'toggle',?)");
                    $rq->execute([$id,$myBranchId,(int)$_SESSION['uid']]);
                    agilavetri_notify_main_admins($pdo, 'New Approval Request', 'Employee status change request is waiting for approval.', 'approval_requests.php');
                    $msg = 'Status change request sent to Main Admin for approval.';
                }
            } else {
                $q = $pdo->prepare('UPDATE collection_team SET active=IF(active=1,0,1) WHERE id=?');
                $q->execute([$id]); $msg = 'Collection team status updated.';
            }
        } elseif ($action === 'delete') {
            $q = $pdo->prepare('SELECT id,branch_id,position,full_name FROM collection_team WHERE id=?');
            $q->execute([$id]); $target = $q->fetch();
            if (!$target || (!$isMainAdmin && (int)$target['branch_id'] !== $myBranchId)) {
                $msg = 'You cannot delete this entry.';
            } elseif (!$isMainAdmin) {
                $pending = $pdo->prepare("SELECT id FROM team_change_requests WHERE target_team_id=? AND status='pending' LIMIT 1");
                $pending->execute([$id]);
                if ($pending->fetchColumn()) $msg = 'An approval request for this employee is already pending.';
                else {
                    $rq = $pdo->prepare("INSERT INTO team_change_requests(target_team_id,branch_id,request_type,requested_by) VALUES(?,?,'delete',?)");
                    $rq->execute([$id,$myBranchId,(int)$_SESSION['uid']]);
                    agilavetri_notify_main_admins($pdo, 'New Approval Request', 'Employee delete request is waiting for approval.', 'approval_requests.php');
                    $msg = 'Delete request sent to Main Admin. The employee remains until approval.';
                }
            } else {
                $q = $pdo->prepare('SELECT COUNT(*) FROM collection_team WHERE reporting_abm_id=?');
                $q->execute([$id]);
                if ($q->fetchColumn() > 0) {
                    $msg = 'This ABM still has SO employees assigned. Reassign those SO employees before deleting the ABM.';
                } else {
                    $q = $pdo->prepare('DELETE FROM collection_team WHERE id=?');
                    $q->execute([$id]); $msg = 'Collection team member deleted.';
                }
            }
        }
    }
}

if ($editId) {
    $q = $pdo->prepare('SELECT * FROM collection_team WHERE id=?');
    $q->execute([$editId]); $editTeam = $q->fetch();
    if (!$editTeam || (!$isMainAdmin && (int)$editTeam['branch_id'] !== $myBranchId)) {
        $editTeam = null; $msg = 'Collection team entry not found or access denied.';
    }
}
$selectedBranch = $isMainAdmin ? (int)($_GET['branch_id'] ?? ($editTeam['branch_id'] ?? ($_POST['branch_id'] ?? 0))) : $myBranchId;
// The list filter must start blank until a branch is explicitly selected.
$listBranchId = ($isMainAdmin || $isBranchHead) ? (int)($_GET['branch_id'] ?? 0) : $myBranchId;
if ($editTeam && !$isMainAdmin) $selectedBranch = $myBranchId;

if ($isMainAdmin) {
    $allAbms = $pdo->query("SELECT id,branch_id,full_name FROM collection_team WHERE position='ABM' AND active=1 ORDER BY full_name")->fetchAll();
} else {
    $abmList = $pdo->prepare("SELECT id,branch_id,full_name FROM collection_team WHERE position='ABM' AND active=1 AND branch_id=? ORDER BY full_name");
    $abmList->execute([$myBranchId]);
    $allAbms = $abmList->fetchAll();
}
$abmQuery = $pdo->prepare("SELECT id,full_name FROM collection_team WHERE branch_id=? AND position='ABM' AND active=1 ORDER BY full_name");
$abmQuery->execute([$selectedBranch]); $abms = $abmQuery->fetchAll();

$listSql = "SELECT t.*,b.branch_name,b.branch_code,a.full_name AS abm_name
            FROM collection_team t JOIN branches b ON b.id=t.branch_id
            LEFT JOIN collection_team a ON a.id=t.reporting_abm_id";
$params = [];
if ($isBranchHead) { $listSql .= ' WHERE t.branch_id IN ('.($assignedIds ? implode(',',array_map('intval',$assignedIds)) : '0').')'; } elseif (!$isMainAdmin) { $listSql .= ' WHERE t.branch_id=?'; $params[] = $myBranchId; }
elseif ($isMainAdmin || $isBranchHead) { if ($listBranchId > 0) { $listSql .= ' WHERE t.branch_id=?'; $params[] = $listBranchId; } else { $listSql .= ' WHERE 1=0'; } }
$listSql .= " ORDER BY FIELD(t.position,'ABM','SO','GM','RM','CMO','Director'),t.full_name";
$q = $pdo->prepare($listSql); $q->execute($params); $team = $q->fetchAll();

/* Active login users are also valid collection persons.  Keep the existing
   collection_team records untouched, but show branch users (especially Admin/BM)
   in this directory automatically so they can be used for billing without a
   second manual entry.  payment.php also reads these users as a fallback. */
try {
    $userSql = "SELECT u.id,u.full_name,u.position,u.branch_id,u.active,
                       b.branch_name,b.branch_code
                FROM users u
                JOIN branches b ON b.id=u.branch_id
                WHERE u.active=1 AND u.branch_id IS NOT NULL
                  AND u.position IN ('SO','ABM','Admin','OA','BM','GM','RM','CMO','Director')";
    $userParams = [];
    if ($isBranchHead) {
        $userSql .= ' AND u.branch_id IN ('.($assignedIds ? implode(',',array_map('intval',$assignedIds)) : '0').')';
    } elseif (!$isMainAdmin) {
        $userSql .= ' AND u.branch_id=?';
        $userParams[] = $myBranchId;
    } elseif ($listBranchId > 0) {
        $userSql .= ' AND u.branch_id=?';
        $userParams[] = $listBranchId;
    } else {
        $userSql .= ' AND 1=0';
    }
    $userSql .= ' ORDER BY u.full_name';
    $uq = $pdo->prepare($userSql);
    $uq->execute($userParams);
    $loginUsers = $uq->fetchAll(PDO::FETCH_ASSOC);
    $existingKeys = [];
    foreach ($team as $t) {
        $existingKeys[(int)$t['branch_id'].'|'.mb_strtolower(trim((string)$t['full_name'])).'|'.strtoupper(trim((string)$t['position']))] = true;
    }
    foreach ($loginUsers as $u) {
        $key = (int)$u['branch_id'].'|'.mb_strtolower(trim((string)$u['full_name'])).'|'.strtoupper(trim((string)$u['position']));
        if (isset($existingKeys[$key])) continue;
        $team[] = [
            'id' => -((int)$u['id']),
            'branch_id' => (int)$u['branch_id'],
            'full_name' => $u['full_name'],
            'position' => $u['position'],
            'reporting_abm_id' => null,
            'abm_name' => '',
            'bank_name' => '',
            'account_holder' => '',
            'account_number' => '',
            'ifsc_code' => '',
            'bank_branch' => '',
            'active' => 1,
            'branch_name' => $u['branch_name'],
            'branch_code' => $u['branch_code'],
            '_login_user' => true,
            '_username' => '',
        ];
    }
    usort($team, function($a,$b){
        $order = ['ABM'=>1,'SO'=>2,'Admin'=>3,'OA'=>4,'BM'=>5,'GM'=>6,'RM'=>7,'CMO'=>8,'Director'=>9];
        return (($order[$a['position']] ?? 99) <=> ($order[$b['position']] ?? 99)) ?: strcasecmp((string)$a['full_name'],(string)$b['full_name']);
    });
} catch (Throwable $e) {
    // Older installations without the expected users hierarchy continue to work.
}

$title = 'ABM & SO Directory';
require 'header.php';
?>
<div class="grid">
<section class="card">
<h1><?=$editTeam ? 'Edit Collection Team Member' : 'Add ABM / SO / Staff Name'?></h1>
<p class="hint">இந்த பட்டியல் billing collection-க்கானது. Username / password login account உருவாக்கப்படாது.</p>
<p class="hint"><b>Billing:</b> Active Admin / BM / OA / ABM / SO / other allowed branch login users are automatically available as Collection Person in New Payment / Bill. They do not need to be added twice.</p>
<?php if (!$isMainAdmin): ?><p class="hint">புதிய ABM / SO சேர்ப்பதும், Edit, Delete, Activate அல்லது Deactivate செய்வதும் Main Admin approval கிடைத்த பிறகே செயல்படும்.</p><?php endif; ?>
<?php if ($msg !== ''): ?><p class="<?=stripos($msg,'cannot') !== false || stripos($msg,'Could not') !== false || stripos($msg,'Select') !== false || stripos($msg,'Enter') ? 'error' : 'success'?>"><?=e($msg)?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="team_action" value="save">
<input type="hidden" name="id" value="<?=e($editTeam['id'] ?? 0)?>">
<label>Collection person name *<input name="full_name" required maxlength="150" value="<?=e($editTeam['full_name'] ?? '')?>" placeholder="Enter employee name"></label>
<?php if ($isMainAdmin): ?>
<label>Branch *<select name="branch_id" required><option value="">Select branch</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)($editTeam['branch_id'] ?? $selectedBranch)===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label>
<?php else: ?><input type="hidden" name="branch_id" value="<?=$myBranchId?>"><p><b>Branch:</b> <?=e($_SESSION['branch_name'] ?? 'Your branch')?></p><?php endif; ?>
<label>Position *<select name="position" id="team-position" required><option value="">Select position</option><?php foreach($positions as $p): ?><option value="<?=e($p)?>" <?=($editTeam['position'] ?? '')===$p?'selected':''?>><?=e($p)?></option><?php endforeach; ?></select></label>
<div id="team-abm-wrap" class="team-abm-panel"><label>Reporting ABM *<select name="reporting_abm_id" id="team-abm"><option value="">Select ABM</option><?php foreach($abms as $a): ?><option value="<?=$a['id']?>" <?=((int)($editTeam['reporting_abm_id'] ?? 0)===(int)$a['id'])?'selected':''?>><?=e($a['full_name'])?></option><?php endforeach; ?></select></label><p class="hint">SO-க்கு அதே branch-ல் உள்ள Active ABM-ஐ தேர்வு செய்யவும். SO select செய்தால் இந்த option காட்டப்படும்.</p></div>
<h3>Bank Account Details (All fields compulsory)</h3>
<label>Bank name *<input name="bank_name" required maxlength="150" value="<?=e($editTeam['bank_name'] ?? '')?>" placeholder="Enter bank name"></label>
<label>Account holder name *<input name="account_holder" required maxlength="150" value="<?=e($editTeam['account_holder'] ?? '')?>" placeholder="As per bank records"></label>
<label>Account number *<input name="account_number" required maxlength="50" inputmode="numeric" value="<?=e($editTeam['account_number'] ?? '')?>" placeholder="Enter account number"></label>
<label>IFSC code *<input name="ifsc_code" required maxlength="20" pattern="[A-Za-z]{4}0[A-Za-z0-9]{6}" value="<?=e($editTeam['ifsc_code'] ?? '')?>" placeholder="e.g. SBIN0001234"></label>
<label>Bank branch *<input name="bank_branch" required maxlength="150" value="<?=e($editTeam['bank_branch'] ?? '')?>" placeholder="Enter bank branch"></label>
<button type="submit"><?=$editTeam ? 'Update Team Member' : 'Add to Collection List'?></button>
<?php if($editTeam): ?> <a class="button" href="team.php">Cancel</a><?php endif; ?>
</form>
</section>
<section class="card">
<h2>ABM & SO List</h2>
<?php if($isMainAdmin || $isBranchHead): ?><form method="get"><label>Filter branch<select name="branch_id" onchange="this.form.submit()"><option value="">Select branch</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=($listBranchId===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label></form><?php endif; ?>
<div class="scroll"><table><tr><th>Name</th><th>Position</th><th>Reporting ABM</th><th>Branch</th><th>Bank Details</th><th>Status</th><th>Actions</th></tr>
<?php foreach($team as $t): ?><tr>
<td><?=e($t['full_name'])?></td>
<td><?=e($t['position'])?><?php if(!empty($t['_login_user'])): ?> <span class="login-user-badge">Login User</span><?php endif; ?></td>
<td><?=e($t['position']==='SO' ? ($t['abm_name'] ?: '-') : '-')?></td>
<td><?=e($t['branch_name'].' ('.$t['branch_code'].')')?></td>
<td><?=!empty($t['_login_user']) ? '<span class="billing-ready">Available for Billing</span>' : e(($t['bank_name'] ?? '').' / '.($t['account_holder'] ?? '').' / A/c: '.($t['account_number'] ?? '').' / IFSC: '.($t['ifsc_code'] ?? '').' / '.($t['bank_branch'] ?? ''))?></td>
<td><?=!empty($t['active'])?'Active':'Inactive'?></td>
<td><?php if(!empty($t['_login_user'])): ?><span class="auto-billing-note">Auto available in New Payment / Bill</span><?php else: ?>
<a href="team.php?edit_team=<?=$t['id']?>&branch_id=<?=$selectedBranch?>">Edit</a>
<form method="post" class="inline-form" onsubmit="return confirm('Submit status change request / change status?')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="team_action" value="toggle"><input type="hidden" name="id" value="<?=$t['id']?>"><button type="submit"><?=!empty($t['active'])?($isMainAdmin?'Deactivate':'Request Deactivate'):($isMainAdmin?'Activate':'Request Activate')?></button></form>
<form method="post" class="inline-form" onsubmit="return confirm('Request deletion / delete this collection team name? Historical bill details are kept.')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="team_action" value="delete"><input type="hidden" name="id" value="<?=$t['id']?>"><button type="submit" class="danger"><?=$isMainAdmin ? "Delete" : "Request Delete"?></button></form>
<?php endif; ?></td></tr>
<?php endforeach; ?><?php if(!$team): ?><tr><td colspan="7">No collection team members added for this branch yet.</td></tr><?php endif; ?>
</table></div>
</section>
</div>
<style>.inline-form{display:inline-block;margin:0 0 0 4px}.inline-form button.danger{background:#c62828;color:#fff;border:0;border-radius:5px;padding:6px 9px;cursor:pointer}.inline-form button.danger:hover{background:#9f1d1d}.team-abm-panel{padding:12px 14px;margin:10px 0 16px;border:1px solid #b9d7ff;border-radius:8px;background:#f3f8ff}.team-abm-panel label{display:block}.team-abm-panel select{width:100%;box-sizing:border-box}.login-user-badge{display:inline-block;margin-left:5px;padding:2px 6px;border-radius:999px;background:#e0f2fe;color:#0369a1;font-size:9px;font-weight:700}.billing-ready{display:inline-block;padding:3px 7px;border-radius:999px;background:#dcfce7;color:#166534;font-weight:700;font-size:10px}.auto-billing-note{display:inline-block;color:#166534;font-size:10px;font-weight:700}</style>
<script>
const allTeamAbms = <?=json_encode(array_map(fn($a)=>['id'=>(int)$a['id'],'branch'=>(int)$a['branch_id'],'name'=>$a['full_name']],$allAbms),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
function refreshTeamAbms(){
 const branch=document.querySelector('form input[name="branch_id"]') || document.querySelector('form select[name="branch_id"]');
 const branchId=branch?parseInt(branch.value||'0',10):<?= (int)$myBranchId ?>;
 const select=document.getElementById('team-abm');
 const previous=select.value || String(<?= (int)($editTeam['reporting_abm_id'] ?? 0) ?>);
 select.innerHTML='<option value="">Select ABM</option>';
 allTeamAbms.filter(a=>a.branch===branchId).forEach(a=>{const opt=document.createElement('option');opt.value=String(a.id);opt.textContent=a.name;if(String(a.id)===previous)opt.selected=true;select.appendChild(opt);});
}
function teamPositionToggle(){const so=document.getElementById('team-position').value==='SO';const wrap=document.getElementById('team-abm-wrap');const select=document.getElementById('team-abm');wrap.style.display=so?'block':'none';select.required=so;if(!so)select.value='';}
const teamBranchSelect=document.querySelector('form select[name="branch_id"]');if(teamBranchSelect)teamBranchSelect.addEventListener('change',()=>{refreshTeamAbms();teamPositionToggle();});
document.getElementById('team-position').addEventListener('change',teamPositionToggle);refreshTeamAbms();teamPositionToggle();
</script>
<?php require 'footer.php'; ?>
