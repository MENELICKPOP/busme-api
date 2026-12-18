<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(405, ['success' => false, 'message' => 'Method not allowed. Use POST.']);
}

$data = getJsonInput();
$fullName = trim((string) ($data['full_name'] ?? ''));
$email = trim((string) ($data['email'] ?? ''));
$password = (string) ($data['password'] ?? '');

$errors = [];
if ($fullName === '' || mb_strlen($fullName) < 2) {
    $errors[] = 'Full name is required and must be at least 2 characters.';
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'A valid email address is required.';
}
if (strlen($password) < 6) {
    $errors[] = 'Password must be at least 6 characters.';
}

if (!empty($errors)) {
    sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
}

try {
    $pdo = (new Database())->connect();

    $chkStmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
    $chkStmt->execute([$email]);
    if ($chkStmt->fetch()) {
        sendJson(409, ['success' => false, 'message' => 'An account with this email already exists.']);
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    // Force 'passenger' role on public registration to prevent privilege escalation
    $insStmt = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, is_active)
         VALUES (?, ?, ?, ?, 1)'
    );
    $insStmt->execute([$fullName, $email, $passwordHash, 'passenger']);
    $newId = (int) $pdo->lastInsertId();

    startSecureSession();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $newId;
    $_SESSION['full_name'] = $fullName;
    $_SESSION['role'] = 'passenger';

    sendJson(201, [
        'success' => true,
        'message' => 'Account created successfully.',
        'user' => [
            'user_id'   => $newId,
            'full_name' => $fullName,
            'email'     => $email,
            'role'      => 'passenger',
        ],
    ]);
} catch (PDOException $e) {
    sendJson(500, ['success' => false, 'message' => 'Database error during registration.']);
}
