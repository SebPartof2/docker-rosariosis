/**
 * Install PostgreSQL
 * Claude connectors and their OAuth tokens.
 * Also run by the plugin itself when the tables are missing (TeacherMcpInstall()).
 *
 * @package Teacher MCP plugin
 */

/**
 * Connectors: one per Claude connection, made in Next (Claude connectors page).
 * TEACHER_IDS: ',2,5,' the teachers Claude acts for.
 * Only the hash of the client secret is stored.
 */
CREATE TABLE IF NOT EXISTS teacher_mcp_connectors (
    id serial PRIMARY KEY,
    syear numeric(4,0) NOT NULL,
    owner_staff_id integer NOT NULL,
    title varchar(100) NOT NULL,
    client_id varchar(64) NOT NULL UNIQUE,
    client_secret_hash varchar(64) NOT NULL,
    teacher_ids text NOT NULL,
    can_grades varchar(1),
    can_attendance varchar(1),
    can_requests varchar(1),
    can_students varchar(1),
    can_office_attendance varchar(1),
    can_messages varchar(1),
    last_used_at timestamp,
    created_at timestamp DEFAULT current_timestamp
);

/**
 * Authorization codes, access and refresh tokens (KIND: code, access, refresh).
 * Only hashes are stored.
 */
CREATE TABLE IF NOT EXISTS teacher_mcp_tokens (
    token_hash varchar(64) PRIMARY KEY,
    kind varchar(10) NOT NULL,
    connector_id integer NOT NULL REFERENCES teacher_mcp_connectors(id) ON DELETE CASCADE,
    redirect_uri text,
    code_challenge varchar(128),
    expires_at timestamp NOT NULL,
    created_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS teacher_mcp_tokens_connector ON teacher_mcp_tokens (connector_id);

/**
 * Write calls with Claude's request_id (safe retries): the first call's result.
 * STATUS: running, done. Kept 7 days.
 */
CREATE TABLE IF NOT EXISTS teacher_mcp_requests (
    connector_id integer NOT NULL REFERENCES teacher_mcp_connectors(id) ON DELETE CASCADE,
    request_id varchar(100) NOT NULL,
    tool varchar(64) NOT NULL,
    status varchar(10) NOT NULL,
    result text,
    created_at timestamp DEFAULT current_timestamp,
    PRIMARY KEY (connector_id, request_id)
);
