<?php require_once __DIR__ . '/config.php';
require_once __DIR__ . '/so_commission_helpers.php';login_required();
// Payment approval fields: existing bills stay approved; new Cash entries are pending.
try {
    $paymentColumns = $pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('payment_status', $paymentColumns, true)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN payment_status ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved' AFTER method");
    } else {
        $pdo->exec("ALTER TABLE payments MODIFY payment_status ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved'");
    }
    if (!in_array('approved_by', $paymentColumns, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN approved_by INT NULL");
    if (!in_array('approved_at', $paymentColumns, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN approved_at DATETIME NULL");
} catch (Throwable $schemaError) {
    // If the database user cannot alter tables, run cash_approval_migration.sql in phpMyAdmin.
}
$isBranchHead = (($_SESSION['role'] ?? '') === 'branch_head');
$assignedBranchIds = [];
if ($isBranchHead) {
    $assignmentQuery = $pdo->prepare('SELECT b.id FROM branch_head_assignments bha JOIN branches b ON b.id=bha.branch_id WHERE bha.user_id=? AND b.active=1 ORDER BY b.branch_name');
    $assignmentQuery->execute([(int)($_SESSION['uid'] ?? 0)]);
    $assignedBranchIds = array_map('intval', $assignmentQuery->fetchAll(PDO::FETCH_COLUMN));
}
$customers=$pdo->query('SELECT id,customer_code,customer_name,phone FROM customers ORDER BY customer_name')->fetchAll();$schemes=$pdo->query('SELECT * FROM schemes WHERE active=1 ORDER BY scheme_name')->fetchAll();
if (is_main_admin()) {
    $branches=$pdo->query('SELECT * FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();
} elseif ($isBranchHead) {
    if ($assignedBranchIds) {
        $placeholders = implode(',', array_fill(0, count($assignedBranchIds), '?'));
        $branchQuery = $pdo->prepare("SELECT * FROM branches WHERE active=1 AND id IN ($placeholders) ORDER BY branch_name");
        $branchQuery->execute($assignedBranchIds);
        $branches = $branchQuery->fetchAll();
    } else {
        $branches = [];
    }
} else {
    $branchId = (int)($_SESSION['branch_id'] ?? 0);
    $branchQuery = $pdo->prepare('SELECT * FROM branches WHERE active=1 AND id=? ORDER BY branch_name');
    $branchQuery->execute([$branchId]);
    $branches = $branchQuery->fetchAll();
}
$defaultBranchId = $isBranchHead ? (int)($branches[0]['id'] ?? 0) : (int)($_SESSION['branch_id'] ?? 0);
$pdo->exec("CREATE TABLE IF NOT EXISTS collection_team (
    id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    position VARCHAR(20) NOT NULL,
    reporting_abm_id INT NULL,
    active TINYINT NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_team_branch (branch_id),
    INDEX idx_team_position (position),
    INDEX idx_team_abm (reporting_abm_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
try { $cols=$pdo->query("SHOW COLUMNS FROM payments LIKE 'reporting_abm_name'")->fetch(); if(!$cols) $pdo->exec("ALTER TABLE payments ADD COLUMN reporting_abm_name VARCHAR(150) NULL AFTER reporting_abm_user_id"); } catch(Throwable $e) {}
try { $cols=$pdo->query("SHOW COLUMNS FROM payments LIKE 'deposit_proof'")->fetch(); if(!$cols) $pdo->exec("ALTER TABLE payments ADD COLUMN deposit_proof VARCHAR(255) NULL AFTER reference_no"); } catch(Throwable $e) {}
$staff=$pdo->query("SELECT t.id,t.full_name,t.position,t.branch_id,t.reporting_abm_id,abm.full_name AS abm_name FROM collection_team t LEFT JOIN collection_team abm ON abm.id=t.reporting_abm_id WHERE t.active=1 ORDER BY t.full_name")->fetchAll();

/* Fallback to active branch users when the ABM/SO Directory has not yet
   been populated for a branch. This prevents valid branch staff accounts
   from being rejected solely because collection_team is empty. */
try {
    $userStaff=$pdo->query("SELECT u.id,u.full_name,u.position,u.branch_id,
        u.reporting_abm_user_id AS reporting_abm_id,
        abm.full_name AS abm_name
        FROM users u
        LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id
        WHERE u.active=1 AND u.branch_id IS NOT NULL
          AND u.position IN ('SO','ABM','OA','BM','GM','RM','CMO','Director','Admin')
        ORDER BY u.full_name")->fetchAll();
    foreach ($userStaff as $user) {
        $duplicate=false;
        foreach ($staff as $existingStaff) {
            if ((int)$existingStaff['branch_id']===(int)$user['branch_id']
                && mb_strtolower(trim($existingStaff['full_name']))===mb_strtolower(trim($user['full_name']))) {
                $duplicate=true;
                // Use the user's ABM assignment if the directory row has none.
                if (empty($existingStaff['reporting_abm_id']) && !empty($user['reporting_abm_id'])) {
                    foreach ($staff as &$staffRow) {
                        if ((int)$staffRow['id']===(int)$existingStaff['id']) {
                            $staffRow['reporting_abm_id']=$user['reporting_abm_id'];
                            if (empty($staffRow['abm_name'])) $staffRow['abm_name']=$user['abm_name'] ?? '';
                            break;
                        }
                    }
                    unset($staffRow);
                }
                break;
            }
        }
        if (!$duplicate) $staff[]=$user;
    }
} catch (Throwable $e) {
    // Older installations may not yet have the user hierarchy columns.
}
$positions=['SO','ABM','OA','BM','GM','RM','CMO','Director','Admin'];$err='';
if($_SERVER['REQUEST_METHOD']==='POST'){check_csrf();$cid=(int)($_POST['customer_id']??0);$name=trim($_POST['customer_name']??'');$phone=trim($_POST['phone']??'');$email=trim($_POST['email']??'');$address=trim($_POST['address']??'');$sid=(int)($_POST['scheme_id']??0);$amt=filter_var($_POST['amount']??'',FILTER_VALIDATE_FLOAT);$method=$_POST['method']??'';$paymentStatus=($method==='Cash')?'pending':'approved';$approvedBy=($paymentStatus==='approved')?(int)($_SESSION['uid']??0):null;$approvedAt=($paymentStatus==='approved')?date('Y-m-d H:i:s'):null;$bid=(is_main_admin()||$isBranchHead)?(int)($_POST['branch_id']??0):(int)($_SESSION['branch_id']??0);$collectionPersonName=trim($_POST['collection_person_name']??'');$collectionTeamId=0;$position=trim($_POST['collection_position']??'');$reportingAbmId=0;$reportingAbmName='';$collectionRef=trim($_POST['collection_reference']??'');$referenceNo=trim($_POST['reference_no']??'');$proofPath=null;foreach($staff as $u){if((int)$u['branch_id']===$bid && mb_strtolower($u['full_name'])===mb_strtolower($collectionPersonName)){$collectionTeamId=(int)$u['id'];$collectionPersonName=$u['full_name'];$position=$u['position'];if($position==='SO'&&!empty($u['reporting_abm_id'])){$reportingAbmId=(int)$u['reporting_abm_id'];$reportingAbmName=(string)($u['abm_name']??'');}break;}}
if(!$bid||!$sid||$amt===false||$amt<=0||!in_array($method,['Cash','UPI','Bank'],true))$err='Select branch, scheme, valid amount and payment method.';elseif($isBranchHead&&!in_array($bid,$assignedBranchIds,true))$err='You can create payments only for branches assigned to your Branch Head account.';elseif(in_array($method,['UPI','Bank'],true)&&$referenceNo==='')$err='Transaction ID / UTR number is required for UPI and Bank payments.';elseif(in_array($method,['UPI','Bank'],true)&&(!isset($_FILES['deposit_proof'])||($_FILES['deposit_proof']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK))$err='Deposit proof upload is compulsory for UPI and Bank payments.';elseif($collectionPersonName===''||!in_array($position,$positions,true))$err='Choose a collection person and position.';elseif(!$collectionTeamId)$err='Choose a collection person from the managed ABM / SO list for this branch.';elseif($position==='SO' && !$reportingAbmId)$err='This SO has no Reporting ABM assigned. Update the ABM / SO Directory first.';elseif(!$cid&&!$name)$err='Enter customer name or choose existing customer.';else try{
if(in_array($method,['UPI','Bank'],true)){
    $file=$_FILES['deposit_proof'];
    if(($file['size']??0)>5*1024*1024) throw new Exception('Deposit proof must be 5 MB or smaller.');
    $tmp=$file['tmp_name']??''; $mime='';
    if(!is_uploaded_file($tmp)) throw new Exception('Please upload a valid deposit proof file.');
    $fi=new finfo(FILEINFO_MIME_TYPE); $mime=$fi->file($tmp);
    $allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
    if(!isset($allowed[$mime])) throw new Exception('Deposit proof must be JPG, PNG, WEBP or PDF.');
    $uploadDir=__DIR__.'/uploads/deposit_proofs';
    if(!is_dir($uploadDir)&&!mkdir($uploadDir,0755,true)&&!is_dir($uploadDir)) throw new Exception('Could not create deposit proof upload folder.');
    $fileName='proof_'.bin2hex(random_bytes(16)).'.'.$allowed[$mime];
    if(!move_uploaded_file($tmp,$uploadDir.'/'.$fileName)) throw new Exception('Deposit proof upload failed.');
    $proofPath='uploads/deposit_proofs/'.$fileName;
}
$pdo->beginTransaction();$s=$pdo->prepare('SELECT branch_code FROM branches WHERE id=? AND active=1 FOR UPDATE');$s->execute([$bid]);$branch=$s->fetch();if(!$branch)throw new Exception('Branch missing');
if(!$cid){$existing=false; $normalizedPhone=normalize_customer_phone($phone); if($normalizedPhone!==''){ $s=$pdo->prepare('SELECT id,phone FROM customers WHERE branch_id=? ORDER BY id ASC FOR UPDATE'); $s->execute([(int)$bid]); foreach($s->fetchAll(PDO::FETCH_ASSOC) as $row){ if(normalize_customer_phone($row['phone']??'')===$normalizedPhone){$existing=$row; break;} } } if($existing){$cid=(int)$existing['id'];}else{$code='TMP'.bin2hex(random_bytes(8));$s=$pdo->prepare('INSERT INTO customers(customer_code,customer_name,phone,email,address) VALUES(?,?,?,?,?)');$s->execute([$code,$name,$phone,$email,$address]);$cid=(int)$pdo->lastInsertId();$s=$pdo->prepare('UPDATE customers SET customer_code=? WHERE id=?');$s->execute([customer_display_code($cid),$cid]);}}
$s=$pdo->prepare('SELECT id,scheme_name FROM schemes WHERE id=? AND active=1');$s->execute([$sid]);$selectedScheme=$s->fetch(PDO::FETCH_ASSOC);if(!$selectedScheme)throw new Exception('Scheme missing');$commissionCategory=so_commission_category_from_scheme((string)$selectedScheme['scheme_name']) ?? 'new_business';
$s=$pdo->prepare('INSERT IGNORE INTO branch_receipt_counters(branch_id,last_number) VALUES(?,0)');$s->execute([$bid]);$s=$pdo->prepare('SELECT last_number FROM branch_receipt_counters WHERE branch_id=? FOR UPDATE');$s->execute([$bid]);$next=(int)$s->fetchColumn()+1;$s=$pdo->prepare('UPDATE branch_receipt_counters SET last_number=? WHERE branch_id=?');$s->execute([$next,$bid]);$receiptCode=preg_replace('/^AVG/i','',(string)$branch['branch_code']);$receipt='AVG/'.$receiptCode.'/'.str_pad((string)$next,3,'0',STR_PAD_LEFT);
$s=$pdo->prepare('INSERT INTO payments(receipt_no,branch_id,customer_id,scheme_id,amount,method,payment_status,approved_by,approved_at,reference_no,deposit_proof,notes,received_by,collection_person_id,collection_person_name,collection_position,reporting_abm_user_id,reporting_abm_name,collection_reference,commission_category) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$s->execute([$receipt,$bid,$cid,$sid,$amt,$method,$paymentStatus,$approvedBy,$approvedAt,$referenceNo,$proofPath,trim($_POST['notes']??''),$_SESSION['uid'],null,$collectionPersonName,$position,null,$reportingAbmName ?: null,$collectionRef,$commissionCategory]);$id=(int)$pdo->lastInsertId();if($paymentStatus==='approved') sync_so_commission_ledger($pdo,$id);$pdo->commit();header('Location:receipt.php?id='.$id);exit;
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$err=$e->getMessage() ?: 'Payment could not be saved. Check the branch/database setup.';}}
$title='New Payment';require 'header.php';?><section class="card payment-card"><h1>New Payment & Bill</h1><p class="error"><?=e($err)?></p><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><?php if(is_main_admin()||$isBranchHead):?><label>Branch<select name="branch_id" id="branch_id" required><option value="">Select branch</option><?php foreach($branches as $b):?><option value="<?=$b['id']?>" <?=((int)$b['id']===$defaultBranchId)?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach?></select></label><?php if($isBranchHead&&!$branches):?><p class="error">No active branches are assigned to your Branch Head account. Ask Main Admin to assign branches in Branch Head Setup.</p><?php endif?><?php else:?><p><b>Branch:</b> <?=e($_SESSION['branch_name']??'Assigned branch')?> <?=!empty($_SESSION['branch_code'])?'('.e($_SESSION['branch_code']).')':''?></p><?php endif?><div class="choice-row"><label><input type="radio" name="mode" value="new" checked onchange="toggleMode()"> New customer</label><label><input type="radio" name="mode" value="old" onchange="toggleMode()"> Existing customer</label></div><div id="new"><h2>Customer details</h2><label>Customer name *<input name="customer_name" id="customer_name" required></label><label>Mobile<input name="phone" id="phone"></label><label>Email<input name="email" type="email"></label><label>Address<textarea name="address"></textarea></label></div><div id="old" hidden><label>Customer<select name="customer_id" id="customer_id" disabled><option value="">Select customer</option><?php foreach($customers as $c):?><option value="<?=$c['id']?>"><?=e(customer_display_code($c['id']).' — '.$c['customer_name'].' — '.$c['phone'])?></option><?php endforeach?></select></label></div><hr><h2>Collection details</h2><label>Collection person name *<input name="collection_person_name" list="collection-person-list" id="collection_person_name" placeholder="Type collection person name" autocomplete="off" required><datalist id="collection-person-list"></datalist></label><label>Position *<select name="collection_position" id="collection_position" required><option value="">Select position</option><?php foreach($positions as $p):?><option value="<?=e($p)?>"><?=e($p)?></option><?php endforeach?></select></label><label>Reporting ABM (automatic)<input id="reporting_abm_display" value="" readonly placeholder="Select an SO with an assigned ABM"></label><label>Collection reference (optional)<input name="collection_reference" maxlength="120"></label><hr><h2>Payment details</h2><label>Scheme<select name="scheme_id" required><option value="">Select scheme</option><?php foreach($schemes as $s):?><option value="<?=$s['id']?>"><?=e($s['scheme_name'])?></option><?php endforeach?></select></label><label>Amount (₹)<input type="number" name="amount" min=".01" step=".01" required></label><label>Method<select name="method" id="payment_method" required><option value="Cash">Cash</option><option value="UPI">UPI</option><option value="Bank">Bank</option></select></label><p class="hint" id="cash_pending_hint">Cash payments are saved as PENDING and require Main Admin approval after deposit confirmation.</p><label id="reference_label">UPI / Bank Transaction ID / UTR <span class="payment-required-mark" hidden>*</span><input name="reference_no" id="reference_no" maxlength="120" placeholder="Required for UPI / Bank"></label><label id="proof_label">Deposit proof (JPG, PNG, WEBP or PDF; max 5 MB) <span class="payment-required-mark" hidden>*</span><input type="file" name="deposit_proof" id="deposit_proof" accept="image/jpeg,image/png,image/webp,application/pdf"></label><label>Notes<input name="notes"></label><button>Save Payment & Generate Bill</button></form></section><script>function toggleMode(){let n=document.querySelector('[name=mode]:checked').value==='new';document.getElementById('new').hidden=!n;document.getElementById('old').hidden=n;document.getElementById('customer_name').disabled=!n;document.getElementById('customer_name').required=n;document.getElementById('phone').disabled=!n;document.querySelector('[name=email]').disabled=!n;document.querySelector('[name=address]').disabled=!n;document.getElementById('customer_id').disabled=n;document.getElementById('customer_id').required=!n;}const collectionStaff = <?=json_encode(array_map(fn($u)=>['name'=>$u['full_name'],'position'=>$u['position']??'','branch'=>(int)$u['branch_id'],'abm'=>$u['abm_name']??''], $staff),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
function currentCollectionBranch(){const branchField=document.querySelector('[name=branch_id]');return branchField?parseInt(branchField.value||'0',10):<?= (int)($_SESSION['branch_id'] ?? 0) ?>;}
function refreshCollectionPeople(){const branch=currentCollectionBranch();const list=document.getElementById('collection-person-list');list.replaceChildren();collectionStaff.filter(u=>branch>0&&u.branch===branch).forEach(u=>{const option=document.createElement('option');option.value=u.name;option.label=u.position+(u.abm?' — '+u.abm:'');list.appendChild(option);});}
function updateCollectionHierarchy(){const name=document.getElementById('collection_person_name').value.trim().toLowerCase();const branch=currentCollectionBranch();const user=collectionStaff.find(u=>u.name.toLowerCase()===name&&u.branch===branch);const pos=document.getElementById('collection_position');const abm=document.getElementById('reporting_abm_display');if(user){pos.value=user.position;abm.value=(user.position==='SO'&&user.abm)?user.abm:'';if(user.position==='SO'&&!user.abm){abm.placeholder='No ABM assigned — update ABM / SO Directory';}}else{pos.value='';abm.value='';abm.placeholder='Select an SO with an assigned ABM';} }
const branchField=document.querySelector('[name=branch_id]');if(branchField)branchField.addEventListener('change',()=>{document.getElementById('collection_person_name').value='';document.getElementById('collection_position').value='';document.getElementById('reporting_abm_display').value='';refreshCollectionPeople();});
refreshCollectionPeople();document.getElementById('collection_person_name').addEventListener('input',updateCollectionHierarchy);document.getElementById('collection_position').addEventListener('change',updateCollectionHierarchy);
</script><?php require 'footer.php';?>

<style>.payment-required-mark{color:#dc2626;font-weight:700}#deposit_proof{padding:10px;background:#f8fafc}</style><script>function updatePaymentProofFields(){const m=document.getElementById('payment_method').value;const required=(m==='UPI'||m==='Bank');document.getElementById('cash_pending_hint').style.display=(m==='Cash')?'':'none';const ref=document.getElementById('reference_no');const proof=document.getElementById('deposit_proof');ref.required=required;proof.required=required;document.querySelectorAll('.payment-required-mark').forEach(x=>x.hidden=!required);document.getElementById('proof_label').style.display=required?'':'none';document.getElementById('reference_label').style.display=required?'':'none';}document.getElementById('payment_method').addEventListener('change',updatePaymentProofFields);updatePaymentProofFields();</script>
