<?php
/**
 * 관리자 API
 * 로그인 없이:  GET ping · GET me · POST login
 * 로그인 필요 (POST는 X-CSRF-Token 헤더 필요):
 *   POST logout
 *   GET  summary
 *   GET  reservations   ?status=&from=&to=&q=
 *   POST cancel_reservation  {id}
 *   GET  guestbook      ?page=
 *   POST gb_hide        {id, hidden}
 *   POST gb_delete      {id}
 *   POST gb_regenerate  {id}
 *   POST gb_edit_reply  {id, reply}
 *   GET  settings       POST settings_save {...}
 *   GET  room           POST room_save {...}
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

const LOGIN_MAX_FAILS = 5;
const LOGIN_LOCK_SEC  = 600;

start_admin_session();

function login_key(): string
{
    return 'login_fail:' . substr(client_ip_hash(), 0, 16);
}

/** @return array{0:int,1:int} [실패 횟수, 잠금 풀리는 시각] */
function login_state(): array
{
    [$count, $until] = array_map('intval', explode('|', setting(login_key(), '0|0')) + [0, 0]);
    return [$count, $until];
}

function phone_text(?string $p): string
{
    if (!$p) {
        return '';
    }
    return strlen($p) === 11 ? substr($p, 0, 3) . '-' . substr($p, 3, 4) . '-' . substr($p, 7) : $p;
}

function id_param(array $in): int
{
    $id = int_param($in['id'] ?? null, 0);
    if ($id < 1) {
        json_error('대상이 올바르지 않습니다.', 422);
    }
    return $id;
}

$action = request_action();

switch ($action) {
    case 'ping':
        ping('admin');

    case 'me':
        json_response([
            'ok'        => true,
            'logged_in' => is_admin(),
            'csrf'      => is_admin() ? $_SESSION['csrf'] : null,
        ]);

    case 'login':
        require_method('POST');
        $password = env('ADMIN_PASSWORD');
        if ($password === null) {
            json_error('ADMIN_PASSWORD 환경변수가 설정되지 않았습니다.', 500);
        }
        [$count, $until] = login_state();
        if ($until > time()) {
            $min = (int) ceil(($until - time()) / 60);
            json_error("비밀번호를 여러 번 틀려 잠겼어요. {$min}분 뒤에 다시 시도하세요.", 429);
        }
        $input = (string) (request_data()['password'] ?? '');
        if (!hash_equals($password, $input)) {
            $count++;
            if ($count >= LOGIN_MAX_FAILS) {
                set_setting(login_key(), '0|' . (time() + LOGIN_LOCK_SEC));
                json_error('비밀번호를 5번 틀려 10분 동안 잠겼어요.', 429);
            }
            set_setting(login_key(), $count . '|0');
            json_error('비밀번호가 맞지 않아요. (' . (LOGIN_MAX_FAILS - $count) . '번 남음)', 401);
        }
        delete_setting(login_key());
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['csrf']  = bin2hex(random_bytes(32));
        $_SESSION['seen']  = time();
        json_response(['ok' => true, 'csrf' => $_SESSION['csrf']]);
}

// ---- 여기부터 로그인 필요 ----
require_admin();
$in = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? request_data() : [];

