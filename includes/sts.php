<?php
declare(strict_types=1);

/**
 * Shared Smart Training System workflow helpers.
 * This file is loaded after auth.php has defined db(), current_user(),
 * normalized_role(), role_label(), and stage_label().
 */


function sts_sedco_departments(): array
{
    return [
        'Bahagian Audit Dalam (IAD)',
        'Bahagian Pembangunan Perniagaan dan Pelaburan (BDI)',
        'Bahagian Kewangan (FND)',
        'Bahagian Pembangunan Usahawan (EDD)',
        'Bahagian Pengurusan Strategik (SMD)',
        'Bahagian Pengurusan Hartanah (PMD)',
        'Bahagian Sumber Manusia dan Pentadbiran (HRAD)',
    ];
}

function sts_form_name(string $type): string
{
    return match (strtoupper($type)) {
        'BPL' => 'Permohonan Latihan',
        'PKK' => 'Penilaian Keberkesanan Kursus',
        'TEA' => 'Training Effectiveness Assessment',
        default => strtoupper($type),
    };
}

function sts_bpl_applicant_fields(): array
{
    return [
        'nama', 'bahagian', 'jawatan', 'tarikh', 'kursus', 'kaitan_kursus',
        'tajuk', 'penganjur', 'tarikh_mula', 'tarikh_tamat', 'tarikh_tutup',
        'tempat', 'yuran', 'kandungan', 'tempat_tugas', 'kenderaan',
        'kenderaan_other', 'masa_bertolak', 'masa_kembali',
        'pendahuluan', 'pendahuluan_nyatakan',
    ];
}

/** Validate both initial submissions and corrections, using the same rules. */
function sts_validate_bpl_payload(array $payload): void
{
    foreach (sts_bpl_applicant_fields() as $key) {
        if (isset($payload[$key]) && is_array($payload[$key]) && $key !== 'kenderaan') {
            throw new RuntimeException('Invalid value for ' . $key . '.');
        }
    }
    foreach (['nama', 'bahagian', 'jawatan', 'tarikh', 'kursus', 'kaitan_kursus', 'tajuk', 'penganjur', 'tarikh_mula', 'tarikh_tamat', 'tempat', 'yuran', 'kandungan'] as $key) {
        if (trim((string) ($payload[$key] ?? '')) === '') {
            throw new RuntimeException('Please complete all required applicant fields.');
        }
    }
    foreach (['tarikh_mula', 'tarikh_tamat', 'tarikh_tutup'] as $key) {
        $value = trim((string) ($payload[$key] ?? ''));
        if ($value === '' && $key === 'tarikh_tutup') continue;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new RuntimeException('Please enter valid training dates.');
        }
    }
    if ($payload['tarikh_tamat'] < $payload['tarikh_mula']) {
        throw new RuntimeException('Training end date cannot be earlier than the start date.');
    }
    $fee = str_replace([',', 'RM', ' '], '', (string) $payload['yuran']);
    if (!is_numeric($fee) || (float) $fee < 0 || (float) $fee > 1000000) {
        throw new RuntimeException('Course fee must be a valid amount between RM 0 and RM 1,000,000.');
    }
    $vehicles = $payload['kenderaan'] ?? [];
    if (!is_array($vehicles) || array_filter($vehicles, 'is_array')) {
        throw new RuntimeException('Invalid vehicle selection.');
    }
    if (in_array('Lain-lain', $vehicles, true) && trim((string) ($payload['kenderaan_other'] ?? '')) === '') {
        throw new RuntimeException('Please specify the other vehicle.');
    }
    if (($payload['pendahuluan'] ?? '') === 'Ya' && trim((string) ($payload['pendahuluan_nyatakan'] ?? '')) === '') {
        throw new RuntimeException('Please provide details when Pendahuluan is selected as Ya.');
    }
}

function sts_setting(string $key, string $default = ''): string
{
    try {
        $stmt = db()->prepare(
            'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1'
        );
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? (string) $row['setting_value'] : $default;
    } catch (Throwable) {
        return $default;
    }
}

function sts_review_sla_due(): string
{
    $days = max(1, (int) sts_setting('review_sla_days', '3'));
    return date('Y-m-d H:i:s', time() + ($days * 86400));
}

function sts_followup_due(?string $trainingEnd, string $type): ?string
{
    if (!$trainingEnd) {
        return null;
    }

    $timestamp = strtotime($trainingEnd . ' 23:59:59');

    if (!$timestamp) {
        return null;
    }

    $days = strtoupper($type) === 'PKK'
        ? 7
        : max(1, (int) sts_setting('tea_due_days', '30'));

    return date('Y-m-d H:i:s', $timestamp + ($days * 86400));
}

function sts_pending_pkk_requirement(int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }

    try {
        $stmt = db()->prepare(
            'SELECT
                b.id,
                b.application_no,
                b.title,
                b.training_end,
                b.followup_due_at
             FROM applications b
             WHERE b.user_id = ?
               AND b.form_type = "BPL"
               AND b.status = "approved"
               AND b.current_stage = "completed"
               AND b.training_end IS NOT NULL
               AND b.training_end <= CURDATE()
               AND NOT EXISTS (
                 SELECT 1
                 FROM applications p
                 WHERE p.parent_application_id = b.id
                   AND p.form_type = "PKK"
                   AND p.status <> "cancelled"
               )
             ORDER BY b.training_end ASC, b.id ASC
             LIMIT 1'
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        $due = (string) (sts_followup_due(
            (string) ($row['training_end'] ?? ''),
            'PKK'
        ) ?? '');

        $row['pkk_due_at'] = $due;
        $row['is_overdue'] = $due !== '' && strtotime($due) < time();

        return $row;
    } catch (Throwable) {
        return null;
    }
}

function sts_department_hod(?string $department): ?int
{
    $department = trim((string) $department);

    if ($department === '') {
        return null;
    }

    try {
        $stmt = db()->prepare(
            'SELECT hod_user_id
             FROM departments
             WHERE name = ? AND is_active = 1
             LIMIT 1'
        );
        $stmt->bind_param('s', $department);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return !empty($row['hod_user_id']) ? (int) $row['hod_user_id'] : null;
    } catch (Throwable) {
        return null;
    }
}

function sts_audit(
    string $action,
    ?string $entityType = null,
    string|int|null $entityId = null,
    array $metadata = [],
    ?int $userId = null
): void {
    try {
        if ($userId === null && function_exists('current_user')) {
            $actor = current_user();
            $userId = $actor ? (int) $actor['id'] : null;
        }

        $entityIdString = $entityId === null ? null : (string) $entityId;
        $metadataJson = $metadata
            ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

        $stmt = db()->prepare(
            'INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, metadata, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param(
            'isssss',
            $userId,
            $action,
            $entityType,
            $entityIdString,
            $metadataJson,
            $ip
        );
        $stmt->execute();
        $stmt->close();
    } catch (Throwable) {
        // Audit logging must never block the main workflow.
    }
}

