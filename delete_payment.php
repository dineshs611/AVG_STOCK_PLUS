<?php
require_once __DIR__ . '/config.php';
login_required();

// Bill deletion is restricted to Main Admin only.
if (!is_main_admin()) {
    http_response_code(403);
    exit('Only Main Admin can delete bills.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Use the delete confirmation form.');
}
check_csrf();

$id = (int)($_POST['id'] ?? 0);
if ($id < 1) {
    http_response_code(400);
    exit('Invalid bill ID.');
}

/** Check live database schema instead of assuming optional tables exist. */
function delete_payment_table_exists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}
function delete_payment_column_exists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

$proofFilesToDelete = [];

try {
    $pdo->beginTransaction();

    // Lock the bill row. proof_path is optional in older installations.
    $billColumns = ['id'];
    if (delete_payment_column_exists($pdo, 'payments', 'proof_path')) {
        $billColumns[] = 'proof_path';
    }
    if (delete_payment_column_exists($pdo, 'payments', 'gold_card_id')) {
        $billColumns[] = 'gold_card_id';
    }
    foreach (['customer_id','branch_id','amount','scheme','scheme_name','scheme_type'] as $optionalCol) {
        if (delete_payment_column_exists($pdo, 'payments', $optionalCol)) {
            $billColumns[] = $optionalCol;
        }
    }
    $selectColumns = implode(', ', array_map(
        static fn($col) => '`' . str_replace('`', '', $col) . '`',
        $billColumns
    ));
    $q = $pdo->prepare("SELECT {$selectColumns} FROM payments WHERE id = ? FOR UPDATE");
    $q->execute([$id]);
    $bill = $q->fetch(PDO::FETCH_ASSOC);

    if (!$bill) {
        $pdo->rollBack();
        $returnTo = (($_POST['return_to'] ?? '') === 'old_bills.php') ? 'old_bills.php' : 'index.php';
        header('Location: ' . $returnTo . '?deleted=0');
        exit;
    }

    if (!empty($bill['proof_path'])) {
        $proofFilesToDelete[] = (string)$bill['proof_path'];
    }

    // Remember the Gold Monthly Card attached to this bill. If this was the
    // card's last remaining bill, the card itself is removed so its number
    // becomes available for the next new card.
    $deletedGoldCardId = (int)($bill['gold_card_id'] ?? 0);

    // Remove all extra proof records if the optional table exists.
    if (delete_payment_table_exists($pdo, 'payment_proofs')
        && delete_payment_column_exists($pdo, 'payment_proofs', 'payment_id')) {
        if (delete_payment_column_exists($pdo, 'payment_proofs', 'proof_path')) {
            $q = $pdo->prepare('SELECT proof_path FROM payment_proofs WHERE payment_id = ? FOR UPDATE');
            $q->execute([$id]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $path) {
                if (is_string($path) && $path !== '') $proofFilesToDelete[] = $path;
            }
        }
        $q = $pdo->prepare('DELETE FROM payment_proofs WHERE payment_id = ?');
        $q->execute([$id]);
    }

    // Remove Gold Monthly Card month allocations belonging to this bill so a
    // deleted renewal bill does not leave its months permanently marked as paid.
    if (delete_payment_table_exists($pdo, 'gold_monthly_payment_months')
        && delete_payment_column_exists($pdo, 'gold_monthly_payment_months', 'payment_id')) {
        $q = $pdo->prepare('DELETE FROM gold_monthly_payment_months WHERE payment_id = ?');
        $q->execute([$id]);
    }

    // SO commission wallet is ledger-based. Delete its row only if this installation
    // has the expected ledger table/column; otherwise don't fail a bill deletion.
    if (delete_payment_table_exists($pdo, 'so_commission_ledger')
        && delete_payment_column_exists($pdo, 'so_commission_ledger', 'payment_id')) {
        $q = $pdo->prepare('DELETE FROM so_commission_ledger WHERE payment_id = ?');
        $q->execute([$id]);
    }

    // Reports based on payments will stop including this bill after the payment row is removed.
    // Any remaining FK/database problem is logged and rolled back instead of partially deleting.
    $q = $pdo->prepare('DELETE FROM payments WHERE id = ?');
    $q->execute([$id]);
    if ($q->rowCount() !== 1) {
        throw new RuntimeException('Bill was not deleted; payments row count was not 1.');
    }

    // If the deleted bill was the only payment belonging to its Gold Monthly
    // Card, remove the now-empty card. This lets the exact same card number
    // (for example GMC/TPT/002) be generated again for the next new card.
    if ($deletedGoldCardId > 0
        && delete_payment_table_exists($pdo, 'gold_monthly_cards')
        && delete_payment_column_exists($pdo, 'gold_monthly_cards', 'id')) {
        $remainingPayments = 0;
        $q = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE gold_card_id = ?');
        $q->execute([$deletedGoldCardId]);
        $remainingPayments = (int)$q->fetchColumn();

        $remainingReturns = 0;
        if (delete_payment_table_exists($pdo, 'gold_monthly_return_payments')
            && delete_payment_column_exists($pdo, 'gold_monthly_return_payments', 'card_id')) {
            $q = $pdo->prepare('SELECT COUNT(*) FROM gold_monthly_return_payments WHERE card_id = ?');
            $q->execute([$deletedGoldCardId]);
            $remainingReturns = (int)$q->fetchColumn();
        }

        if ($remainingPayments === 0 && $remainingReturns === 0) {
            $q = $pdo->prepare('DELETE FROM gold_monthly_cards WHERE id = ?');
            $q->execute([$deletedGoldCardId]);
        }
    }

    // IMPORTANT: remove only the Gold Coin Saving membership created by this exact bill.
    // Newer bills have payment_id on gold_coin_members. Older bills may not, so we also
    // use customer + branch + exact amount + Gold Coin scheme as a safe fallback.
    // If another matching Gold Coin bill still exists, keep the membership.
    if (delete_payment_table_exists($pdo, 'gold_coin_members')
        && delete_payment_table_exists($pdo, 'gold_coin_groups')) {

        $customerId = (int)($bill['customer_id'] ?? 0);
        $branchId   = (int)($bill['branch_id'] ?? 0);
        $amount     = (float)($bill['amount'] ?? 0);
        $goldMemberIds = [];
        $goldGroupIds = [];

        $hasPaymentId = delete_payment_column_exists($pdo, 'gold_coin_members', 'payment_id');
        $hasStatus    = delete_payment_column_exists($pdo, 'gold_coin_members', 'status');
        $hasCustomer  = delete_payment_column_exists($pdo, 'gold_coin_members', 'customer_id');
        $hasGroupId   = delete_payment_column_exists($pdo, 'gold_coin_members', 'group_id');

        // 1) Preferred path: exact bill -> membership link.
        if ($hasPaymentId) {
            $sql = 'SELECT id, group_id FROM gold_coin_members WHERE payment_id = ?';
            if ($hasStatus) $sql .= " AND UPPER(COALESCE(status,'')) = 'ACTIVE'";
            $sql .= ' FOR UPDATE';
            $q = $pdo->prepare($sql);
            $q->execute([$id]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $goldMemberIds[] = (int)$row['id'];
                $goldGroupIds[]  = (int)$row['group_id'];
            }
        }

        // 2) Legacy path: payment_id was not populated on the membership.
        if (!$goldMemberIds && $customerId > 0 && $hasCustomer && $hasGroupId) {
            $schemeParts = [];
            foreach (['scheme', 'scheme_name', 'scheme_type'] as $candidate) {
                if (delete_payment_column_exists($pdo, 'payments', $candidate)) {
                    $schemeParts[] = "LOWER(COALESCE(`{$candidate}`,'')) LIKE ?";
                }
            }

            $where = ['p.customer_id = ?', 'p.id <> ?'];
            $args  = [$customerId, $id];
            if ($branchId > 0 && delete_payment_column_exists($pdo, 'payments', 'branch_id')) {
                $where[] = 'p.branch_id = ?';
                $args[] = $branchId;
            }
            if ($amount > 0 && delete_payment_column_exists($pdo, 'payments', 'amount')) {
                $where[] = 'ABS(p.amount - ?) < 0.01';
                $args[] = $amount;
            }
            if ($schemeParts) {
                $where[] = '(' . implode(' OR ', $schemeParts) . ')';
                foreach ($schemeParts as $_) $args[] = '%gold coin%';
            } elseif (delete_payment_column_exists($pdo, 'payments', 'scheme_id')
                      && delete_payment_table_exists($pdo, 'schemes')) {
                $where[] = "EXISTS (SELECT 1 FROM schemes s WHERE s.id=p.scheme_id AND LOWER(COALESCE(s.scheme_name,'')) LIKE '%gold coin%')";
            }

            $anotherGoldBill = false;
            if (count($where) >= 2) {
                $q = $pdo->prepare('SELECT p.id FROM payments p WHERE ' . implode(' AND ', $where) . ' LIMIT 1');
                $q->execute($args);
                $anotherGoldBill = (bool)$q->fetchColumn();
            }

            // Only remove the legacy membership when this deleted bill was the last
            // matching Gold Coin bill for this customer/branch/amount.
            if (!$anotherGoldBill) {
                $sql = 'SELECT m.id, m.group_id
                        FROM gold_coin_members m
                        INNER JOIN gold_coin_groups g ON g.id=m.group_id
                        WHERE m.customer_id = ?';
                $params = [$customerId];
                if ($hasStatus) $sql .= " AND UPPER(COALESCE(m.status,'')) = 'ACTIVE'";
                if ($branchId > 0) {
                    $sql .= ' AND g.branch_id = ?';
                    $params[] = $branchId;
                }
                if ($amount > 0) {
                    $sql .= ' AND ABS(g.monthly_contribution - ?) < 0.01';
                    $params[] = $amount;
                }
                $sql .= ' FOR UPDATE';
                $q = $pdo->prepare($sql);
                $q->execute($params);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $goldMemberIds[] = (int)$row['id'];
                    $goldGroupIds[]  = (int)$row['group_id'];
                }
            }
        }

        $goldMemberIds = array_values(array_unique(array_filter(array_map('intval', $goldMemberIds))));
        $goldGroupIds  = array_values(array_unique(array_filter(array_map('intval', $goldGroupIds))));

        if ($goldMemberIds) {
            $ph = implode(',', array_fill(0, count($goldMemberIds), '?'));

            // If the group has no cycle history, physically delete the member row.
            // This makes the member slot available again and prevents an orphan 0/N group.
            // If cycle history exists, keep the audit row and mark it REMOVED.
            foreach ($goldGroupIds as $goldGroupId) {
                $cycleCount = 0;
                if (delete_payment_table_exists($pdo, 'gold_coin_cycles')
                    && delete_payment_column_exists($pdo, 'gold_coin_cycles', 'group_id')) {
                    $q = $pdo->prepare('SELECT COUNT(*) FROM gold_coin_cycles WHERE group_id=?');
                    $q->execute([$goldGroupId]);
                    $cycleCount = (int)$q->fetchColumn();
                }

                if ($cycleCount === 0) {
                    $q = $pdo->prepare("DELETE FROM gold_coin_members WHERE id IN ($ph)");
                    $q->execute($goldMemberIds);
                } else {
                    $set = "status='REMOVED'";
                    if (delete_payment_column_exists($pdo, 'gold_coin_members', 'exited_at')) {
                        $set .= ', exited_at=COALESCE(exited_at,NOW())';
                    }
                    $q = $pdo->prepare("UPDATE gold_coin_members SET {$set} WHERE id IN ($ph)");
                    $q->execute($goldMemberIds);
                }
            }

            // Remove any now-empty group only when it has no cycle history.
            foreach ($goldGroupIds as $goldGroupId) {
                $q = $pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
                $q->execute([$goldGroupId]);
                $remainingMembers = (int)$q->fetchColumn();

                $cycleCount = 0;
                if (delete_payment_table_exists($pdo, 'gold_coin_cycles')
                    && delete_payment_column_exists($pdo, 'gold_coin_cycles', 'group_id')) {
                    $q = $pdo->prepare('SELECT COUNT(*) FROM gold_coin_cycles WHERE group_id=?');
                    $q->execute([$goldGroupId]);
                    $cycleCount = (int)$q->fetchColumn();
                }

                if ($remainingMembers === 0 && $cycleCount === 0) {
                    if (delete_payment_table_exists($pdo, 'gold_coin_monthly_schedule')
                        && delete_payment_column_exists($pdo, 'gold_coin_monthly_schedule', 'group_id')) {
                        $pdo->prepare('DELETE FROM gold_coin_monthly_schedule WHERE group_id=?')->execute([$goldGroupId]);
                    }
                    $pdo->prepare('DELETE FROM gold_coin_members WHERE group_id=?')->execute([$goldGroupId]);
                    $pdo->prepare('DELETE FROM gold_coin_groups WHERE id=?')->execute([$goldGroupId]);
                }
            }
        }
    }

    // IMPORTANT: remove only the ACTIVE Land Saving membership created by this bill.
