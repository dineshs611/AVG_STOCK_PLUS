<?php
/*
 * Gold Coin Saving automatic enrollment.
 *
 * Rules:
 *  ₹11,000  = 1g
 *  ₹22,000  = 2g
 *  ₹33,000  = 3g
 *  ₹44,000  = 4g
 *  ₹55,000  = 5g
 *  ₹66,000  = 6g
 *  ₹77,000  = 7g
 *  ₹88,000  = 8g
 *  ₹99,000 = 9g
 *  ₹1,10,000 = 10g
 *
 * Each exact bill amount normally creates ONE member in that amount's group.
 *
 * BULK PAYMENT RULE:
 * If the bill amount is not one of the exact member amounts but is an exact
 * multiple of ₹11,000, it is treated as multiple ₹11,000 member slots.
 * Example: ₹1,76,000 = 16 × ₹11,000, so ONE customer/payment fills all 16
 * member slots and completes one ₹11,000 Gold Coin group automatically.
 *
 * The same payment is idempotent by payment_id, so refresh/retry cannot add
 * the same payment twice.
 */

if (!function_exists('gold_coin_repair_membership_unique_indexes')) {
    function gold_coin_repair_membership_unique_indexes(PDO $pdo): void {
        try { $indexes = $pdo->query("SHOW INDEX FROM gold_coin_members")->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e) { return; }
        $byName=[];
        foreach($indexes as $row){
            $name=(string)($row['Key_name']??'');
            if($name===''||strtoupper($name)==='PRIMARY'||(int)($row['Non_unique']??1)!==0) continue;
            $byName[$name][]=['seq'=>(int)($row['Seq_in_index']??0),'column'=>(string)($row['Column_name']??'')];
        }
        foreach($byName as $name=>$parts){
            usort($parts,fn($a,$b)=>$a['seq']<=>$b['seq']);
            $cols=array_map(fn($p)=>$p['column'],$parts);
            // A bulk payment may intentionally occupy several member slots for
            // the same customer in the same group. Keep only group/member_no
            // uniqueness, not group/customer uniqueness.
            if($cols===['group_id','customer_id']){
                try{$safe=str_replace('`','``',$name);$pdo->exec("ALTER TABLE gold_coin_members DROP INDEX `{$safe}`");}catch(Throwable $ignored){}
            }
        }
    }
}

