# Next

JSON API for the Next portal, the app served at `/next/` (source in `next/`).

- Endpoint: `plugins/Next/api.php?action=...` (actions listed at the top of the file).
- Auth: the RosarioSIS session cookie. Teacher and admin profiles; each action
  is for one of them (admin actions are listed in `$admin_actions` in `api.php`).
- Writes (POST) need the `X-CSRF-Token` header (token from `action=session`).
- The API answers only when the plugin is activated in
  School > Configuration > Plugins.
- School year: `action=context` switches it as the classic menu does (`Side.php`),
  among the years where the user has an account at the school. The session is
  shared, so RosarioSIS switches too; `User()` reads that year's account. The
  quarter starts at today's quarter, else the year's last (past year) or first.
  The app warns while the year is not the default one (`Config('SYEAR')`).

Reads and writes follow the classic programs' rules, using RosarioSIS functions
where it has them:

- Attendance: `modules/Attendance/TakeAttendance.php` (edit window, office codes
  kept, `UpdateAttendanceDaily()`, `attendance_completed`, its action hooks).
- Grade book: `modules/Grades/Grades.php` (points, `*`, `85%`, letter grades;
  totals from `FinalGradesQtrOrProCalculate()`; its `before_save` hook and
  automatic final grades). Any quarter of the school year (`mp`), not only the
  one picked in RosarioSIS's side menu.
- Assignments: `modules/Grades/Assignments.php` (add, edit, delete with its
  grades, file and online submissions; new categories; its hooks). Not in Next:
  the file upload, and the description editor (plain text).
- Categories (assignment types): `modules/Grades/Assignments.php` (title, sort
  order, color, percent of final grade; the teacher's own, per course; only an
  empty category can be deleted; a percent change recalculates final grades when
  automatic final grades are on). "Weight grades by category" is the teacher's
  Grades > Configuration `WEIGHT` setting, for all of their sections; read-only
  when administrators override the gradebook configuration.
- Final grades: `modules/Grades/InputFinalGrades.php` (grade posting dates,
  letter / percent / GPA / credits, `grades_completed`, class rank). Not in Next:
  report card comment codes. "Complete" means every student on the roster has a
  grade (the classic screen checks the last student saved only).
- Student card: students in the teacher's sections only; photo and contacts
  follow the teacher profile's Student Info tab permissions.
  Grades in all of the student's courses this quarter, whoever teaches them
  (current grade book total and posted quarter grade), when the profile can use
  Grades > Student Grades (classic Student Grades shows a teacher only their own
  courses). Each total is calculated as that course's teacher, with their
  gradebook configuration.
- Master schedule (admin, read-only): needs access to Scheduling > Courses.
  Sections whose marking period overlaps the chosen term (FY, semester or
  quarter); seats counted on the sim date moved into that term, as `calcSeats0()`
  does. The roster needs Students > Student Info or Scheduling > Schedule.
  Double-booked slots (same teacher or room, a common day, overlapping terms)
  are found in the app.
- Students (admin, read-only): search and profile need Students > Student Info,
  scoped to the admin's school and school year. Each field category follows its
  Student Info tab permission (Addresses & Contacts for addresses and contacts),
  the schedule needs Scheduling > Schedule, grades need Grades > Student Grades.
  The per-course breakdown (categories, weights, every assignment of the quarter)
  is calculated as the course's teacher (`NextAsTeacher()`), so it matches their
  Gradebook. Report card grades are the posted `student_report_card_grades`.
