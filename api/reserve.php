<?php
/**
 * 숙소 예약 API (솔숲 글램핑)
 *   GET  ?action=ping     상태 점검
 *   GET  ?action=room     숙소 정보 + 결제 안내 + 취소 기한(일)
 *   GET  ?action=booked   이미 찬 기간 목록
 *   POST ?action=create   예약하기   {check_in, check_out, guests, guest_name, phone, request?, agree}
 *   POST ?action=lookup   예약 확인  {reservation_code, phone}
 *   POST ?action=cancel   예약 취소  {reservation_code, phone}
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

const MAX_NIGHTS     = 14;
const MAX_DAYS_AHEAD = 365;

function parse_date(mixed $s): ?DateTimeImmutable
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $d : null;
}

/** 숫자만 남긴 휴대폰·일반 전화번호 (0으로 시작, 9~11자리) */
function norm_phone(mixed $s): ?string
{
    if (!is_string($s)) {
        return null;
    }
    $digits = preg_replace('/\D/', '', $s);
    return preg_match('/^0\d{8,10}$/', $digits) ? $digits : null;
}

function mask_phone(?string $p): string
{
    if (!$p) {
        return '';
    }
    return substr($p, 0, 3) . '-****-' . substr($p, -4);
}

function format_phone(string $p): string
{
    return strlen($p) === 11
        ? substr($p, 0, 3) . '-' . substr($p, 3, 4) . '-' . substr($p, 7)
        : $p;
}

function norm_code(mixed $s): ?string
{
    if (!is_string($s)) {
        return null;
    }
    $s = strtoupper(trim($s));
    return preg_match('/^SD-\d{8}-[A-Z0-9]{4}$/', $s) ? $s : null;
}

/** 총 금액: 금·토 숙박은 주말 요금, 기준 인원을 넘으면 1박마다 추가 요금 */
function quote(array $room, DateTimeImmutable $in, DateTimeImmutable $out, int $guests): int
{
    $extra = max(0, $guests - $room['base_guests']) * $room['price_extra'];
    $total = 0;
    for ($d = $in; $d < $out; $d = $d->modify('+1 day')) {
        $dow = (int) $d->format('N'); // 5=금, 6=토
        $total += ($dow === 5 || $dow === 6 ? $room['price_weekend'] : $room['price_weekday']) + $extra;
    }
    return $total;
}

function cancel_days(): int
{
    return max(0, int_param(setting('cancel_days_before', '7'), 7));
}

/** 손님이 취소할 수 있는 마지막 시각: 체크인 N일 전 23:59:59 (한국 시간) */
function cancel_deadline(string $checkIn): DateTimeImmutable
{
    return (new DateTimeImmutable($checkIn))->modify('-' . cancel_days() . ' days')->setTime(23, 59, 59);
}

function public_reservation(array $r): array
{
    $deadline = cancel_deadline($r['check_in']);
    return [
        'reservation_code' => $r['reservation_code'],
        'room_name'        => $r['room_name'],
        'check_in'         => $r['check_in'],
        'check_out'        => $r['check_out'],
        'guests'           => (int) $r['guests'],
        'guest_name'       => $r['guest_name'],
        'phone'            => mask_phone($r['phone']),
        'request'          => $r['request'],
        'total_price'      => (int) $r['total_price'],
        'status'           => $r['status'],
        'cancel_deadline'  => $deadline->format('Y-m-d H:i'),
        'can_cancel'       => $r['status'] === 'confirmed' && new DateTimeImmutable() <= $deadline,
    ];
}

function find_reservation(array $in, bool $forUpdate = false): array
{
    $code  = norm_code($in['reservation_code'] ?? null);
    $phone = norm_phone($in['phone'] ?? null);
    if ($code === null || $phone === null) {
        json_error('예약번호와 연락처를 정확히 넣어 주세요.', 422);
    }
    $stmt = db()->prepare(
        'SELECT r.*, m.name AS room_name
           FROM reservations r JOIN rooms m ON m.code = r.room
          WHERE r.reservation_code = :c AND r.phone = :p' . ($forUpdate ? ' FOR UPDATE OF r' : '')
    );
    $stmt->execute(['c' => $code, 'p' => $phone]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('예약을 찾을 수 없어요. 예약번호와 연락처를 다시 확인해 주세요.', 404);
    }
    return $row;
}

