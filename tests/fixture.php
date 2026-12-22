<?php
declare(strict_types=1);

// This fixture can only reset explicitly named, disposable test databases.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$name = (string) getenv('DB_NAME');
if (!in_array($name, ['sts_access_test', 'sts_migration_test'], true) || getenv('STS_TEST_RESET') !== '1') {
    throw new RuntimeException('Use a disposable sts_access_test or sts_migration_test database with STS_TEST_RESET=1.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connection = new mysqli(getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', '', (int) (getenv('DB_PORT') ?: 3306));
$connection->set_charset('utf8mb4');
function fixture_sql(mysqli $db, string $sql): void {
    $db->multi_query($sql);
    do {
        if ($result = $db->store_result()) $result->free();
    } while ($db->more_results() && $db->next_result());
}
$action = $argv[1] ?? 'setup';
if ($action === 'setup' || $action === 'migration') {
    $connection->query('DROP DATABASE IF EXISTS `' . $name . '`');
    $connection->query('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    $connection->select_db($name);
    fixture_sql($connection, file_get_contents(dirname(__DIR__) . '/SQL.sql'));
    $password = password_hash(getenv('STS_TEST_PASSWORD') ?: bin2hex(random_bytes(20)), PASSWORD_DEFAULT);
    $departmentA = 'Bahagian Audit Dalam (IAD)';
    $departmentB = 'Bahagian Sumber Manusia dan Pentadbiran (HRAD)';
    $roles = ['admin', 'staff', 'staff', 'training_section', 'training_section', 'head_of_department', 'head_of_department', 'general_manager', 'pengerusi_besar', 'finance', 'head_of_division', 'staff'];
    foreach ($roles as $offset => $role) {
        $id = $offset + 1;
        $email = 'user' . $id . '@access.test';
        $fullname = 'Test User ' . $id;
        $department = $id === 7 ? $departmentB : $departmentA;
        $active = $id === 12 ? 0 : 1;
        $stmt = $connection->prepare('INSERT INTO users (id, fullname, email, department, job_title, role, is_active, password) VALUES (?, ?, ?, ?, "Test Officer", ?, ?, ?)');
        $stmt->bind_param('issssis', $id, $fullname, $email, $department, $role, $active, $password);
        $stmt->execute();
    }
    $stmt = $connection->prepare('INSERT INTO departments (name, hod_user_id) VALUES (?, 6), (?, 7)');
    $stmt->bind_param('ss', $departmentA, $departmentB);
    $stmt->execute();
    $stages = ['training', 'hod', 'gm', 'chairman', 'training_final'];
    $reviewers = [4, 6, 8, 9, 5];
    $applications = [];
    $addApplication = function (string $reference, int $owner, string $stage, string $status = 'pending', ?string $department = null, ?int $hod = null, ?int $approvedCount = null) use ($connection, $departmentA, $stages, $reviewers, &$applications): int {
        $department ??= $departmentA;
        $hod ??= 6;
        $payload = [
            'nama' => 'Test User ' . $owner, 'bahagian' => $department, 'jawatan' => 'Test Officer',
            'tarikh' => date('Y-m-d'), 'kursus' => 'Kursus', 'kaitan_kursus' => 'Improve work skills',
            'tajuk' => 'Course ' . $reference, 'penganjur' => 'Test Provider',
            'tarikh_mula' => date('Y-m-d', strtotime('+10 days')), 'tarikh_tamat' => date('Y-m-d', strtotime('+11 days')),
            'tempat' => 'KK', 'yuran' => '350', 'kandungan' => 'Learning', 'pendahuluan' => 'Tidak',
            'ulasan_latihan' => 'PRIVATE_TRAINING_NOTE', 'ulasan_bahagian' => 'PRIVATE_HOD_NOTE',
            'kelulusan_pgs' => 'PRIVATE_GM_NOTE', 'kelulusan_sedco' => 'PRIVATE_CHAIRMAN_NOTE',
            'ulasan_final' => 'PRIVATE_FINAL_NOTE',
        ];
        $json = json_encode($payload);
        $title = $payload['tajuk'];
        $stmt = $connection->prepare('INSERT INTO applications (application_no, user_id, form_type, title, department, assigned_hod_id, payload, status, current_stage, training_start, training_end) VALUES (?, ?, "BPL", ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('sississsss', $reference, $owner, $title, $department, $hod, $json, $status, $stage, $payload['tarikh_mula'], $payload['tarikh_tamat']);
        $stmt->execute();
        $id = (int) $connection->insert_id;
        $count = $approvedCount ?? ($stage === 'completed' ? 5 : (int) array_search($stage, $stages, true));
        for ($index = 0; $index < $count; $index++) {
            $stmt = $connection->prepare('INSERT INTO application_reviews (application_id, reviewer_id, review_stage, decision, note) VALUES (?, ?, ?, "approved", ?)');
            $note = 'PRIVATE_REVIEW_' . $stages[$index];
            $reviewerId = $reviewers[$index] === $owner ? 5 : $reviewers[$index];
            $stmt->bind_param('iiss', $id, $reviewerId, $stages[$index], $note);
            $stmt->execute();
        }
        $applications[$reference] = $id;
        return $id;
    };
    if ($action === 'migration') {
        $connection->query("ALTER TABLE applications MODIFY current_stage ENUM('training','hod','gm','chairman','finance','completed') NOT NULL DEFAULT 'training'");
        $connection->query("ALTER TABLE application_reviews MODIFY review_stage ENUM('training','hod','gm','chairman','finance') NOT NULL");
        $legacy = $addApplication('LEGACY-COMPLETE', 2, 'completed', 'approved', null, null, 4);
        $connection->query("INSERT INTO application_reviews (application_id, reviewer_id, review_stage, decision) VALUES ($legacy, 10, 'finance', 'approved')");
        $addApplication('LEGACY-PENDING', 2, 'finance', 'pending', null, null, 4);
        $addApplication('LEGACY-CORRECTION', 2, 'finance', 'correction', null, null, 4);
        $addApplication('LEGACY-EARLY', 3, 'gm', 'pending', null, null, 0);
        fixture_sql($connection, file_get_contents(dirname(__DIR__) . '/MIGRATE_P0_WORKFLOW_V2.sql'));
        fixture_sql($connection, file_get_contents(dirname(__DIR__) . '/MIGRATE_P0_WORKFLOW_V2.sql'));
        foreach (['LEGACY-PENDING', 'LEGACY-CORRECTION'] as $reference) {
            $stage = $connection->query("SELECT current_stage FROM applications WHERE application_no='$reference'")->fetch_assoc()['current_stage'];
            if ($stage !== 'training_final') throw new RuntimeException('Legacy migration did not route to Training Final.');
        }
        $legacyState = $connection->query("SELECT status, current_stage FROM applications WHERE id=$legacy")->fetch_assoc();
        if ($legacyState !== ['status' => 'approved', 'current_stage' => 'completed']) throw new RuntimeException('Legacy completed record was changed.');
        if ($connection->query("SELECT current_stage FROM applications WHERE application_no='LEGACY-EARLY'")->fetch_assoc()['current_stage'] !== 'training') throw new RuntimeException('Out-of-order legacy application was not repaired.');
        $connection->query("INSERT INTO application_reviews (application_id, reviewer_id, review_stage, decision) VALUES ($legacy, 5, 'training_final', 'approved')");
        fixture_sql($connection, file_get_contents(dirname(__DIR__) . '/MIGRATE_P0_WORKFLOW_V2_ROLLBACK.sql'));
        if ((int) $connection->query("SELECT COUNT(*) AS n FROM application_reviews WHERE review_stage='training_final'")->fetch_assoc()['n'] !== 1) throw new RuntimeException('Rollback removed Training Final history.');
        echo json_encode(['migration' => 'passed', 'rerun' => 'passed', 'rollback_history' => 'preserved']);
        exit;
    }
    foreach ($stages as $stage) $addApplication('BPL-TEST-' . strtoupper($stage), 2, $stage);
    $approved = $addApplication('BPL-TEST-APPROVED', 2, 'completed', 'approved');
    $addApplication('BPL-TEST-PRIVATE', 3, 'training');
    $addApplication('BPL-TEST-OUT-OF-ORDER', 3, 'training');
    $addApplication('BPL-TEST-OTHER-HOD', 3, 'hod', 'pending', $departmentB, 7);
    $addApplication('BPL-TEST-UNRELATED-APPROVED', 3, 'completed', 'approved', $departmentB, 7, 0);
    $addApplication('BPL-TEST-TRAINING-SELF', 4, 'training');
    $addApplication('BPL-TEST-TRAINING-FINAL-SELF', 4, 'training_final');
    $addApplication('BPL-TEST-ADMIN-SELF', 1, 'training');
    $legacy = $addApplication('BPL-TEST-LEGACY', 2, 'completed', 'approved', null, null, 4);
    $connection->query("INSERT INTO application_reviews (application_id, reviewer_id, review_stage, decision, note) VALUES ($legacy,10,'finance','approved','Legacy Finance note')");
    $connection->query("INSERT INTO applications (application_no,user_id,parent_application_id,form_type,title,department,payload,status,current_stage) VALUES ('PKK-TEST-OWN',2,$approved,'PKK','PKK_TEST_PRIVATE','$departmentA','{}','approved','completed'), ('TEA-TEST-OWN',6,$approved,'TEA','TEA_TEST_PRIVATE','$departmentA','{}','approved','completed')");
    $attachmentApp = $applications['BPL-TEST-HOD'];
    $connection->query("INSERT INTO application_attachments (application_id,uploaded_by,original_name,stored_name,mime_type,file_size) VALUES ($attachmentApp,2,'test.txt','sts-access-test.txt','text/plain',20)");
    $upload = dirname(__DIR__) . '/uploads/applications';
    if (!is_dir($upload)) mkdir($upload, 0775, true);
    file_put_contents($upload . '/sts-access-test.txt', 'TEST_ATTACHMENT_DATA');
    echo json_encode(['applications' => $applications]);
    exit;
}
$connection->select_db($name);
if ($action === 'corrupt_stage') {
    $connection->query("UPDATE applications SET current_stage='gm' WHERE application_no='BPL-TEST-OUT-OF-ORDER'");
    exit;
}
if ($action === 'deactivate') {
    $connection->query('UPDATE users SET is_active=0 WHERE id=3');
    exit;
}
if ($action === 'maintenance_seed') {
    $connection->query("UPDATE applications SET sla_due_at = DATE_SUB(NOW(),INTERVAL 2 DAY) WHERE application_no='BPL-TEST-HOD'");
    // Deliberately invalid mail configuration: exercise retry without sending any email.
    $connection->query("UPDATE system_settings SET setting_value='1' WHERE setting_key='email_notifications'");
    $connection->query("INSERT INTO email_queue (user_id,recipient_email,subject,body,status,attempts,created_at) VALUES (2,'user2@access.test','Retry fixture','Fixture only','failed',1,DATE_SUB(NOW(),INTERVAL 1 HOUR))");
    exit;
}
if ($action === 'maintenance_snapshot') {
    echo json_encode([
        'reminders' => $connection->query("SELECT COUNT(*) AS total FROM notifications WHERE title LIKE 'Approval overdue · BPL-TEST-HOD%'")->fetch_assoc()['total'],
        'mail' => $connection->query("SELECT status,attempts FROM email_queue WHERE subject='Retry fixture'")->fetch_assoc(),
    ]);
    exit;
}
if ($action === 'reset_seed') {
    fixture_sql($connection, file_get_contents(dirname(__DIR__) . '/MIGRATE_PASSWORD_RECOVERY.sql'));
    fixture_sql($connection, file_get_contents(dirname(__DIR__) . '/MIGRATE_PASSWORD_RECOVERY.sql'));
    $tokens = ['valid' => bin2hex(random_bytes(32)), 'expired' => bin2hex(random_bytes(32)), 'stale' => bin2hex(random_bytes(32))];
    foreach (['valid' => 2, 'expired' => 4, 'stale' => 5] as $type => $id) {
        $hash = hash('sha256', $tokens[$type]);
        $password = $connection->query("SELECT password FROM users WHERE id=$id")->fetch_assoc()['password'];
        $fingerprint = hash('sha256', $type === 'stale' ? 'previous hash' : $password);
        $expiry = $type === 'expired' ? -30 : 30;
        $stmt = $connection->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,password_fingerprint,expires_at) VALUES (?,?,?,DATE_ADD(NOW(), INTERVAL ? MINUTE))');
        $stmt->bind_param('issi', $id, $hash, $fingerprint, $expiry);
        $stmt->execute();
        $stmt->close();
    }
    echo json_encode($tokens);
    exit;
}
if ($action === 'snapshot') {
    $applications = [];
    $result = $connection->query('SELECT * FROM applications');
    while ($row = $result->fetch_assoc()) { $row['payload'] = json_decode($row['payload'], true); $applications[$row['application_no']] = $row; }
    echo json_encode([
        'applications' => $applications,
        'reviews' => $connection->query('SELECT * FROM application_reviews')->fetch_all(MYSQLI_ASSOC),
        'notifications' => $connection->query('SELECT user_id, title, message FROM notifications')->fetch_all(MYSQLI_ASSOC),
        'users' => $connection->query('SELECT id, role, department, is_active FROM users')->fetch_all(MYSQLI_ASSOC),
    ]);
}