- Quick Swap (admin): pick a student, select a class in one of their periods,
  set the switch date, then pick another section that meets that period with a
  term running on that date (same course first, then the same subject; seats on the date, schedule conflicts and "already
  takes this course" are flagged; the swap is still allowed). Needs Students >
  Student Info to find the student and Scheduling > Schedule to look (edit to
  swap). In one query (all or nothing): the old section ends the day before the
  switch date (removed if it starts on or after it) and its attendance from the
  switch date on is deleted, as Scheduling > Schedule does; the new section starts
  on the switch date (a section the student left the day before is reopened
  instead, so a swap can be undone); the `schedule_requests` row for the old
  course is deleted and one for the new course added (none touched when both are
  the same course). Grades stay. The Schedule hooks (`drop_student`,
  `schedule_student`, used by the Moodle plugin) are not called.
- Section Board (admin, `includes/Board.fnc.php`): the sections that meet one
  period (the Ohana period by default: short name `O` or titled Ohana), grouped by
  course, with their students on a date. Open a course, or several together to
  move students between courses; drag students between sections (or select them,
  then Move to). Moves stay pending until reviewed and applied: each is a Quick
  Swap on the board's date (`_nextQuickSwapPlan()`), all checked first and saved
  in one query, all or nothing. Same permissions as Quick Swap.
- On Track (admin, read-only): a grade level's students (8th and 12th offered
  first) for a quarter, needs Students > Student Info and Grades > Student Grades.
  Each class's grade is the posted quarter grade, else the teacher's grade book
  total now (one `FinalGradesQtrOrProCalculate()` per section, as its teacher).
  Failing follows Input Final Grades' credit rule: the grade's GPA value is 0 or
  below the scale's Minimum Passing Grade (grades without a GPA value, like N/A,
  are not failing). Missing work counts due assignments with no grade.
- Section Planning (admin): needs Scheduling > Courses (edit rights to change
  anything) and, to load, the Course_Express module with its Section Defaults
  saved for the year. A load plan drafts the sections of the current school year
  (existing course, term, period, teacher; period and teacher may stay empty in
  a draft). Seats, days and every other setting come from Course Express
  (defaults plus override sets), resolved at load time. Tables `next_plans`,
  `next_plan_sections` and `next_teacher_rules` (`planning.sql`) are created on
  first use. One editor at a time: a lock token per editor tab, released after
  15 minutes without activity or on leaving, and another admin can take it over.
  Checks run in the app (`next/src/planChecks.ts`); the server repeats the
  blockers (no teacher, no period, Course Express problems) before a load.
  Teacher load rules (sections, free periods, periods in a row) are checked in
  each of the year's smallest terms (quarters, else semesters): a section
  counts in the terms its own term overlaps.
- Roll new users (admin with Rollover rights, `includes/RollUsers.fnc.php`,
  shown on Section Planning): once next year exists, Rollover can no longer roll
  users alone without rolling courses again (which deletes next year's sections
  and requests). This lists users of this year with no next-year account (not
  linked by `ROLLOVER_ID`, no same username) and creates them as Rollover does:
  same login, profile, permissions (`staff_exceptions`), settings
  (`program_user_config`) and parent links, `ROLLOVER_ID` set. Optionally adds
  them to their departments next year (after carrying the rest of the
  departments forward first), and copies name, login, profile and school
  changes made since Rollover to existing next-year accounts. Courses, sections,
  requests and existing staff IDs are not touched.
- Departments (admin; view: Users > User Info or Scheduling > Courses, edit:
  edit rights to Users > User Info): departments of the school with one level of
  sub-departments, members and leads per school year (staff IDs change at
  Rollover; an empty year is filled from last year's through `ROLLOVER_ID`).
  **Copy from last year** adds last year's members missing this year (matched
  by `ROLLOVER_ID`, else the same username, to an admin or teacher of the school),
  with their leads, even when the year already has members; it also clears
  members whose account is no longer in the year (accounts remade by Rollover).
  Members already in are left as they are.
  Tables `next_departments` and `next_department_staff` (`departments.sql`) are
  created on first use. Teacher lists of Section Planning and the Master
  Schedule carry each teacher's `departments`, shown next to their name. The
  planning grid filters its teachers by department (with its sub-departments),
  sub-department, or no department.