/** Never derive reset links from the client-supplied Host header. */
function sts_public_base_url(): ?string
{
    $url = rtrim(trim((string) getenv('STS_PUBLIC_BASE_URL')), '/');
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || ($parts['scheme'] ?? '') !== 'https'
        || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    return $url . '/';
}

/** Send through the PHP host's configured mail transport, not a fake preview service. */
function sts_send_mail(string $recipient, string $subject, string $body): bool
{
    $from = trim(sts_setting('mail_from', 'noreply@sts.local'));
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)
        || str_ends_with(strtolower($from), '.local') || preg_match('/[\r\n]/', $recipient . $from . $subject)) {
        return false;
    }
    $headers = [
        'From: Smart Training System <' . $from . '>',
        'Content-Type: text/plain; charset=UTF-8',
    ];
    try {
        return @mail($recipient, $subject, $body, implode("\r\n", $headers));
    } catch (Throwable) {
        return false;
    }
}

/** Named locks serialize both page-triggered and scheduled delivery of the same message. */
function sts_with_lock(string $name, callable $callback): bool
{
    $key = hash('sha256', (getenv('DB_NAME') ?: 'sts') . ':' . $name);
    $db = db();
    $stmt = $db->prepare('SELECT GET_LOCK(?, 0) AS acquired');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $acquired = (int) ($stmt->get_result()->fetch_assoc()['acquired'] ?? 0) === 1;
    $stmt->close();
    if (!$acquired) return false;
    try {
        $callback();
        return true;
    } finally {
        $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->close();
    }
}

