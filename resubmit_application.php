<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: application-status.php');
    exit;
}

verify_csrf();

$user = current_user();

if (!$user) {
    header('Location: login.php');
    exit;
}

$applicationNo = trim((string) ($_POST['application_no'] ?? ''));

if ($applicationNo === '') {
    http_response_code(400);
    exit('Invalid application.');
}

$db = db();
$createdFiles = [];
$db->begin_transaction();

try {
    $stmt = $db->prepare(
        'SELECT id, application_no, user_id, form_type, department, assigned_hod_id,
                payload, status, current_stage
         FROM applications
         WHERE application_no = ?
         LIMIT 1
         FOR UPDATE'
    );
    $stmt->bind_param('s', $applicationNo);
    $stmt->execute();
    $application = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$application || $application['form_type'] !== 'BPL') {
        throw new RuntimeException('Application not found.');
    }

    if ((int) $application['user_id'] !== (int) $user['id']) {
        http_response_code(403);
        throw new RuntimeException('You can only resubmit your own application.');
    }

    if ($application['status'] !== 'correction') {
        throw new RuntimeException('This application is not awaiting correction.');
    }

    // Profile identity and review sections cannot be changed through resubmission.
    $allowedKeys = array_values(array_diff(
        sts_bpl_applicant_fields(), ['nama', 'bahagian', 'jawatan', 'tarikh']
    ));

    $payload = json_decode((string) $application['payload'], true);
    $payload = is_array($payload) ? $payload : [];

    sts_save_version(
        (int) $application['id'],
        (int) $user['id'],
        'before_correction',
        $payload
    );

    $submittedFields = array_intersect_key($_POST, array_flip($allowedKeys));

    foreach ($submittedFields as $key => $value) {
        if (is_array($value)) {
            $payload[$key] = array_values(array_map('strval', $value));
        } else {
            $payload[$key] = trim((string) $value);
        }
    }

    sts_validate_bpl_payload($payload);
    if (
        in_array('hod', sts_bpl_required_stages(['applicant_role' => $user['role'] ?? '']), true)
        && empty($application['assigned_hod_id'])
        && sts_department_hod((string) ($application['department'] ?? '')) === null
    ) {
        throw new RuntimeException('Your department does not have an assigned HOD yet. Please contact the STS administrator.');
    }

    unset(
        $payload['_correction_fields'],
        $payload['_correction_stage'],
        $payload['_correction_requested_at']
    );

    $payloadJson = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );

    $applicationId = (int) $application['id'];
    $slaDueAt = sts_review_sla_due();

    $update = $db->prepare(
        'UPDATE applications
         SET payload = ?, title = ?, status = "pending", review_note = NULL,
             sla_due_at = ?, training_start = ?, training_end = ?, followup_due_at = ?
         WHERE id = ?'
    );

    $trainingStart = trim((string) ($payload['tarikh_mula'] ?? '')) ?: null;
    $trainingEnd = trim((string) ($payload['tarikh_tamat'] ?? '')) ?: null;
    $followupDueAt = sts_followup_due($trainingEnd, 'PKK');

    $update->bind_param(
        'ssssssi',
        $payloadJson,
        $payload['tajuk'],
        $slaDueAt,
        $trainingStart,
        $trainingEnd,
        $followupDueAt,
        $applicationId
    );
    $update->execute();
    $update->close();

    sts_save_version(
        $applicationId,
        (int) $user['id'],
        'correction_resubmitted',
        $payload
    );

    sts_store_attachments($applicationId, (int) $user['id'], $createdFiles);


    sts_audit(
        'application_resubmitted',
        'application',
        $applicationNo,
        ['stage' => $application['current_stage']],
        (int) $user['id']
    );

    if ((string) $application['current_stage'] !== 'training') {
        sts_notify_training_activity(
            $applicationNo,
            'Application resubmitted',
            (string) $application['current_stage'],
            (int) $user['id']
        );
    }

    sts_notify_stage(
        (string) $application['current_stage'],
        $applicationNo,
        $application['department'] ?? null,
        !empty($application['assigned_hod_id'])
            ? (int) $application['assigned_hod_id']
            : null,
        (int) $application['user_id']
    );

    $db->commit();
    header(
        'Location: application-status.php?resubmitted=1&application='
        . rawurlencode($applicationNo)
    );
    exit;
} catch (Throwable $error) {
    $db->rollback();
    foreach ($createdFiles as $file) {
        if (is_file($file) && !@unlink($file)) {
            error_log('STS failed to remove uncommitted attachment ' . basename($file));
        }
    }
    if ($error instanceof StsUploadException) {
        http_response_code(422);
        exit(e($error->getMessage()));
    }

    if (http_response_code() < 400) {
        http_response_code(400);
    }

    exit(e($error->getMessage()));
}
