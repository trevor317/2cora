<?php
/**
 * Task Management & Workload Distribution Engine.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/risk_engine.php';
require_once __DIR__ . '/risk_inputs.php';
require_once __DIR__ . '/risk_save.php';
require_once __DIR__ . '/messaging.php';

const WORKLOAD_POINTS = [
    'Critical' => 5,
    'High'     => 3,
    'Medium'   => 2,
    'Low'      => 1,
];

// Presence, not preference: anyone signed in can receive a task. Legacy
// 'busy' / 'paused' rows are swept to available by the login heartbeat.
const WORKING_STATUSES = ['available'];
const MAX_OPEN_TASKS_PER_OFFICER = 10;
const MAX_POINTS_PER_OFFICER = 30;
const DEFAULT_DISTRIBUTE_PRIORITIES = ['Critical', 'High'];
const RECONTACT_COOLDOWN_HOURS = 24;
const STALE_AFTER_MINUTES = 30;

function recommendedAction(string $priority): string
{
    return match ($priority) {
        'Critical' => 'Immediate human follow-up',
        'High'     => 'Officer follow-up today',
        'Medium'   => 'Follow-up message or call',
        'Low'      => 'Routine reminder',
        default    => 'Follow-up',
    };
}

function setUserStatus(PDO $db, string $userId, string $newStatus, ?string $byUserId = null): void
{
    $valid = ['offline', 'logged_in', 'available'];
    if (!in_array($newStatus, $valid, true)) {
        throw new Exception('Invalid status.');
    }

    $stmt = $db->prepare("UPDATE `user` SET Status = ?, Status_Changed_At = NOW() WHERE User_ID = ?");
    $stmt->execute([$newStatus, $userId]);

    if (isset($_SESSION['user_id']) && $_SESSION['user_id'] === $userId) {
        $_SESSION['status'] = $newStatus;
    }

    $orgId = $_SESSION['organization_id'] ?? '';
    if (!$orgId) {
        $orgStmt = $db->prepare("SELECT Organization_ID FROM `user` WHERE User_ID = ?");
        $orgStmt->execute([$userId]);
        $orgId = $orgStmt->fetchColumn() ?: '';
    }

    if ($orgId) {
        $log = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Action, Description)
            VALUES (?, ?, ?, 'status_changed', ?)
        ");
        $log->execute([generateUUID(), $orgId, $byUserId ?? $userId, json_encode(['target_user' => $userId, 'status' => $newStatus])]);
    }
}

function releaseTasks(PDO $db, string $officerId, string $orgId, string $byUserId, string $reason, ?array $taskIds = null): int
{
    if ($taskIds !== null && empty($taskIds)) {
        return 0;
    }

    $sql = "
        UPDATE task_assignment
        SET Status = 'reassigned', Released_At = NOW(), Released_By = ?, Release_Reason = ?
        WHERE Officer_ID = ? AND Organization_ID = ? AND Status IN ('open', 'in_progress')
    ";
    $params = [$byUserId, $reason, $officerId, $orgId];

    if ($taskIds !== null) {
        $in = str_repeat('?,', count($taskIds) - 1) . '?';
        $sql .= " AND Task_ID IN ($in)";
        $params = array_merge($params, $taskIds);
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $count = $stmt->rowCount();

    if ($count > 0) {
        $log = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Action, Description)
            VALUES (?, ?, ?, 'tasks_released', ?)
        ");
        $log->execute([generateUUID(), $orgId, $byUserId, json_encode(['officer_id' => $officerId, 'count' => $count, 'reason' => $reason])]);
    }

    return $count;
}

function releaseStaleOfficers(PDO $db, string $orgId): void
{
    $stmt = $db->prepare("
        SELECT User_ID FROM `user`
        WHERE Organization_ID = ? AND Status IN ('available', 'busy', 'paused')  /* legacy values included on purpose */
          AND Last_Seen_At IS NOT NULL AND Last_Seen_At < DATE_SUB(NOW(), INTERVAL ? MINUTE)
    ");
    $stmt->execute([$orgId, STALE_AFTER_MINUTES]);
    $staleUsers = $stmt->fetchAll();

    foreach ($staleUsers as $u) {
        $uid = $u['User_ID'];
        setUserStatus($db, $uid, 'offline', $uid);
        releaseTasks($db, $uid, $orgId, $uid, 'Officer inactive');

        $log = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Action, Description)
            VALUES (?, ?, ?, 'officer_timed_out', ?)
        ");
        $log->execute([generateUUID(), $orgId, $uid, json_encode(['officer_id' => $uid])]);
    }
}