switch ($action) {
    case 'logout':
        require_method('POST');
        $_SESSION = [];
        session_destroy();
        json_response(['ok' => true]);

    case 'summary':
        require_method('GET');
        purge_old_personal_data();
        $pdo = db();
        $one = fn(string $sql) => (int) $pdo->query($sql)->fetchColumn();
        $upcoming = $pdo->query(
            "SELECT id, reservation_code, check_in, check_out, guests, guest_name
               FROM reservations
              WHERE status = 'confirmed' AND check_out >= current_date
              ORDER BY check_in LIMIT 5"
        )->fetchAll();
        json_response([
            'ok'                  => true,
            'today'               => date('Y-m-d'),
            'checkins_today'      => $one("SELECT count(*) FROM reservations WHERE status = 'confirmed' AND check_in = current_date"),
            'new_reservations'    => $one("SELECT count(*) FROM reservations WHERE created_at >= current_date"),
            'new_guestbook'       => $one("SELECT count(*) FROM guestbook WHERE created_at >= current_date"),
            'failed_replies'      => $one("SELECT count(*) FROM guestbook WHERE reply_status <> 'done' AND NOT is_hidden"),
            'upcoming'            => $upcoming,
            'notify_email_set'    => setting('notify_email') !== '',
        ]);

    case 'reservations':
        require_method('GET');
        $where  = ['1=1'];
        $params = [];
        $status = (string) ($_GET['status'] ?? '');
        if (in_array($status, ['confirmed', 'cancelled'], true)) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        foreach (['from' => 'check_out > :from', 'to' => 'check_in <= :to'] as $key => $cond) {
            $v = (string) ($_GET[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $where[] = $cond;
                $params[$key] = $v;
            }
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q !== '' && mb_strlen($q) <= 30) {
            // 네이티브 prepare에서는 같은 이름의 자리표시자를 두 번 쓸 수 없어 나눠 둔다
            $like  = '%' . addcslashes($q, '%_\\') . '%';
            $digit = preg_replace('/\D/', '', $q);
            $cond  = '(reservation_code ILIKE :q1 OR guest_name ILIKE :q2';
            $params['q1'] = $like;
            $params['q2'] = $like;
            if ($digit !== '') {
                $cond .= ' OR phone LIKE :qd';
                $params['qd'] = '%' . $digit . '%';
            }
            $where[] = $cond . ')';
        }
        $stmt = db()->prepare(
            'SELECT id, reservation_code, check_in, check_out, guests, guest_name, phone, request,
                    total_price, status, cancelled_at, cancelled_by, created_at
               FROM reservations WHERE ' . implode(' AND ', $where) . '
              ORDER BY check_in DESC, id DESC LIMIT 200'
        );
        $stmt->execute($params);
        $rows = array_map(function (array $r) {
            $r['phone'] = phone_text($r['phone']);
            return $r;
        }, $stmt->fetchAll());
        json_response(['ok' => true, 'items' => $rows]);

    case 'cancel_reservation':
        require_method('POST');
        $stmt = db()->prepare(
            "UPDATE reservations
                SET status = 'cancelled', cancelled_at = now(), cancelled_by = 'admin', updated_at = now()
              WHERE id = :id AND status = 'confirmed'
          RETURNING reservation_code, check_in, check_out, guest_name"
        );
        $stmt->execute(['id' => id_param($in)]);
        $row = $stmt->fetch();
        if (!$row) {
            json_error('이미 취소됐거나 없는 예약입니다.', 409);
        }
        notify_admin(
            "[쓰담마을] 관리자 취소 {$row['reservation_code']}",
            "관리자가 예약을 취소했습니다.\n\n예약번호: {$row['reservation_code']}\n날짜: {$row['check_in']} ~ {$row['check_out']}\n이름: {$row['guest_name']}"
        );
        json_response(['ok' => true]);

    case 'guestbook':
        require_method('GET');
        $page  = max(1, int_param($_GET['page'] ?? 1, 1));
        $size  = 20;
        $total = (int) db()->query('SELECT count(*) FROM guestbook')->fetchColumn();
        $stmt  = db()->prepare(
            'SELECT id, name, content, ai_reply, ai_model, reply_status, is_hidden, created_at
               FROM guestbook ORDER BY created_at DESC, id DESC LIMIT :l OFFSET :o'
        );
        $stmt->bindValue('l', $size, PDO::PARAM_INT);
        $stmt->bindValue('o', ($page - 1) * $size, PDO::PARAM_INT);
        $stmt->execute();
        json_response(['ok' => true, 'items' => $stmt->fetchAll(), 'page' => $page, 'pages' => max(1, (int) ceil($total / $size))]);

    case 'gb_hide':
        require_method('POST');
        db()->prepare('UPDATE guestbook SET is_hidden = :h WHERE id = :id')
            ->execute(['h' => !empty($in['hidden']) ? 'true' : 'false', 'id' => id_param($in)]);
        json_response(['ok' => true]);

    case 'gb_delete':
        require_method('POST');
        db()->prepare('DELETE FROM guestbook WHERE id = :id')->execute(['id' => id_param($in)]);
        json_response(['ok' => true]);

    case 'gb_regenerate':
        require_method('POST');
        $stmt = db()->prepare('SELECT id, name, content FROM guestbook WHERE id = :id');
        $stmt->execute(['id' => id_param($in)]);
        $row = $stmt->fetch();
        if (!$row) {
            json_error('글을 찾을 수 없습니다.', 404);
        }
        $result = generate_reply_for((int) $row['id'], $row['name'], $row['content']);
        if ($result['reply_status'] !== 'done') {
            json_error('AI 답글을 만들지 못했어요. 잠시 후 다시 시도하거나 직접 적어 주세요.', 502);
        }
        json_response(['ok' => true] + $result);

    case 'gb_edit_reply':
        require_method('POST');
        $reply = clean_text($in['reply'] ?? null, 1000);
        if ($reply === null) {
            json_error('답글을 1~1000자로 적어 주세요.', 422);
        }
        db()->prepare("UPDATE guestbook SET ai_reply = :r, ai_model = 'admin', reply_status = 'done' WHERE id = :id")
            ->execute(['r' => $reply, 'id' => id_param($in)]);
        json_response(['ok' => true]);

    case 'settings':
        require_method('GET');
        json_response([
            'ok'             => true,
            'ai_enabled'     => setting('ai_enabled', 'true') === 'true',
            'ai_model'       => setting('ai_model', ALLOWED_MODELS[0]),
            'models'         => ALLOWED_MODELS,
            'ai_prompt'      => setting('ai_prompt'),
            'payment_notice' => setting('payment_notice'),
            'notify_email'   => setting('notify_email'),
        ]);

    case 'settings_save':
        require_method('POST');
        $model = (string) ($in['ai_model'] ?? '');
        if (!in_array($model, ALLOWED_MODELS, true)) {
            json_error('AI 모델을 목록에서 골라 주세요.', 422);
        }
        $prompt = clean_text($in['ai_prompt'] ?? null, 4000);
        $notice = clean_text($in['payment_notice'] ?? null, 1000);
        if ($prompt === null || $notice === null) {
            json_error('쓰담이 프롬프트와 결제 안내 문구를 비워 둘 수 없어요.', 422);
        }
        $email = trim((string) ($in['notify_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('알림 이메일 주소가 올바르지 않아요.', 422);
        }
        // 기본 모델을 바꾸면 나머지 두 개가 대체 모델이 된다
        $fallback = array_values(array_diff(ALLOWED_MODELS, [$model]));
        set_setting('ai_enabled', !empty($in['ai_enabled']) ? 'true' : 'false');
        set_setting('ai_model', $model);
        set_setting('ai_fallback_models', implode(',', $fallback));
        set_setting('ai_prompt', $prompt);
        set_setting('payment_notice', $notice);
        set_setting('notify_email', $email);
        json_response(['ok' => true]);

    case 'room':
        require_method('GET');
        json_response(['ok' => true, 'room' => room()]);

    case 'room_save':
        require_method('POST');
        $desc = clean_text($in['description'] ?? null, 1000);
        $nums = [];
        foreach (['base_guests', 'max_guests', 'price_weekday', 'price_weekend', 'price_extra'] as $k) {
            $nums[$k] = int_param($in[$k] ?? null, -1);
        }
        if ($desc === null) {
            json_error('설명을 적어 주세요.', 422);
        }
        if ($nums['base_guests'] < 1 || $nums['max_guests'] < $nums['base_guests'] || $nums['max_guests'] > 20) {
            json_error('인원은 기준 1명 이상, 최대 인원은 기준 이상 20명 이하로 적어 주세요.', 422);
        }
        foreach (['price_weekday', 'price_weekend', 'price_extra'] as $k) {
            if ($nums[$k] < 0 || $nums[$k] > 10000000) {
                json_error('요금은 0원 이상으로 적어 주세요.', 422);
            }
        }
        db()->prepare(
            'UPDATE rooms SET description = :d, base_guests = :b, max_guests = :m,
                    price_weekday = :pw, price_weekend = :pe, price_extra = :px, updated_at = now()
              WHERE code = :code'
        )->execute([
            'd' => $desc, 'b' => $nums['base_guests'], 'm' => $nums['max_guests'],
            'pw' => $nums['price_weekday'], 'pe' => $nums['price_weekend'], 'px' => $nums['price_extra'],
            'code' => ROOM_CODE,
        ]);
        json_response(['ok' => true, 'room' => room()]);

    default:
        json_error('알 수 없는 요청입니다.', 404);
}
