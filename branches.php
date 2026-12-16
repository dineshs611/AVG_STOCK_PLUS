<?php
require_once 'config.php';
login_required();

$title = 'Branches';
$msg = '';
$err = '';

$isMainAdmin = function_exists('is_main_admin')
    ? is_main_admin()
    : (($_SESSION['role'] ?? '') === 'admin' || ($_SESSION['role'] ?? '') === 'main_admin');
$isBranchAdmin = (($_SESSION['role'] ?? '') === 'branch_admin');
$currentBranchId = (int)($_SESSION['branch_id'] ?? 0);

try {
    $cols=$pdo->query("SHOW COLUMNS FROM branches")->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('alternate_phone',$cols,true)) $pdo->exec("ALTER TABLE branches ADD COLUMN alternate_phone VARCHAR(30) NULL AFTER phone");
} catch(Throwable $ignored) {}

function branch_post_value(string $key): string {
    return trim((string)($_POST[$key] ?? ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('check_csrf')) {
        check_csrf();
    }

    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'save') {
            $name = branch_post_value('branch_name');
            $code = strtoupper(branch_post_value('branch_code'));
            $address = branch_post_value('address');
            $phone = branch_post_value('phone');
            $alternatePhone = branch_post_value('alternate_phone');

            if ($name === '' || $code === '') {
                throw new RuntimeException('Branch name and branch code are required.');
            }

            if (!$isMainAdmin && !$isBranchAdmin) {
                throw new RuntimeException('You do not have permission to manage branches.');
            }

            if ($id > 0) {
                $check = $pdo->prepare('SELECT id FROM branches WHERE id = ? LIMIT 1');
                $check->execute([$id]);
                $existing = $check->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    throw new RuntimeException('Branch not found.');
                }
                if (!$isMainAdmin && (int)$existing['id'] !== $currentBranchId) {
                    throw new RuntimeException('You can only edit your assigned branch.');
                }

                $sql = 'UPDATE branches SET branch_name = ?, branch_code = ?, address = ?, phone = ?, alternate_phone = ? WHERE id = ?';
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$name, $code, $address, $phone, $alternatePhone, $id]);
                header('Location: branches.php?updated=1');
                exit;
            }

            if (!$isMainAdmin) {
                throw new RuntimeException('Only Main Admin can add a branch.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO branches (branch_name, branch_code, address, phone, alternate_phone, active) VALUES (?, ?, ?, ?, ?, 1)'
            );
            $stmt->execute([$name, $code, $address, $phone, $alternatePhone]);
            header('Location: branches.php?added=1');
            exit;
        }

        if ($action === 'delete') {
            if (!$isMainAdmin) throw new RuntimeException('Only Main Admin can delete a branch.');
            $q=$pdo->prepare('SELECT id FROM branches WHERE id=? LIMIT 1'); $q->execute([$id]);
            if(!$q->fetchColumn()) throw new RuntimeException('Branch not found.');
            $linked=[];
            foreach(['users','payments','bills','product_sales','product_requests','branch_head_assignments'] as $table){
                try{
                    if($pdo->query('SHOW TABLES LIKE '.$pdo->quote($table))->fetchColumn()){
                        $c=$pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE branch_id=?"); $c->execute([$id]);
                        if((int)$c->fetchColumn()>0) $linked[]=$table;
                    }
                }catch(Throwable $ignored){}
            }
            if($linked) throw new RuntimeException('Branch has linked records ('.implode(', ',$linked).'). Deactivate it instead to preserve history.');
            $q=$pdo->prepare('DELETE FROM branches WHERE id=?'); $q->execute([$id]);
            header('Location: branches.php?deleted=1'); exit;
        }

        if ($action === 'toggle') {
            if (!$isMainAdmin && !$isBranchAdmin) {
                throw new RuntimeException('You do not have permission to change branch status.');
            }
            $stmt = $pdo->prepare('SELECT id, active FROM branches WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $branch = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$branch) {
                throw new RuntimeException('Branch not found.');
            }
            if (!$isMainAdmin && $id !== $currentBranchId) {
                throw new RuntimeException('You can only manage your assigned branch.');
            }
            $newStatus = ((int)($branch['active'] ?? 0) === 1) ? 0 : 1;
            $stmt = $pdo->prepare('UPDATE branches SET active = ? WHERE id = ?');
            $stmt->execute([$newStatus, $id]);
            header('Location: branches.php?status=' . ($newStatus ? 'activated' : 'deactivated'));
            exit;
        }
    } catch (Throwable $e) {
        // Keep the page usable without exposing database credentials or stack traces.
        $err = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Could not save branch. Check that the branches table has branch_name, branch_code, address, phone and active columns, and that branch code is unique.';
    }
}

