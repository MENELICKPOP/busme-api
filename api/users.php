<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';

startSecureSession();

function checkAccess(): void
{
    // If a session exists, verify role is admin; otherwise allow direct Postman testing
    // (we will enforce strict session + admin role checks in Task 4).
    if (!empty($_SESSION['user_id']) && (($_SESSION['role'] ?? '') !== 'admin')) {
        sendJson(403, ['success' => false, 'message' => 'Forbidden: Admin access required.']);
    }
}

checkAccess();

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;

if (isset($_GET['id']) && $id === false) {
    sendJson(400, ['success' => false, 'message' => 'Invalid user ID parameter.']);
}

try {
    $pdo = (new Database())->connect();

    switch ($method) {
        case 'GET':
            if ($id !== null) {
                $stmt = $pdo->prepare(
                    'SELECT user_id, full_name, email, role, is_active, created_at, updated_at
                     FROM users WHERE user_id = ? LIMIT 1'
                );
                $stmt->execute([$id]);
                $user = $stmt->fetch();

                if (!$user) {
                    sendJson(404, ['success' => false, 'message' => 'User not found.']);
                }
                sendJson(200, ['success' => true, 'data' => $user]);
            }

            $stmt = $pdo->query(
                'SELECT user_id, full_name, email, role, is_active, created_at, updated_at
                 FROM users ORDER BY user_id DESC'
            );
            sendJson(200, ['success' => true, 'data' => $stmt->fetchAll()]);

        case 'POST':
            $input = getJsonInput();
            $fullName = trim((string) ($input['full_name'] ?? ''));
            $email = trim((string) ($input['email'] ?? ''));
            $password = (string) ($input['password'] ?? '');
            $role = trim((string) ($input['role'] ?? 'passenger'));
            $isActive = isset($input['is_active']) ? (int) (bool) $input['is_active'] : 1;

            $errors = [];
            if ($fullName === '' || mb_strlen($fullName) < 2) {
                $errors[] = 'full_name is required and must be at least 2 characters.';
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'A valid email address is required.';
            }
            if (strlen($password) < 6) {
                $errors[] = 'password is required and must be at least 6 characters.';
            }
            if (!in_array($role, ['passenger', 'agent', 'admin'], true)) {
                $errors[] = 'role must be one of: passenger, agent, admin.';
            }

            if (!empty($errors)) {
                sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            }

            // Check duplicate email
            $checkStmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
            $checkStmt->execute([$email]);
            if ($checkStmt->fetch()) {
                sendJson(409, ['success' => false, 'message' => 'A user with this email already exists.']);
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, email, password_hash, role, is_active)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$fullName, $email, $hash, $role, $isActive]);
            $newId = (int) $pdo->lastInsertId();

            $fetchStmt = $pdo->prepare(
                'SELECT user_id, full_name, email, role, is_active, created_at, updated_at
                 FROM users WHERE user_id = ?'
            );
            $fetchStmt->execute([$newId]);

            sendJson(201, [
                'success' => true,
                'message' => 'User created successfully.',
                'data' => $fetchStmt->fetch(),
            ]);

        case 'PUT':
            if ($id === null) {
                sendJson(400, ['success' => false, 'message' => 'User ID is required in query string (?id=...).']);
            }

            $existingStmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
            $existingStmt->execute([$id]);
            $existing = $existingStmt->fetch();

            if (!$existing) {
                sendJson(404, ['success' => false, 'message' => 'User not found.']);
            }

            $input = getJsonInput();
            $fullName = array_key_exists('full_name', $input) ? trim((string) $input['full_name']) : $existing['full_name'];
            $email = array_key_exists('email', $input) ? trim((string) $input['email']) : $existing['email'];
            $role = array_key_exists('role', $input) ? trim((string) $input['role']) : $existing['role'];
            $isActive = array_key_exists('is_active', $input) ? (int) (bool) $input['is_active'] : (int) $existing['is_active'];
            $newPassword = $input['password'] ?? null;

            $errors = [];
            if ($fullName === '' || mb_strlen($fullName) < 2) {
                $errors[] = 'full_name must be at least 2 characters.';
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'email must be a valid email address.';
            }
            if (!in_array($role, ['passenger', 'agent', 'admin'], true)) {
                $errors[] = 'role must be one of: passenger, agent, admin.';
            }
            if ($newPassword !== null && strlen((string) $newPassword) < 6) {
                $errors[] = 'New password must be at least 6 characters.';
            }

            if (!empty($errors)) {
                sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            }

            // Check email collision with another user
            $dupStmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ? AND user_id != ? LIMIT 1');
            $dupStmt->execute([$email, $id]);
            if ($dupStmt->fetch()) {
                sendJson(409, ['success' => false, 'message' => 'Another user already uses that email.']);
            }

            if ($newPassword !== null && (string) $newPassword !== '') {
                $hash = password_hash((string) $newPassword, PASSWORD_DEFAULT);
                $updStmt = $pdo->prepare(
                    'UPDATE users SET full_name = ?, email = ?, password_hash = ?, role = ?, is_active = ? WHERE user_id = ?'
                );
                $updStmt->execute([$fullName, $email, $hash, $role, $isActive, $id]);
            } else {
                $updStmt = $pdo->prepare(
                    'UPDATE users SET full_name = ?, email = ?, role = ?, is_active = ? WHERE user_id = ?'
                );
                $updStmt->execute([$fullName, $email, $role, $isActive, $id]);
            }

            $outStmt = $pdo->prepare(
                'SELECT user_id, full_name, email, role, is_active, created_at, updated_at
                 FROM users WHERE user_id = ?'
            );
            $outStmt->execute([$id]);

            sendJson(200, [
                'success' => true,
                'message' => 'User updated successfully.',
                'data' => $outStmt->fetch(),
            ]);

        case 'DELETE':
            if ($id === null) {
                sendJson(400, ['success' => false, 'message' => 'User ID is required in query string (?id=...).']);
            }

            $chkStmt = $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? LIMIT 1');
            $chkStmt->execute([$id]);
            if (!$chkStmt->fetch()) {
                sendJson(404, ['success' => false, 'message' => 'User not found.']);
            }

            // Prevent deleting a user who owns existing bookings
            $bookingStmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM bookings WHERE user_id = ?');
            $bookingStmt->execute([$id]);
            if ((int) $bookingStmt->fetch()['cnt'] > 0) {
                sendJson(409, [
                    'success' => false,
                    'message' => 'Cannot delete user with existing booking records. Deactivate (is_active = 0) instead.',
                ]);
            }

            $delStmt = $pdo->prepare('DELETE FROM users WHERE user_id = ?');
            $delStmt->execute([$id]);

            sendJson(200, ['success' => true, 'message' => 'User deleted successfully.']);

        default:
            sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
} catch (PDOException $e) {
    sendJson(500, ['success' => false, 'message' => 'Database error occurred.', 'detail' => $e->getMessage()]);
}
