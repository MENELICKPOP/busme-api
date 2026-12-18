<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(405, ['success' => false, 'message' => 'Method not allowed. Use POST.']);
}

$data = getJsonInput();
$email = trim($data['email'] ?? '');
$password = (string) ($data['password'] ?? '');

if ($email === '' || $password === '') {
    sendJson(422, ['success' => false, 'message' => 'Email and password are required.']);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendJson(422, ['success' => false, 'message' => 'Please provide a valid email address.']);
}

try {
    $pdo = (new Database())->connect();
    $stmt = $pdo->prepare('SELECT user_id, full_name, email, password_hash, role, is_active FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        sendJson(401, ['success' => false, 'message' => 'Invalid email or password.']);
    }

    if ((int) $user['is_active'] !== 1) {
        sendJson(403, ['success' => false, 'message' => 'Account is deactivated. Contact an administrator.']);
    }

    startSecureSession();
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $user['user_id'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role'] = $user['role'];

    sendJson(200, [
        'success' => true,
        'message' => 'Login successful.',
        'user' => [
            'user_id'   => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'email'     => $user['email'],
            'role'      => $user['role'],
        ],
    ]);
} catch (PDOException $e) {
    sendJson(500, ['success' => false, 'message' => 'Database error during login.']);
}
