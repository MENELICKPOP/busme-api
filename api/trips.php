<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;

if (isset($_GET['id']) && $id === false) {
    sendJson(400, ['success' => false, 'message' => 'Invalid trip ID parameter.']);
}

try {
    $pdo = (new Database())->connect();

    switch ($method) {
        case 'GET':
            if ($id !== null) {
                $stmt = $pdo->prepare('SELECT * FROM routes_trips WHERE trip_id = ? LIMIT 1');
                $stmt->execute([$id]);
                $trip = $stmt->fetch();

                if (!$trip) {
                    sendJson(404, ['success' => false, 'message' => 'Trip not found.']);
                }
                sendJson(200, ['success' => true, 'data' => $trip]);
            }

            $stmt = $pdo->query('SELECT * FROM routes_trips ORDER BY departure_time ASC');
            sendJson(200, ['success' => true, 'data' => $stmt->fetchAll()]);

        case 'POST':
            $input = getJsonInput();
            $busCompany = trim((string) ($input['bus_company'] ?? ''));
            $origin = trim((string) ($input['origin_city'] ?? ''));
            $destination = trim((string) ($input['destination_city'] ?? ''));
            $departure = trim((string) ($input['departure_time'] ?? ''));
            $arrival = trim((string) ($input['arrival_time'] ?? ''));
            $fare = filter_var($input['fare'] ?? null, FILTER_VALIDATE_FLOAT);
            $totalSeats = filter_var($input['total_seats'] ?? null, FILTER_VALIDATE_INT);
            $availableSeats = array_key_exists('available_seats', $input)
                ? filter_var($input['available_seats'], FILTER_VALIDATE_INT)
                : $totalSeats;
            $status = trim((string) ($input['status'] ?? 'scheduled'));

            $errors = [];
            if ($busCompany === '') $errors[] = 'bus_company is required.';
            if ($origin === '') $errors[] = 'origin_city is required.';
            if ($destination === '') $errors[] = 'destination_city is required.';
            if ($origin !== '' && $destination !== '' && strcasecmp($origin, $destination) === 0) {
                $errors[] = 'origin_city and destination_city must be different.';
            }

            $depTs = strtotime($departure);
            $arrTs = strtotime($arrival);
            if ($departure === '' || $depTs === false) {
                $errors[] = 'Valid departure_time is required (e.g., 2026-12-18 08:00:00).';
            }
            if ($arrival === '' || $arrTs === false) {
                $errors[] = 'Valid arrival_time is required.';
            }
            if ($depTs !== false && $arrTs !== false && $arrTs <= $depTs) {
                $errors[] = 'arrival_time must be after departure_time.';
            }

            if ($fare === false || $fare < 0) {
                $errors[] = 'fare must be a non-negative number.';
            }
            if ($totalSeats === false || $totalSeats <= 0) {
                $errors[] = 'total_seats must be a positive integer.';
            }
            if ($availableSeats === false || $availableSeats < 0 || ($totalSeats !== false && $availableSeats > $totalSeats)) {
                $errors[] = 'available_seats must be between 0 and total_seats.';
            }
            if (!in_array($status, ['scheduled', 'boarding', 'departed', 'cancelled'], true)) {
                $errors[] = 'Invalid status value.';
            }

            if (!empty($errors)) {
                sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO routes_trips
                 (bus_company, origin_city, destination_city, departure_time, arrival_time, fare, total_seats, available_seats, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $busCompany,
                $origin,
                $destination,
                date('Y-m-d H:i:s', $depTs),
                date('Y-m-d H:i:s', $arrTs),
                $fare,
                $totalSeats,
                $availableSeats,
                $status,
            ]);

            $newId = (int) $pdo->lastInsertId();
            $out = $pdo->prepare('SELECT * FROM routes_trips WHERE trip_id = ?');
            $out->execute([$newId]);

            sendJson(201, [
                'success' => true,
                'message' => 'Trip created successfully.',
                'data' => $out->fetch(),
            ]);

        case 'PUT':
            if ($id === null) {
                sendJson(400, ['success' => false, 'message' => 'Trip ID is required (?id=...).']);
            }

            $chk = $pdo->prepare('SELECT * FROM routes_trips WHERE trip_id = ? LIMIT 1');
            $chk->execute([$id]);
            $existing = $chk->fetch();
            if (!$existing) {
                sendJson(404, ['success' => false, 'message' => 'Trip not found.']);
            }

            $input = getJsonInput();
            $busCompany = array_key_exists('bus_company', $input) ? trim((string) $input['bus_company']) : $existing['bus_company'];
            $origin = array_key_exists('origin_city', $input) ? trim((string) $input['origin_city']) : $existing['origin_city'];
            $destination = array_key_exists('destination_city', $input) ? trim((string) $input['destination_city']) : $existing['destination_city'];
            $departure = array_key_exists('departure_time', $input) ? trim((string) $input['departure_time']) : $existing['departure_time'];
            $arrival = array_key_exists('arrival_time', $input) ? trim((string) $input['arrival_time']) : $existing['arrival_time'];
            $fare = array_key_exists('fare', $input) ? filter_var($input['fare'], FILTER_VALIDATE_FLOAT) : (float) $existing['fare'];
            $totalSeats = array_key_exists('total_seats', $input) ? filter_var($input['total_seats'], FILTER_VALIDATE_INT) : (int) $existing['total_seats'];
            $availableSeats = array_key_exists('available_seats', $input) ? filter_var($input['available_seats'], FILTER_VALIDATE_INT) : (int) $existing['available_seats'];
            $status = array_key_exists('status', $input) ? trim((string) $input['status']) : $existing['status'];

            $errors = [];
            if ($busCompany === '') $errors[] = 'bus_company cannot be empty.';
            if ($origin === '' || $destination === '') $errors[] = 'origin_city and destination_city cannot be empty.';
            if ($origin !== '' && $destination !== '' && strcasecmp($origin, $destination) === 0) {
                $errors[] = 'origin_city and destination_city must be different.';
            }

            $depTs = strtotime($departure);
            $arrTs = strtotime($arrival);
            if ($depTs === false || $arrTs === false || $arrTs <= $depTs) {
                $errors[] = 'arrival_time must be a valid timestamp after departure_time.';
            }
            if ($fare === false || $fare < 0) $errors[] = 'fare must be non-negative.';
            if ($totalSeats === false || $totalSeats <= 0) $errors[] = 'total_seats must be positive.';
            if ($availableSeats === false || $availableSeats < 0 || ($totalSeats !== false && $availableSeats > $totalSeats)) {
                $errors[] = 'available_seats must be between 0 and total_seats.';
            }
            if (!in_array($status, ['scheduled', 'boarding', 'departed', 'cancelled'], true)) {
                $errors[] = 'Invalid status value.';
            }

            if (!empty($errors)) {
                sendJson(422, ['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            }

            $upd = $pdo->prepare(
                'UPDATE routes_trips
                 SET bus_company = ?, origin_city = ?, destination_city = ?, departure_time = ?, arrival_time = ?,
                     fare = ?, total_seats = ?, available_seats = ?, status = ?
                 WHERE trip_id = ?'
            );
            $upd->execute([
                $busCompany,
                $origin,
                $destination,
                date('Y-m-d H:i:s', $depTs),
                date('Y-m-d H:i:s', $arrTs),
                $fare,
                $totalSeats,
                $availableSeats,
                $status,
                $id,
            ]);

            $out = $pdo->prepare('SELECT * FROM routes_trips WHERE trip_id = ?');
            $out->execute([$id]);

            sendJson(200, [
                'success' => true,
                'message' => 'Trip updated successfully.',
                'data' => $out->fetch(),
            ]);

        case 'DELETE':
            if ($id === null) {
                sendJson(400, ['success' => false, 'message' => 'Trip ID is required (?id=...).']);
            }

            $chk = $pdo->prepare('SELECT trip_id FROM routes_trips WHERE trip_id = ? LIMIT 1');
            $chk->execute([$id]);
            if (!$chk->fetch()) {
                sendJson(404, ['success' => false, 'message' => 'Trip not found.']);
            }

            $bStmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM bookings WHERE trip_id = ?');
            $bStmt->execute([$id]);
            if ((int) $bStmt->fetch()['cnt'] > 0) {
                sendJson(409, [
                    'success' => false,
                    'message' => 'Cannot delete a trip that already has bookings. Set status to cancelled instead.',
                ]);
            }

            $del = $pdo->prepare('DELETE FROM routes_trips WHERE trip_id = ?');
            $del->execute([$id]);

            sendJson(200, ['success' => true, 'message' => 'Trip deleted successfully.']);

        default:
            sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
} catch (PDOException $e) {
    sendJson(500, ['success' => false, 'message' => 'Database error occurred.', 'detail' => $e->getMessage()]);
}
