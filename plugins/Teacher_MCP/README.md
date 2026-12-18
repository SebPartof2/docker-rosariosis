# Teacher MCP

Connects Claude to RosarioSIS as a teacher. The connection is a remote MCP
server with OAuth, added in Claude as a custom connector. Claude can view
anything the teacher sees in Next. If the connector allows it, Claude can also
take attendance and change grades.

You make connectors in Next, on the **Claude Connectors** page (`/next/#/connectors`):

- A teacher makes connectors that act for themselves.
- An administrator makes connectors that act for one or more teachers. Each tool
  call names the teacher (`teacher_id`).
- Each connector has a name, its teachers and three permissions: *Take attendance*,
  *Enter grades* (grades, assignments, categories, final grades) and *Read and
  send internal messages* (Next > Messages, as the teacher; reading needs it too,
  since messages are private). Viewing the rest is always allowed.
- An administrator can also allow permissions of their own: *View student
  profiles and grades* (any student of the school), *Add office absences*
  (Attendance > Add Absences) and *View and edit course requests* (Scheduling >
  Requests). Those tools run as the administrator who owns the connector, not as
  a teacher. A connector with any of them may have no teachers.
- Making a connector shows an OAuth client ID and secret. The secret is shown
  once; *New secret* replaces it.
- *Sign Claude out* deletes Claude's tokens. *Delete* removes the connector.
- A change to a connector's teachers or permissions applies to Claude at once.

## Setup

1. Activate **Teacher MCP** and **Next** in *School > Configuration > Plugins*.
   The tables are created on activation, or on first use.
2. The Docker image serves the OAuth discovery URLs at the site root
   (`conf/apache-teacher-mcp.conf`, `/.well-known/oauth-*`). On another server,
   map them to `plugins/Teacher_MCP/well-known.php` the same way.
3. Serve RosarioSIS over HTTPS: Claude refuses plain HTTP. Behind a proxy that
   ends TLS (Dokploy, Traefik), `X-Forwarded-Proto` gives the scheme. To force
   the public address, set `TEACHER_MCP_BASE_URL` (environment variable, or a
   constant in `config.inc.php`), for example `https://sis.example.com`.

## Connect Claude

1. In Next, open **Claude Connectors** and click **New connector**.
2. In Claude, go to **Settings > Connectors > Add custom connector**. Paste the
   server URL (`https://<host>/plugins/Teacher_MCP/mcp.php`). Under **Advanced
   settings**, paste the client ID and client secret.
3. Click **Connect**. RosarioSIS opens. Sign in as the connector's owner and
   click **Allow**.

If you were already signed in, the approval page reloads itself once first.
The RosarioSIS cookie is `SameSite=Strict`, so the browser does not send it on
the jump from claude.ai. A same-site reload does carry it. If you are not
signed in, Next asks you to, then returns to the approval page.

## Tools

Every tool except `list_teachers` takes `teacher_id`. It is required when the
connector has more than one teacher, and optional when it has one.

| Tool | What it does | Permission |
| --- | --- | --- |
| `list_teachers` | Teachers of the connection, what Claude may change, today's date | |
| `get_teaching_center` | Sections meeting on a date, attendance taken, assignments to score | |
| `list_sections` | All of the teacher's sections this quarter | |
| `get_roster` | Students in a section | |
| `get_student` | Student card: schedule, contacts, grades in all courses | |
| `get_attendance` | A section's attendance on a date, with the attendance codes | |
| `get_gradebook` | Categories, assignments, points and totals | |
| `get_assignment` | One assignment | |
| `get_final_grades` | Grade scale and posted final grades | |
| `take_attendance` | Save attendance: `default_code_id` with `exceptions` by student ID, or one entry per student; short summary reply (`return: "full"` for the roster) | Take attendance |
| `enter_grades` | Points and comments: `assignment_id` with `scores` by student ID, or one entry per student and assignment | Enter grades |
| `save_assignment`, `delete_assignment` | Add, edit, delete assignments | Enter grades |
| `save_category`, `delete_category`, `set_category_weighting` | Grade book categories and weighting | Enter grades |
| `post_final_grades` | Post final grades in the posting window | Enter grades |
| `get_request_options` | Courses with request and section counts, grade levels, terms, periods, teachers | Course requests |
| `find_students` | Enrolled students by name or ID, grade level, without requests; request counts | Course requests |
| `get_student_requests` | A student's requests with their constraints | Course requests |
| `save_student_requests` | Add, update (constraints) and remove one student's requests, all or nothing | Course requests |
| `add_course_requests`, `remove_course_requests` | One course for up to 1,000 students | Course requests |

