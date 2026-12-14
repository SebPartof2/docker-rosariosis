/**
 * Next: staff departments (PostgreSQL)
 *
 * Created on first use by NextDeptInstall(): no activation step needed.
 *
 * - next_departments: departments of a school; a sub-department has the parent
 *   department's ID (one level only).
 * - next_department_staff: staff members of a department or sub-department, per
 *   school year (staff IDs change at Rollover); lead = department lead.
 */

CREATE TABLE IF NOT EXISTS next_departments (
	id serial PRIMARY KEY,
	school_id integer NOT NULL,
	parent_id integer REFERENCES next_departments(id) ON DELETE CASCADE,
	title varchar(100) NOT NULL,
	created_at timestamp DEFAULT current_timestamp,
	updated_at timestamp
);

CREATE INDEX IF NOT EXISTS next_departments_school ON next_departments (school_id);

CREATE TABLE IF NOT EXISTS next_department_staff (
	department_id integer NOT NULL REFERENCES next_departments(id) ON DELETE CASCADE,
	syear numeric(4,0) NOT NULL,
	staff_id integer NOT NULL,
	lead boolean NOT NULL DEFAULT false,
	PRIMARY KEY (department_id, syear, staff_id)
);

CREATE INDEX IF NOT EXISTS next_department_staff_staff ON next_department_staff (syear, staff_id);