function getAssignmentPool(PDO $db, string $orgId, array $priorities): array
{
    // Find accounts with balance > 0, customer DNC = 0, no open/in_progress task, not completed in last 24h (unless priority band is higher)
    // First, let's pull all eligible accounts with their latest risk score
    $sql = "
        SELECT
            a.Account_ID,
            a.Outstanding_Balance,
            a.Due_Date,
            c.Customer_ID,
            c.Full_Name,
            c.Phone,
            c.Do_Not_Contact,
            rs.score,
            rs.priority_level,
            rs.calculation_date,
            GREATEST(0, DATEDIFF(CURRENT_DATE, a.Due_Date)) as days_overdue
        FROM account a
        JOIN customer c ON a.customer_id = c.customer_id
        LEFT JOIN (
            SELECT rs1.*
            FROM risk_score rs1
            LEFT JOIN risk_score rs2
                ON rs1.account_id = rs2.account_id
                AND (rs1.calculation_date < rs2.calculation_date
                     OR (rs1.calculation_date = rs2.calculation_date AND rs1.riskscore_id < rs2.riskscore_id))
            WHERE rs2.riskscore_id IS NULL
        ) rs ON a.account_id = rs.account_id
        WHERE c.organization_id = ? AND a.outstanding_balance > 0
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute([$orgId]);
    $allAccounts = $stmt->fetchAll();

    $pool = [];
    $notScoredCount = 0;
    $dncCount = 0;

    $ranks = ['Low' => 1, 'Medium' => 2, 'High' => 3, 'Critical' => 4];

    foreach ($allAccounts as $acc) {
        if ($acc['Do_Not_Contact'] == 1) {
            $dncCount++;
            continue;
        }
        if (empty($acc['priority_level'])) {
            $notScoredCount++;
            continue;
        }
        if (!in_array($acc['priority_level'], $priorities, true)) {
            continue;
        }

        // Check if active task exists
        $taskChk = $db->prepare("SELECT Task_ID FROM task_assignment WHERE Account_ID = ? AND Status IN ('open', 'in_progress') LIMIT 1");
        $taskChk->execute([$acc['Account_ID']]);
        if ($taskChk->fetch()) {
            continue;
        }

        // Check completion in last 24h
        $compChk = $db->prepare("
            SELECT Priority_At_Assignment FROM task_assignment
            WHERE Account_ID = ? AND Status = 'completed' AND Completed_At >= DATE_SUB(NOW(), INTERVAL ? HOUR)
            ORDER BY Completed_At DESC LIMIT 1
        ");
        $compChk->execute([$acc['Account_ID'], RECONTACT_COOLDOWN_HOURS]);
        $lastCompleted = $compChk->fetch();

        if ($lastCompleted) {
            $prevPriority = $lastCompleted['Priority_At_Assignment'] ?? 'Low';
            if ($ranks[$acc['priority_level']] <= ($ranks[$prevPriority] ?? 0)) {
                // Cooldown active and priority not higher
                continue;
            }
        }

        $pool[] = $acc;
    }

    // Sort pool: Priority (Critical first -> ranks desc), then score desc, then days overdue desc
    usort($pool, function($a, $b) use ($ranks) {
        $pA = $ranks[$a['priority_level']] ?? 0;
        $pB = $ranks[$b['priority_level']] ?? 0;
        if ($pA !== $pB) {
            return $pB <=> $pA; // higher priority first
        }
        if ($a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        return $b['days_overdue'] <=> $a['days_overdue'];
    });

    return [
        'pool'             => $pool,
        'not_scored_count' => $notScoredCount,
        'dnc_count'        => $dncCount,
    ];
}

function getOfficerLoads(PDO $db, string $orgId): array
{
    $stmt = $db->prepare("
        SELECT u.User_ID, u.Full_Name, u.Email, u.Role_ID, u.Status, u.Is_Active, u.Last_Seen_At,
               (SELECT COUNT(*) FROM task_assignment t WHERE t.Officer_ID = u.User_ID AND t.Status IN ('open', 'in_progress')) as open_tasks_count,
               (SELECT COALESCE(SUM(t.Workload_Points), 0) FROM task_assignment t WHERE t.Officer_ID = u.User_ID AND t.Status IN ('open', 'in_progress')) as open_points,
               (SELECT COUNT(*) FROM task_assignment t WHERE t.Officer_ID = u.User_ID AND t.Status = 'completed' AND DATE(t.Completed_At) = CURDATE()) as completed_today
        FROM `user` u
        WHERE u.Organization_ID = ? AND u.Role_ID IN ('admin', 'officer', 'supervisor') AND u.Is_Active = 1
        ORDER BY u.Full_Name
    ");
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

function distributeTasks(PDO $db, string $orgId, string $byUserId, array $options = []): array
{
    $priorities = $options['priorities'] ?? DEFAULT_DISTRIBUTE_PRIORITIES;
    $dryRun = $options['dry_run'] ?? false;

    releaseStaleOfficers($db, $orgId);

    $poolData = getAssignmentPool($db, $orgId, $priorities);
    $pool = $poolData['pool'];

    // Get working officers
    $officers = getOfficerLoads($db, $orgId);
    $workingOfficers = [];
    foreach ($officers as $o) {
        if ($o['Is_Active'] == 1 && in_array($o['Status'], WORKING_STATUSES, true)) {
            $workingOfficers[$o['User_ID']] = [
                'user_id'       => $o['User_ID'],
                'full_name'     => $o['Full_Name'],
                'open_tasks'    => (int)$o['open_tasks_count'],
                'points'        => (int)$o['open_points'],
            ];
        }
    }

    $assignmentsPerOfficer = [];
    foreach ($workingOfficers as $uid => $_) {
        $assignmentsPerOfficer[$uid] = [];
    }

    $leftoverCount = 0;

    if (!empty($workingOfficers)) {
        foreach ($pool as $acc) {
            $points = WORKLOAD_POINTS[$acc['priority_level']] ?? 1;

            // Find eligible officer: lowest points, below caps. Tie break: fewer open tasks, then User_ID
            $eligible = [];
            foreach ($workingOfficers as $uid => $o) {
                if ($o['open_tasks'] + 1 <= MAX_OPEN_TASKS_PER_OFFICER && $o['points'] + $points <= MAX_POINTS_PER_OFFICER) {
                    $eligible[] = $o;
                }
            }

            if (empty($eligible)) {
                $leftoverCount++;
                continue;
            }

            // Sort eligible by points asc, open_tasks asc, user_id asc
            usort($eligible, function($a, $b) use ($workingOfficers) {
                if ($a['points'] !== $b['points']) {
                    return $a['points'] <=> $b['points'];
                }
                if ($a['open_tasks'] !== $b['open_tasks']) {
                    return $a['open_tasks'] <=> $b['open_tasks'];
                }
                return strcmp($a['user_id'], $b['user_id']);
            });

            $chosen = $eligible[0];
            $cId = $chosen['user_id'];

            $assignmentsPerOfficer[$cId][] = [
                'account_id' => $acc['Account_ID'],
                'full_name'  => $acc['Full_Name'],
                'priority'   => $acc['priority_level'],
                'score'      => $acc['score'],
                'points'     => $points,
            ];

            // Update local working load tracking for subsequent iterations
            $workingOfficers[$cId]['open_tasks']++;
            $workingOfficers[$cId]['points'] += $points;
        }
    } else {
        $leftoverCount = count($pool);
    }

    if (!$dryRun && $leftoverCount < count($pool) + 1) { // if any assignments made or attempted
        $db->beginTransaction();
        try {
            // Lock organization row
            $orgLock = $db->prepare("SELECT * FROM organization WHERE Organization_ID = ? FOR UPDATE");
            $orgLock->execute([$orgId]);

            $logCounts = [];
            foreach ($assignmentsPerOfficer as $uid => $accs) {
                if (empty($accs)) continue;
                $logCounts[$uid] = count($accs);

                foreach ($accs as $item) {
                    // Re-check no active task
                    $chk = $db->prepare("SELECT Task_ID FROM task_assignment WHERE Account_ID = ? AND Status IN ('open', 'in_progress') LIMIT 1");
                    $chk->execute([$item['account_id']]);
                    if ($chk->fetch()) continue;

                    $ins = $db->prepare("
                        INSERT INTO task_assignment (
                            Task_ID, Organization_ID, Account_ID, Officer_ID, Status,
                            Assigned_At, Assigned_By, Assignment_Type, Priority_At_Assignment,
                            Score_At_Assignment, Workload_Points
                        ) VALUES (?, ?, ?, ?, 'open', NOW(), ?, 'auto', ?, ?, ?)
                    ");
                    $ins->execute([
                        generateUUID(), $orgId, $item['account_id'], $uid, $byUserId,
                        $item['priority'], $item['score'], $item['points']
                    ]);
                }
            }

            if (!empty($logCounts)) {
                $log = $db->prepare("
                    INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Action, Description)
                    VALUES (?, ?, ?, 'tasks_distributed', ?)
                ");
                $log->execute([generateUUID(), $orgId, $byUserId, json_encode($logCounts)]);
            }

            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    return [
        'assignments'      => $assignmentsPerOfficer,
        'leftover_count'   => $leftoverCount,
        'not_scored_count' => $poolData['not_scored_count'],
        'dnc_count'        => $poolData['dnc_count'],
    ];
}

function assignAccountToOfficer(PDO $db, string $accountId, string $officerId, string $orgId, string $byUserId): string
{
    // Verify officer is active and working status
    $stmt = $db->prepare("SELECT User_ID, Status, Is_Active FROM `user` WHERE User_ID = ? AND Organization_ID = ?");
    $stmt->execute([$officerId, $orgId]);
    $off = $stmt->fetch();
    if (!$off || $off['Is_Active'] == 0 || !in_array($off['Status'], WORKING_STATUSES, true)) {
        throw new Exception('Officer is not active or available.');
    }

    // Check account active task
    $chk = $db->prepare("SELECT Task_ID FROM task_assignment WHERE Account_ID = ? AND Status IN ('open', 'in_progress') LIMIT 1");
    $chk->execute([$accountId]);
    if ($chk->fetch()) {
        throw new Exception('Account already has an active task.');
    }

    // Get latest score
    $sc = getLatestScore($db, $accountId);
    $priority = $sc['priority_level'] ?? 'Medium';
    $score = (int)($sc['score'] ?? 50);
    $points = WORKLOAD_POINTS[$priority] ?? 2;

    $taskId = generateUUID();
    $ins = $db->prepare("
        INSERT INTO task_assignment (
            Task_ID, Organization_ID, Account_ID, Officer_ID, Status,
            Assigned_At, Assigned_By, Assignment_Type, Priority_At_Assignment,
            Score_At_Assignment, Workload_Points
        ) VALUES (?, ?, ?, ?, 'open', NOW(), ?, 'manual', ?, ?, ?)
    ");
    $ins->execute([$taskId, $orgId, $accountId, $officerId, $byUserId, $priority, $score, $points]);

    $log = $db->prepare("
        INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Account_ID, Action, Description)
        VALUES (?, ?, ?, ?, 'task_assigned', ?)
    ");
    $log->execute([generateUUID(), $orgId, $byUserId, $accountId, json_encode(['officer_id' => $officerId])]);

    return $taskId;
}

function reassignTask(PDO $db, string $taskId, string $newOfficerId, string $orgId, string $byUserId, string $reason): void
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
        throw new Exception('Reason must be between 5 and 255 characters.');
    }

    $stmt = $db->prepare("SELECT * FROM task_assignment WHERE Task_ID = ? AND Organization_ID = ? AND Status IN ('open', 'in_progress')");
    $stmt->execute([$taskId, $orgId]);
    $task = $stmt->fetch();
    if (!$task) {
        throw new Exception('Task not found or not open/in_progress.');
    }

    // Verify new officer
    $offStmt = $db->prepare("SELECT Status, Is_Active FROM `user` WHERE User_ID = ? AND Organization_ID = ?");
    $offStmt->execute([$newOfficerId, $orgId]);
    $off = $offStmt->fetch();
    if (!$off || $off['Is_Active'] == 0 || !in_array($off['Status'], WORKING_STATUSES, true)) {
        throw new Exception('Target officer is not active or available.');
    }

    $db->beginTransaction();
    try {
        // Mark old task reassigned
        $upd = $db->prepare("
            UPDATE task_assignment
            SET Status = 'reassigned', Released_At = NOW(), Released_By = ?, Release_Reason = ?
            WHERE Task_ID = ?
        ");
        $upd->execute([$byUserId, $reason, $taskId]);

        // Insert new open task
        $ins = $db->prepare("
            INSERT INTO task_assignment (
                Task_ID, Organization_ID, Account_ID, Officer_ID, Status,
                Assigned_At, Assigned_By, Assignment_Type, Priority_At_Assignment,
                Score_At_Assignment, Workload_Points
            ) VALUES (?, ?, ?, ?, 'open', NOW(), ?, 'manual', ?, ?, ?)
        ");
        $ins->execute([
            generateUUID(), $orgId, $task['Account_ID'], $newOfficerId, $byUserId,
            $task['Priority_At_Assignment'], $task['Score_At_Assignment'], $task['Workload_Points']
        ]);

        $log = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Account_ID, Action, Description)
            VALUES (?, ?, ?, ?, 'task_reassigned', ?)
        ");
        $log->execute([generateUUID(), $orgId, $byUserId, $task['Account_ID'], json_encode(['from_officer' => $task['Officer_ID'], 'to_officer' => $newOfficerId, 'reason' => $reason])]);

        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function startTask(PDO $db, string $taskId, string $officerId): void
{
    $stmt = $db->prepare("SELECT * FROM task_assignment WHERE Task_ID = ? AND Officer_ID = ? AND Status = 'open'");
    $stmt->execute([$taskId, $officerId]);
    $task = $stmt->fetch();
    if (!$task) {
        throw new Exception('Open task not found or not owned by you.');
    }

    // Check if officer already has an in_progress task
    $inProgChk = $db->prepare("SELECT Task_ID FROM task_assignment WHERE Officer_ID = ? AND Status = 'in_progress' LIMIT 1");
    $inProgChk->execute([$officerId]);
    if ($inProgChk->fetch()) {
        throw new Exception('You already have an in_progress task. Complete or pause it before starting another.');
    }

    $db->beginTransaction();
    try {
        $upd = $db->prepare("UPDATE task_assignment SET Status = 'in_progress', Started_At = NOW() WHERE Task_ID = ?");
        $upd->execute([$taskId]);

        $log = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Account_ID, Action, Description)
            VALUES (?, ?, ?, ?, 'task_started', ?)
        ");
        $log->execute([generateUUID(), $task['Organization_ID'], $officerId, $task['Account_ID'], json_encode(['task_id' => $taskId])]);

        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function completeTask(PDO $db, string $taskId, string $officerId, string $note): void
{
    $note = trim($note);
    $stmt = $db->prepare("SELECT * FROM task_assignment WHERE Task_ID = ? AND Officer_ID = ? AND Status IN ('open', 'in_progress')");
    $stmt->execute([$taskId, $officerId]);
    $task = $stmt->fetch();
    if (!$task) {
        throw new Exception('Active task not found or not owned by you.');
    }

    $accountId = $task['Account_ID'];
    $assignedAt = $task['Assigned_At'];

    // Check if contact attempt, message, payment, or promise recorded since Assigned_At
    $contactStmt = $db->prepare("SELECT 1 FROM collection_attempt WHERE Account_ID = ? AND Officer_ID = ? AND Attempt_Date >= ? LIMIT 1");
    $contactStmt->execute([$accountId, $officerId, $assignedAt]);
    $hasContact = (bool)$contactStmt->fetch();

    if (!$hasContact) {
        $msgStmt = $db->prepare("SELECT 1 FROM message WHERE account_id = ? AND user_id = ? AND sent_date >= ? LIMIT 1");
        $msgStmt->execute([$accountId, $officerId, $assignedAt]);
        $hasContact = (bool)$msgStmt->fetch();
    }

    if (!$hasContact) {
        $payStmt = $db->prepare("SELECT 1 FROM payment p JOIN account a ON p.account_id = a.account_id WHERE p.account_id = ? AND p.created_at >= ? LIMIT 1");
        $payStmt->execute([$accountId, $assignedAt]);
        $hasContact = (bool)$payStmt->fetch();
    }

    if (!$hasContact) {
        $promStmt = $db->prepare("SELECT 1 FROM promise_to_pay WHERE account_id = ? AND recorded_by = ? AND created_at >= ? LIMIT 1");
        $promStmt->execute([$accountId, $officerId, $assignedAt]);
        $hasContact = (bool)$promStmt->fetch();
    }

    if (!$hasContact && mb_strlen($note) < 10) {
        throw new Exception('No interaction recorded since assignment. Please provide a note of at least 10 characters explaining why no contact was made.');
    }

    $db->beginTransaction();
    try {
        $upd = $db->prepare("
            UPDATE task_assignment
            SET Status = 'completed', Completed_At = NOW(), Completion_Note = ?
            WHERE Task_ID = ?
        ");
        $upd->execute([$note ?: null, $taskId]);

        // If officer has no other in_progress task, set status back to 'available'
        $otherProg = $db->prepare("SELECT Task_ID FROM task_assignment WHERE Officer_ID = ? AND Status = 'in_progress' LIMIT 1");
        $otherProg->execute([$officerId]);
        if (!$otherProg->fetch()) {
            setUserStatus($db, $officerId, 'available', $officerId);
        }

        $log = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Account_ID, Action, Description)
            VALUES (?, ?, ?, ?, 'task_completed', ?)
        ");
        $log->execute([generateUUID(), $task['Organization_ID'], $officerId, $accountId, json_encode(['task_id' => $taskId, 'note' => $note])]);

        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function completeTasksForPaidAccount(PDO $db, string $accountId, string $orgId): void
{
    try {
        $stmt = $db->prepare("
            UPDATE task_assignment
            SET Status = 'completed', Completed_At = NOW(), Completion_Note = 'Account fully paid'
            WHERE Account_ID = ? AND Organization_ID = ? AND Status IN ('open', 'in_progress')
        ");
        $stmt->execute([$accountId, $orgId]);
        $count = $stmt->rowCount();

        if ($count > 0) {
            $log = $db->prepare("
                INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Account_ID, Action, Description)
                VALUES (?, ?, ?, ?, 'task_completed', ?)
            ");
            $log->execute([generateUUID(), $orgId, $_SESSION['user_id'] ?? 'system', $accountId, json_encode(['auto_completed' => $count, 'note' => 'Account fully paid'])]);
        }
    } catch (Exception $e) {
        error_log('Failed to complete tasks for paid account: ' . $e->getMessage());
    }
}

function canAccessAccount(PDO $db, string $userId, string $role, string $accountId, string $orgId): bool
{
    if (in_array($role, ADMIN_ROLES, true)) {
        // Verify org access
        $stmt = $db->prepare("
            SELECT 1 FROM account a
            JOIN customer c ON a.customer_id = c.customer_id
            WHERE a.account_id = ? AND c.organization_id = ?
        ");
        $stmt->execute([$accountId, $orgId]);
        return (bool)$stmt->fetch();
    }

    if ($role === ROLE_OFFICER) {
        // Officer can open if they have open/in_progress task, or completed one in last 7 days
        $stmt = $db->prepare("
            SELECT 1 FROM task_assignment t
            WHERE t.Account_ID = ? AND t.Officer_ID = ? AND t.Organization_ID = ?
              AND (t.Status IN ('open', 'in_progress') OR (t.Status = 'completed' AND t.Completed_At >= DATE_SUB(NOW(), INTERVAL 7 DAY)))
            LIMIT 1
        ");
        $stmt->execute([$accountId, $userId, $orgId]);
        return (bool)$stmt->fetch();
    }

    return false;
}
