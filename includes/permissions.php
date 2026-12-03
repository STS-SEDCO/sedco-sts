<?php
declare(strict_types=1);

/** Shared server-side policy, also used by the navigation and regression tests. */
function normalized_role(?string $role): string
{
    return $role === 'head_of_division' ? 'head_of_department' : (string) $role;
}

function sts_access_user(?array $user = null): ?array
{
    $user ??= function_exists('current_user') ? current_user() : null;
    if (!$user || (int) ($user['id'] ?? 0) <= 0 || (int) ($user['is_active'] ?? 1) !== 1) {
        return null;
    }
    return in_array(normalized_role($user['role'] ?? ''), [
        'admin', 'staff', 'training_section', 'head_of_department',
        'general_manager', 'pengerusi_besar', 'finance',
    ], true) ? $user : null;
}

function sts_page_roles(): array
{
    $all = ['admin', 'staff', 'training_section', 'head_of_department', 'general_manager', 'pengerusi_besar', 'finance'];
    $reviewers = ['admin', 'training_section', 'head_of_department', 'general_manager', 'pengerusi_besar'];
    $custodians = ['admin', 'training_section'];
    return [
        'dashboard' => $all,
        'task' => [...$reviewers, 'staff'],
        'training-calendar' => $all,
        'application-status' => $all,
        'employee-training-history' => $all,
        'global-search' => $all,
        'profile' => $all,
        'notifications' => $all,
        'submissions' => $reviewers,
        'approval-history' => [...$reviewers, 'finance'],
        'training-operations' => $custodians,
        'reports' => $custodians,
        'monthly-report' => $custodians,
        'export_applications' => $custodians,
        'tea' => ['head_of_department'],
        'admin-users' => ['admin'],
        'admin-settings' => ['admin'],
        'admin-system-health' => ['admin'],
        'audit-log' => ['admin'],
    ];
}

function user_can_access_page(string $page, ?array $user = null): bool
{
    $user = sts_access_user($user);
    return $user !== null
        && in_array(normalized_role($user['role'] ?? ''), sts_page_roles()[$page] ?? [], true);
}

function user_visible_pages(?array $user = null): array
{
    $user = sts_access_user($user);
    return $user ? array_values(array_filter(
        array_keys(sts_page_roles()),
        static fn (string $page): bool => user_can_access_page($page, $user)
    )) : [];
}

function user_can_review_applications(?array $user = null): bool
{
    return user_can_access_page('submissions', $user);
}

function user_can_submit_form_type(string $formType, ?array $user = null): bool
{
    $user = sts_access_user($user);
    if (!$user) {
        return false;
    }
    $role = normalized_role($user['role'] ?? '');
    return match (strtoupper($formType)) {
        'TEA' => $role === 'head_of_department',
        'BPL', 'PKK' => in_array($role, ['admin', 'staff', 'training_section', 'head_of_department', 'general_manager', 'pengerusi_besar'], true),
        default => false,
    };
}

function review_stage_for_role(?string $role): ?string
{
    return match (normalized_role($role)) {
        'training_section' => 'training',
        'head_of_department' => 'hod',
        'general_manager' => 'gm',
        'pengerusi_besar' => 'chairman',
        'finance' => 'finance', // Historical records only; never an active queue.
        default => null,
    };
}

function role_label(?string $role): string
{
    return match (normalized_role($role)) {
        'staff' => 'Staff / Applicant',
        'head_of_department' => 'Head of Department',
        'training_section' => 'Training Department',
        'general_manager' => 'General Manager',
        'pengerusi_besar' => 'Pengerusi',
        'finance' => 'Kewangan (Legacy)',
        'admin' => 'System Administrator',
        default => 'User',
    };
}

function stage_label(?string $stage): string
{
    return match ($stage) {
        'training' => 'Training Department',
        'hod' => 'Head of Department',
        'gm' => 'General Manager',
        'chairman' => 'Pengerusi',
        'training_final' => 'Training Department (Final Action)',
        'finance' => 'Kewangan (Legacy)',
        'completed' => 'Completed',
        default => 'Pending',
    };
}

function user_can_review_stage(string $stage, ?array $user = null): bool
{
    $user = sts_access_user($user);
    if (!$user || !in_array($stage, ['training', 'hod', 'gm', 'chairman', 'training_final'], true)) {
        return false;
    }
    $role = normalized_role($user['role'] ?? '');
    if ($role === 'admin') {
        return true;
    }
    if ($role === 'training_section') {
        return in_array($stage, ['training', 'training_final'], true);
    }
    return review_stage_for_role($role) === $stage;
}
