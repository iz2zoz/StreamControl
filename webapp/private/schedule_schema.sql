CREATE TABLE IF NOT EXISTS sc_schedule_state (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
 ack_revision BIGINT UNSIGNED NULL,
 synced_at DATETIME NULL,
 enabled TINYINT NOT NULL DEFAULT 0,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_schedule_events (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 series_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 title VARCHAR(200) NOT NULL,
 profile_name VARCHAR(128) NOT NULL,
 collection_name VARCHAR(128) NOT NULL,
 start_at BIGINT NOT NULL,
 end_at BIGINT NOT NULL,
 prepare_at BIGINT NOT NULL,
 stream_at BIGINT NOT NULL,
 stop_at BIGINT NOT NULL,
 close_at BIGINT NOT NULL,
 close_obs TINYINT NOT NULL DEFAULT 1,
 canceled TINYINT NOT NULL DEFAULT 0,
 modified_at DATETIME NOT NULL,
 INDEX(agent_id,prepare_at,close_at),
 INDEX(series_id),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_schedule_results (
 event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 phase VARCHAR(12) CHARACTER SET ascii NOT NULL,
 outcome VARCHAR(12) CHARACTER SET ascii NOT NULL,
 code VARCHAR(32) CHARACTER SET ascii NOT NULL,
 observed_at BIGINT NOT NULL,
 received_at DATETIME NOT NULL,
 PRIMARY KEY(event_id,revision,phase),
 FOREIGN KEY(event_id) REFERENCES sc_schedule_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_override_state (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 remote_enabled TINYINT NOT NULL DEFAULT 0,
 current_json TEXT NULL,
 synced_at DATETIME NOT NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_override_commands (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 expected_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 action VARCHAR(16) CHARACTER SET ascii NOT NULL,
 minutes INT UNSIGNED NOT NULL,
 expires_at BIGINT NOT NULL,
 status VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'queued',
 code VARCHAR(32) CHARACTER SET ascii NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 INDEX(agent_id,status,expires_at),
 INDEX(event_id,created_at),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id),
 FOREIGN KEY(event_id) REFERENCES sc_schedule_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_schedule_archive (
 event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 archived_at BIGINT NOT NULL,
 FOREIGN KEY(event_id) REFERENCES sc_schedule_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_schedule_retries (
 event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 authorized_at BIGINT NOT NULL,
 PRIMARY KEY(event_id,revision),
 UNIQUE KEY(request_id),
 FOREIGN KEY(event_id) REFERENCES sc_schedule_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
