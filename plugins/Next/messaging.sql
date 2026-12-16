/**
 * Next: internal staff messages (PostgreSQL)
 *
 * Created on first use by NextMsgInstall(): no activation step needed.
 *
 * - next_msg_threads: conversations (subject, school, last message time).
 * - next_msg_participants: who is in a conversation; LAST_READ_ID is the last
 *   message they have read, ARCHIVED hides it from their inbox until a new message,
 *   STARRED keeps it in their Starred folder.
 * - next_msg_messages: the messages.
 * - next_msg_student_accounts: students with messages (used through the Teacher
 *   MCP); in conversations a student is STAFF_ID -STUDENT_ID.
 *
 * Staff IDs change at Rollover: a user's earlier IDs (staff.ROLLOVER_ID chain)
 * count as theirs, so conversations carry over to the next school year.
 */

CREATE TABLE IF NOT EXISTS next_msg_threads (
	id serial PRIMARY KEY,
	school_id integer NOT NULL,
	subject varchar(200) NOT NULL,
	created_by integer NOT NULL,
	created_at timestamp DEFAULT current_timestamp,
	last_message_at timestamp DEFAULT current_timestamp
);

CREATE TABLE IF NOT EXISTS next_msg_participants (
	thread_id integer NOT NULL REFERENCES next_msg_threads(id) ON DELETE CASCADE,
	staff_id integer NOT NULL,
	last_read_id integer NOT NULL DEFAULT 0,
	archived boolean NOT NULL DEFAULT false,
	starred boolean NOT NULL DEFAULT false,
	PRIMARY KEY (thread_id, staff_id)
);

CREATE INDEX IF NOT EXISTS next_msg_participants_staff ON next_msg_participants (staff_id);

CREATE TABLE IF NOT EXISTS next_msg_messages (
	id serial PRIMARY KEY,
	thread_id integer NOT NULL REFERENCES next_msg_threads(id) ON DELETE CASCADE,
	staff_id integer NOT NULL,
	body text NOT NULL,
	created_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS next_msg_messages_thread ON next_msg_messages (thread_id, id);

CREATE TABLE IF NOT EXISTS next_msg_student_accounts (
	school_id integer NOT NULL,
	student_id integer NOT NULL,
	created_by integer NOT NULL,
	created_at timestamp DEFAULT current_timestamp,
	PRIMARY KEY (school_id, student_id)
);
