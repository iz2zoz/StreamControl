CREATE TABLE IF NOT EXISTS sc_backup_recovery (
 old_agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 new_agent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
 restored_at BIGINT NOT NULL,
 FOREIGN KEY(old_agent_id) REFERENCES sc_agents(id),
 FOREIGN KEY(new_agent_id) REFERENCES sc_agents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