The course request tools take an optional `school_year` (2027 for 2027-2028): the
current school year by default, or a later one once it exists (after Rollover), as
RosarioSIS's school year picker does. The owner's account of that year (same
username) and its permissions apply; in a later year, `find_students` lists the
students enrolled and not dropped. Course and term IDs differ between years.
| `search_students` | Any student of the school by name, username or ID, grade level, inactive too; filter on student fields and return their values | Student profiles |
| `list_student_fields` | The student fields (custom fields included) the owner may see, by category, with types and options; address and contact fields | Student profiles |
| `get_student_profile` | Student Info: enrollment, field categories, addresses and contacts with their own fields, schedule | Student profiles |
| `get_student_grades` | Each course's grade book grade for a quarter, and posted report card grades | Student profiles |
| `get_student_course_grades` | One course's categories and assignments with the student's scores | Student profiles |
| `get_student_graduation` | Graduation audit: each requirement's credits and status, counted courses; what-if with another plan | Student profiles |
| `list_graduation_students` | Students' plan, credits and status (complete, on track, behind, no plan), by grade, plan, status or name | Student profiles |
| `get_office_attendance_options` | Attendance codes, periods that take attendance, today, the year's first and last school days | Office absences |
| `find_attendance_students` | Students enrolled today by name or ID, grade level | Office absences |
| `get_student_attendance` | A student's daily state and period codes (office or teacher entry, reason), up to 62 days | Office absences |
| `add_office_absences` | An office code for up to 1,000 students and 31 school days, all or some periods | Office absences |
| `list_messages` | The teacher's conversations: subject, people, last message, unread counts; inbox, starred, sent, archived or all; search | Messages |
| `read_message_thread` | One conversation's messages; left unread unless `mark_read` | Messages |
| `list_message_recipients` | Staff (with departments) and departments the teacher can write to | Messages |
| `send_message` | New conversation to staff and/or departments | Messages |
| `reply_message` | Reply in a conversation | Messages |
| `archive_message_thread` | Archive or unarchive a conversation, for the teacher only | Messages |
| `list_student_message_accounts` | Students with a messages account: grade, enrolled today, unread. Any connector made by an administrator | Admin connector |
| `add_student_message_account` / `remove_student_message_account` | Give a student (enrolled this year) a messages account, or take it away (their conversations stay) | Admin connector |
| `list_student_messages` / `read_student_message_thread` | A student account's conversations, and one conversation's messages, as for a teacher | Admin connector |
| `list_student_message_recipients` | Staff, departments and other student accounts a student can write to | Admin connector |
| `send_student_message` / `reply_student_message` / `archive_student_message_thread` | Write, reply or archive as a student account | Admin connector |
| `list_interventions` | Interventions whose team the teacher is on (case manager, intervenist or teacher of the student): open, closed or all; by student | |
| `get_intervention` | One intervention: student (Program, Position), Dorm, DA, Ohana, team, accommodations, log, this quarter's grades and their average | |
| `add_intervention_note` | A note in the intervention's log, as the teacher; notes cannot be edited. Open interventions | |
| `add_intervention_accommodation` | An accommodation, as the teacher, if they are its case manager or an intervenist. Open interventions | |
| `get_day_status` | Every section of a date for all the connection's teachers: roster size, attendance taken, codes saved, absent, office codes, assignments due that day and graded, still to score | |
| `save_sections` | Attendance and/or grades of up to 400 sections (each as its teacher) in one call, one transaction (all or nothing by default) | Take attendance and/or Enter grades |
| `list_unread_all` | Unread conversations of all the connection's teachers | Messages |
| `mark_messages_read` | Mark a conversation read for several teachers | Messages |
| `list_intervention_updates` | Log notes and accommodations added since a time, in the interventions of all the connection's teachers; returns `server_time` for the next call | |
| `list_departments` | Staff departments and sub-departments with members and leads this school year (Next > Departments); one person's with `staff_id`. Read only; the owner must be an administrator allowed in Users > User Info or Scheduling > Courses | |

Course request tools take no `teacher_id`. They follow the classic program's
rules: one request per course per student (a duplicate is skipped and
reported), and the constraints are term, with or not with a teacher, in or not in a
period. The owner needs the *Scheduling > Requests* permission: to use it for
reading, to edit it for changes.

Student profile tools take no `teacher_id` either. They are the views of Next's
Students pages for administrators (`plugins/Next/includes/AdminStudents.fnc.php`)
and follow the owner's permissions: *Students > Student Info* to use them at all,
its tabs for the field categories and contacts, *Scheduling > Schedule* for the
schedule, and *Grades > Student Grades* for grades and graduation. Parts the
owner may not see come back as `null`. The graduation tools are those of Next's
Graduation page (`plugins/Next/includes/Graduation.fnc.php`): read only, plans
and course settings are set up in Next.