if (!function_exists('is_gold_coin_scheme')) {
    function is_gold_coin_scheme(PDO $pdo, int $schemeId): bool {
        if ($schemeId <= 0) return false;
        try {
            $q = $pdo->prepare('SELECT scheme_name FROM schemes WHERE id=? LIMIT 1');
            $q->execute([$schemeId]);
            return stripos((string)$q->fetchColumn(), 'gold coin') !== false;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('gold_coin_auto_enroll_from_payment')) {
    function gold_coin_auto_enroll_from_payment(PDO $pdo, int $branchId, int $customerId, float $amount, string $billDate, int $userId=0, int $paymentId=0): array {
        $amount=round($amount,2);
        $allowed=[11000.00,22000.00,33000.00,44000.00,55000.00,66000.00,77000.00,88000.00,99000.00,110000.00];
        if($branchId<=0||$customerId<=0) throw new RuntimeException('Gold Coin Saving automatic enrollment requires a valid branch and customer.');

        // Always remove the old (group_id, customer_id) unique key. A single
        // bulk payment can legitimately occupy multiple member slots.
        gold_coin_repair_membership_unique_indexes($pdo);

        // Exact allowed amount = one member in that exact amount group.
        $matched=0.0;
        $slotsToAdd=1;
        foreach($allowed as $v){
            if(abs($amount-$v)<0.01){$matched=$v;break;}
        }

        // Bulk mode: non-standard total must be an exact multiple of ₹11,000.
        // Example ₹1,76,000 = 16 members × ₹11,000.
        if($matched<=0){
            $base=11000.00;
            $slotFloat=$amount/$base;
            $slotsRound=(int)round($slotFloat);
            if($slotsRound<1 || abs($slotFloat-$slotsRound)>0.00001){
                throw new RuntimeException('Gold Coin Scheme payment must be an exact allowed member amount or an exact multiple of ₹11,000. Example: ₹1,76,000 = 16 × ₹11,000.');
            }
            $matched=$base;
            $slotsToAdd=$slotsRound;
        }

        // A group has exactly 16 member slots. The current requested bulk case
        // is 16 × ₹11,000, but the loop below also safely handles larger totals.
        if($slotsToAdd<1) $slotsToAdd=1;

        // Idempotency: one payment must never be enrolled twice. This also
        // protects the Cash Approval retry and the Gold Saving backfill.
        if($paymentId>0){
            $q=$pdo->prepare("SELECT m.group_id,g.group_code,COUNT(*) AS slots_added,MIN(m.member_no) AS first_member_no
                FROM gold_coin_members m
                JOIN gold_coin_groups g ON g.id=m.group_id
                WHERE m.payment_id=?
                GROUP BY m.group_id,g.group_code
                ORDER BY MIN(m.id) ASC");
            $q->execute([$paymentId]);
            $existingRows=$q->fetchAll(PDO::FETCH_ASSOC);
            if($existingRows){
                $first=$existingRows[0];
                $totalSlots=0;
                foreach($existingRows as $er) $totalSlots += (int)$er['slots_added'];
                return [
                    'added'=>false,
                    'group_id'=>(int)$first['group_id'],
                    'group_code'=>(string)$first['group_code'],
                    'member_no'=>(int)$first['first_member_no'],
                    'member_count'=>null,
                    'slots_added'=>$totalSlots,
                    'requested_slots'=>$slotsToAdd,
                    'payment_amount'=>$amount,
                    'member_contribution'=>$matched,
                    'gold_grams'=>round($matched/11000,3),
                    'reason'=>'already_enrolled'
                ];
            }
        }

        $remaining=$slotsToAdd;
        $results=[];
        $month=date('Y-m-01',strtotime($billDate?:date('Y-m-d')));
        $grams=round($matched/11000,3);

        while($remaining>0){
            // Lock eligible groups during the surrounding payment transaction.
            $gq=$pdo->prepare("SELECT g.*,
                    (SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') member_count,
                    (SELECT COUNT(*) FROM gold_coin_cycles c WHERE c.group_id=g.id) cycle_count
                FROM gold_coin_groups g
                WHERE g.branch_id=?
                  AND ABS(g.monthly_contribution-?)<0.01
                  AND g.status NOT IN ('COMPLETED','CANCELLED')
                ORDER BY g.id ASC FOR UPDATE");
            $gq->execute([$branchId,$matched]);
            $groups=$gq->fetchAll(PDO::FETCH_ASSOC);
            $target=null;
            foreach($groups as $g){
                $count=(int)$g['member_count'];
                $total=max(1,(int)$g['total_members']);
                $capacity=$total-$count;
                if($capacity>0 && (int)$g['cycle_count']===0){
                    $target=$g;
                    break;
                }
                if($capacity<=0 && $g['status']!=='ACTIVE'){
                    $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=?")->execute([(int)$g['id']]);
                }
            }

            if(!$target){
                $bq=$pdo->prepare('SELECT branch_code FROM branches WHERE id=? AND active=1 LIMIT 1');
                $bq->execute([$branchId]);
                $branchCode=strtoupper(trim((string)$bq->fetchColumn()));
                if($branchCode==='') throw new RuntimeException('Active branch not found for Gold Coin group.');
                $safe=preg_replace('/[^A-Z0-9]/','',$branchCode);
                $prefix='GCS/'.$safe.'/'.(int)$matched.'/';
                $sq=$pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(group_code,'/',-1) AS UNSIGNED)),0)
                    FROM gold_coin_groups WHERE branch_id=? AND group_code LIKE ?");
                $sq->execute([$branchId,$prefix.'%']);
                $seq=(int)$sq->fetchColumn()+1;
                do{
                    $code=$prefix.str_pad((string)$seq,3,'0',STR_PAD_LEFT);
                    $cq=$pdo->prepare('SELECT id FROM gold_coin_groups WHERE group_code=? LIMIT 1');
                    $cq->execute([$code]);
                    $exists=$cq->fetchColumn();
                    if($exists)$seq++;
                }while($exists);
                $name='Gold Coin Group ₹'.number_format($matched,0,'.',',').' - '.date('Y-m',strtotime($billDate?:date('Y-m-d')));
                $ins=$pdo->prepare("INSERT INTO gold_coin_groups
                    (group_code,group_name,branch_id,monthly_contribution,variable_contribution,fixed_gold_grams,total_members,start_month,status,created_by)
                    VALUES(?,?,?,?,0,?,16,?,'OPEN',?)");
                $ins->execute([$code,$name,$branchId,$matched,$grams,$month,$userId?:null]);
                $gid=(int)$pdo->lastInsertId();
                $sch=$pdo->prepare("INSERT INTO gold_coin_monthly_schedule
                    (group_id,cycle_no,cycle_month,contribution_amount,gold_grams,status)
                    VALUES(?,?,?,?,?,'OPEN')");
                $sch->execute([$gid,1,$month,$matched,$grams]);
                $target=[
                    'id'=>$gid,'group_code'=>$code,'group_name'=>$name,
                    'monthly_contribution'=>$matched,'total_members'=>16,'member_count'=>0
                ];
            }

            $gid=(int)$target['id'];
            $countQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
            $countQ->execute([$gid]);
            $count=(int)$countQ->fetchColumn();
            $capacity=max(0,16-$count);
            if($capacity<=0){
                $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=?")->execute([$gid]);
                continue;
            }

            $toAdd=min($remaining,$capacity);
            $used=$pdo->prepare("SELECT member_no FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
            $used->execute([$gid]);
            $usedNos=array_fill_keys(array_map('intval',$used->fetchAll(PDO::FETCH_COLUMN)),true);

            $insertedHere=0;
            for($i=0;$i<$toAdd;$i++){
                $memberNo=1;
                while(isset($usedNos[$memberNo])) $memberNo++;
                if($memberNo>16) break;

                $hasPaymentId=false;
                try{$hasPaymentId=(bool)$pdo->query("SHOW COLUMNS FROM gold_coin_members LIKE 'payment_id'")->fetch(PDO::FETCH_ASSOC);}catch(Throwable $e){}

                if($hasPaymentId){
                    $m=$pdo->prepare("INSERT INTO gold_coin_members
                        (group_id,member_no,customer_id,status,contribution_amount,payment_id)
                        VALUES(?,?,?,'ACTIVE',?,?)");
                    $m->execute([$gid,$memberNo,$customerId,$matched,$paymentId?:null]);
                } else {
                    $m=$pdo->prepare("INSERT INTO gold_coin_members
                        (group_id,member_no,customer_id,status,contribution_amount)
                        VALUES(?,?,?,'ACTIVE',?)");
                    $m->execute([$gid,$memberNo,$customerId,$matched]);
                }
                $usedNos[$memberNo]=true;
                $insertedHere++;
            }

            $newCount=$count+$insertedHere;
            if($newCount>=16){
                $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=? AND status='OPEN'")->execute([$gid]);
            }

            $results[]=[
                'group_id'=>$gid,
                'group_code'=>(string)$target['group_code'],
                'slots_added'=>$insertedHere,
                'member_count'=>$newCount
            ];
            $remaining-=$insertedHere;
            if($insertedHere<=0) throw new RuntimeException('Unable to allocate Gold Coin member slots.');
        }

        $first=$results[0];
        return [
            'added'=>true,
            'group_id'=>(int)$first['group_id'],
            'group_code'=>(string)$first['group_code'],
            'member_no'=>null,
            'member_count'=>(int)$first['member_count'],
            'slots_added'=>$slotsToAdd,
            'requested_slots'=>$slotsToAdd,
            'groups_used'=>count($results),
            'groups'=>$results,
            'payment_amount'=>$amount,
            'member_contribution'=>$matched,
            'gold_grams'=>$grams,
            'reason'=>'added'
        ];
    }
}
?>
