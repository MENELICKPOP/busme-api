<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;

if (isset($_GET['id']) && $id === false) {
    sendJson(400, ['success' => false, 'message' => 'Invalid booking ID parameter.']);
}

try {
    $pdo = (new Database())->connect();

    switch ($method) {
        case 'GET':
            if ($id !== null) {
                $stmt = $pdo->prepare(
                    'SELECT b.*, u.full_name AS account_holder, u.email AS account_email,
                            t.bus_company, t.origin_city, t.destination_city, t.departure_time, t.fare
                     FROM bookings b
                     JOIN users u ON b.user_id = u.user_id
                     JOIN routes_trips t ON b.trip_id = t.trip_id
                     WHERE b.booking_id = ? LIMIT 1'
                );
                $stmt->execute([$id]);
                $booking = $stmt->fetch();

                if (!$booking) {
                    sendJson(404, ['success' => false, 'message' => 'Booking not found.']);
                }
                sendJson(200, ['success' => true, 'data' => $booking]);
            }

            $stmt = $pdo->query(
                'SELECT b.*, u.full_name AS account_holder,
                        t.bus_company, t.origin_city, t.destination_city, t.departure_time
                 FROM bookings b
                 JOIN users u ON b.user_id = u.user_id
                 JOIN routes_trips t ON b.trip_id = t.trip_id
                 ORDER BY b.booking_id DESC'
            );
            sendJson(200, ['success' => true, 'data' => $stmt->fetchAll()]);

        case 'POST':
            $input = getJsonInput();
            $userId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $tripId = filter_var($input['trip_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $passengerName = trim((string) ($input['passenger_name'] ?? ''));
            $passengerPhone = trim((string) ($input['passenger_phone'] ?? ''));
            $seatNumber = strtoupper(trim((string) ($input['seat_number'] ?? '')));
            $seatsCount = filter_var($input['seats_count'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            $errors = [];
            if ($userId === false) $errors[] = 'Valid user_id is required.';
            if ($tripId === false) $errors[] = 'Valid trip_id is required.';
            if ($passengerName === '' || mb_strlen($passengerName) < 2) {
                $errors[] = 'passenger_name is required (at least 2 characters).';
            }
            if ($passengerPhone === '' || !preg_match('/^[0-9+\-\s()]{7,25}$/', $passengerPhone)) {
                $errors[] = 'Valid passenger_phone is required.';
            }
            if ($seatNumber === '' || strlen($seatNumber) > 10) {
                $errors[] = 'seat_number is required (max 10 characters).';
            }
            if ($seatsCount === false) {
                $errors[] = 'seats_count must be a positive integer.';
            }

            if (!empty($errors)) {
                sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            }

            $pdo->beginTransaction();

            $uStmt = $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? AND is_active = 1 LIMIT 1');
            $uStmt->execute([$userId]);
            if (!$uStmt->fetch()) {
                $pdo->rollBack();
                sendJson(404, ['success' => false, 'message' => 'Active user not found for user_id.']);
            }

            $tStmt = $pdo->prepare('SELECT * FROM routes_trips WHERE trip_id = ? FOR UPDATE');
            $tStmt->execute([$tripId]);
            $trip = $tStmt->fetch();
            if (!$trip) {
                $pdo->rollBack();
                sendJson(404, ['success' => false, 'message' => 'Trip not found for trip_id.']);
            }

            if (!in_array($trip['status'], ['scheduled', 'boarding'], true)) {
                $pdo->rollBack();
                sendJson(409, ['success' => false, 'message' => 'Cannot book seats on a departed or cancelled trip.']);
            }

            if ((int) $trip['available_seats'] < $seatsCount) {
                $pdo->rollBack();
                sendJson(409, [
                    'success' => false,
                    'message' => 'Not enough available seats. Available: ' . $trip['available_seats'],
                ]);
            }

            // Check duplicate seat on the same trip
            $seatChk = $pdo->prepare(
                'SELECT booking_id FROM bookings WHERE trip_id = ? AND seat_number = ? AND status != "cancelled" LIMIT 1'
            );
            $seatChk->execute([$tripId, $seatNumber]);
            if ($seatChk->fetch()) {
                $pdo->rollBack();
                sendJson(409, ['success' => false, 'message' => "Seat {$seatNumber} is already taken on this trip."]);
            }

            $totalAmount = (float) $trip['fare'] * (int) $seatsCount;

            $ins = $pdo->prepare(
                'INSERT INTO bookings
                 (user_id, trip_id, passenger_name, passenger_phone, seat_number, seats_count, total_amount, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "confirmed")'
            );
            $ins->execute([
                $userId,
                $tripId,
                $passengerName,
                $passengerPhone,
                $seatNumber,
                $seatsCount,
                $totalAmount,
            ]);
            $newId = (int) $pdo->lastInsertId();

            $updSeats = $pdo->prepare(
                'UPDATE routes_trips SET available_seats = available_seats - ? WHERE trip_id = ?'
            );
            $updSeats->execute([$seatsCount, $tripId]);

            $pdo->commit();

            $out = $pdo->prepare('SELECT * FROM bookings WHERE booking_id = ?');
            $out->execute([$newId]);

            sendJson(201, [
                'success' => true,
                'message' => 'Booking created successfully.',
                'data' => $out->fetch(),
            ]);

        case 'PUT':
            if ($id === null) {
                sendJson(400, ['success' => false, 'message' => 'Booking ID is required (?id=...).']);
            }

            $pdo->beginTransaction();

            $bStmt = $pdo->prepare('SELECT * FROM bookings WHERE booking_id = ? FOR UPDATE');
            $bStmt->execute([$id]);
            $existing = $bStmt->fetch();
            if (!$existing) {
                $pdo->rollBack();
                sendJson(404, ['success' => false, 'message' => 'Booking not found.']);
            }

            $input = getJsonInput();
            $passengerName = array_key_exists('passenger_name', $input)
                ? trim((string) $input['passenger_name'])
                : $existing['passenger_name'];
            $passengerPhone = array_key_exists('passenger_phone', $input)
                ? trim((string) $input['passenger_phone'])
                : $existing['passenger_phone'];
            $status = array_key_exists('status', $input)
                ? trim((string) $input['status'])
                : $existing['status'];

            $errors = [];
            if ($passengerName === '' || mb_strlen($passengerName) < 2) {
                $errors[] = 'passenger_name must be at least 2 characters.';
            }
            if ($passengerPhone === '' || !preg_match('/^[0-9+\-\s()]{7,25}$/', $passengerPhone)) {
                $errors[] = 'passenger_phone format is invalid.';
            }
            if (!in_array($status, ['confirmed', 'cancelled', 'checked_in'], true)) {
                $errors[] = 'status must be confirmed, cancelled, or checked_in.';
            }

            if (!empty($errors)) {
                $pdo->rollBack();
                sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            }

            // Restore seats if transitioning from non-cancelled to cancelled
            if ($existing['status'] !== 'cancelled' && $status === 'cancelled') {
                $restore = $pdo->prepare(
                    'UPDATE routes_trips
                     SET available_seats = LEAST(total_seats, available_seats + ?)
                     WHERE trip_id = ?'
                );
                $restore->execute([(int) $existing['seats_count'], (int) $existing['trip_id']]);
            }

            $upd = $pdo->prepare(
                'UPDATE bookings SET passenger_name = ?, passenger_phone = ?, status = ? WHERE booking_id = ?'
            );
            $upd->execute([$passengerName, $passengerPhone, $status, $id]);

            $pdo->commit();

            $out = $pdo->prepare('SELECT * FROM bookings WHERE booking_id = ?');
            $out->execute([$id]);

            sendJson(200, [
                'success' => true,
                'message' => 'Booking updated successfully.',
                'data' => $out->fetch(),
            ]);

        case 'DELETE':
            if ($id === null) {
                sendJson(400, ['success' => false, 'message' => 'Booking ID is required (?id=...).']);
            }

            $pdo->beginTransaction();

            $bStmt = $pdo->prepare('SELECT * FROM bookings WHERE booking_id = ? FOR UPDATE');
            $bStmt->execute([$id]);
            $existing = $bStmt->fetch();
            if (!$existing) {
                $pdo->rollBack();
                sendJson(404, ['success' => false, 'message' => 'Booking not found.']);
            }

            if ($existing['status'] !== 'cancelled') {
                $restore = $pdo->prepare(
                    'UPDATE routes_trips
                     SET available_seats = LEAST(total_seats, available_seats + ?)
                     WHERE trip_id = ?'
                );
                $restore->execute([(int) $existing['seats_count'], (int) $existing['trip_id']]);
            }

            $del = $pdo->prepare('DELETE FROM bookings WHERE booking_id = ?');
            $del->execute([$id]);

            $pdo->commit();

            sendJson(200, ['success' => true, 'message' => 'Booking deleted successfully.']);

        default:
            sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sendJson(500, ['success' => false, 'message' => 'Database error occurred.', 'detail' => $e->getMessage()]);
}