function sts_deliver_queued_email(int $queueId): void
{
    sts_with_lock('email:' . $queueId, function () use ($queueId): void {
        $stmt = db()->prepare('SELECT q.*, u.email AS current_email, u.is_active
            FROM email_queue q LEFT JOIN users u ON u.id = q.user_id
            WHERE q.id = ? AND q.status IN ("queued", "failed") AND q.attempts < 5');
        $stmt->bind_param('i', $queueId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return;
        $cancelled = $row['user_id'] === null || (int) $row['is_active'] !== 1
            || strcasecmp((string) $row['current_email'], (string) $row['recipient_email']) !== 0;
        $sent = !$cancelled && sts_send_mail($row['recipient_email'], $row['subject'], $row['body']);
        $status = $sent ? 'sent' : 'failed';
        $error = $sent ? null : ($cancelled ? 'Recipient account or email changed; delivery stopped.' : 'Mail transport rejected message. Check PHP mail settings.');
        $attempts = $cancelled ? 5 : (int) $row['attempts'] + 1;
        $update = db()->prepare('UPDATE email_queue SET status = ?, attempts = ?, last_error = ?, sent_at = IF(? = "sent", NOW(), NULL) WHERE id = ?');
        $update->bind_param('sissi', $status, $attempts, $error, $status, $queueId);
        $update->execute();
        $update->close();
    });
}

function sts_queue_email(
    ?int $userId,
    string $recipient,
    string $subject,
    string $body
): void {
    if (sts_setting('email_notifications', '0') !== '1' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    try {
        $status = 'queued';
        $stmt = db()->prepare(
            'INSERT INTO email_queue
                (user_id, recipient_email, subject, body, status)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('issss', $userId, $recipient, $subject, $body, $status);
        $stmt->execute();
        $queueId = (int) $stmt->insert_id;
        $stmt->close();
        sts_deliver_queued_email($queueId);
    } catch (Throwable) {
        // In-app notifications remain the source of truth when email is unavailable.
    }
}

function sts_retry_queued_email(): int
{
    if (sts_setting('email_notifications', '0') !== '1') return 0;
    $rows = db()->query('SELECT id FROM email_queue WHERE status IN ("queued","failed") AND attempts < 5
        AND created_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE) ORDER BY created_at ASC LIMIT 100');
    $count = 0;
    while ($row = $rows->fetch_assoc()) {
        sts_deliver_queued_email((int) $row['id']);
        $count++;
    }
    return $count;
}

function sts_notify(
    int $userId,
    string $title,
    string $message,
    ?string $link = null,
    string $type = 'info'
): void {
    try {
        $stmt = db()->prepare(
            'INSERT INTO notifications
                (user_id, type, title, message, link)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('issss', $userId, $type, $title, $message, $link);
        $stmt->execute();
        $stmt->close();

        $emailStmt = db()->prepare(
            'SELECT email FROM users WHERE id = ? AND is_active = 1 LIMIT 1'
        );
        $emailStmt->bind_param('i', $userId);
        $emailStmt->execute();
        $row = $emailStmt->get_result()->fetch_assoc();
        $emailStmt->close();

        if ($row) {
            sts_queue_email(
                $userId,
                (string) $row['email'],
                '[STS] ' . $title,
                $message . ($link && sts_public_base_url() ? "\n\nOpen STS: " . sts_public_base_url() . ltrim($link, '/') : '')
            );
        }
    } catch (Throwable) {
        // Notifications must not block submissions or approvals.
    }
}

function sts_notify_once(
    int $userId,
    string $title,
    string $message,
    ?string $link = null,
    string $type = 'info'
): void {
    if ($userId <= 0) {
        return;
    }

    try {
        sts_with_lock('notification:' . hash('sha256', json_encode([$userId, $title, $link ?? ''])), function () use ($userId, $title, $message, $link, $type): void {
            $check = db()->prepare(
                'SELECT id
                 FROM notifications
                 WHERE user_id = ?
                   AND title = ?
                   AND COALESCE(link,"") = COALESCE(?,"")
                 LIMIT 1'
            );
            $check->bind_param('iss',$userId,$title,$link);
            $check->execute();
            $exists = $check->get_result()->fetch_assoc();
            $check->close();
    
            if ($exists) {
                return;
            }
    
            sts_notify($userId,$title,$message,$link,$type);
        });
    } catch (Throwable) {
        // Escalation notifications must not block the workflow.
    }
}

function sts_stage_reviewer_ids(
    string $stage,
    ?string $department = null,
    ?int $assignedHodId = null
): array {
    try {
        if ($stage === 'hod' && $assignedHodId !== null && $assignedHodId > 0) {
            return [$assignedHodId];
        }

        $roles = match ($stage) {
            'training', 'training_final' => ['training_section'],
            'hod'            => ['head_of_department','head_of_division'],
            'gm'             => ['general_manager'],
            'chairman'       => ['pengerusi_besar'],
            default          => [],
        };

        if (!$roles) {
            return [];
        }

        $placeholders = implode(',',array_fill(0,count($roles),'?'));
        $sql =
            'SELECT id,department
             FROM users
             WHERE is_active = 1
               AND role IN (' . $placeholders . ')';

        $stmt = db()->prepare($sql);
        $types = str_repeat('s',count($roles));
        $args = [$types];

        foreach ($roles as $index => $value) {
            $args[] = &$roles[$index];
        }

        call_user_func_array([$stmt,'bind_param'],$args);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];

        while ($row = $result->fetch_assoc()) {
            if ($stage === 'hod' && trim((string) $department) !== '') {
                $recipientDepartment = trim((string) ($row['department'] ?? ''));
                if (
                    $recipientDepartment === ''
                    || strcasecmp($recipientDepartment,(string) $department) !== 0
                ) {
                    continue;
                }
            }

            $ids[] = (int) $row['id'];
        }

        $stmt->close();
        return array_values(array_unique(array_filter($ids)));
    } catch (Throwable) {
        return [];
    }
}

function sts_ensure_sla_escalations(): void
{
    static $ran = false;

    if ($ran) {
        return;
    }
    $ran = true;

    try {
        $result = db()->query(
            'SELECT id,application_no,title,department,assigned_hod_id,current_stage,sla_due_at
             FROM applications
             WHERE form_type = "BPL"
               AND status = "pending"
               AND current_stage <> "completed"
               AND sla_due_at IS NOT NULL
               AND sla_due_at <= DATE_ADD(NOW(),INTERVAL 1 DAY)
             ORDER BY sla_due_at ASC
             LIMIT 250'
        );

        $now = time();

        while ($application = $result->fetch_assoc()) {
            $dueAt = strtotime((string) ($application['sla_due_at'] ?? ''));
            if (!$dueAt) {
                continue;
            }

            $applicationNo = (string) $application['application_no'];
            $stage = (string) $application['current_stage'];
            $link = 'bpl.php?application=' . rawurlencode($applicationNo);
            $seconds = $dueAt - $now;
            $overdue = $seconds < 0;
            $overdueSeconds = $overdue ? abs($seconds) : 0;

            $reviewerIds = sts_stage_reviewer_ids(
                $stage,
                $application['department'] ?? null,
                !empty($application['assigned_hod_id'])
                    ? (int) $application['assigned_hod_id']
                    : null
            );

            foreach ($reviewerIds as $reviewerId) {
                if ($overdue) {
                    $days = max(1,(int) ceil($overdueSeconds / 86400));
                    sts_notify_once(
                        $reviewerId,
                        'Approval overdue · ' . $applicationNo . ' · ' . date('d M', $dueAt),
                        $applicationNo . ' · ' . $application['title']
                            . ' is overdue at ' . stage_label($stage)
                            . ' by ' . $days . ' day' . ($days === 1 ? '' : 's')
                            . '. Please review it as soon as possible.',
                        $link,
                        'danger'
                    );
                } else {
                    $hours = max(1,(int) ceil($seconds / 3600));
                    sts_notify_once(
                        $reviewerId,
                        'Approval due soon · ' . $applicationNo . ' · ' . date('d M', $dueAt),
                        $applicationNo . ' · ' . $application['title']
                            . ' is due at ' . stage_label($stage)
                            . ' within ' . $hours . ' hour' . ($hours === 1 ? '' : 's') . '.',
                        $link,
                        'warning'
                    );
                }
            }

            if ($overdueSeconds >= 86400) {
                $escalationDays = max(1,(int) floor($overdueSeconds / 86400));
                $oversightRoles = ['admin','training_section'];
                $placeholders = implode(',',array_fill(0,count($oversightRoles),'?'));
                $stmt = db()->prepare(
                    'SELECT id
                     FROM users
                     WHERE is_active = 1
                       AND role IN (' . $placeholders . ')'
                );
                $types = str_repeat('s',count($oversightRoles));
                $args = [$types];

                foreach ($oversightRoles as $index => $roleValue) {
                    $args[] = &$oversightRoles[$index];
                }

                call_user_func_array([$stmt,'bind_param'],$args);
                $stmt->execute();
                $oversightResult = $stmt->get_result();

                while ($recipient = $oversightResult->fetch_assoc()) {
                    sts_notify_once(
                        (int) $recipient['id'],
                        'SLA escalation · ' . $applicationNo . ' · ' . date('d M', $dueAt),
                        $applicationNo . ' · ' . $application['title']
                            . ' has been overdue for ' . $escalationDays
                            . ' day' . ($escalationDays === 1 ? '' : 's')
                            . ' at ' . stage_label($stage) . '.',
                        $link,
                        'danger'
                    );
                }

                $stmt->close();
            }
        }
    } catch (Throwable) {
        // SLA monitoring is supportive and must not block the application workflow.
    }
}

function sts_notify_role(
    array $roles,
    string $title,
    string $message,
    ?string $link = null,
    string $type = 'info',
    ?string $department = null,
    ?int $onlyUserId = null,
    ?int $excludeUserId = null
): void {
    try {
        if ($onlyUserId !== null) {
            if ($onlyUserId === $excludeUserId) {
                return;
            }
            sts_notify($onlyUserId, $title, $message, $link, $type);
            return;
        }

        $roles = array_values(array_unique(array_filter($roles)));

        if (!$roles) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($roles), '?'));
        $sql = 'SELECT id, department FROM users
                WHERE is_active = 1 AND role IN (' . $placeholders . ')';

        $stmt = db()->prepare($sql);

        $bindTypes = str_repeat('s', count($roles));
        $bindArgs = [$bindTypes];

        foreach ($roles as $index => $roleValue) {
            $bindArgs[] = &$roles[$index];
        }

        call_user_func_array([$stmt, 'bind_param'], $bindArgs);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            if ((int) $row['id'] === $excludeUserId) {
                continue;
            }
            if ($department !== null && $department !== '') {
                $recipientDepartment = trim((string) ($row['department'] ?? ''));

                if ($recipientDepartment !== '' && strcasecmp($recipientDepartment, $department) !== 0) {
                    continue;
                }
            }

            sts_notify((int) $row['id'], $title, $message, $link, $type);
        }

        $stmt->close();
    } catch (Throwable) {
        // Keep workflow operational even if notification setup is incomplete.
    }
}

/**
 * Keep every active Training officer informed of workflow activity across
 * departments. Notifications are private to each recipient, while the
 * application audit trail remains the shared source of truth.
 */
function sts_notify_training_activity(
    string $applicationNo,
    string $actionLabel,
    ?string $stage = null,
    ?int $actorId = null
): void {
    try {
        $actor = current_user();
        $actorId ??= $actor ? (int) $actor['id'] : 0;
        $actorName = $actor && (int) $actor['id'] === $actorId
            ? (string) $actor['fullname']
            : 'System';

        $message = $applicationNo . ': ' . $actionLabel
            . ($stage ? ' at ' . stage_label($stage) : '')
            . ' by ' . $actorName . '.';

        $stmt = db()->prepare(
            'SELECT id FROM users WHERE is_active = 1 AND role = "training_section"'
        );
        $stmt->execute();
        $result = $stmt->get_result();

        while ($recipient = $result->fetch_assoc()) {
            $recipientId = (int) $recipient['id'];

            // The officer who made the change does not need a self-notification.
            if ($recipientId === $actorId) {
                continue;
            }

            sts_notify(
                $recipientId,
                'Training workflow update',
                $message,
                'application-detail.php?application=' . rawurlencode($applicationNo),
                'info'
            );
        }

        $stmt->close();
    } catch (Throwable) {
        // Observability notifications must never interfere with approvals.
    }
}

function sts_notify_stage(
    string $stage,
    string $applicationNo,
    ?string $department = null,
    ?int $assignedHodId = null,
    ?int $applicantUserId = null
): void {
    $link = 'submissions.php';
    $title = 'Application ready for review';
    $message = $applicationNo . ' is waiting for your review.';

    if ($stage === 'training') {
        // Exclude the applicant and notify the other active Training officer.
        sts_notify_role(
            ['training_section'],
            $title,
            $message,
            $link,
            'review',
            null,
            null,
            $applicantUserId
        );
        return;
    }

    if ($stage === 'hod') {
        sts_notify_role(
            ['head_of_department', 'head_of_division'],
            $title,
            $message,
            $link,
            'review',
            $department,
            $assignedHodId
        );
        return;
    }

    if ($stage === 'gm') {
        sts_notify_role(
            ['general_manager'],
            $title,
            $message,
            $link,
            'review'
        );
        return;
    }

    if ($stage === 'chairman') {
        sts_notify_role(
            ['pengerusi_besar'],
            $title,
            $message,
            $link,
            'review'
        );
        return;
    }

    if ($stage === 'training_final') {
        // Training Final Action — exclude the applicant (same logic as initial training stage).
        sts_notify_role(
            ['training_section'],
            $title,
            $message,
            $link,
            'review',
            null,
            null,
            $applicantUserId
        );
    }
}

function sts_save_version(
    int $applicationId,
    ?int $actorUserId,
    string $eventType,
    array $payload
): void {
    try {
        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        $stmt = db()->prepare(
            'INSERT INTO application_versions
                (application_id, actor_user_id, event_type, payload)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->bind_param('iiss', $applicationId, $actorUserId, $eventType, $json);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable) {
        // Version history is supportive and must not stop a transaction.
    }
}


function sts_cancel_application_supported(): bool
{
    static $supported = null;

    if ($supported !== null) {
        return $supported;
    }

    try {
        $statusResult = db()->query("SHOW COLUMNS FROM applications LIKE 'status'");
        $statusColumn = $statusResult ? $statusResult->fetch_assoc() : null;
        $statusType = strtolower((string) ($statusColumn['Type'] ?? ''));

        $reasonResult = db()->query("SHOW COLUMNS FROM applications LIKE 'cancellation_reason'");
        $reasonColumn = $reasonResult ? $reasonResult->fetch_assoc() : null;

        $cancelledResult = db()->query("SHOW COLUMNS FROM applications LIKE 'cancelled_at'");
        $cancelledColumn = $cancelledResult ? $cancelledResult->fetch_assoc() : null;

        $supported =
            str_contains($statusType, "'cancelled'")
            && $reasonColumn !== null
            && $cancelledColumn !== null;
    } catch (Throwable) {
        $supported = false;
    }

    return $supported;
}

function sts_bpl_has_downstream_tea(int $parentBplId): bool
{
    if ($parentBplId <= 0) {
        return false;
    }

    static $evaluatedBplIds = null;

    if ($evaluatedBplIds === null) {
        $evaluatedBplIds = [];

        $stmt = db()->prepare(
            'SELECT parent_application_id, payload
             FROM applications
             WHERE form_type = "TEA"
               AND status <> "cancelled"'
        );
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $primaryParentId = (int) ($row['parent_application_id'] ?? 0);

            if ($primaryParentId > 0) {
                $evaluatedBplIds[$primaryParentId] = true;
            }

            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $linkedIds = $payload['evaluated_parent_ids'] ?? [];

            if (!is_array($linkedIds)) {
                $linkedIds = [$linkedIds];
            }

            foreach ($linkedIds as $linkedId) {
                $linkedId = (int) $linkedId;

                if ($linkedId > 0) {
                    $evaluatedBplIds[$linkedId] = true;
                }
            }
        }

        $stmt->close();
    }

    return isset($evaluatedBplIds[$parentBplId]);
}

function sts_pkk_has_downstream_tea(array $application): bool
{
    $parentBplId = (int) ($application['parent_application_id'] ?? 0);

    if ($parentBplId <= 0) {
        return true;
    }

    return sts_bpl_has_downstream_tea($parentBplId);
}

function sts_can_edit_pkk(array $application, array $user): bool
{
    if (
        !user_can_submit_form_type('PKK', $user)
        || (string) ($application['form_type'] ?? '') !== 'PKK'
        || (int) ($application['user_id'] ?? 0) !== (int) ($user['id'] ?? 0)
        || (string) ($application['status'] ?? '') === 'cancelled'
    ) {
        return false;
    }

    return !sts_pkk_has_downstream_tea($application);
}

function sts_can_cancel_pkk(array $application, array $user): bool
{
    return sts_cancel_application_supported()
        && sts_can_edit_pkk($application, $user);
}

/**
 * Only system custodians and the applicant may see the full sequential
 * approval history for this application.
 * Roles are evaluated on the server, never from browser-supplied values.
 */
function sts_can_view_full_workflow(array $application, array $user): bool
{
    if (!sts_access_user($user)) {
        return false;
    }
    $role = normalized_role($user['role'] ?? '');

    return in_array($role, ['admin', 'training_section'], true)
        || (int) ($application['user_id'] ?? 0) === (int) ($user['id'] ?? 0);
}

/**
 * BPL reviewers need the applicant's submitted fields and their own
 * section. Do not expose any other reviewer's notes, signatures, decisions,
 * or correction metadata inside embedded JSON, application detail, or print.
 */
function sts_visible_application_payload(
    array $application,
    array $user,
    array $payload
): array {
    if (!sts_can_view_application($application, $user)) {
        return [];
    }
    if (
        strtoupper((string) ($application['form_type'] ?? '')) !== 'BPL'
        || sts_can_view_full_workflow($application, $user)
    ) {
        return $payload;
    }

    $applicantFields = [
        'nama', 'bahagian', 'jawatan', 'tarikh', 'kursus', 'tajuk',
        'penganjur', 'tarikh_mula', 'tarikh_tamat', 'tempat',
        'yuran', 'kandungan', 'tempat_tugas', 'kenderaan',
        'kenderaan_other', 'masa_bertolak', 'masa_kembali', 'pendahuluan',
        // P0 new applicant fields
        'kaitan_kursus', 'tarikh_tutup', 'pendahuluan_nyatakan',
    ];

    $role = normalized_role($user['role'] ?? '');
    $currentStage = (string) ($application['current_stage'] ?? '');

    // training_section sees their own section based on the current stage.
    $effectiveStage = ($role === 'training_section' && $currentStage === 'training_final')
        ? 'training_final'
        : review_stage_for_role($user['role'] ?? '');

    $reviewFields = match ($effectiveStage) {
        'training'       => ['ulasan_latihan', 'tarikh_latihan', 'tt_latihan'],
        'hod'            => ['ulasan_bahagian', 'tarikh_bahagian', 'tt_bahagian'],
        'gm'             => ['kelulusan_pgs', 'tarikh_pgs', 'tt_pgs'],
        'chairman'       => ['kelulusan_sedco', 'tarikh_sedco', 'tt_sedco'],
        'training_final' => ['ulasan_final', 'tarikh_final', 'tt_final',
                             'bayaran_kursus', 'pendahuluan_diterima', 'telah_didaftar', 'tarikh_didaftar'],
        'finance' => ['bayaran_kursus', 'pendahuluan_diterima', 'telah_didaftar', 'tarikh_didaftar'],
        default          => [],
    };

    return array_intersect_key($payload, array_flip(array_merge($applicantFields, $reviewFields)));
}

/**
 * An HOD must be specifically assigned to the application, or belong to
 * the application's department when no individual HOD is assigned.
 */
function sts_is_assigned_hod(array $application, array $user): bool
{
    $assignedHod = (int) ($application['assigned_hod_id'] ?? 0);
    if ($assignedHod > 0) {
        return $assignedHod === (int) ($user['id'] ?? 0);
    }

    $applicationDepartment = trim((string) ($application['department'] ?? ''));
    $userDepartment = trim((string) ($user['department'] ?? ''));

    return $applicationDepartment !== ''
        && $userDepartment !== ''
        && strcasecmp($applicationDepartment, $userDepartment) === 0;
}

function sts_can_view_application(array $application, array $user): bool
{
    if (!sts_access_user($user)) {
        return false;
    }
    $role = normalized_role($user['role'] ?? '');

    // Workflow custodians may inspect every stage.
    if (in_array($role, ['admin', 'training_section'], true)) {
        return true;
    }

    // An applicant can always inspect their own application lifecycle.
    if (
        (int) ($application['user_id'] ?? 0) > 0
        && (int) ($application['user_id'] ?? 0) === (int) ($user['id'] ?? 0)
    ) {
        return true;
    }

    if (
        !user_can_access_page('approval-history', $user)
        || strtoupper((string) ($application['form_type'] ?? '')) !== 'BPL'
    ) {
        return false;
    }

    $reviewStage = review_stage_for_role($role);
    if ($reviewStage === null) {
        return false;
    }

    // HOD access is always constrained to its own assigned department.
    if ($role === 'head_of_department' && !sts_is_assigned_hod($application, $user)) {
        return false;
    }

    // Reviewers can open a pending application only at their exact stage.
    if (
        (string) ($application['status'] ?? '') === 'pending'
        && (string) ($application['current_stage'] ?? '') === $reviewStage
        && user_can_review_stage($reviewStage, $user)
        && sts_stage_prerequisites_met($application)
    ) {
        return true;
    }

    // Historical access is limited to applications previously acted on by
    // this specific reviewer. It never grants other departments' records.
    $applicationId = (int) ($application['id'] ?? 0);
    $reviewerId = (int) ($user['id'] ?? 0);
    if ($applicationId <= 0 || $reviewerId <= 0) {
        return false;
    }

    $stmt = db()->prepare(
        'SELECT id FROM application_reviews
         WHERE application_id = ? AND reviewer_id = ? LIMIT 1'
    );
    $stmt->bind_param('ii', $applicationId, $reviewerId);
    $stmt->execute();
    $reviewed = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $reviewed;
}

/** SQL equivalent of sts_can_view_application; filter lists before limits/counts. */
function sts_application_visibility_sql(array $user, string $alias = 'a'): array
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)) {
        throw new InvalidArgumentException('Invalid application alias.');
    }
    if (!sts_access_user($user)) {
        return ['sql' => '1 = 0', 'types' => '', 'params' => []];
    }
    $role = normalized_role($user['role'] ?? '');
    if (in_array($role, ['admin', 'training_section'], true)) {
        return ['sql' => '1 = 1', 'types' => '', 'params' => []];
    }
    $id = (int) $user['id'];
    $sql = $alias . '.user_id = ?';
    $types = 'i';
    $params = [$id];
    if (user_can_access_page('approval-history', $user)) {
        $stage = review_stage_for_role($role);
        $reviewSql = [];
        if ($stage !== null && user_can_review_stage($stage, $user)) {
            $reviewSql[] = '(' . $alias . '.status = "pending" AND ' . $alias . '.current_stage = ?)';
            $types .= 's';
            $params[] = $stage;
        }
        $reviewSql[] = 'EXISTS (SELECT 1 FROM application_reviews visibility_review WHERE visibility_review.application_id = ' . $alias . '.id AND visibility_review.reviewer_id = ?)';
        $types .= 'i';
        $params[] = $id;
        $scope = '';
        if ($role === 'head_of_department') {
            $scope = ' AND (' . $alias . '.assigned_hod_id = ? OR (COALESCE(' . $alias . '.assigned_hod_id, 0) = 0 AND TRIM(COALESCE(' . $alias . '.department, "")) <> "" AND LOWER(TRIM(' . $alias . '.department)) = LOWER(TRIM(?))))';
            $types .= 'is';
            $params[] = $id;
            $params[] = trim((string) ($user['department'] ?? ''));
        }
        $sql .= ' OR (' . $alias . '.form_type = "BPL" AND (' . implode(' OR ', $reviewSql) . ')' . $scope . ')';
    }
    return ['sql' => '(' . $sql . ')', 'types' => $types, 'params' => $params];
}

