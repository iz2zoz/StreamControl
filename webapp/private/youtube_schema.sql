CREATE TABLE IF NOT EXISTS sc_yt_settings (
 id TINYINT PRIMARY KEY,
 client_id VARCHAR(255) NOT NULL,
 client_secret TEXT NOT NULL,
 cron_hash CHAR(64) CHARACTER SET ascii NULL,
 last_run DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_yt_channels (
 id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 title VARCHAR(255) NOT NULL,
 refresh_secret TEXT NOT NULL,
 inventory MEDIUMTEXT NULL,
 synced_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_yt_templates (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 label VARCHAR(100) NOT NULL,
 channel_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 profile_name VARCHAR(128) NOT NULL,
 stream_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 default_title VARCHAR(100) NOT NULL,
 description TEXT NOT NULL,
 privacy VARCHAR(12) CHARACTER SET ascii NOT NULL,
 made_for_kids TINYINT NOT NULL,
 chat_enabled TINYINT NULL DEFAULT NULL,
 dvr TINYINT NOT NULL,
 replay_unlisted TINYINT NOT NULL DEFAULT 0,
 playlist_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 thumb_mime VARCHAR(32) CHARACTER SET ascii NULL,
 thumbnail MEDIUMBLOB NULL,
 archived TINYINT NOT NULL DEFAULT 0,
 FOREIGN KEY(channel_id) REFERENCES sc_yt_channels(id),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_yt_jobs (
 event_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 template_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 broadcast_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
 operation VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'create',
 status VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'queued',
 remote_status VARCHAR(24) CHARACTER SET ascii NULL,
 remote_checked_at DATETIME NULL,
 message VARCHAR(250) NOT NULL DEFAULT '',
 updated_at DATETIME NOT NULL,
 replay_done TINYINT NOT NULL DEFAULT 0,
 chat_enabled TINYINT NULL DEFAULT NULL,
 chat_confirmed_at DATETIME NULL,
 INDEX(status,updated_at),
 FOREIGN KEY(event_id) REFERENCES sc_schedule_events(id),
 FOREIGN KEY(template_id) REFERENCES sc_yt_templates(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