- Messages (teachers and admins): internal staff conversations with a subject,
  sent to people or departments (their members this year, sub-departments
  included). Each participant has their own read state, star and archive; a new
  message brings a conversation back to the inbox. A conversation the user
  started waits in Sent, not the inbox, until someone answers. A number in a
  message that is a student the user may open (administrators: any student of
  the school, active or inactive; teachers: their students) links to the
  student card. A student ID typed in To offers "Teachers of <student>": the
  student's teachers this year (today's sections, else every section of the year). A user's earlier staff IDs
  (`ROLLOVER_ID` chain) count as theirs, so conversations carry over to the next
  year. Plain text, up to 10,000 characters. Tables `next_msg_threads`,
  `next_msg_participants` and `next_msg_messages` (`messaging.sql`) are created
  on first use. The app polls `message-unread` every minute for the header and
  menu badges. Teacher MCP tools use the same functions (`includes/Messaging.fnc.php`).
  Student accounts: administrators (Students > Student Info) give a few students
  messages (Messages > Student accounts, `next_msg_student_accounts`). Students
  use them only through the Teacher MCP: any administrator's connector reads and
  sends as them. Staff write to them from New message, and see a Student tag on
  their messages. In conversations a student is `STAFF_ID` -`STUDENT_ID`.
- Interventions (teachers and admins, `includes/Interventions.fnc.php`): an
  administrator (Students > Student Info) opens one for a student with a start
  date and a case manager (any admin or teacher of the school year), adds
  intervenists, changes the case manager, and closes or reopens it (one open
  intervention per student; a closed one is read-only). The team: the case
  manager, the intervenists and the student's teachers (today's classes, main or
  secondary teacher). Teachers see only the interventions whose team they are on;
  administrators see all. The page shows the student's Program and Position
  (student fields with those titles), Dorm and DA (course and teacher of the
  class in period ADV / Advisory), Ohana (teacher of the class in period O /
  Ohana), each class's grade book total by quarter with their average, and opens
  each grade book. Team members post in the log (newest first; notes are never
  edited); the case manager, intervenists and administrators keep the
  accommodations. A note written by someone else after the user last opened the
  intervention is unread: `message-unread` also answers `interventions`, the red
  badge on Interventions in the menu (open interventions; all of them for
  administrators). Tables `next_interventions`, `next_intervention_staff`,
  `next_intervention_notes`, `next_intervention_accommodations` and
  `next_intervention_reads` (`interventions.sql`) are created on first use.
  Teacher MCP tools use the same functions.
- Installable app (PWA): `manifest.php` is the web app manifest (scope `/next/`,
  colors and icons of the theme; icons in `next/public/icons/`). The service
  worker `next/public/sw.js` caches only Next's page and `/next/assets/`, never
  the API. Installing needs HTTPS (or localhost).
- Mode and theme: `NEXT_MODE` (`school` or `sports`, `includes/Sports.fnc.php`)
  is answered as `mode` by `action=session`. `theme.php` sets the color theme
  (`NEXT_THEME`, blue by default in sports mode) before the app loads.
  Loading (one transaction): plan and live sections are matched by course and
  term (same teacher and period, then teacher, then period, then any). Matched
  sections are updated in place, so their students stay (`CoursePeriodUpdateTeacher()`
  moves attendance taken, grades posted and assignments to the new teacher);
  the others are created (`CourseExpressSectionCreate()`) or deleted
  (`CoursePeriodDeleteSQL()`), except sections with grades, attendance or grade
  book assignments, which are kept. Then every course's sections are named
  Section 1..N in period order and their titles rebuilt, and the plan is
  archived. The Scheduler is not run.
- New section (Master Schedule, admin): one section in the live schedule, with
  its course's Course Express settings, named the next "Section N"; same edit
  rights and Course Express needs as loading a plan.
