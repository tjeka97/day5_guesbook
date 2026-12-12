<?php
/**
 * 쓰담마을 공통 설정과 도우미 (PHP 8.2)
 * - 비밀 값은 환경변수에서만 읽는다. 이 파일에 값을 적지 않는다.
 * - api/*.php 에서 require 해서 쓴다. 직접 열어도 아무것도 출력하지 않는다.
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Seoul');
ini_set('display_errors', '0');

const REQUIRED_ENV = [
    'OPENROUTER_API_KEY',
    'ADMIN_PASSWORD',
    'DB_HOST',
    'DB_PORT',
    'DB_NAME',
    'DB_USER',
    'DB_PASSWORD',
];

/** 쓸 수 있는 AI 모델 (이 밖의 값은 설정에 저장돼도 쓰지 않는다) */
const ALLOWED_MODELS = [
    'nvidia/nemotron-3-ultra-550b-a55b:free',
    'google/gemma-4-31b-it:free',
    'google/gemma-4-26b-a4b-it:free',
];

const AI_TOTAL_TIMEOUT = 15;   // 초. 모델 여러 개를 시도해도 합쳐서 이 시간을 넘지 않는다.
const ROOM_CODE = 'solsup_glamping';

// ---------------------------------------------------------------
// 환경변수
// ---------------------------------------------------------------

function env(string $name): ?string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? null;
    }
    return ($value === null || $value === '') ? null : (string) $value;
}

/** 빠진 환경변수의 "이름"만 돌려준다. 값은 절대 돌려주지 않는다. */
function missing_env(): array
{
    return array_values(array_filter(REQUIRED_ENV, fn(string $n) => env($n) === null));
}

// ---------------------------------------------------------------
// 응답과 요청
// ---------------------------------------------------------------

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_error(string $message, int $status = 400, array $extra = []): never
{
    json_response(['ok' => false, 'error' => $message] + $extra, $status);
}

function request_data(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($type, 'application/json')) {
        $data = json_decode((string) file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function request_action(): string
{
    $action = (string) ($_GET['action'] ?? '');
    return preg_match('/^[a-z_]{1,30}$/', $action) ? $action : '';
}

function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        json_error('허용되지 않은 요청 방식입니다.', 405);
    }
}

/** 앞뒤 공백을 지우고 글자 수를 검사한 문자열. 비었거나 길면 null. */
function clean_text(mixed $value, int $maxLength): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim(str_replace("\r\n", "\n", $value));
    if ($value === '' || mb_strlen($value) > $maxLength) {
        return null;
    }
    return $value;
}

function int_param(mixed $value, int $default = 0): int
{
    return filter_var($value, FILTER_VALIDATE_INT) !== false ? (int) $value : $default;
}

// ---------------------------------------------------------------
// DB
// ---------------------------------------------------------------

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $missing = array_values(array_filter(
        ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'],
        fn(string $n) => env($n) === null
    ));
    if ($missing) {
        json_error('DB 환경변수가 설정되지 않았습니다.', 500, ['missing_env' => $missing]);
    }

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', env('DB_HOST'), env('DB_PORT'), env('DB_NAME'));
    try {
        $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET TIME ZONE 'Asia/Seoul'");
        ensure_schema($pdo);
    } catch (PDOException $e) {
        error_log('[sseudam] DB 연결 실패: ' . $e->getCode());
        json_error('DB에 연결할 수 없습니다.', 500);
    }
    return $pdo;
}

/**
 * 표가 아직 없으면 schema.sql 을 한 번 실행한다.
 * 호스팅에 SQL 콘솔이 없어서 첫 요청이 표를 만든다. schema.sql 은 여러 번 돌려도 안전하다.
 */
function ensure_schema(PDO $pdo): void
{
    if ($pdo->query("SELECT to_regclass('public.settings') IS NOT NULL")->fetchColumn()) {
        return;
    }
    $pdo->exec('SELECT pg_advisory_lock(842001)');
    try {
        if (!$pdo->query("SELECT to_regclass('public.settings') IS NOT NULL")->fetchColumn()) {
            $sql = file_get_contents(dirname(__DIR__) . '/schema.sql');
            if ($sql === false) {
                throw new RuntimeException('schema.sql 을 읽을 수 없습니다.');
            }
            $pdo->exec($sql);
        }
    } finally {
        $pdo->exec('SELECT pg_advisory_unlock(842001)');
    }
}

