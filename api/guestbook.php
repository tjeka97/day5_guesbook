<?php
/**
 * 방명록 API
 *   GET  ?action=ping            상태 점검
 *   GET  ?action=list&page=1     글 목록 (숨긴 글 제외, 10개씩)
 *   POST ?action=create          글쓰기 + 쓰담이 답글  {name, content}
 */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

const PAGE_SIZE = 10;

switch (request_action()) {
    case 'ping':
        ping('guestbook');

    case 'list':
        require_method('GET');
        $page  = max(1, int_param($_GET['page'] ?? 1, 1));
        $total = (int) db()->query('SELECT count(*) FROM guestbook WHERE NOT is_hidden')->fetchColumn();
        $stmt  = db()->prepare(
            "SELECT id, name, content,
                    CASE WHEN reply_status = 'done' THEN ai_reply END AS ai_reply,
                    reply_status, created_at
               FROM guestbook
              WHERE NOT is_hidden
              ORDER BY created_at DESC, id DESC
              LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue('limit', PAGE_SIZE, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * PAGE_SIZE, PDO::PARAM_INT);
        $stmt->execute();
        json_response([
            'ok'    => true,
            'items' => $stmt->fetchAll(),
            'page'  => $page,
            'pages' => max(1, (int) ceil($total / PAGE_SIZE)),
            'total' => $total,
        ]);

    case 'create':
        require_method('POST');
        purge_old_personal_data();
        $in      = request_data();
        $name    = clean_text($in['name'] ?? null, 20);
        $content = clean_text($in['content'] ?? null, 500);
        if ($name === null) {
            json_error('이름을 1~20자로 적어 주세요.', 422, ['field' => 'name']);
        }
        if ($content === null) {
            json_error('내용을 1~500자로 적어 주세요.', 422, ['field' => 'content']);
        }

        // 같은 IP는 1분에 한 번만
        $ipHash = client_ip_hash();
        $stmt = db()->prepare(
            "SELECT 1 FROM guestbook WHERE ip_hash = :h AND created_at > now() - interval '60 seconds' LIMIT 1"
        );
        $stmt->execute(['h' => $ipHash]);
        if ($stmt->fetchColumn()) {
            json_error('조금 전에 글을 남기셨어요. 1분 뒤에 다시 남겨 주세요.', 429);
        }

        $stmt = db()->prepare(
            "INSERT INTO guestbook (name, content, ip_hash, reply_status)
             VALUES (:n, :c, :h, 'pending') RETURNING id, created_at"
        );
        $stmt->execute(['n' => $name, 'c' => $content, 'h' => $ipHash]);
        $row = $stmt->fetch();

        // 글은 이미 저장됐다. AI가 실패해도 글은 남는다.
        $reply = generate_reply_for((int) $row['id'], $name, $content);

        json_response([
            'ok'   => true,
            'item' => [
                'id'           => (int) $row['id'],
                'name'         => $name,
                'content'      => $content,
                'ai_reply'     => $reply['ai_reply'],
                'reply_status' => $reply['reply_status'],
                'created_at'   => $row['created_at'],
            ],
        ], 201);

    default:
        json_error('알 수 없는 요청입니다.', 404);
}