function new_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // 헷갈리는 0, O, 1, I 제외
    $s = '';
    for ($i = 0; $i < 4; $i++) {
        $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return 'SD-' . date('Ymd') . '-' . $s;
}

function reservation_mail_body(array $r, string $title): string
{
    return implode("\n", [
        $title,
        '',
        '예약번호: ' . $r['reservation_code'],
        '숙소: ' . $r['room_name'],
        '날짜: ' . $r['check_in'] . ' ~ ' . $r['check_out'],
        '인원: ' . $r['guests'] . '명',
        '이름: ' . $r['guest_name'],
        '연락처: ' . format_phone((string) $r['phone']),
        '금액: ' . number_format((int) $r['total_price']) . '원 (현장 결제)',
        '요청사항: ' . ($r['request'] ?: '-'),
    ]);
}

switch (request_action()) {
    case 'ping':
        ping('reserve');

    case 'room':
        require_method('GET');
        json_response([
            'ok'             => true,
            'room'           => room(),
            'payment_notice' => setting('payment_notice'),
            'cancel_days'    => cancel_days(),
            'max_nights'     => MAX_NIGHTS,
            'max_days_ahead' => MAX_DAYS_AHEAD,
            'today'          => date('Y-m-d'),
        ]);

    case 'booked':
        require_method('GET');
        $stmt = db()->prepare(
            "SELECT check_in, check_out FROM reservations
              WHERE room = :room AND status = 'confirmed' AND check_out > current_date
              ORDER BY check_in"
        );
        $stmt->execute(['room' => ROOM_CODE]);
        json_response(['ok' => true, 'ranges' => $stmt->fetchAll()]);

    case 'create':
        require_method('POST');
        purge_old_personal_data();
        $in   = request_data();
        $room = room();

        $checkIn  = parse_date($in['check_in'] ?? null);
        $checkOut = parse_date($in['check_out'] ?? null);
        $today    = new DateTimeImmutable('today');
        if (!$checkIn || !$checkOut) {
            json_error('체크인과 체크아웃 날짜를 골라 주세요.', 422, ['field' => 'check_in']);
        }
        if ($checkIn < $today) {
            json_error('지난 날짜는 예약할 수 없어요.', 422, ['field' => 'check_in']);
        }
        if ($checkOut <= $checkIn) {
            json_error('체크아웃은 체크인 다음 날 이후여야 해요.', 422, ['field' => 'check_out']);
        }
        $nights = (int) $checkIn->diff($checkOut)->days;
        if ($nights > MAX_NIGHTS) {
            json_error('한 번에 최대 ' . MAX_NIGHTS . '박까지 예약할 수 있어요.', 422, ['field' => 'check_out']);
        }
        if ($checkIn > $today->modify('+' . MAX_DAYS_AHEAD . ' days')) {
            json_error('오늘부터 1년 안의 날짜만 예약할 수 있어요.', 422, ['field' => 'check_in']);
        }

        $guests = int_param($in['guests'] ?? null, 0);
        if ($guests < 1 || $guests > $room['max_guests']) {
            json_error("인원은 1~{$room['max_guests']}명이에요.", 422, ['field' => 'guests']);
        }
        $name = clean_text($in['guest_name'] ?? null, 30);
        if ($name === null) {
            json_error('이름을 적어 주세요.', 422, ['field' => 'guest_name']);
        }
        $phone = norm_phone($in['phone'] ?? null);
        if ($phone === null) {
            json_error('연락처를 숫자로 정확히 적어 주세요. (예: 010-1234-5678)', 422, ['field' => 'phone']);
        }
        $request = null;
        if (isset($in['request']) && trim((string) $in['request']) !== '') {
            $request = clean_text($in['request'], 500);
            if ($request === null) {
                json_error('요청사항은 500자까지 적을 수 있어요.', 422, ['field' => 'request']);
            }
        }
        if (($in['agree'] ?? false) !== true) {
            json_error('개인정보 수집에 동의해 주세요.', 422, ['field' => 'agree']);
        }

        $total = quote($room, $checkIn, $checkOut, $guests);
        $pdo   = db();
        $pdo->beginTransaction();
        try {
            // 2안: 같은 숙소 예약은 한 번에 하나씩 처리한다 (1안 EXCLUDE 제약이 있으면 이중 안전장치)
            $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:k))')->execute(['k' => 'reserve:' . ROOM_CODE]);

            $stmt = $pdo->prepare(
                "SELECT 1 FROM reservations
                  WHERE room = :room AND status = 'confirmed'
                    AND check_in < :out AND check_out > :in LIMIT 1"
            );
            $stmt->execute(['room' => ROOM_CODE, 'in' => $checkIn->format('Y-m-d'), 'out' => $checkOut->format('Y-m-d')]);
            if ($stmt->fetchColumn()) {
                $pdo->rollBack();
                json_error('그 날짜에는 이미 예약이 있어요. 다른 날짜를 골라 주세요.', 409, ['field' => 'check_in']);
            }

            $check = $pdo->prepare('SELECT 1 FROM reservations WHERE reservation_code = :c');
            do {
                $code = new_code();
                $check->execute(['c' => $code]);
            } while ($check->fetchColumn());

            $stmt = $pdo->prepare(
                "INSERT INTO reservations
                    (reservation_code, room, check_in, check_out, guests, guest_name, phone, request, total_price, status)
                 VALUES (:code, :room, :in, :out, :guests, :name, :phone, :request, :total, 'confirmed')
                 RETURNING *"
            );
            $stmt->execute([
                'code'    => $code,
                'room'    => ROOM_CODE,
                'in'      => $checkIn->format('Y-m-d'),
                'out'     => $checkOut->format('Y-m-d'),
                'guests'  => $guests,
                'name'    => $name,
                'phone'   => $phone,
                'request' => $request,
                'total'   => $total,
            ]);
            $row = $stmt->fetch();
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '23P01') { // EXCLUDE 제약 위반 = 겹치는 예약
                json_error('그 날짜에는 이미 예약이 있어요. 다른 날짜를 골라 주세요.', 409, ['field' => 'check_in']);
            }
            throw $e;
        }

        $row['room_name'] = $room['name'];
        notify_admin("[쓰담마을] 새 예약 {$row['reservation_code']}", reservation_mail_body($row, '새 예약이 확정됐습니다.'));

        json_response(['ok' => true, 'reservation' => public_reservation($row)], 201);

    case 'lookup':
        require_method('POST');
        $row = find_reservation(request_data());
        json_response(['ok' => true, 'reservation' => public_reservation($row)]);

    case 'cancel':
        require_method('POST');
        $pdo = db();
        $pdo->beginTransaction();
        $row = find_reservation(request_data(), true);
        if ($row['status'] !== 'confirmed') {
            $pdo->rollBack();
            json_error('이미 취소된 예약이에요.', 409);
        }
        if (new DateTimeImmutable() > cancel_deadline($row['check_in'])) {
            $pdo->rollBack();
            json_error('체크인 ' . cancel_days() . '일 전이 지나 온라인으로 취소할 수 없어요. 관리자에게 문의해 주세요.', 409);
        }
        $stmt = $pdo->prepare(
            "UPDATE reservations
                SET status = 'cancelled', cancelled_at = now(), cancelled_by = 'guest', updated_at = now()
              WHERE id = :id RETURNING *"
        );
        $stmt->execute(['id' => $row['id']]);
        $updated = $stmt->fetch() + ['room_name' => $row['room_name']];
        $pdo->commit();

        notify_admin("[쓰담마을] 예약 취소 {$updated['reservation_code']}", reservation_mail_body($updated, '손님이 예약을 취소했습니다.'));
        json_response(['ok' => true, 'reservation' => public_reservation($updated)]);

    default:
        json_error('알 수 없는 요청입니다.', 404);
}
