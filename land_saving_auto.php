<?php
/*
 * Land Saving automatic bill enrollment.
 *
 * IMPORTANT BUSINESS RULE
 * -----------------------
 * One branch + one exact Land Saving bill amount uses ONE OPEN group at a time.
 * A group can contain up to 20 approved bills. Only when it reaches 20/20 is
 * the next group for that same branch + amount created.
 *
 * Examples:
 *   TPT + ₹5,000  -> LSG/TPT/5000/001 until 20 members
 *   TPT + ₹10,000 -> LSG/TPT/10000/001 until 20 members
 *   TPT + ₹5,000 after /001 is full -> LSG/TPT/5000/002
 *
 * The customer's bill is the membership. The same customer can legitimately
 * have more than one approved Land Saving bill/member.
 */


/*
 * Database compatibility repair for older Land Saving installations.
 * Some older builds created the unique key as `uq_land_group_customer`
 * instead of `uq_land_customer`. That key is incompatible with the current
 * bill-based membership rule because one customer may have multiple bills in
 * the same amount group. This function MUST be called before a payment
 * transaction starts because ALTER TABLE may implicitly commit in MySQL.
 */
if (!function_exists('land_saving_repair_membership_unique_indexes')) {
    function land_saving_repair_membership_unique_indexes(PDO $pdo): void {
        try {
            $indexes = $pdo->query("SHOW INDEX FROM land_saving_members")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return;
        }

        $byName = [];
        foreach ($indexes as $row) {
            $name = (string)($row['Key_name'] ?? '');
            if ($name === '' || strtoupper($name) === 'PRIMARY') continue;
            if ((int)($row['Non_unique'] ?? 1) !== 0) continue;
            $byName[$name][] = [
                'seq' => (int)($row['Seq_in_index'] ?? 0),
                'column' => (string)($row['Column_name'] ?? '')
            ];
        }

        foreach ($byName as $name => $parts) {
            usort($parts, static fn($a,$b) => $a['seq'] <=> $b['seq']);
            $columns = array_map(static fn($p) => $p['column'], $parts);
            // Drop only a UNIQUE index whose exact columns are group_id + customer_id.
            if ($columns === ['group_id','customer_id']) {
                try {
                    $safeName = str_replace('`','``',$name);
                    $pdo->exec("ALTER TABLE land_saving_members DROP INDEX `{$safeName}`");
                } catch (Throwable $ignored) {}
            }
        }
    }
}

