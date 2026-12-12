# Next

JSON API for the Next portal, the app served at `/next/` (source in `next/`).

- Endpoint: `plugins/Next/api.php?action=...` (actions listed at the top of the file).
- Auth: the RosarioSIS session cookie; teachers only for now.
- Writes (POST) need the `X-CSRF-Token` header (token from `action=session`).
- The API answers only when the plugin is activated in
  School > Configuration > Plugins.

Reads and writes follow the classic programs' rules, using RosarioSIS functions
where it has them:

- Attendance: `modules/Attendance/TakeAttendance.php` (edit window, office codes
  kept, `UpdateAttendanceDaily()`, `attendance_completed`, its action hooks).
- Grade book: `modules/Grades/Grades.php` (points, `*`, `85%`, letter grades;
  totals from `FinalGradesQtrOrProCalculate()`; its `before_save` hook and
  automatic final grades).
