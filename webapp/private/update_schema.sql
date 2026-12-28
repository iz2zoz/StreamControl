CREATE TABLE IF NOT EXISTS sc_update_catalog (
 id TINYINT PRIMARY KEY,
 public_key TEXT NULL,
 fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 envelope TEXT NULL,
 version VARCHAR(20) CHARACTER SET ascii NULL,
 manifest_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 auto_refresh TINYINT NOT NULL DEFAULT 0,
 checked_at BIGINT NULL,
 check_code VARCHAR(24) CHARACTER SET ascii NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_update_agents (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 version VARCHAR(20) CHARACTER SET ascii NOT NULL,
 mode VARCHAR(12) CHARACTER SET ascii NOT NULL,
 fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 ready TINYINT NOT NULL,
 reason VARCHAR(24) CHARACTER SET ascii NOT NULL,
 seen_at BIGINT NOT NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_update_jobs (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 version VARCHAR(20) CHARACTER SET ascii NOT NULL,
 manifest_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_id BIGINT UNSIGNED NULL,
 actor_version BIGINT UNSIGNED NULL,
 state VARCHAR(16) CHARACTER SET ascii NOT NULL,
 result_code VARCHAR(24) CHARACTER SET ascii NULL,
 requested_at BIGINT NOT NULL,
 expires_at BIGINT NOT NULL,
 claimed_at BIGINT NULL,
 finished_at BIGINT NULL,
 INDEX(agent_id,requested_at),
 INDEX(state,expires_at),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id),
 FOREIGN KEY(actor_id) REFERENCES sc_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
