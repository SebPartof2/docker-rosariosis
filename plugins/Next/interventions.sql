/**
 * Next: student interventions (PostgreSQL)
 *
 * Created on first use by NextInterventionInstall(): no activation step needed.
 *
 * - next_interventions: one per student and start; status open or closed.
 *   case_manager_id: any staff member (staff IDs are per school year).
 * - next_intervention_staff: intervenists added by administrators. The student's
 *   teachers are on the team from the schedule, not stored here.
 * - next_intervention_notes: the team's log; notes are never edited.
 * - next_intervention_accommodations: free-text accommodations.
 * - next_intervention_reads: when each staff member last opened it (unread log notes).
 */

CREATE TABLE IF NOT EXISTS next_interventions (
	id serial PRIMARY KEY,
	syear numeric(4,0) NOT NULL,
	school_id integer NOT NULL,
	student_id integer NOT NULL,
	start_date date NOT NULL,
	case_manager_id integer NOT NULL,
	status varchar(10) NOT NULL DEFAULT 'open',
	created_by integer,
	created_at timestamp DEFAULT current_timestamp,
	closed_by integer,
	closed_at timestamp
);

CREATE INDEX IF NOT EXISTS next_interventions_school ON next_interventions (syear, school_id, status);
CREATE INDEX IF NOT EXISTS next_interventions_student ON next_interventions (student_id);

CREATE TABLE IF NOT EXISTS next_intervention_staff (
	intervention_id integer NOT NULL REFERENCES next_interventions(id) ON DELETE CASCADE,
	staff_id integer NOT NULL,
	added_by integer,
	added_at timestamp DEFAULT current_timestamp,
	PRIMARY KEY (intervention_id, staff_id)
);

CREATE INDEX IF NOT EXISTS next_intervention_staff_staff ON next_intervention_staff (staff_id);

CREATE TABLE IF NOT EXISTS next_intervention_notes (
	id serial PRIMARY KEY,
	intervention_id integer NOT NULL REFERENCES next_interventions(id) ON DELETE CASCADE,
	staff_id integer NOT NULL,
	body text NOT NULL,
	created_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS next_intervention_notes_intervention ON next_intervention_notes (intervention_id, created_at);

CREATE TABLE IF NOT EXISTS next_intervention_accommodations (
	id serial PRIMARY KEY,
	intervention_id integer NOT NULL REFERENCES next_interventions(id) ON DELETE CASCADE,
	staff_id integer NOT NULL,
	body varchar(500) NOT NULL,
	created_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS next_intervention_accommodations_intervention ON next_intervention_accommodations (intervention_id);

-- When each staff member last opened the intervention: notes written by others
-- after that are unread (red badge in Next's menu).
CREATE TABLE IF NOT EXISTS next_intervention_reads (
	intervention_id integer NOT NULL REFERENCES next_interventions(id) ON DELETE CASCADE,
	staff_id integer NOT NULL,
	read_at timestamp NOT NULL DEFAULT current_timestamp,
	PRIMARY KEY (intervention_id, staff_id)
);