// Historical WINNER / RETURN_PENDING / EXITED records are preserved.
// If the membership has payment_id, use the exact bill-to-membership link.
// Older installations without payment_id use a safe customer + branch + amount fallback.
if (delete_payment_table_exists($pdo, 'land_saving_members')
    && delete_payment_table_exists($pdo, 'land_saving_groups')) {

    $hasPaymentId = delete_payment_column_exists($pdo, 'land_saving_members', 'payment_id');
    $hasStatus = delete_payment_column_exists($pdo, 'land_saving_members', 'status');
    $hasCustomer = delete_payment_column_exists($pdo, 'land_saving_members', 'customer_id');
    $hasGroupId = delete_payment_column_exists($pdo, 'land_saving_members', 'group_id');

    $customerId = (int)($bill['customer_id'] ?? 0);
    $branchId = (int)($bill['branch_id'] ?? 0);
    $amount = (float)($bill['amount'] ?? 0);
    $landSavingMembershipIds = [];

    if ($hasCustomer && $hasGroupId && $customerId > 0) {

        // 1) Preferred path: exact membership created from this payment.
        if ($hasPaymentId) {
            $sql = 'SELECT m.id
                    FROM land_saving_members m
                    WHERE m.payment_id = ?';
            if ($hasStatus) {
                $sql .= " AND UPPER(COALESCE(m.status,'')) = 'ACTIVE'";
            }
            $sql .= ' FOR UPDATE';

            $q = $pdo->prepare($sql);
            $q->execute([$id]);
            $landSavingMembershipIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        }

        // 2) Legacy path: membership has no payment_id.
        if (!$landSavingMembershipIds) {
            $schemeColumns = [];
            foreach (['scheme', 'scheme_name', 'scheme_type'] as $candidate) {
                if (delete_payment_column_exists($pdo, 'payments', $candidate)) {
                    $schemeColumns[] = $candidate;
                }
            }

            // Check whether another Land Saving bill should keep the membership alive.
            $where = ['customer_id = ?', 'id <> ?'];
            $args = [$customerId, $id];

            if ($branchId > 0 && delete_payment_column_exists($pdo, 'payments', 'branch_id')) {
                $where[] = 'branch_id = ?';
                $args[] = $branchId;
            }

            if ($amount > 0 && delete_payment_column_exists($pdo, 'payments', 'amount')) {
                $where[] = 'ABS(amount - ?) < 0.01';
                $args[] = $amount;
            }

            if ($schemeColumns) {
                $schemeParts = [];
                foreach ($schemeColumns as $col) {
                    $schemeParts[] = "LOWER(COALESCE(`{$col}`,'')) LIKE ?";
                    $args[] = '%land saving%';
                }
                $where[] = '(' . implode(' OR ', $schemeParts) . ')';
            }

            $q = $pdo->prepare(
                'SELECT id FROM payments WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
            );
            $q->execute($args);
            $hasAnotherLandSavingBill = (bool)$q->fetchColumn();

            if (!$hasAnotherLandSavingBill) {
                $sql = 'SELECT m.id
                        FROM land_saving_members m
                        INNER JOIN land_saving_groups g ON g.id = m.group_id
                        WHERE m.customer_id = ?';
                $params = [$customerId];

                if ($hasStatus) {
                    $sql .= " AND UPPER(COALESCE(m.status,'')) = 'ACTIVE'";
                }

                if ($branchId > 0 && delete_payment_column_exists($pdo, 'land_saving_groups', 'branch_id')) {
                    $sql .= ' AND g.branch_id = ?';
                    $params[] = $branchId;
                }

                if ($amount > 0 && delete_payment_column_exists($pdo, 'land_saving_groups', 'monthly_contribution')) {
                    $sql .= ' AND ABS(g.monthly_contribution - ?) < 0.01';
                    $params[] = $amount;
                }

                $sql .= ' FOR UPDATE';

                $q = $pdo->prepare($sql);
                $q->execute($params);
                $landSavingMembershipIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            }
        }

        // Physically remove the ACTIVE membership from the group.
        // This is required because the group member list/count is row-based.
        // Historical winner/shuffle records are untouched.
        if ($landSavingMembershipIds) {
            $placeholders = implode(',', array_fill(0, count($landSavingMembershipIds), '?'));

            // Capture the group IDs before deleting the membership rows.
            $groupIdsQ = $pdo->prepare("SELECT DISTINCT group_id FROM land_saving_members WHERE id IN ($placeholders)");
            $groupIdsQ->execute($landSavingMembershipIds);
            $affectedGroupIds = array_map('intval', $groupIdsQ->fetchAll(PDO::FETCH_COLUMN));

            if ($hasStatus) {
                $q = $pdo->prepare(
                    "DELETE FROM land_saving_members
                     WHERE id IN ($placeholders)
                       AND UPPER(COALESCE(status,'')) = 'ACTIVE'"
                );
            } else {
                $q = $pdo->prepare(
                    "DELETE FROM land_saving_members
                     WHERE id IN ($placeholders)"
                );
            }

            $q->execute($landSavingMembershipIds);

            // If the deleted bill was the last active member of the group and the
            // group has no shuffle/winner history, remove the now-empty group too.
            // This prevents an orphan 0/20 group from remaining in the group list.

            foreach ($affectedGroupIds as $affectedGroupId) {
                $remainingQ = $pdo->prepare("SELECT COUNT(*) FROM land_saving_members WHERE group_id=? AND status<>'REMOVED'");
                $remainingQ->execute([$affectedGroupId]);
                $remainingMembers = (int)$remainingQ->fetchColumn();

                $historyQ = $pdo->prepare("SELECT COUNT(*) FROM land_saving_cycles WHERE group_id=?");
                $historyQ->execute([$affectedGroupId]);
                $historyCount = (int)$historyQ->fetchColumn();

                if ($remainingMembers === 0 && $historyCount === 0) {
                    if (delete_payment_table_exists($pdo, 'land_saving_monthly_schedule')
                        && delete_payment_column_exists($pdo, 'land_saving_monthly_schedule', 'group_id')) {
                        $pdo->prepare('DELETE FROM land_saving_monthly_schedule WHERE group_id=?')->execute([$affectedGroupId]);
                    }
                    // Remove any leftover membership rows before deleting the group,
                    // so this also works on databases without ON DELETE CASCADE.
                    $pdo->prepare('DELETE FROM land_saving_members WHERE group_id=?')->execute([$affectedGroupId]);
                    $pdo->prepare('DELETE FROM land_saving_groups WHERE id=?')->execute([$affectedGroupId]);
                }
            }
        }
    }
}

    $pdo->commit();

    // Delete uploaded proof files only after the DB transaction succeeds. Keep within the
    // expected upload directory and do not remove files still referenced by another record.
    $uploadRoot = realpath(__DIR__ . '/uploads/deposit_proofs');
    if ($uploadRoot !== false) {
        foreach (array_unique($proofFilesToDelete) as $relativePath) {
            $normalized = str_replace('\\', '/', ltrim((string)$relativePath, '/'));
            if (strpos($normalized, 'uploads/deposit_proofs/') !== 0) continue;
            $fileName = substr($normalized, strlen('uploads/deposit_proofs/'));
            if ($fileName === '' || strpos($fileName, '/') !== false || strpos($fileName, '..') !== false) continue;
            $candidate = $uploadRoot . DIRECTORY_SEPARATOR . $fileName;
            $realFile = realpath($candidate);
            if ($realFile === false || strpos($realFile, $uploadRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($realFile)) continue;

            $stillUsed = false;
            if (delete_payment_table_exists($pdo, 'payments')
                && delete_payment_column_exists($pdo, 'payments', 'proof_path')) {
                $q = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE proof_path = ?');
                $q->execute([$relativePath]);
                $stillUsed = (int)$q->fetchColumn() > 0;
            }
            if (!$stillUsed && delete_payment_table_exists($pdo, 'payment_proofs')
                && delete_payment_column_exists($pdo, 'payment_proofs', 'proof_path')) {
                $q = $pdo->prepare('SELECT COUNT(*) FROM payment_proofs WHERE proof_path = ?');
                $q->execute([$relativePath]);
                $stillUsed = (int)$q->fetchColumn() > 0;
            }
            if (!$stillUsed) @unlink($realFile);
        }
    }

    $returnTo = (($_POST['return_to'] ?? '') === 'old_bills.php') ? 'old_bills.php' : 'index.php';
    header('Location: ' . $returnTo . '?deleted=1');
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('delete_payment.php failed for payment ID ' . $id . ': ' . $e->getMessage());
    http_response_code(500);
    exit('Could not delete this bill. The deletion was rolled back; please check the database error log. Reference: DP-' . $id);
}
