-- 쓰담마을 DB 준비 (PostgreSQL)
-- 여러 번 실행해도 안전하다 (IF NOT EXISTS, ON CONFLICT DO NOTHING).
-- 실행 예: psql "host=... dbname=... user=..." -f schema.sql

SET TIME ZONE 'Asia/Seoul';

-- ---------------------------------------------------------------
-- 0. btree_gist 확인 (PRD 6.5)
--    아래 결과가 비어 있으면 서버에 확장이 없다 → 2안(PHP 잠금)을 쓴다.
-- ---------------------------------------------------------------
SELECT name, default_version, installed_version
  FROM pg_available_extensions
 WHERE name = 'btree_gist';

-- 확장을 켜 본다. 실패해도 스크립트는 멈추지 않고 안내만 남긴다.
DO $$
BEGIN
    CREATE EXTENSION IF NOT EXISTS btree_gist;
    RAISE NOTICE 'btree_gist 사용 가능 → 1안(EXCLUDE 제약)';
EXCEPTION WHEN OTHERS THEN
    RAISE NOTICE 'btree_gist 사용 불가 (%) → 2안(PHP advisory lock)', SQLERRM;
END $$;

-- ---------------------------------------------------------------
-- 1. rooms (숙소)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rooms (
    code           VARCHAR(30) PRIMARY KEY,
    name           VARCHAR(30)  NOT NULL,
    description    TEXT         NOT NULL DEFAULT '',
    base_guests    SMALLINT     NOT NULL CHECK (base_guests > 0),
    max_guests     SMALLINT     NOT NULL CHECK (max_guests >= base_guests),
    price_weekday  INTEGER      NOT NULL CHECK (price_weekday >= 0),
    price_weekend  INTEGER      NOT NULL CHECK (price_weekend >= 0),
    price_extra    INTEGER      NOT NULL CHECK (price_extra >= 0),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------
-- 2. guestbook (방명록)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS guestbook (
    id            SERIAL PRIMARY KEY,
    name          VARCHAR(20)  NOT NULL,
    content       TEXT         NOT NULL CHECK (char_length(content) BETWEEN 1 AND 500),
    ai_reply      TEXT,
    ai_model      VARCHAR(100),
    reply_status  VARCHAR(10)  NOT NULL DEFAULT 'pending'
                  CHECK (reply_status IN ('pending', 'done', 'failed')),
    is_hidden     BOOLEAN      NOT NULL DEFAULT FALSE,
    ip_hash       VARCHAR(64),                       -- 1년 뒤 삭제
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS guestbook_list_idx ON guestbook (is_hidden, created_at DESC);
CREATE INDEX IF NOT EXISTS guestbook_ip_idx   ON guestbook (ip_hash, created_at DESC);

-- ---------------------------------------------------------------
-- 3. reservations (예약) — 즉시 확정이라 confirmed / cancelled 만 쓴다
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS reservations (
    id                SERIAL PRIMARY KEY,
    reservation_code  VARCHAR(20)  NOT NULL UNIQUE,
    room              VARCHAR(30)  NOT NULL REFERENCES rooms (code),
    check_in          DATE         NOT NULL,
    check_out         DATE         NOT NULL,
    guests            SMALLINT     NOT NULL CHECK (guests > 0),
    guest_name        VARCHAR(30),                   -- 1년 뒤 삭제
    phone             VARCHAR(20),                   -- 1년 뒤 삭제
    request           TEXT,                          -- 1년 뒤 삭제
    total_price       INTEGER      NOT NULL CHECK (total_price >= 0),
    status            VARCHAR(10)  NOT NULL DEFAULT 'confirmed'
                      CHECK (status IN ('confirmed', 'cancelled')),
    cancelled_at      TIMESTAMPTZ,
    cancelled_by      VARCHAR(10)  CHECK (cancelled_by IN ('guest', 'admin')),
    created_at        TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at        TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CHECK (check_out > check_in)
);
CREATE INDEX IF NOT EXISTS reservations_room_date_idx ON reservations (room, check_in, check_out);
CREATE INDEX IF NOT EXISTS reservations_status_idx    ON reservations (status, check_in);

-- 1안: btree_gist가 있으면 겹치는 예약을 DB가 막는다.
-- 없으면 건너뛰고, 2단계 PHP에서 pg_advisory_xact_lock으로 막는다 (2안).
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'btree_gist')
       AND NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'reservations_no_overlap') THEN
        ALTER TABLE reservations
            ADD CONSTRAINT reservations_no_overlap
            EXCLUDE USING gist (
                room WITH =,
                daterange(check_in, check_out, '[)') WITH &&
            ) WHERE (status = 'confirmed');
        RAISE NOTICE '겹침 방지 제약을 만들었습니다 (1안).';
    END IF;
END $$;

-- ---------------------------------------------------------------
-- 4. settings (설정)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
    key         VARCHAR(50) PRIMARY KEY,
    value       TEXT        NOT NULL DEFAULT '',
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------
-- 5. 초기값
-- ---------------------------------------------------------------
INSERT INTO rooms (code, name, description, base_guests, max_guests,
                   price_weekday, price_weekend, price_extra)
VALUES ('solsup_glamping', '솔숲 글램핑',
        '소나무 숲속의 글램핑 텐트. 개별 화로와 별 보기 좋은 데크가 있습니다. 체크인 15:00, 체크아웃 11:00.',
        2, 4, 130000, 170000, 20000)
ON CONFLICT (code) DO NOTHING;

INSERT INTO settings (key, value) VALUES
    ('ai_enabled', 'true'),
    ('ai_model',   'nvidia/nemotron-3-ultra-550b-a55b:free'),
    ('ai_fallback_models', 'google/gemma-4-31b-it:free,google/gemma-4-26b-a4b-it:free'),
    ('ai_prompt',
     '너는 쓰담마을의 친절한 AI 안내원 "쓰담이"야. 방명록 글에 짧고 따뜻하게 한국어로 답해. '
     || '쓰담마을과 솔숲 글램핑(체크인 15:00, 체크아웃 11:00, 기준 2명/최대 4명) 정보 안에서만 답하고, '
     || '모르는 내용은 지어내지 말고 관리자에게 문의하라고 안내해. '
     || '빈방 여부는 확정해서 말하지 말고 숙소 예약 화면에서 확인하라고 안내해.'),
    ('payment_notice',
     '요금은 체크인할 때 현장에서 결제해 주세요. 카드와 현금 모두 가능합니다. '
     || '취소는 체크인 7일 전까지 이 화면에서 직접 하실 수 있습니다.'),
    ('cancel_days_before', '7'),
    ('privacy_retention_days', '365'),
    ('notify_email', '')          -- 알림 받을 주소: 관리자 화면에서 설정 (아직 미정)
ON CONFLICT (key) DO NOTHING;
