/**
 * Next: section planning tables (PostgreSQL)
 *
 * Created on first use by NextPlanInstall(): no activation step needed.
 *
 * - next_plans: load plans of a school year (draft, then loaded = archived).
 * - next_plan_sections: the sections of a plan. Deleted ones are kept (deleted = true)
 *   so undo can bring them back with the same ID.
 * - next_teacher_rules: teacher requirements of a school year; STAFF_ID 0 holds
 *   the school-wide defaults.
 */

CREATE TABLE IF NOT EXISTS next_plans (
	id serial PRIMARY KEY,
	syear numeric(4,0) NOT NULL,
	school_id integer NOT NULL,
	title varchar(100) NOT NULL,
	notes text,
	status varchar(10) NOT NULL DEFAULT 'draft',
	created_by integer,
	created_at timestamp DEFAULT current_timestamp,
	updated_at timestamp,
	loaded_by integer,
	loaded_at timestamp,
	load_summary text,
	lock_staff_id integer,
	lock_token varchar(64),
	lock_at timestamp
);

CREATE INDEX IF NOT EXISTS next_plans_year ON next_plans (syear, school_id);

CREATE TABLE IF NOT EXISTS next_plan_sections (
	id serial PRIMARY KEY,
	plan_id integer NOT NULL REFERENCES next_plans(id) ON DELETE CASCADE,
	course_id integer NOT NULL,
	marking_period_id integer NOT NULL,
	period_id integer,
	teacher_id integer,
	deleted boolean NOT NULL DEFAULT false,
	created_at timestamp DEFAULT current_timestamp,
	updated_at timestamp
);

CREATE INDEX IF NOT EXISTS next_plan_sections_plan ON next_plan_sections (plan_id);

CREATE TABLE IF NOT EXISTS next_teacher_rules (
	syear numeric(4,0) NOT NULL,
	school_id integer NOT NULL,
	staff_id integer NOT NULL,
	min_sections integer,
	max_sections integer,
	min_free integer,
	max_consecutive integer,
	unavailable_periods text,
	subjects text,
	exclusive_courses text,
	updated_at timestamp,
	PRIMARY KEY (syear, school_id, staff_id)
);
