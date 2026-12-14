/**
 * Next: graduation requirement tables (PostgreSQL)
 *
 * Created on first use by NextGradInstall(): no activation step needed.
 * Everything is per school; nothing here is per school year, except the course
 * settings, which follow the course's own ID (see next_grad_courses).
 *
 * - next_grad_groups: credit groups (English, Math...). CODE also matches the
 *   "Credit Category" of grades typed in Grades > Edit Report Card Grades
 *   (transfer and older grades, which have no course).
 * - next_grad_tags: course tags, for subrequirements (US History, Lab Science...).
 * - next_grad_courses: a course's group, tags, and whether retaking it earns
 *   credit again. Courses get a new ID each school year; a course without its own
 *   row takes the row of the same course in another year (ROLLOVER_ID chain).
 *   A row with GROUP_ID NULL: no group (counts as an elective).
 * - next_grad_plans: diploma plans. REQUIREMENTS is JSON:
 *   [ { id, title, kind: groups|electives, credits, groupIds, subs: [ { id, title, credits, tagIds } ] } ]
 *   PACE is JSON: { finalGradeId (null: the school's last grade level), years,
 *   checkpoints: { grade level ID: credits expected by the end of that grade } }.
 * - next_grad_students: the plan each student follows, assigned by hand.
 */

CREATE TABLE IF NOT EXISTS next_grad_groups (
	id serial PRIMARY KEY,
	school_id integer NOT NULL,
	title varchar(100) NOT NULL,
	code varchar(50),
	sort_order integer,
	created_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS next_grad_groups_school ON next_grad_groups (school_id);

CREATE TABLE IF NOT EXISTS next_grad_tags (
	id serial PRIMARY KEY,
	school_id integer NOT NULL,
	title varchar(100) NOT NULL,
	sort_order integer,
	created_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS next_grad_tags_school ON next_grad_tags (school_id);

CREATE TABLE IF NOT EXISTS next_grad_courses (
	course_id integer PRIMARY KEY,
	school_id integer NOT NULL,
	group_id integer REFERENCES next_grad_groups(id) ON DELETE SET NULL,
	tag_ids text,
	repeatable varchar(1),
	updated_by integer,
	updated_at timestamp DEFAULT current_timestamp
);

CREATE INDEX IF NOT EXISTS next_grad_courses_school ON next_grad_courses (school_id);

CREATE TABLE IF NOT EXISTS next_grad_plans (
	id serial PRIMARY KEY,
	school_id integer NOT NULL,
	title varchar(100) NOT NULL,
	description text,
	total_credits numeric(6,2) NOT NULL DEFAULT 0,
	requirements text NOT NULL DEFAULT '[]',
	pace text,
	created_by integer,
	created_at timestamp DEFAULT current_timestamp,
	updated_by integer,
	updated_at timestamp
);

CREATE INDEX IF NOT EXISTS next_grad_plans_school ON next_grad_plans (school_id);

CREATE TABLE IF NOT EXISTS next_grad_students (
	school_id integer NOT NULL,
	student_id integer NOT NULL,
	plan_id integer NOT NULL REFERENCES next_grad_plans(id) ON DELETE CASCADE,
	assigned_by integer,
	assigned_at timestamp DEFAULT current_timestamp,
	PRIMARY KEY (school_id, student_id)
);

CREATE INDEX IF NOT EXISTS next_grad_students_plan ON next_grad_students (plan_id);