- Graduation (admin, per school): credit groups, course tags, diploma plans and
  the plan each student follows (assigned by hand), with each student's audit on
  the Graduation tab of their profile. Audits need Students > Student Info and
  Grades > Student Grades; groups, tags, course settings and plans need edit
  rights on Grades > Grading Scales; assigning plans needs edit rights on
  Students > Student Info. Tables `next_grad_*` (`graduation.sql`) are created on
  first use. Credits are the posted `student_report_card_grades` of every year and
  school (CREDIT_EARNED), plus this year's classes as in progress (the section's
  credits not posted yet), and requested courses (Scheduling > Requests, this
  year and later) not scheduled yet, in progress for the course's credit hours. `credit()` splits a section's credits across marking
  periods, so each section counts its year grade, else each semester grade, else
  that semester's quarter grades; progress periods never count. A course's group,
  tags and "repeatable" are stored by course ID and carry to the same course in
  other years through `courses.ROLLOVER_ID`. Grades with no course of the school
  (Edit Report Card Grades, other schools) take the settings of the school's
  course with the same title, else the group whose code (10 characters) or title
  is their Credit Category. A course retaken without being repeatable (same
  rollover chain or same title) counts once: the attempt with the most credits,
  earned first. A group requirement takes its groups' courses, a tag
  requirement courses with one of its tags, each credit serving one
  requirement. Credits are spread to cover as many required credits as possible
  (maximum flow): a course that fits two requirements goes where it is needed,
  and one taken later can take its place so it fills another. Earned credits
  first, then in progress; plan order only breaks ties. The rest goes to
  Electives, else to the total only.
  Subrequirements count the requirement's credits from courses with one of
  their tags, each credit serving one subrequirement. Status follows the
  student's grade level through the plan's pace (final grade level, years,
  optional credits expected by the end of each grade, else an even share per
  year): before the final year a student is behind when credits earned and in
  progress fall under the pace, and unmet requirements are "to do"; in the
  final year, behind when a requirement stays short even if every current and requested class
  is passed.

- Graduation Report (Graduation > Graduation Report): the 8th or 12th grade
  class of the school year (a grade level with 8 or 12 in its short name or
  title), alphabetical or by class rank, graduating students or the whole
  class, printable with signature lines. Who graduates comes from the
  enrollment's Rolling / Retention Options: 8th grade, next grade (at this
  school or another one); 12th grade, do not enroll after this school year.
  GPA is cumulative: every posted grade up to the report's year (transfer
  grades too), the same marking periods as credits, weighted by credits
  attempted, on the school's reporting scale. Class rank uses the weighted GPA
  of the courses that affect class rank, among the whole class; ties share a
  rank. RosarioSIS's own GPA / Class Rank list is per marking period, so its
  numbers differ. Switch the school year to report on a past class.

- First login: `ProgramFunctions/FirstLogin.fnc.php`. When RosarioSIS would
  show its first-login form after sign-in (Force password change on first login,
  or the admin confirming a new installation), `action=session` returns
  `firstLogin` and every other action answers `first_login_required` until
  `action=first-login` saves the new password. The app checks its strength with
  RosarioSIS's zxcvbn (`assets/js/zxcvbn`) and `PASSWORD_STRENGTH`. The
  password is hashed as sent (the classic form hashes the escaped value, so a
  password with a quote could not sign in afterwards). The installation poll is
  not shown.

Text from the JSON body goes through `NextApiText()` (`strip_tags()` and
`DBEscapeString()`, as RosarioSIS does for `$_REQUEST`): `DBInsert()` and
`DBUpdate()` expect escaped values. Use it for every text value written.

Claude connectors: the `Teacher_MCP` plugin calls these functions from its MCP
endpoint, as a teacher. It sets `$next_api_throw`, so `NextApiSend()` throws a
`NextApiError` for an error instead of answering and exiting. `action=session`
returns `mcp: true` when that plugin is activated, and Next then shows its
Claude Connectors page.
