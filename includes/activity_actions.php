<?php
/**
 * Action registry for activity log.
 */

const ACTIVITY_REGISTRY = [
    'status_changed' => ['label' => 'Status changed', 'category' => 'Staff and access', 'severity' => 'info'],
    'tasks_released' => ['label' => 'Tasks released', 'category' => 'Tasks', 'severity' => 'notice'],
    'officer_timed_out' => ['label' => 'Officer timed out', 'category' => 'Staff and access', 'severity' => 'notice'],
    'tasks_distributed' => ['label' => 'Tasks distributed', 'category' => 'Tasks', 'severity' => 'notice'],
    'task_reassigned' => ['label' => 'Task reassigned', 'category' => 'Tasks', 'severity' => 'notice'],
    'task_started' => ['label' => 'Task started', 'category' => 'Tasks', 'severity' => 'info'],
    'task_completed' => ['label' => 'Task completed', 'category' => 'Tasks', 'severity' => 'notice'],
    'officer_created' => ['label' => 'Officer created', 'category' => 'Staff and access', 'severity' => 'important'],
    'officer_deactivated' => ['label' => 'Officer deactivated', 'category' => 'Staff and access', 'severity' => 'important'],
    'officer_reactivated' => ['label' => 'Officer reactivated', 'category' => 'Staff and access', 'severity' => 'info'],
    'password_reset' => ['label' => 'Password reset', 'category' => 'Staff and access', 'severity' => 'important'],
    'officer_forced_offline' => ['label' => 'Officer forced offline', 'category' => 'Staff and access', 'severity' => 'important'],
    'password_changed' => ['label' => 'Password changed', 'category' => 'Staff and access', 'severity' => 'info'],
    'risk_weights_changed' => ['label' => 'Risk weights changed', 'category' => 'Scoring', 'severity' => 'important'],
    'payment_recorded' => ['label' => 'Payment recorded', 'category' => 'Payments', 'severity' => 'notice'],
    'payment_voided' => ['label' => 'Payment voided', 'category' => 'Payments', 'severity' => 'important'],
    'promise_recorded' => ['label' => 'Promise recorded', 'category' => 'Promises', 'severity' => 'info'],
    'promise_fulfilled' => ['label' => 'Promise fulfilled', 'category' => 'Promises', 'severity' => 'notice'],
    'promise_broken' => ['label' => 'Promise broken', 'category' => 'Promises', 'severity' => 'important'],
    'message_sent' => ['label' => 'Message sent', 'category' => 'Messaging', 'severity' => 'info'],
    'priority_escalated' => ['label' => 'Priority escalated', 'category' => 'Scoring', 'severity' => 'important'],
    'rescore_failed' => ['label' => 'Rescore failed', 'category' => 'Scoring', 'severity' => 'important'],
    'login_success' => ['label' => 'Login success', 'category' => 'Staff and access', 'severity' => 'info'],
    'login_failed' => ['label' => 'Login failed', 'category' => 'Staff and access', 'severity' => 'important'],
    'logout' => ['label' => 'Logout', 'category' => 'Staff and access', 'severity' => 'info'],
    'do_not_contact_changed' => ['label' => 'Do Not Contact changed', 'category' => 'Accounts', 'severity' => 'important'],
    'sms_settings_changed' => ['label' => 'SMS settings changed', 'category' => 'Settings', 'severity' => 'important'],
    'activity_log_exported' => ['label' => 'Activity log exported', 'category' => 'System', 'severity' => 'notice'],
    'company_created' => ['label' => 'Company created', 'category' => 'Companies', 'severity' => 'important'],
    'company_deactivated' => ['label' => 'Company paused', 'category' => 'Companies', 'severity' => 'important'],
    'company_activated' => ['label' => 'Company reactivated', 'category' => 'Companies', 'severity' => 'notice'],
    'import_uploaded' => ['label' => 'Import uploaded', 'category' => 'System', 'severity' => 'notice'],
    'import_committed' => ['label' => 'Import committed', 'category' => 'System', 'severity' => 'important'],
    'import_discarded' => ['label' => 'Import discarded', 'category' => 'System', 'severity' => 'notice'],
    'import_rescored' => ['label' => 'Import rescored', 'category' => 'System', 'severity' => 'notice'],
    'organization_created' => ['label' => 'Company registered', 'category' => 'Companies', 'severity' => 'important'],
    'company_viewed' => ['label' => 'Company opened by platform owner', 'category' => 'Companies', 'severity' => 'notice'],
    'risk_score_calculated' => ['label' => 'Risk score calculated', 'category' => 'Scoring', 'severity' => 'info'],
    'scores_recalculated' => ['label' => 'Scores recalculated', 'category' => 'Scoring', 'severity' => 'notice'],
    'task_assigned' => ['label' => 'Task assigned', 'category' => 'Tasks', 'severity' => 'info'],
    'page_viewed' => ['label' => 'Page opened', 'category' => 'Navigation', 'severity' => 'info'],
];

function getActionInfo(string $action): array
{
    return ACTIVITY_REGISTRY[$action] ?? [
        'label' => ucfirst(str_replace('_', ' ', $action)),
        'category' => 'Other',
        'severity' => 'info',
    ];
}

function describeActivity(array $row): string
{
    $action = $row['Action'] ?? '';
    $userName = $row['Full_Name'] ?? 'System';
    $clientName = $row['Customer_Name'] ?? 'Account';

    return match ($action) {
        'payment_recorded' => "{$userName} recorded a payment on {$clientName}'s account.",
        'payment_voided' => "{$userName} voided a payment on {$clientName}'s account.",
        'promise_recorded' => "{$userName} recorded a promise to pay for {$clientName}.",
        'message_sent' => "{$userName} sent a message to {$clientName}.",
        'task_completed' => "{$userName} completed the task for {$clientName}.",
        'task_started' => "{$userName} started working on {$clientName}'s task.",
        'login_success' => "{$userName} logged in successfully.",
        'logout' => "{$userName} logged out.",
        'login_failed' => "A login failed for email: " . ($row['Description'] ?? ''),
        // Company-level events already carry a complete sentence in Description.
        'company_activated' => (string)($row['Description'] ?: 'Company reactivated by the platform administrator.'),
        'company_deactivated' => (string)($row['Description'] ?: 'Company paused by the platform administrator.'),
        'company_created' => (string)($row['Description'] ?: 'Company registered by the platform administrator.'),
        'organization_created' => (string)($row['Description'] ?: 'Company registered by the platform administrator.'),
        'company_viewed' => "{$userName} opened a company from the platform portfolio.",
        'risk_score_calculated' => "{$userName} recalculated the risk score for {$clientName}.",
        'scores_recalculated' => "{$userName} recalculated scores across the portfolio.",
        'page_viewed' => $userName . ' ' . (($d = (string)($row['Description'] ?? '')) !== '' ? lcfirst($d) : 'opened a page.'),
        // Platform-level events carry no account, so their own description is
        // already the clearest sentence - do not wrap it in the account template.
        default => (!empty($row['Description']) && empty($row['Account_ID']))
            ? "{$userName}: {$row['Description']}"
            : "{$userName} performed {$action} on {$clientName}.",
    };
}