Office absence tools take no `teacher_id` either. They do what *Attendance >
Add Absences* does: each chosen period the student is scheduled in that day, in
a section that takes attendance, gets the code with `ADMIN='Y'`. The teacher's
own entry stays in `ATTENDANCE_TEACHER_CODE`, the office code wins, and daily
attendance is recalculated (the reason is also the day's comment). Like the
classic program, nothing is deleted: to correct an entry, add the right code.
The owner needs *Attendance > Add Absences*: to use it for reading, to edit it
for adding.

Tools call the Next API functions (`plugins/Next/includes`) as the teacher. The
rules are therefore those of Next and the classic programs: the teacher's
profile permissions, edit and posting windows, rosters, grade scales and hooks.
Next errors come back to Claude as tool errors (`NextApiError`, thrown when
`$next_api_throw` is set).

### Many sections and teachers in one call

Each call is one PHP request that boots RosarioSIS and works on the database
directly (no login, no web pages): booting is most of a small call's time, so a
school day run section by section costs hundreds of calls. The tools of
`includes/Bulk.fnc.php` cover many teachers in one call: `get_day_status`,
`save_sections`, `list_unread_all`, `mark_messages_read` and
`list_intervention_updates`. They act as each teacher in turn
(`TeacherMcpSwitchTeacher()` clears RosarioSIS's per-user caches; programs are
checked again for each teacher, as `AllowUse()` keeps its answers for the
request). `save_sections` runs the Next saves in one transaction: they skip
their own (`NextTransStart()`, `$next_api_batch_trans`); a failing section rolls
everything back and is named in the error. `read_message_thread` takes
`since_message_id` for new messages only.

**Safe retries.** Write tools take an optional `request_id`. The first call with
it is recorded (`teacher_mcp_requests`, kept 7 days); a retry with the same ID
returns the first call's result instead of saving again, or says it is still
running. A call that failed is forgotten, so the same ID can run again.

**Calls at once.** At most `TEACHER_MCP_MAX_CONCURRENT` calls (environment
variable, default 4) work in RosarioSIS at the same time; the others wait for a
free slot (file locks in the temporary folder), up to 30 seconds, then get
"busy, retry". A burst from Claude then queues instead of overloading the server.

## Security

- OAuth 2.1, authorization code with PKCE (S256). Codes last 10 minutes and are
  used once. Access tokens last 1 hour and refresh tokens 30 days. Refresh tokens
  are used once, then replaced. Only SHA-256 hashes of secrets and tokens are
  stored (`teacher_mcp_connectors`, `teacher_mcp_tokens`).
- Claude does not register clients (no dynamic client registration). The client
  ID and secret come from Next.
- Allowed redirect URIs are Claude's callbacks
  (`https://claude.ai/api/mcp/auth_callback`, `https://claude.com/...`) and
  loopback addresses (Claude Code, Claude Desktop).
- Only the connector's owner can approve it. Checked again on every call: the
  owner is still an administrator (or the same teacher), the teachers are still
  teachers, and the school year has not changed. Only an administrator can
  allow course requests, student profiles or office absences. After rollover, connectors stop
  working; make new ones.
- `mcp.php` and `token.php` run without a RosarioSIS cookie, on a session that
  is never saved. Each request acts as one teacher.
- Every tool call is written to the PHP error log (`docker logs`), with the
  connector, the teacher (or the owner, for the administrator's tools)
  and the arguments.
- Student information Claude reads is sent to Anthropic. Check your school's
  rules before connecting.

## Files

- `mcp.php`: MCP endpoint (Streamable HTTP, stateless, JSON responses; protocol
  2025-11-25, 2025-06-18, 2025-03-26).
- `authorize.php`, `token.php`, `well-known.php`: OAuth.
- `api.php`: Next's Claude Connectors page.
- `includes/Common.fnc.php`: boot, URLs, connectors, tokens.
- `includes/Protocol.fnc.php`, `includes/Tools.fnc.php`: MCP messages and tools.
- `includes/Requests.fnc.php`: course request tools.
- `includes/Students.fnc.php`: student profile and grade tools.
- `includes/OfficeAttendance.fnc.php`: office absence tools.
- `includes/Departments.fnc.php`: department tool.
- `includes/Messages.fnc.php`: internal message tools.
- `includes/Interventions.fnc.php`: intervention tools (Next > Interventions).
- `includes/StudentMessages.fnc.php`: student message account tools (admin connectors).
- `includes/Bulk.fnc.php`: tools covering many sections and teachers in one call.
- `install.sql`: tables (PostgreSQL).

The older `MCP_Server` plugin is a separate read-only server that uses bearer
tokens made by administrators.
