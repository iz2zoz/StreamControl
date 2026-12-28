CREATE TABLE IF NOT EXISTS sc_obs_status (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 state VARCHAR(20) CHARACTER SET ascii NOT NULL,
 recording TINYINT NOT NULL,
 safe_to_close TINYINT NOT NULL,
 remote_enabled TINYINT NOT NULL,
 updated_at DATETIME NOT NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_obs_commands (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 action VARCHAR(24) CHARACTER SET ascii NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 actor_version BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 dispatched_at DATETIME NULL,
 finished_at DATETIME NULL,
 outcome VARCHAR(16) CHARACTER SET ascii NULL,
 result_code VARCHAR(24) CHARACTER SET ascii NULL,
 INDEX(agent_id,created_at),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id),
 FOREIGN KEY(actor_id) REFERENCES sc_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_obs_details (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 payload MEDIUMTEXT NOT NULL,
 updated_at DATETIME NOT NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_obs_command_targets (
 command_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 target_name VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 FOREIGN KEY(command_id) REFERENCES sc_obs_commands(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_obs_catalog (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 kind VARCHAR(12) CHARACTER SET ascii NOT NULL,
 payload MEDIUMTEXT NOT NULL,
 observed_at DATETIME NOT NULL,
 PRIMARY KEY(agent_id,kind),
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_multiview_watch (
 id TINYINT PRIMARY KEY,
 viewed_until DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_multiview_frames (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 enabled TINYINT NOT NULL,
 payload MEDIUMTEXT NULL,
 updated_at DATETIME NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_obs_switch_context (
 command_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 payload TEXT NOT NULL,
 FOREIGN KEY(command_id) REFERENCES sc_obs_commands(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sc_obs_switch_watch (
 agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 viewed_until DATETIME NOT NULL,
 FOREIGN KEY(agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
