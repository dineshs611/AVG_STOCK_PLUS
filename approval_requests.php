<?php
require_once __DIR__ . '/config.php';
login_required();
$isMainAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$assignedIds = $isBranchHead ? assigned_branch_ids() : [];
if (!$isMainAdmin && !$isBranchHead) { http_response_code(403); exit('Main Admin or Branch Head access required.'); }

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

$msg = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $requestId = (int)($_POST['request_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    $note = trim((string)($_POST['review_note'] ?? ''));
    if (!$requestId || !in_array($decision, ['approve','reject'], true)) {
        $error = 'Invalid approval request.';
    } else {
        try {
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT * FROM team_change_requests WHERE id=? AND status='pending' FOR UPDATE");
            $q->execute([$requestId]);
            $request = $q->fetch();
            if (!$request) {
                throw new RuntimeException('This request has already been reviewed or no longer exists.');
            }
            if ($isBranchHead && !in_array((int)$request['branch_id'], $assignedIds, true)) throw new RuntimeException('This request belongs to a branch not assigned to you.');
            if ($decision === 'reject') {
                $q = $pdo->prepare("UPDATE team_change_requests SET status='rejected', reviewed_by=?, reviewed_at=NOW(), review_note=? WHERE id=? AND status='pending'");
                $q->execute([(int)$_SESSION['uid'], $note ?: 'Rejected by Main Admin.', $requestId]);
                $pdo->commit();
                $msg = 'Request rejected. The existing employee details were not changed.';
            } else {
                $payload = json_decode((string)$request['payload_json'], true);
                if ($request['request_type'] === 'create') {
                    if (!is_array($payload)) throw new RuntimeException('The saved new employee request is invalid.');
                    $name = trim((string)($payload['full_name'] ?? ''));
                    $position = trim((string)($payload['position'] ?? ''));
                    $branchId = (int)($payload['branch_id'] ?? 0);
                    $abmId = !empty($payload['reporting_abm_id']) ? (int)$payload['reporting_abm_id'] : null;
                    $allowedPositions = ['SO','ABM','OA','BM','GM','RM','CMO','Director','Admin'];
                    if ($name === '' || !in_array($position, $allowedPositions, true) || $branchId !== (int)$request['branch_id']) {
                        throw new RuntimeException('The proposed name, position or branch is invalid.');
                    }
                    if ($position === 'SO') {
                        if (!$abmId) throw new RuntimeException('An SO must be assigned to an approved ABM before approval.');
                        $check = $pdo->prepare("SELECT id FROM collection_team WHERE id=? AND branch_id=? AND position='ABM' AND active=1");
                        $check->execute([$abmId,$branchId]);
                        if (!$check->fetchColumn()) throw new RuntimeException('The selected ABM is no longer active in this branch.');
                    } else { $abmId = null; }
                    $bankName = trim((string)($payload['bank_name'] ?? ''));
                    $accountHolder = trim((string)($payload['account_holder'] ?? ''));
                    $accountNumber = trim((string)($payload['account_number'] ?? ''));
                    $ifscCode = trim((string)($payload['ifsc_code'] ?? ''));
                    $bankBranch = trim((string)($payload['bank_branch'] ?? ''));
                    $q = $pdo->prepare('INSERT INTO collection_team(branch_id,full_name,position,reporting_abm_id,bank_name,account_holder,account_number,ifsc_code,bank_branch,active) VALUES(?,?,?,?,?,?,?,?,?,1)');
                    $q->execute([$branchId,$name,$position,$abmId,$bankName,$accountHolder,$accountNumber,$ifscCode,$bankBranch]);
                    $msg = 'New '.$position.' request approved. The employee is now active and selectable.';
                } else {
                    $q = $pdo->prepare('SELECT * FROM collection_team WHERE id=? FOR UPDATE');
                    $q->execute([(int)$request['target_team_id']]);
                    $target = $q->fetch();
                    if (!$target || (int)$target['branch_id'] !== (int)$request['branch_id']) {
                        throw new RuntimeException('The employee record is missing or no longer belongs to the requested branch.');
                    }

                if ($request['request_type'] === 'edit') {
                    $payload = json_decode((string)$request['payload_json'], true);
                    if (!is_array($payload)) throw new RuntimeException('The saved edit request is invalid.');
                    $name = trim((string)($payload['full_name'] ?? ''));
                    $position = trim((string)($payload['position'] ?? ''));
                    $branchId = (int)($payload['branch_id'] ?? 0);
                    $abmId = !empty($payload['reporting_abm_id']) ? (int)$payload['reporting_abm_id'] : null;
                    $allowedPositions = ['SO','ABM','OA','BM','GM','RM','CMO','Director','Admin'];
                    if ($name === '' || !in_array($position, $allowedPositions, true) || $branchId !== (int)$request['branch_id']) {
                        throw new RuntimeException('The proposed name, position or branch is invalid.');
                    }
                    if ($position === 'SO') {
                        if (!$abmId) throw new RuntimeException('An SO must be assigned to an ABM before approval.');
                        $check = $pdo->prepare("SELECT id FROM collection_team WHERE id=? AND branch_id=? AND position='ABM' AND active=1");
                        $check->execute([$abmId, $branchId]);
                        if (!$check->fetchColumn()) throw new RuntimeException('The selected ABM is no longer active in this branch.');
                    } else {
                        $abmId = null;
                    }
                    $bankName = trim((string)($payload['bank_name'] ?? ''));
                    $accountHolder = trim((string)($payload['account_holder'] ?? ''));
                    $accountNumber = trim((string)($payload['account_number'] ?? ''));
                    $ifscCode = trim((string)($payload['ifsc_code'] ?? ''));
                    $bankBranch = trim((string)($payload['bank_branch'] ?? ''));
                    $q = $pdo->prepare('UPDATE collection_team SET full_name=?,position=?,reporting_abm_id=?,bank_name=?,account_holder=?,account_number=?,ifsc_code=?,bank_branch=? WHERE id=? AND branch_id=?');
                    $q->execute([$name,$position,$abmId,$bankName,$accountHolder,$accountNumber,$ifscCode,$bankBranch,(int)$target['id'],$branchId]);
                    $msg = 'Edit request approved and employee details updated.';
                } elseif ($request['request_type'] === 'delete') {
                    $q = $pdo->prepare('SELECT COUNT(*) FROM collection_team WHERE reporting_abm_id=?');
                    $q->execute([(int)$target['id']]);
                    if ((int)$q->fetchColumn() > 0) {
                        throw new RuntimeException('This ABM still has SO employees assigned. Reassign those SO employees before approving deletion.');
                    }
                    $q = $pdo->prepare('DELETE FROM collection_team WHERE id=? AND branch_id=?');
                    $q->execute([(int)$target['id'],(int)$request['branch_id']]);
                    $msg = 'Delete request approved. The collection team member was deleted.';
                } elseif ($request['request_type'] === 'toggle') {
                    $q = $pdo->prepare('UPDATE collection_team SET active=IF(active=1,0,1) WHERE id=? AND branch_id=?');
                    $q->execute([(int)$target['id'],(int)$request['branch_id']]);
                    $msg = 'Status-change request approved.';
                }
                }
                $q = $pdo->prepare("UPDATE team_change_requests SET status='approved', reviewed_by=?, reviewed_at=NOW(), review_note=? WHERE id=? AND status='pending'");
                $q->execute([(int)$_SESSION['uid'], $note ?: 'Approved by Main Admin.', $requestId]);
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not process this request. Please check server error logs.';
        }
    }
}

$filter = $_GET['status'] ?? 'pending';
if (!in_array($filter, ['pending','approved','rejected','all'], true)) $filter = 'pending';
$sql = "SELECT r.*, b.branch_name, b.branch_code, requester.full_name AS requester_name,
               t.full_name AS current_name, t.position AS current_position
        FROM team_change_requests r
        LEFT JOIN branches b ON b.id=r.branch_id
        LEFT JOIN users requester ON requester.id=r.requested_by
        LEFT JOIN collection_team t ON t.id=r.target_team_id";
$params = [];
if ($isBranchHead) { $sql .= ' WHERE r.branch_id IN ('.($assignedIds ? implode(',',array_map('intval',$assignedIds)) : '0').')'; }
if ($filter !== 'all') { $sql .= ($isBranchHead ? ' AND ' : ' WHERE ') . 'r.status=?'; $params[] = $filter; }
$sql .= " ORDER BY (r.status='pending') DESC, r.requested_at DESC, r.id DESC LIMIT 300";
$q = $pdo->prepare($sql);
$q->execute($params);
$requests = $q->fetchAll();

$title = 'ABM / SO Approval Requests';
require __DIR__ . '/header.php';
?>
<section class="card">
  <h1>ABM / SO Approval Requests</h1>
  <p class="hint">Branch Head can review requests only for assigned branches. New ABM / SO additions, edits, deletes and status changes are applied only after approval. New employees become active/selectable only after approval.</p>
  <?php if ($msg): ?><p class="success"><?=e($msg)?></p><?php endif; ?>
  <?php if ($error): ?><p class="error"><?=e($error)?></p><?php endif; ?>
  <form method="get" class="filter-row">
    <label>Status
      <select name="status" onchange="this.form.submit()">
        <?php foreach (['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','all'=>'All requests'] as $value=>$label): ?>
          <option value="<?=e($value)?>" <?=$filter===$value?'selected':''?>><?=e($label)?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </form>
  <div class="scroll"><table>
    <tr><th>Requested</th><th>Branch</th><th>Employee</th><th>Request</th><th>Requested by</th><th>Proposed changes</th><th>Status</th><th>Review</th></tr>
    <?php foreach ($requests as $r): ?>
      <?php
        $typeLabels = ['create'=>'Add new ABM / SO','edit'=>'Edit','delete'=>'Delete','toggle'=>'Activate / Deactivate'];
        $proposed = '';
        if (in_array($r['request_type'], ['create','edit'], true)) {
            $p = json_decode((string)$r['payload_json'], true) ?: [];
            $proposed = 'Name: '.(string)($p['full_name'] ?? '').' | Position: '.(string)($p['position'] ?? '');
            if (!empty($p['bank_name']) || !empty($p['account_number'])) {
                $proposed .= ' | Bank: '.(string)($p['bank_name'] ?? '').' | Account holder: '.(string)($p['account_holder'] ?? '').' | Account no: '.(string)($p['account_number'] ?? '').' | IFSC: '.(string)($p['ifsc_code'] ?? '').' | Bank branch: '.(string)($p['bank_branch'] ?? '');
            }
            if ($r['request_type'] === 'create') $proposed = 'Create new employee — '.$proposed;
            if (!empty($p['reporting_abm_id'])) {
                $aq = $pdo->prepare('SELECT full_name FROM collection_team WHERE id=?');
                $aq->execute([(int)$p['reporting_abm_id']]);
                $proposed .= ' | ABM: '.((string)$aq->fetchColumn() ?: 'Unavailable');
            }
        } elseif ($r['request_type'] === 'delete') $proposed = 'Delete this collection team entry';
        else $proposed = 'Change active status';
      ?>
      <tr>
        <td><?=e(date('d M Y h:i A', strtotime($r['requested_at'])))?></td>
        <td><?=e(($r['branch_name'] ?? 'Unknown').' ('.($r['branch_code'] ?? '').')')?></td>
        <td><?php $rp = json_decode((string)$r['payload_json'], true) ?: []; echo e($r['current_name'] ?? ($r['request_type']==='create' ? ($rp['full_name'] ?? '[New employee]') : '[Employee deleted]')); ?><?=!empty($r['current_position'])?' — '.e($r['current_position']):(!empty($rp['position'])?' — '.e($rp['position']):'')?></td>
        <td><?=e($typeLabels[$r['request_type']] ?? $r['request_type'])?></td>
        <td><?=e($r['requester_name'] ?? ('User #'.$r['requested_by']))?></td>
        <td><?=e($proposed)?></td>
        <td><span class="badge"><?=e(ucfirst($r['status']))?></span><?php if ($r['review_note']): ?><small><?=e($r['review_note'])?></small><?php endif; ?></td>
        <td>
          <?php if ($r['status'] === 'pending'): ?>
            <form method="post" class="approval-form">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="request_id" value="<?=(int)$r['id']?>">
              <input name="review_note" maxlength="500" placeholder="Optional note">
              <button type="submit" name="decision" value="approve" onclick="return confirm('Approve this request?')">Approve</button>
              <button type="submit" name="decision" value="reject" class="danger" onclick="return confirm('Reject this request?')">Reject</button>
            </form>
          <?php else: ?><small><?=e($r['reviewed_at'] ? date('d M Y h:i A', strtotime($r['reviewed_at'])) : '')?></small><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$requests): ?><tr><td colspan="8">No requests found.</td></tr><?php endif; ?>
  </table></div>
</section>
<style>
.filter-row{display:flex;gap:12px;align-items:end;margin:16px 0}.filter-row label{max-width:260px}
.approval-form{display:grid;gap:6px;min-width:150px}.approval-form input{min-width:140px;padding:7px;border:1px solid #ccd7e8;border-radius:6px}
.approval-form button{padding:7px 10px}.approval-form .danger{background:#b91c1c;color:#fff}
.badge{display:inline-block;padding:4px 8px;border-radius:10px;background:#e7eef9;font-size:12px;font-weight:700}
td small{display:block;color:#64748b;margin-top:4px}
</style>
<?php require __DIR__ . '/footer.php'; ?>