if (!function_exists('land_auto_enroll_from_payment')) {
    function land_auto_enroll_from_payment(PDO $pdo, int $branchId, int $customerId, float $amount, string $billDate, int $userId = 0, int $paymentId = 0): array {
        $amount = round($amount, 2);
        $allowed = [5000.00, 10000.00, 15000.00, 20000.00, 25000.00];

        if ($branchId <= 0 || $customerId <= 0) {
            throw new RuntimeException('Land Saving automatic enrollment requires a valid branch and customer.');
        }

        /*
         * IMPORTANT:
         * A Land Saving bill may represent one member or multiple member slots.
         *
         * Example:
         *   Group contribution = ₹10,000
         *   Payment = ₹200,000
         *   200000 / 10000 = 20 slots
         *
         * The same payment/customer is therefore enrolled into 20 member slots
         * in the ₹10,000 group. This keeps the existing 20-slot shuffle model
         * unchanged while allowing one customer to pay for the whole group.
         *
         * For a normal ₹10,000 bill, slots = 1.
         */

        // Detect payment_id support without changing the schema.
        $hasPaymentId = false;
        try {
            $cq = $pdo->query("SHOW COLUMNS FROM land_saving_members LIKE 'payment_id'");
            $hasPaymentId = (bool)$cq->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $ignore) {}

        /*
         * Idempotency:
         * if this exact payment has already created membership rows, do not add
         * the slots again. Multiple rows with the same payment_id are expected
         * for a multi-member payment.
         */
        if ($paymentId > 0 && $hasPaymentId) {
            $pq = $pdo->prepare("SELECT m.group_id,g.group_code,
                    MIN(m.member_no) AS first_member_no,
                    COUNT(*) AS payment_member_count,
                    (SELECT COUNT(*) FROM land_saving_members mm
                     WHERE mm.group_id=m.group_id AND mm.status<>'REMOVED') AS member_count
                FROM land_saving_members m
                JOIN land_saving_groups g ON g.id=m.group_id
                WHERE m.payment_id=?
                GROUP BY m.group_id,g.group_code
                ORDER BY m.id ASC
                LIMIT 1");
            $pq->execute([$paymentId]);
            $already = $pq->fetch(PDO::FETCH_ASSOC);
            if ($already) {
                return [
                    'added'=>false,
                    'group_id'=>(int)$already['group_id'],
                    'group_code'=>(string)$already['group_code'],
                    'member_no'=>(int)$already['first_member_no'],
                    'member_count'=>(int)$already['member_count'],
                    'slots_added'=>(int)$already['payment_member_count'],
                    'reason'=>'already_enrolled'
                ];
            }
        }

        /*
         * Read the current unfinished groups for this branch.
         * We choose the group from the payment amount:
         *
         *   slots = payment amount / group's monthly contribution
         *
         * Priority:
         *   1. An exact-fill group (e.g. ₹200,000 / ₹10,000 = 20 and
         *      the group has 20 free slots).
         *   2. Any existing group that has enough free slots.
         *
         * This lets an ordinary ₹10,000 bill continue using the ₹10,000 group,
         * while a ₹200,000 payment can fill that same group with 20 slots.
         */
        $groupsQ = $pdo->prepare("SELECT g.*,
                (SELECT COUNT(*) FROM land_saving_members m
                 WHERE m.group_id=g.id AND m.status<>'REMOVED') AS member_count,
                (SELECT COUNT(*) FROM land_saving_cycles c
                 WHERE c.group_id=g.id) AS cycle_count
            FROM land_saving_groups g
            WHERE g.branch_id=?
              AND g.status NOT IN ('COMPLETED','CANCELLED')
            ORDER BY g.id ASC
            FOR UPDATE");
        $groupsQ->execute([$branchId]);
        $allGroups = $groupsQ->fetchAll(PDO::FETCH_ASSOC);

        $exactTarget = null;
        $partialTarget = null;

        foreach ($allGroups as $candidate) {
            $contribution = round((float)$candidate['monthly_contribution'], 2);
            if ($contribution <= 0) continue;

            $isAllowedContribution = false;
            foreach ($allowed as $v) {
                if (abs($contribution - $v) < 0.01) {
                    $isAllowedContribution = true;
                    $contribution = $v;
                    break;
                }
            }
            if (!$isAllowedContribution) continue;

            $memberCount = (int)$candidate['member_count'];
            $totalMembers = max(1, (int)$candidate['total_members']);
            $capacity = max(0, $totalMembers - $memberCount);
            $cycleCount = (int)$candidate['cycle_count'];

            if ($capacity <= 0) {
                if ($candidate['status'] !== 'ACTIVE') {
                    $pdo->prepare("UPDATE land_saving_groups SET status='ACTIVE' WHERE id=?")
                        ->execute([(int)$candidate['id']]);
                }
                continue;
            }

            // Never add members to a group that already has shuffle history.
            if ($cycleCount > 0) continue;

            $slotsFloat = $amount / $contribution;
            $slots = (int)round($slotsFloat);

            // Payment must be an exact multiple of the group's contribution.
            if ($slots < 1 || abs($slotsFloat - $slots) > 0.001) continue;
            if ($slots > $capacity) continue;

            $candidate['member_count'] = $memberCount;
            $candidate['capacity'] = $capacity;
            $candidate['slots'] = $slots;
            $candidate['contribution'] = $contribution;

            if ($slots === $capacity) {
                if ($exactTarget === null) {
                    $exactTarget = $candidate;
                }
            } elseif ($partialTarget === null) {
                $partialTarget = $candidate;
            }
        }

        $target = $exactTarget ?: $partialTarget;

        /*
         * If there is no existing matching group, allow a full 20-member
         * payment to create its amount group automatically.
         *
         * Example:
         *   ₹200,000 / 20 = ₹10,000 => create/use ₹10,000 group.
         */
        if ($target === null) {
            $inferredContribution = 0.0;

            // First preference: a full 20-member group.
            $fullContribution = round($amount / 20, 2);
            foreach ($allowed as $v) {
                if (abs($fullContribution - $v) < 0.01) {
                    $inferredContribution = $v;
                    break;
                }
            }

            // Otherwise a normal one-member payment (₹5k/₹10k/₹15k/₹20k/₹25k).
            if ($inferredContribution <= 0) {
                foreach ($allowed as $v) {
                    if (abs($amount - $v) < 0.01) {
                        $inferredContribution = $v;
                        break;
                    }
                }
            }

            if ($inferredContribution <= 0) {
                throw new RuntimeException(
                    'Land Saving Scheme payment must be an exact multiple of ₹5,000, ₹10,000, ₹15,000, ₹20,000 or ₹25,000 group contribution. For example, ₹200,000 can fill 20 members of a ₹10,000 group.'
                );
            }

            $slots = (int)round($amount / $inferredContribution);
            if ($slots < 1 || $slots > 20 || abs(($amount / $inferredContribution) - $slots) > 0.001) {
                throw new RuntimeException('Invalid Land Saving member allocation for this payment amount.');
            }

            $bq = $pdo->prepare("SELECT branch_code FROM branches WHERE id=? AND active=1 LIMIT 1");
            $bq->execute([$branchId]);
            $branchCode = strtoupper(trim((string)$bq->fetchColumn()));
            if ($branchCode === '') {
                throw new RuntimeException('Active branch not found for Land Saving group.');
            }

            $safeBranch = preg_replace('/[^A-Z0-9]/', '', $branchCode);
            $amountCode = (int)$inferredContribution;
            $prefix = 'LSG/' . $safeBranch . '/' . $amountCode . '/';

            $sq = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(group_code,'/',-1) AS UNSIGNED)),0)
                FROM land_saving_groups
                WHERE branch_id=? AND group_code LIKE ?");
            $sq->execute([$branchId, $prefix . '%']);
            $seq = (int)$sq->fetchColumn() + 1;

            do {
                $code = $prefix . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
                $codeQ = $pdo->prepare("SELECT id FROM land_saving_groups WHERE group_code=? LIMIT 1");
                $codeQ->execute([$code]);
                $existsCode = $codeQ->fetchColumn();
                if ($existsCode) $seq++;
            } while ($existsCode);

            $month = date('Y-m-01', strtotime($billDate ?: date('Y-m-d')));
            $name = 'Land Group ₹' . number_format($inferredContribution, 0, '.', ',') . ' - ' . date('Y-m', strtotime($billDate ?: date('Y-m-d')));

            $ins = $pdo->prepare("INSERT INTO land_saving_groups
                (group_code,group_name,branch_id,monthly_contribution,variable_contribution,
                 fixed_return_amount,total_members,start_month,status,created_by)
                VALUES(?,?,?,?,0,0,20,?,'OPEN',?)");
            $ins->execute([$code,$name,$branchId,$inferredContribution,$month,$userId ?: null]);
            $gid = (int)$pdo->lastInsertId();

            $sch = $pdo->prepare("INSERT INTO land_saving_monthly_schedule
                (group_id,cycle_no,cycle_month,contribution_amount,return_amount,status)
                VALUES(?,?,?,?,?,'OPEN')");
            $sch->execute([$gid,1,$month,$inferredContribution,0]);

            $target = [
                'id'=>$gid,
                'group_code'=>$code,
                'group_name'=>$name,
                'branch_id'=>$branchId,
                'monthly_contribution'=>$inferredContribution,
                'total_members'=>20,
                'member_count'=>0,
                'capacity'=>20,
                'slots'=>$slots,
                'contribution'=>$inferredContribution
            ];
        } else {
            // Re-open an incomplete legacy group if needed.
            if ($target['status'] !== 'OPEN') {
                $pdo->prepare("UPDATE land_saving_groups SET status='OPEN' WHERE id=?")
                    ->execute([(int)$target['id']]);
                $target['status'] = 'OPEN';
            }
        }

        $gid = (int)$target['id'];
        $slots = (int)$target['slots'];
        $contribution = (float)$target['contribution'];
        $totalMembers = max(1, (int)$target['total_members']);

        /*
         * Final locked capacity check.
         */
        $countQ = $pdo->prepare("SELECT COUNT(*) FROM land_saving_members
            WHERE group_id=? AND status<>'REMOVED'");
        $countQ->execute([$gid]);
        $count = (int)$countQ->fetchColumn();

        $capacity = $totalMembers - $count;
        if ($slots > $capacity) {
            throw new RuntimeException(
                'This Land Saving group has only ' . $capacity . ' free member slot(s), but this payment requires ' . $slots . ' slot(s).'
            );
        }

        // Get used member numbers once and allocate consecutive free slots.
        $used = $pdo->prepare("SELECT member_no FROM land_saving_members
            WHERE group_id=? AND status<>'REMOVED'");
        $used->execute([$gid]);
        $memberNos = array_fill_keys(array_map('intval', $used->fetchAll(PDO::FETCH_COLUMN)), true);

        $inserted = 0;
        $firstMemberNo = 0;

        for ($slot = 0; $slot < $slots; $slot++) {
            $memberNo = 1;
            while (isset($memberNos[$memberNo])) {
                $memberNo++;
            }

            if ($memberNo > $totalMembers) {
                throw new RuntimeException('Unable to allocate a Land Saving member slot.');
            }

            if ($firstMemberNo === 0) $firstMemberNo = $memberNo;

            if ($hasPaymentId) {
                $member = $pdo->prepare("INSERT INTO land_saving_members
                    (group_id,member_no,customer_id,status,contribution_amount,payment_id)
                    VALUES(?,?,?,'ACTIVE',?,?)");
                $member->execute([$gid,$memberNo,$customerId,$contribution,$paymentId ?: null]);
            } else {
                $member = $pdo->prepare("INSERT INTO land_saving_members
                    (group_id,member_no,customer_id,status,contribution_amount)
                    VALUES(?,?,?,'ACTIVE',?)");
                $member->execute([$gid,$memberNo,$customerId,$contribution]);
            }

            $memberNos[$memberNo] = true;
            $inserted++;
        }

        $newCount = $count + $inserted;

        if ($newCount >= $totalMembers) {
            $pdo->prepare("UPDATE land_saving_groups SET status='ACTIVE' WHERE id=?")
                ->execute([$gid]);
        }

        return [
            'added'=>true,
            'group_id'=>$gid,
            'group_code'=>(string)$target['group_code'],
            'member_no'=>$firstMemberNo,
            'member_count'=>$newCount,
            'slots_added'=>$inserted,
            'payment_amount'=>$amount,
            'member_contribution'=>$contribution,
            'reason'=>'added'
        ];
    }
}
?>