function sts_bpl_applicant_role(array $application): string
{
    if (!empty($application['applicant_role'])) {
        return normalized_role((string) $application['applicant_role']);
    }

    $userId = (int) ($application['user_id'] ?? 0);

    if ($userId <= 0) {
        return '';
    }

    static $roleCache = [];

    if (array_key_exists($userId, $roleCache)) {
        return $roleCache[$userId];
    }

    try {
        $stmt = db()->prepare(
            'SELECT role
             FROM users
             WHERE id = ?
             LIMIT 1'
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $roleCache[$userId] = normalized_role((string) ($row['role'] ?? ''));
    } catch (Throwable) {
        $roleCache[$userId] = '';
    }

    return $roleCache[$userId];
}

function sts_bpl_required_stages(array $application): array
{
    // P0 workflow update: Finance removed; Training section acts twice —
    // initial review (training) and final action (training_final).
    $stages = ['training', 'hod', 'gm', 'chairman', 'training_final'];
    $applicantRole = sts_bpl_applicant_role($application);

    // Applicants who hold a review role skip their own review stage.
    // training_final is always required — no applicant role bypasses it.
    $skipByRole = [
        'head_of_department' => ['hod'],
        'general_manager'    => ['hod', 'gm'],
        'pengerusi_besar'    => ['hod', 'gm', 'chairman'],
    ];

    $skipStages = $skipByRole[$applicantRole] ?? [];

    if ($skipStages) {
        $stages = array_values(array_filter(
            $stages,
            static fn (string $stage): bool => !in_array($stage, $skipStages, true)
        ));
    }

    return $stages;
}

function sts_next_bpl_stage(array $application, string $currentStage): string
{
    $stages = sts_bpl_required_stages($application);
    $index = array_search($currentStage, $stages, true);

    if ($index === false) {
        return $stages[0] ?? 'completed';
    }

    return $stages[$index + 1] ?? 'completed';
}

function sts_expected_bpl_stage(array $application): string
{
    if ((string) ($application['form_type'] ?? '') !== 'BPL') {
        return (string) ($application['current_stage'] ?? 'completed');
    }

    if ((string) ($application['status'] ?? '') !== 'pending') {
        return (string) ($application['current_stage'] ?? 'training');
    }

    $applicationId = (int) ($application['id'] ?? 0);

    if ($applicationId <= 0) {
        return 'training';
    }

    $approvedStages = [];

    try {
        $stmt = db()->prepare(
            'SELECT review_stage
             FROM application_reviews
             WHERE application_id = ?
               AND decision = "approved"
             ORDER BY reviewed_at ASC, id ASC'
        );
        $stmt->bind_param('i', $applicationId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $approvedStages[(string) $row['review_stage']] = true;
        }

        $stmt->close();
    } catch (Throwable) {
        return (string) ($application['current_stage'] ?? 'training');
    }

    foreach (sts_bpl_required_stages($application) as $stage) {
        if (empty($approvedStages[$stage])) {
            return $stage;
        }
    }

    return 'completed';
}

function sts_sync_bpl_pending_stage(array $application): string
{
    $expectedStage = sts_expected_bpl_stage($application);
    $currentStage = (string) ($application['current_stage'] ?? '');

    if (
        (string) ($application['form_type'] ?? '') !== 'BPL'
        || (string) ($application['status'] ?? '') !== 'pending'
        || $expectedStage === $currentStage
    ) {
        return $expectedStage;
    }

    $applicationId = (int) ($application['id'] ?? 0);

    if ($applicationId <= 0) {
        return $expectedStage;
    }

    try {
        $slaDueAt = $expectedStage === 'completed'
            ? null
            : sts_review_sla_due();

        $stmt = db()->prepare(
            'UPDATE applications
             SET current_stage = ?, sla_due_at = ?
             WHERE id = ?
               AND status = "pending"'
        );
        $stmt->bind_param('ssi', $expectedStage, $slaDueAt, $applicationId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable) {
        // Stage validation still uses the expected stage even if repair cannot be persisted.
    }

    return $expectedStage;
}

function sts_repair_pending_bpl_stages(): void
{
    try {
        $result = db()->query(
            'SELECT a.id, a.application_no, a.user_id, a.form_type,
                    a.status, a.current_stage, u.role AS applicant_role
             FROM applications a
             INNER JOIN users u ON u.id = a.user_id
             WHERE a.form_type = "BPL"
               AND a.status = "pending"'
        );

        $applications = [];

        while ($row = $result->fetch_assoc()) {
            $applications[] = $row;
        }

        foreach ($applications as $application) {
            sts_sync_bpl_pending_stage($application);
        }
    } catch (Throwable) {
        // Approval screens still enforce stage prerequisites even if repair fails.
    }
}

function sts_stage_prerequisites_met(array $application): bool
{
    if ((string) ($application['form_type'] ?? '') !== 'BPL') {
        return true;
    }

    if ((string) ($application['status'] ?? '') !== 'pending') {
        return false;
    }

    $expectedStage = sts_expected_bpl_stage($application);
    $currentStage = (string) ($application['current_stage'] ?? '');

    return $currentStage === $expectedStage;
}

function sts_can_review_application(array $application, array $user): bool
{
    if (!sts_access_user($user) || (string) ($application['form_type'] ?? '') !== 'BPL') {
        return false;
    }
    if (!sts_stage_prerequisites_met($application)) {
        return false;
    }

    $stage = (string) ($application['current_stage'] ?? '');
    $applicantId = (int) ($application['user_id'] ?? 0);
    $reviewerId = (int) ($user['id'] ?? 0);

    // No user, including Admin or the Training system owner, can approve
    // or reject their own BPL or request corrections on it.
    if ($applicantId <= 0 || $reviewerId <= 0 || $applicantId === $reviewerId) {
        return false;
    }

    // Training staff submissions must pass through a *different* Training
    // officer at both the initial and final stage.
    // Admin is a custodian and cannot bypass this restriction.
    if (
        in_array($stage, ['training', 'training_final'], true)
        && sts_bpl_applicant_role($application) === 'training_section'
        && normalized_role($user['role'] ?? '') !== 'training_section'
    ) {
        return false;
    }

    if (!user_can_review_stage($stage, $user)) {
        return false;
    }

    if (!sts_can_view_application($application, $user)) {
        return false;
    }

    return (string) ($application['status'] ?? '') === 'pending'
        && $stage !== 'completed';
}

function sts_calendar_feed(
    array $user,
    ?string $startDate = null,
    ?string $endDate = null,
    string $filterDepartment = '',
    string $search = ''
): array {
    $db = db();
    $role = normalized_role($user['role'] ?? '');
    $userId = (int) ($user['id'] ?? 0);
    $userDepartment = trim((string) ($user['department'] ?? ''));

    $where = [
        'a.form_type = "BPL"',
        'a.status = "approved"',
        'a.training_start IS NOT NULL',
    ];
    $visibility = sts_application_visibility_sql($user);
    $where[] = $visibility['sql'];
    $params = $visibility['params'];
    $types = $visibility['types'];

    if ($startDate !== null && $endDate !== null) {
        $where[] = 'a.training_start < ?';
        $where[] = 'COALESCE(a.training_end, a.training_start) >= ?';
        $params[] = $endDate;
        $params[] = $startDate;
        $types .= 'ss';
    }

    if ($filterDepartment !== '' && in_array($role, ['admin', 'training_section'], true)) {
        $where[] = 'COALESCE(NULLIF(a.department,""),NULLIF(u.department,"")) = ?';
        $params[] = $filterDepartment;
        $types .= 's';
    }

    if ($search !== '') {
        $like = '%' . $search . '%';
        $where[] = '(a.title LIKE ? OR u.fullname LIKE ? OR a.application_no LIKE ?)';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $types .= 'sss';
    }

    $sql =
        'SELECT a.id,a.application_no,a.title,a.department,a.training_start,a.training_end,
                a.user_id,u.fullname,
                COALESCE(NULLIF(a.department,""),NULLIF(u.department,"")) AS resolved_department
         FROM applications a
         INNER JOIN users u ON u.id = a.user_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY a.training_start ASC,u.fullname ASC';

    $stmt = $db->prepare($sql);

    if ($params) {
        $bind = [$types];
        foreach ($params as $index => $value) {
            $bind[] = &$params[$index];
        }
        call_user_func_array([$stmt, 'bind_param'], $bind);
    }

    $stmt->execute();
    $result = $stmt->get_result();

    $trainings = [];
    $events = [];

    while ($row = $result->fetch_assoc()) {
        $row['department'] = (string) ($row['resolved_department'] ?? $row['department'] ?? '');
        $row['training_end'] = (string) ($row['training_end'] ?: $row['training_start']);
        $trainings[] = $row;

        $events[] = [
            'date' => (string) $row['training_start'],
            'endDate' => (string) $row['training_end'],
            'title' => (string) $row['title'],
            'ref' => (string) $row['application_no'],
            'type' => 'training',
            'kind' => 'training',
            'applicant' => (string) $row['fullname'],
            'department' => (string) ($row['department'] ?: 'Unassigned'),
            'url' => 'application-detail.php?application=' . rawurlencode((string) $row['application_no']),
        ];
    }
    $stmt->close();

    $eventWhere = [];
    $eventParams = [];
    $eventTypes = '';

    if ($startDate !== null && $endDate !== null) {
        $eventWhere[] = 'event_date >= ?';
        $eventWhere[] = 'event_date < ?';
        $eventParams[] = $startDate;
        $eventParams[] = $endDate;
        $eventTypes = 'ss';
    }

    $eventSql =
        'SELECT id,title,event_date,event_type,description
         FROM calendar_events'
        . ($eventWhere ? ' WHERE ' . implode(' AND ', $eventWhere) : '')
        . ' ORDER BY event_date ASC,title ASC';

    $eventStmt = $db->prepare($eventSql);

    if ($eventParams) {
        $eventStmt->bind_param($eventTypes, ...$eventParams);
    }

    $eventStmt->execute();
    $eventResult = $eventStmt->get_result();
    $companyEvents = [];

    while ($row = $eventResult->fetch_assoc()) {
        $companyEvents[] = $row;
        $events[] = [
            'date' => (string) $row['event_date'],
            'endDate' => (string) $row['event_date'],
            'title' => (string) $row['title'],
            'ref' => '',
            'type' => (string) ($row['event_type'] ?: 'company'),
            'kind' => 'company',
            'applicant' => 'Company event',
            'department' => 'SEDCO',
            'url' => '#',
        ];
    }
    $eventStmt->close();

    return [
        'trainings' => $trainings,
        'company_events' => $companyEvents,
        'events' => $events,
    ];
}


function sts_unread_notifications(int $userId): int
{
    try {
        $stmt = db()->prepare(
            'SELECT COUNT(*) AS total
             FROM notifications
             WHERE user_id = ? AND is_read = 0'
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return (int) ($row['total'] ?? 0);
    } catch (Throwable) {
        return 0;
    }
}

function sts_store_attachments(int $applicationId, int $userId): array
{
    $stored = [];

    if (
        empty($_FILES['attachments'])
        || !is_array($_FILES['attachments']['name'] ?? null)
    ) {
        return $stored;
    }

    $allowed = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    $uploadDir = dirname(__DIR__) . '/uploads/applications';

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        return $stored;
    }

    $names = $_FILES['attachments']['name'];
    $tmpNames = $_FILES['attachments']['tmp_name'];
    $errors = $_FILES['attachments']['error'];
    $sizes = $_FILES['attachments']['size'];

    foreach ($names as $index => $originalName) {
        if (($errors[$index] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }

        $size = (int) ($sizes[$index] ?? 0);

        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            continue;
        }

        $tmp = (string) ($tmpNames[$index] ?? '');

        if (!is_uploaded_file($tmp)) {
            continue;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);

        if (!isset($allowed[$mime])) {
            continue;
        }

        $storedName = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $destination = $uploadDir . '/' . $storedName;

        if (!move_uploaded_file($tmp, $destination)) {
            continue;
        }

        $safeOriginal = mb_substr(basename((string) $originalName), 0, 255);

        $stmt = db()->prepare(
            'INSERT INTO application_attachments
                (application_id, uploaded_by, original_name, stored_name, mime_type, file_size)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param(
            'iisssi',
            $applicationId,
            $userId,
            $safeOriginal,
            $storedName,
            $mime,
            $size
        );
        $stmt->execute();
        $attachmentId = (int) $stmt->insert_id;
        $stmt->close();

        $stored[] = [
            'id' => $attachmentId,
            'name' => $safeOriginal,
            'size' => $size,
        ];
    }

    return $stored;
}

function sts_validate_parent_bpl(
    int $parentApplicationId,
    array $user,
    string $followupType
): ?array {
    if ($parentApplicationId <= 0) {
        return null;
    }

    $stmt = db()->prepare(
        'SELECT id, application_no, user_id, department, assigned_hod_id,
                title, payload, status, current_stage, training_end
         FROM applications
         WHERE id = ? AND form_type = "BPL"
         LIMIT 1'
    );
    $stmt->bind_param('i', $parentApplicationId);
    $stmt->execute();
    $parent = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$parent || $parent['status'] !== 'approved') {
        return null;
    }

    $role = normalized_role($user['role'] ?? '');

    if (strtoupper($followupType) === 'PKK') {
        if ((int) $parent['user_id'] !== (int) $user['id']) {
            return null;
        }

        $trainingEnd = trim((string) ($parent['training_end'] ?? ''));
        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d');

        if ($trainingEnd === '' || $trainingEnd > $today) {
            return null;
        }

        $duplicate = db()->prepare(
            'SELECT id
             FROM applications
             WHERE parent_application_id = ?
               AND form_type = "PKK"
               AND status <> "cancelled"
             LIMIT 1'
        );
        $duplicate->bind_param('i', $parentApplicationId);
        $duplicate->execute();
        $existing = $duplicate->get_result()->fetch_assoc();
        $duplicate->close();

        return $existing ? null : $parent;
    }

    if (strtoupper($followupType) === 'TEA') {
        if ($role !== 'head_of_department') {
            return null;
        }

        if ((int) ($parent['user_id'] ?? 0) === (int) ($user['id'] ?? 0)) {
            return null;
        }

        $hodDepartment = trim((string) ($user['department'] ?? ''));
        $applicantDepartment = trim((string) ($parent['department'] ?? ''));

        if ($applicantDepartment === '') {
            $departmentStmt = db()->prepare(
                'SELECT department
                 FROM users
                 WHERE id = ?
                 LIMIT 1'
            );
            $parentUserId = (int) ($parent['user_id'] ?? 0);
            $departmentStmt->bind_param('i', $parentUserId);
            $departmentStmt->execute();
            $departmentRow = $departmentStmt->get_result()->fetch_assoc();
            $departmentStmt->close();
            $applicantDepartment = trim((string) ($departmentRow['department'] ?? ''));
        }

        if (
            $hodDepartment === ''
            || $applicantDepartment === ''
            || strcasecmp($hodDepartment, $applicantDepartment) !== 0
        ) {
            return null;
        }

        $trainingEnd = trim((string) ($parent['training_end'] ?? ''));
        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d');

        if ($trainingEnd === '' || $trainingEnd > $today) {
            return null;
        }

        $pkkCheck = db()->prepare(
            'SELECT id
             FROM applications
             WHERE parent_application_id = ?
               AND form_type = "PKK"
               AND status = "approved"
               AND current_stage = "completed"
             LIMIT 1'
        );
        $pkkCheck->bind_param('i', $parentApplicationId);
        $pkkCheck->execute();
        $hasCompletedPkk = (bool) $pkkCheck->get_result()->fetch_assoc();
        $pkkCheck->close();

        if (!$hasCompletedPkk) {
            return null;
        }

        return sts_bpl_has_downstream_tea($parentApplicationId)
            ? null
            : $parent;
    }

    return null;
}


function sts_ensure_followup_notifications(array $user): void
{
    $role = normalized_role($user['role'] ?? '');
    $userId = (int) ($user['id'] ?? 0);

    if ($userId <= 0 || !in_array($role, ['staff', 'head_of_department'], true)) {
        return;
    }

    if ($role === 'head_of_department') {
        $evaluationMonth = (int) (
            new DateTimeImmutable('now', new DateTimeZone('Asia/Kuala_Lumpur'))
        )->format('n');

        if (!in_array($evaluationMonth, [1, 6, 7, 12], true)) {
            return;
        }
    }

    try {
        if ($role === 'staff') {
            $stmt = db()->prepare(
                'SELECT b.id, b.application_no, b.title, b.training_end
                 FROM applications b
                 WHERE b.user_id = ?
                   AND b.form_type = "BPL"
                   AND b.status = "approved"
                   AND b.training_end IS NOT NULL
                   AND NOT EXISTS (
                     SELECT 1 FROM applications p
                     WHERE p.parent_application_id = b.id
                       AND p.form_type = "PKK"
                       AND p.status <> "cancelled"
                   )
                 ORDER BY b.training_end ASC'
            );
            $stmt->bind_param('i', $userId);
            $type = 'PKK';
        } else {
            $department = trim((string) ($user['department'] ?? ''));
            $stmt = db()->prepare(
                'SELECT b.id, b.application_no, b.title, b.training_end
                 FROM applications b
                 INNER JOIN users u ON u.id = b.user_id
                 WHERE b.form_type = "BPL"
                   AND b.status = "approved"
                   AND b.training_end IS NOT NULL
                   AND b.training_end <= CURDATE()
                   AND b.user_id <> ?
                   AND LOWER(TRIM(COALESCE(NULLIF(b.department, ""), NULLIF(u.department, "")))) = LOWER(TRIM(?))
                   AND EXISTS (
                     SELECT 1 FROM applications p
                     WHERE p.parent_application_id = b.id
                       AND p.form_type = "PKK"
                       AND p.status = "approved"
                       AND p.current_stage = "completed"
                   )
                 ORDER BY b.training_end ASC'
            );
            $stmt->bind_param('is', $userId, $department);
            $type = 'TEA';
        }

        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            if ($type === 'TEA' && sts_bpl_has_downstream_tea((int) ($row['id'] ?? 0))) {
                continue;
            }

            $due = sts_followup_due((string) $row['training_end'], $type);

            if (!$due) {
                continue;
            }

            if ($type === 'PKK' && strtotime((string) $row['training_end'] . ' 23:59:59') > time()) {
                continue;
            }

            if ($type === 'TEA' && strtotime($due) > time()) {
                continue;
            }

            $link = strtolower($type) . '.php?parent=' . (int) $row['id'];
            $overdue = strtotime($due) < time();
            $title = $type === 'PKK'
                ? ($overdue ? 'PKK overdue' : 'PKK required')
                : $type . ' follow up due';

            $message = $row['application_no'] . ' · ' . $row['title'];

            if ($type === 'PKK') {
                $message .= $overdue
                    ? ' has an overdue PKK. Complete it before submitting a new BPL.'
                    : ' has completed training. Submit PKK by '
                        . date('d M Y', strtotime($due))
                        . ' before applying for a new BPL.';
            } else {
                $message .= ' is ready for ' . $type . ' follow up.';
            }

            sts_notify_once(
                $userId,
                $title,
                $message,
                $link,
                'warning'
            );
        }

        $stmt->close();
    } catch (Throwable) {
        // Follow up reminders are recreated the next time the dashboard loads.
    }
}