$edit = null;
$editId = (int)($_GET['edit'] ?? 0);
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM branches WHERE id = ? LIMIT 1');
    $stmt->execute([$editId]);
    $edit = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($edit && !$isMainAdmin && (!$isBranchAdmin || $editId !== $currentBranchId)) {
        $edit = null;
        $err = 'You do not have permission to edit this branch.';
    }
}

$branchSearch = trim((string)($_GET['q'] ?? ''));
if ($isMainAdmin) {
    $sql='SELECT * FROM branches'; $params=[];
    if($branchSearch!==''){ $sql.=' WHERE branch_name LIKE ? OR branch_code LIKE ? OR address LIKE ? OR phone LIKE ? OR alternate_phone LIKE ?'; $like='%'.$branchSearch.'%'; $params=[$like,$like,$like,$like,$like]; }
    $sql.=' ORDER BY branch_name'; $stmt=$pdo->prepare($sql); $stmt->execute($params); $branches=$stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($isBranchAdmin && $currentBranchId > 0) {
    $stmt=$pdo->prepare('SELECT * FROM branches WHERE id=? ORDER BY branch_name'); $stmt->execute([$currentBranchId]); $branches=$stmt->fetchAll(PDO::FETCH_ASSOC);
} else { $branches=[]; }

require 'header.php';
?>
<style>
.branch-grid{display:grid;grid-template-columns:minmax(280px,1fr) minmax(360px,1fr);gap:16px;align-items:stretch}
.branch-card{background:#fff;border:1px solid #e0e9f7;border-radius:14px;padding:18px;box-shadow:0 5px 18px rgba(20,60,120,.06);min-width:0}
.branch-card h1,.branch-card h2{margin:0 0 16px;color:#102b50}
.branch-form label{display:block;font-weight:650;font-size:13px;margin:12px 0;color:#17365d}
.branch-form input,.branch-form textarea{display:block;width:100%;box-sizing:border-box;margin-top:6px;border:1px solid #cbdaf0;border-radius:7px;padding:11px 12px;font:inherit;background:#fff}
.branch-form textarea{min-height:76px;resize:vertical}
.branch-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.branch-btn{display:inline-block;border:0;border-radius:7px;padding:9px 13px;background:#0877df;color:#fff!important;text-decoration:none;cursor:pointer;font-weight:700;font-size:13px}
.branch-btn.secondary{background:#e9f2ff;color:#0759ae!important}
.branch-btn.danger{background:#dc3545}
.branch-table-wrap{overflow-x:auto}
.branch-table{width:100%;border-collapse:collapse;font-size:13px}
.branch-table th{background:#eff4fc;color:#29466b;text-align:left;padding:11px 9px;white-space:nowrap}
.branch-table td{padding:11px 9px;border-bottom:1px solid #e7edf6;vertical-align:top}
.branch-muted{color:#71829a;font-size:12px}
.branch-status{display:inline-block;padding:4px 8px;border-radius:20px;font-size:11px;font-weight:700;background:#e3f8eb;color:#087b43}
.branch-status.off{background:#fff0f0;color:#b42332}
.branch-alert{padding:11px 13px;border-radius:8px;margin:0 0 14px}
.branch-alert.ok{background:#e8f8ee;color:#126b3a}
.branch-alert.err{background:#fff0f0;color:#a51f2d}
@media(max-width:900px){.branch-grid{grid-template-columns:1fr}}
</style>

<?php if (isset($_GET['added'])): ?><p class="branch-alert ok">Branch added successfully.</p><?php endif; ?>
<?php if (isset($_GET['updated'])): ?><p class="branch-alert ok">Branch updated successfully.</p><?php endif; ?>
<?php if (isset($_GET['deleted'])): ?><p class="branch-alert ok">Branch deleted successfully.</p><?php endif; ?>
<?php if (isset($_GET['status'])): ?><p class="branch-alert ok">Branch status <?=e((string)$_GET['status'])?>.</p><?php endif; ?>
<?php if ($msg !== ''): ?><p class="branch-alert ok"><?=e($msg)?></p><?php endif; ?>
<?php if ($err !== ''): ?><p class="branch-alert err"><?=e($err)?></p><?php endif; ?>

<div class="branch-grid">
  <?php if ($isMainAdmin || $isBranchAdmin): ?>
  <section class="branch-card">
    <h1><?= $edit ? 'Edit Branch' : 'Add Branch' ?></h1>
    <form class="branch-form" method="post">
      <input type="hidden" name="csrf" value="<?=e(function_exists('csrf') ? csrf() : '')?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?=e((string)($edit['id'] ?? 0))?>">
      <label>Branch name
        <input name="branch_name" required maxlength="120" value="<?=e((string)($edit['branch_name'] ?? ''))?>" placeholder="e.g. Ambur">
      </label>
      <label>Branch code
        <input name="branch_code" required maxlength="30" value="<?=e((string)($edit['branch_code'] ?? ''))?>" placeholder="e.g. AMB">
      </label>
      <label>Address
        <textarea name="address" placeholder="Full branch address"><?=e((string)($edit['address'] ?? ''))?></textarea>
      </label>
      <label>Phone
        <input name="phone" type="tel" maxlength="30" value="<?=e((string)($edit['phone'] ?? ''))?>" placeholder="Branch contact number">
      </label>
      <label>Alternate Mobile Number
        <input name="alternate_phone" type="tel" maxlength="30" value="<?=e((string)($edit['alternate_phone'] ?? ''))?>" placeholder="Alternate branch contact number">
      </label>
      <div class="branch-actions">
        <button class="branch-btn" type="submit"><?= $edit ? 'Save Changes' : 'Add Branch' ?></button>
        <?php if ($edit): ?><a class="branch-btn secondary" href="branches.php">Cancel</a><?php endif; ?>
      </div>
    </form>
    <p class="branch-muted">Branch codes should be unique. Existing receipt numbers will not be changed.</p>
  </section>
  <?php endif; ?>

  <section class="branch-card">
    <h2>Branch list</h2>
    <?php if ($isMainAdmin): ?>
    <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0">
      <input type="search" name="q" value="<?=e($branchSearch)?>" placeholder="Search branch name, code, address or phone" style="flex:1;min-width:220px;padding:11px;border:1px solid #cbd5e1;border-radius:9px">
      <button class="branch-btn" type="submit">Search</button><a class="branch-btn secondary" href="branches.php">Clear</a>
    </form>
    <?php endif; ?>
    <div class="branch-table-wrap">
      <table class="branch-table">
        <thead><tr><th>Name / Address</th><th>Code</th><th>Phone</th><th>Alternate Mobile</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if (!$branches): ?>
          <tr><td colspan="6" class="branch-muted">No branches found.</td></tr>
        <?php else: foreach ($branches as $b): ?>
          <tr>
            <td><strong><?=e((string)($b['branch_name'] ?? ''))?></strong><br><span class="branch-muted"><?=e((string)($b['address'] ?? ''))?></span></td>
            <td><?=e((string)($b['branch_code'] ?? ''))?></td>
            <td><?=e((string)(($b['phone'] ?? '') !== '' ? $b['phone'] : '—'))?></td>
            <td><?=e((string)(($b['alternate_phone'] ?? '') !== '' ? $b['alternate_phone'] : '—'))?></td>
            <td><span class="branch-status <?=((int)($b['active'] ?? 0) === 1) ? '' : 'off'?>"><?=((int)($b['active'] ?? 0) === 1) ? 'Active' : 'Inactive'?></span></td>
            <td><div class="branch-actions">
              <?php if ($isMainAdmin || ($isBranchAdmin && (int)$b['id'] === $currentBranchId)): ?>
                <a class="branch-btn secondary" href="branches.php?edit=<?=(int)$b['id']?>">Edit</a>
                <form method="post" onsubmit="return confirm('Change this branch status?');">
                  <input type="hidden" name="csrf" value="<?=e(function_exists('csrf') ? csrf() : '')?>">
                  <input type="hidden" name="action" value="toggle">
                  <input type="hidden" name="id" value="<?=(int)$b['id']?>">
                  <button class="branch-btn <?=((int)($b['active'] ?? 0) === 1) ? 'danger' : ''?>" type="submit"><?=((int)($b['active'] ?? 0) === 1) ? 'Deactivate' : 'Activate'?></button>
                </form>
                <?php if ($isMainAdmin): ?>
                <form method="post" onsubmit="return confirm('Permanently delete this branch? Only branches without linked records can be deleted.');">
                  <input type="hidden" name="csrf" value="<?=e(function_exists('csrf') ? csrf() : '')?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?=(int)$b['id']?>">
                  <button class="branch-btn danger" type="submit">Delete</button>
                </form>
                <?php endif; ?>
              <?php else: ?><span class="branch-muted">View only</span><?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
<?php require 'footer.php'; ?>
