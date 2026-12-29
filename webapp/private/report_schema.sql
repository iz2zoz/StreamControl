CREATE TABLE IF NOT EXISTS sc_report_settings (
 id TINYINT PRIMARY KEY,
 retention_days SMALLINT UNSIGNED NOT NULL DEFAULT 180,
 last_cleanup BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_report_sessions (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 origin_at BIGINT NULL,
 first_seen BIGINT NOT NULL,
 last_seen BIGINT NOT NULL,
 ended_at BIGINT NULL,
 end_reason VARCHAR(16) CHARACTER SET ascii NULL,
 last_state VARCHAR(16) CHARACTER SET ascii NOT NULL,
 reconnects INT UNSIGNED NOT NULL DEFAULT 0,
 last_sample BIGINT NULL,
 samples INT UNSIGNED NOT NULL DEFAULT 0,
 bitrate_n INT UNSIGNED NOT NULL DEFAULT 0,
 bitrate_sum DOUBLE NOT NULL DEFAULT 0,
 bitrate_min DOUBLE NULL,
 bitrate_max DOUBLE NULL,
 congestion_n INT UNSIGNED NOT NULL DEFAULT 0,
 congestion_sum DOUBLE NOT NULL DEFAULT 0,
 congestion_max DOUBLE NULL,
 last_skipped BIGINT NULL,
 last_frames BIGINT NULL,
 skipped_delta BIGINT NOT NULL DEFAULT 0,
 frames_delta BIGINT NOT NULL DEFAULT 0,
 counter_n INT UNSIGNED NOT NULL DEFAULT 0,
 INDEX(agent_id,first_seen),
 INDEX(first_seen),
 INDEX(ended_at,last_seen),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_report_track (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 last_at BIGINT NOT NULL DEFAULT 0,
 session_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