/** 처리하지 못한 DB 오류는 자세한 내용을 로그에만 남기고 일반 메시지로 답한다. */
set_exception_handler(function (Throwable $e): void {
    error_log('[sseudam] ' . get_class($e) . ': ' . $e->getMessage());
    json_error('잠시 문제가 생겼어요. 잠시 후 다시 시도해 주세요.', 500);
});

function setting(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE key = :k');
    $stmt->execute(['k' => $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string) $value;
}

function set_setting(string $key, string $value): void
{
    db()->prepare(
        'INSERT INTO settings (key, value, updated_at) VALUES (:k, :v, now())
         ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
    )->execute(['k' => $key, 'v' => $value]);
}

function delete_setting(string $key): void
{
    db()->prepare('DELETE FROM settings WHERE key = :k')->execute(['k' => $key]);
}

function room(): array
{
    $stmt = db()->prepare(
        'SELECT code, name, description, base_guests, max_guests,
                price_weekday, price_weekend, price_extra
           FROM rooms WHERE code = :code'
    );
    $stmt->execute(['code' => ROOM_CODE]);
    $room = $stmt->fetch();
    if (!$room) {
        json_error('숙소 정보가 없습니다. schema.sql을 실행했는지 확인하세요.', 500);
    }
    foreach (['base_guests', 'max_guests', 'price_weekday', 'price_weekend', 'price_extra'] as $k) {
        $room[$k] = (int) $room[$k];
    }
    return $room;
}

// ---------------------------------------------------------------
// 손님 식별 (IP 원문은 저장하지 않는다)
// ---------------------------------------------------------------

/**
 * IP를 그대로 저장하지 않고 HMAC으로 바꾼 값.
 * 주의: 서버가 프록시 뒤에 있으면 REMOTE_ADDR가 모두 같을 수 있다 (배포 후 확인).
 */
function client_ip_hash(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return hash_hmac('sha256', $ip, 'sseudam-ip|' . (string) env('ADMIN_PASSWORD'));
}

// ---------------------------------------------------------------
// 관리자 세션
// ---------------------------------------------------------------

function start_admin_session(): void
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('SDADMIN');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();

    // 2시간 동안 아무것도 하지 않으면 로그아웃
    if (!empty($_SESSION['admin']) && time() - (int) ($_SESSION['seen'] ?? 0) > 7200) {
        $_SESSION = [];
    }
    $_SESSION['seen'] = time();
}

function is_admin(): bool
{
    return !empty($_SESSION['admin']);
}

/** 관리자만. 상태를 바꾸는 POST는 CSRF 토큰도 확인한다. */
function require_admin(): void
{
    if (!is_admin()) {
        json_error('로그인이 필요합니다.', 401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), $token)) {
            json_error('보안 토큰이 맞지 않습니다. 새로고침 후 다시 시도하세요.', 403);
        }
    }
}

// ---------------------------------------------------------------
// AI 답글 (OpenRouter)
// ---------------------------------------------------------------

/** 설정한 기본 모델 → 대체 모델 순서. 허용 목록에 있는 것만. */
function ai_models(): array
{
    $list = array_merge(
        [setting('ai_model', ALLOWED_MODELS[0])],
        explode(',', setting('ai_fallback_models', implode(',', array_slice(ALLOWED_MODELS, 1))))
    );
    $list = array_map('trim', $list);
    return array_values(array_unique(array_filter($list, fn($m) => in_array($m, ALLOWED_MODELS, true))));
}

/**
 * 쓰담이 답글을 만든다. 실패하면 null.
 * @return array{reply:string, model:string}|null
 */
function ai_reply(string $name, string $content): ?array
{
    $key = env('OPENROUTER_API_KEY');
    if ($key === null || setting('ai_enabled', 'true') !== 'true') {
        return null;
    }

    $prompt   = setting('ai_prompt', '너는 쓰담마을의 친절한 AI 안내원 "쓰담이"야. 짧고 따뜻하게 한국어로 답해.');
    $deadline = microtime(true) + AI_TOTAL_TIMEOUT;

    foreach (ai_models() as $model) {
        $left = (int) floor($deadline - microtime(true));
        if ($left < 2) {
            break;
        }

        $payload = json_encode([
            'model'       => $model,
            'max_tokens'  => 500,
            'temperature' => 0.6,
            'messages'    => [
                ['role' => 'system', 'content' => $prompt],
                ['role' => 'user', 'content' => "방명록 작성자: {$name}\n글 내용:\n{$content}"],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $left),
            CURLOPT_TIMEOUT        => $left,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $key,
                'Content-Type: application/json',
                'X-Title: Sseudam Village',
            ],
            CURLOPT_POSTFIELDS     => $payload,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code !== 200) {
            error_log("[sseudam] AI 실패: model={$model} http={$code}");
            continue;
        }
        $data = json_decode((string) $body, true);
        $text = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
        if ($text === '') {
            error_log("[sseudam] AI 빈 응답: model={$model}");
            continue;
        }
        return ['reply' => mb_substr($text, 0, 1000), 'model' => $model];
    }
    return null;
}

/** 방명록 글 하나에 답글을 만들어 저장한다. 결과 상태를 돌려준다. */
function generate_reply_for(int $id, string $name, string $content): array
{
    $result = ai_reply($name, $content);
    if ($result) {
        db()->prepare("UPDATE guestbook SET ai_reply = :r, ai_model = :m, reply_status = 'done' WHERE id = :id")
            ->execute(['r' => $result['reply'], 'm' => $result['model'], 'id' => $id]);
        return ['reply_status' => 'done', 'ai_reply' => $result['reply']];
    }
    db()->prepare("UPDATE guestbook SET reply_status = 'failed' WHERE id = :id AND reply_status <> 'done'")
        ->execute(['id' => $id]);
    return ['reply_status' => 'failed', 'ai_reply' => null];
}

// ---------------------------------------------------------------
// 관리자 알림 메일
// ---------------------------------------------------------------

/**
 * 관리자에게 메일을 보낸다. 받는 주소가 없거나 실패해도 예약은 계속된다.
 * TODO: Cafe24에서 mail()이 막혀 있으면 SMTP 방식으로 바꾼다 (PRD 11장).
 */
function notify_admin(string $subject, string $body): bool
{
    $to = setting('notify_email');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log('[sseudam] 알림 메일 건너뜀: 받는 주소 없음');
        return false;
    }
    $host = preg_replace('/[^a-z0-9.\-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    $headers = implode("\r\n", [
        'From: =?UTF-8?B?' . base64_encode('쓰담마을') . "?= <no-reply@{$host}>",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ]);
    $ok = @mail(
        $to,
        '=?UTF-8?B?' . base64_encode($subject) . '?=',
        chunk_split(base64_encode($body)),
        $headers
    );
    if (!$ok) {
        error_log('[sseudam] 알림 메일 실패: ' . $subject);
    }
    return $ok;
}

// ---------------------------------------------------------------
// 개인정보 1년 보관 (하루 한 번)
// ---------------------------------------------------------------

function purge_old_personal_data(bool $force = false): void
{
    $today = date('Y-m-d');
    if (!$force && setting('last_purge') === $today) {
        return;
    }
    $days = max(1, int_param(setting('privacy_retention_days', '365'), 365));
    $pdo = db();
    $pdo->prepare(
        "UPDATE reservations
            SET guest_name = NULL, phone = NULL, request = NULL, updated_at = now()
          WHERE (guest_name IS NOT NULL OR phone IS NOT NULL OR request IS NOT NULL)
            AND (  (status = 'confirmed' AND check_out   < current_date - make_interval(days => :d1))
                OR (status = 'cancelled' AND cancelled_at < now()        - make_interval(days => :d2)))"
    )->execute(['d1' => $days, 'd2' => $days]);
    $pdo->prepare(
        'UPDATE guestbook SET ip_hash = NULL
          WHERE ip_hash IS NOT NULL AND created_at < now() - make_interval(days => :d)'
    )->execute(['d' => $days]);
    set_setting('last_purge', $today);
}

// ---------------------------------------------------------------
// 상태 점검
// ---------------------------------------------------------------

function ping(string $api): never
{
    $missing = missing_env();
    $dbOk = false;
    if (!array_intersect($missing, ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'])) {
        $dbOk = (int) db()->query('SELECT 1')->fetchColumn() === 1;
    }
    json_response([
        'ok'          => $dbOk && !$missing,
        'api'         => $api,
        'db'          => $dbOk,
        'missing_env' => $missing,
        'time'        => date('c'),
    ]);
}
