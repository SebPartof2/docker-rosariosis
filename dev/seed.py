"""Sample data for the local dev stack (dev/docker-compose.yml).

Builds a fictional "Lincoln High School" on top of a fresh RosarioSIS 12.9.3
install: calendar days, grade levels 9-12, students, one teacher's math
sections, gradebook and attendance history, and the sim date.

Run once, after the database is installed (see dev/README.md):

    python dev/seed.py | docker compose -f dev/docker-compose.yml exec -T db psql -U rosario -d rosariosis -v ON_ERROR_STOP=1

Deterministic: the same SQL every run. Not idempotent: run it on a fresh install only.
IDs below are those of a fresh install (school 1, teacher staff 2, calendar 1,
marking periods FY=1 ... Q3=6, periods 4-11 = Period 1-8).
"""
import datetime as dt
import random

SYEAR, SCHOOL, CAL, TEACHER = 2026, 1, 1, 2
FY, Q1, Q2, Q3, Q4 = 1, 4, 5, 6, 7
PERIOD = {1: 4, 2: 5, 3: 6, 4: 7, 5: 8, 6: 9, 7: 10, 8: 11}
SIM_DATE = dt.date(2027, 3, 2)          # Tuesday, Q3, "Day B"
FIRST_DAY, LAST_DAY = dt.date(2026, 8, 17), dt.date(2027, 5, 28)
CODE_ABSENT, CODE_PRESENT, CODE_TARDY, CODE_EXCUSED = 1, 2, 3, 4

rnd = random.Random(2027)
out = []
def sql(s):
    out.append(s)
def q(v):
    if v is None:
        return 'NULL'
    if isinstance(v, (int, float)):
        return str(v)
    return "'" + str(v).replace("'", "''") + "'"
def ins(table, cols, rows):
    for r in rows:
        sql(f"INSERT INTO {table} ({','.join(cols)}) VALUES ({','.join(q(v) for v in r)});")

sql('BEGIN;')

# School, teacher, sim date ------------------------------------------------
sql(f"UPDATE schools SET title='Lincoln High School', address='1200 Lincoln Ave', city='Fairbanks', state='AK', zipcode='99701', principal='Dr. Renee Calloway' WHERE id={SCHOOL} AND syear={SYEAR};")
sql(f"UPDATE staff SET first_name='Dana', last_name='Whitaker', middle_name=NULL, title='Ms.', email='dwhitaker@lincoln.example' WHERE staff_id={TEACHER};")
sql("DELETE FROM config WHERE school_id=0 AND title='SIM_DATE';")
ins('config', ['school_id', 'title', 'config_value'], [(0, 'SIM_DATE', SIM_DATE.isoformat())])

# Grade levels 9-12 (a fresh install stops at 8th, id 9) --------------------
sql("UPDATE school_gradelevels SET next_grade_id=10 WHERE id=9;")
ins('school_gradelevels', ['id', 'school_id', 'short_name', 'title', 'next_grade_id', 'sort_order'], [
    (10, SCHOOL, '09', '9th', 11, 10), (11, SCHOOL, '10', '10th', 12, 11),
    (12, SCHOOL, '11', '11th', 13, 12), (13, SCHOOL, '12', '12th', None, 13)])
sql("SELECT setval('school_gradelevels_id_seq', 13);")
GRADE_ID = {'09': 10, '10': 11, '11': 12, '12': 13}

# Advisory period -----------------------------------------------------------
ins('school_periods', ['period_id', 'syear', 'school_id', 'sort_order', 'title', 'short_name', 'length', 'attendance'],
    [(12, SYEAR, SCHOOL, 12, 'Advisory', 'ADV', 25, 'Y')])
sql("SELECT setval('school_periods_period_id_seq', 12);")
PERIOD['ADV'] = 12

# Calendar: weekdays, alternating A/B days, a few holidays --------------------
holidays = {dt.date(2026, 9, 7), dt.date(2026, 11, 11), dt.date(2026, 11, 26), dt.date(2026, 11, 27),
            dt.date(2027, 1, 18), dt.date(2027, 2, 15)} | \
           {dt.date(2026, 12, 21) + dt.timedelta(d) for d in range(14)} | \
           {dt.date(2027, 3, 22) + dt.timedelta(d) for d in range(5)}
school_days = []
d = FIRST_DAY
while d <= LAST_DAY:
    if d.weekday() < 5 and d not in holidays:
        school_days.append(d)
    d += dt.timedelta(1)
# Sim date must be a B day.
offset = 0 if school_days.index(SIM_DATE) % 2 == 1 else 1
block = {day: 'AB'[(i + offset) % 2] for i, day in enumerate(school_days)}
ins('attendance_calendar', ['syear', 'school_id', 'school_date', 'minutes', 'block', 'calendar_id'],
    [(SYEAR, SCHOOL, day.isoformat(), 300, block[day], CAL) for day in school_days])

# Students ----------------------------------------------------------------
geometry_p3 = [
    ("10", "Adams", "Leo", "J"), ("10", "Baker", "Mia", "R"), ("11", "Chen", "Olivia", None), ("10", "Diaz", "Mateo", "A"),
    ("10", "Evans", "Grace", "L"), ("10", "Fischer", "Noah", "T"), ("11", "Garcia", "Sofia", "M"), ("10", "Hughes", "Ethan", None),
    ("10", "Ibrahim", "Layla", "N"), ("10", "Jensen", "Owen", "P"), ("10", "Kim", "Hannah", "S"), ("11", "Lopez", "Gabriel", None),
    ("10", "Murphy", "Ava", "C"), ("10", "Nguyen", "Daniel", "Q"), ("10", "Okafor", "Chloe", None), ("10", "Patel", "Arjun", "V"),
    ("11", "Quinn", "Ella", "M"), ("10", "Rossi", "Lucas", "D"), ("10", "Santos", "Isabella", None), ("10", "Thompson", "Caleb", "J"),
    ("10", "Usman", "Zara", None), ("10", "Vega", "Diego", "R"), ("11", "Walker", "Lily", "A"), ("10", "Young", "Henry", "B"),
]
firsts = ["Aiden", "Amara", "Ben", "Camila", "Carter", "Dev", "Eli", "Emma", "Felix", "Freya", "Gia", "Hugo", "Ines", "Isaac",
          "Jade", "Jonah", "Kai", "Keira", "Liam", "Lucia", "Maya", "Milo", "Nadia", "Nico", "Nora", "Omar", "Piper", "Priya",
          "Reid", "Rosa", "Ruby", "Sam", "Sana", "Theo", "Tess", "Uma", "Victor", "Wren", "Xavier", "Yara", "Zane", "Zoe"]
lasts = ["Abbott", "Bennett", "Brooks", "Castillo", "Dawson", "Ellis", "Farrow", "Fleming", "Grant", "Hale", "Hayes", "Iverson",
         "Jordan", "Keller", "Lam", "Mendez", "Morales", "Novak", "Ortiz", "Park", "Price", "Ramirez", "Reyes", "Sato", "Shaw",
         "Sullivan", "Tran", "Turner", "Valdez", "Ward", "Webb", "Xu", "Yoon", "Zhang"]
others = []
seen = {(l, f) for _, l, f, _ in geometry_p3}
while len(others) < 116:
    l, f = rnd.choice(lasts), rnd.choice(firsts)
    if (l, f) in seen:
        continue
    seen.add((l, f))
    others.append((rnd.choice(["09", "09", "10", "11", "12"]), l, f, rnd.choice([None, "A", "J", "M", "R"])))

# Full middle names from the initials above (picked by student id, so rnd's sequence is unchanged).
MIDDLE = {  # initial: (masculine, feminine)
    "A": ("Alexander", "Anne"), "B": ("Benjamin", "Beatrice"), "C": ("Christopher", "Claire"), "D": ("Daniel", "Danielle"),
    "J": ("James", "Josephine"), "L": ("Lucas", "Louise"), "M": ("Michael", "Marie"), "N": ("Nathaniel", "Nicole"),
    "P": ("Patrick", "Paige"), "Q": ("Quinn", "Quinn"), "R": ("Robert", "Rose"), "S": ("Samuel", "Sophia"),
    "T": ("Thomas", "Theresa"), "V": ("Vincent", "Victoria"),
}
FEMININE = {"Mia", "Olivia", "Grace", "Sofia", "Layla", "Hannah", "Ava", "Chloe", "Ella", "Isabella", "Zara", "Lily",
            "Amara", "Camila", "Emma", "Freya", "Gia", "Ines", "Jade", "Keira", "Lucia", "Maya", "Nadia", "Nora", "Piper",
            "Priya", "Rosa", "Ruby", "Sana", "Tess", "Uma", "Wren", "Yara", "Zoe"}
students = []  # (student_id, grade, last, first, middle)
sid = 2   # 1 is the install's demo student
for g, l, f, m in geometry_p3 + others:
    if m:
        m = MIDDLE[m][f in FEMININE]
    students.append((sid, g, l, f, m))
    sid += 1
ins('students', ['student_id', 'last_name', 'first_name', 'middle_name', 'username', 'custom_200000000', 'custom_200000004'],
    [(s, l, f, m, None, rnd.choice(['Male', 'Female']), f"{2010 + (12 - int(g))}-{rnd.randint(1, 12):02d}-{rnd.randint(1, 28):02d}")
     for s, g, l, f, m in students])
sql(f"SELECT setval('students_student_id_seq', {sid - 1});")
ins('student_enrollment', ['syear', 'school_id', 'student_id', 'grade_id', 'start_date', 'end_date', 'enrollment_code', 'calendar_id', 'next_school'],
    [(SYEAR, SCHOOL, s, GRADE_ID[g], FIRST_DAY.isoformat(), None, 3, CAL, SCHOOL) for s, g, l, f, m in students])

# Courses and sections ------------------------------------------------------
ins('course_subjects', ['syear', 'school_id', 'subject_id', 'title', 'short_name', 'sort_order'], [
    (SYEAR, SCHOOL, 1, 'Mathematics', 'MATH', 1), (SYEAR, SCHOOL, 2, 'Advisory', 'ADV', 2)])
sql("SELECT setval('course_subjects_subject_id_seq', 2);")
courses = {  # course_id: (subject, title, short)
    1: (1, 'Algebra I', 'MA101'), 2: (1, 'Geometry', 'MA201'), 3: (1, 'AP Calculus AB', 'MA410'), 4: (2, 'Advisory 9B', 'ADV-9B')}
ins('courses', ['syear', 'course_id', 'subject_id', 'school_id', 'title', 'short_name', 'credit_hours'],
    [(SYEAR, cid, sub, SCHOOL, t, sh, 1) for cid, (sub, t, sh) in courses.items()])
sql("SELECT setval('courses_course_id_seq', 4);")
# cp_id: (course, section short name, period key, days, room, grade scale, students)
pool = [s for s in students if s[0] > 25]
sections = {
    1: (1, 'MA101-01', 1, 'MTWHF', '214', 1, [s[0] for s in pool[0:28]]),
    2: (1, 'MA101-02', 2, 'MTWHF', '214', 1, [s[0] for s in pool[28:55]]),
    3: (2, 'MA201-01', 3, 'MTWHF', '214', 1, [s[0] for s in students[:24]]),
    4: (2, 'MA201-02', 4, 'MWF', '214', 1, [s[0] for s in pool[55:76]]),
    5: (3, 'MA410-01', 5, 'MTWHF', '118', 1, [s[0] for s in pool[76:95]]),
    6: (4, 'ADV-9B', 'ADV', 'MTWHF', '214', None, [s[0] for s in pool[95:116]] + [s[0] for s in students[:1]]),
}
rows, cpsp = [], []
for cp, (cid, short, pk, days, room, scale, roster) in sections.items():
    per_title = 'Advisory' if pk == 'ADV' else f'Period {pk}'
    title = f"{per_title} - {short} - Dana Whitaker"
    rows.append((SYEAR, SCHOOL, cp, cid, title, short, 'FY', FY, TEACHER, room, 32, len(roster), ',0,', CAL, scale, 1))
    cpsp.append((cp, cp, PERIOD[pk], days))
ins('course_periods', ['syear', 'school_id', 'course_period_id', 'course_id', 'title', 'short_name', 'mp', 'marking_period_id',
                       'teacher_id', 'room', 'total_seats', 'filled_seats', 'does_attendance', 'calendar_id', 'grade_scale_id', 'credits'], rows)
ins('course_period_school_periods', ['course_period_school_periods_id', 'course_period_id', 'period_id', 'days'], cpsp)
sql("SELECT setval('course_periods_course_period_id_seq', 6);")
sql("SELECT setval(pg_get_serial_sequence('course_period_school_periods', 'course_period_school_periods_id'), 6);")
for cp, (cid, short, pk, days, room, scale, roster) in sections.items():
    ins('schedule', ['syear', 'school_id', 'student_id', 'start_date', 'course_id', 'course_period_id', 'mp', 'marking_period_id'],
        [(SYEAR, SCHOOL, s, FIRST_DAY.isoformat(), cid, cp, 'FY', FY) for s in roster])

# Gradebook: categories per course, Q3 assignments, grades ------------------
ins('program_user_config', ['user_id', 'program', 'title', 'value'], [
    (TEACHER, 'Gradebook', 'WEIGHT', 'Y'), (TEACHER, 'Gradebook', 'ASSIGNMENT_SORTING', 'DUE_DATE')])
type_id = 1
types = {}  # (course, title) -> id
for cid in (1, 2, 3):
    for i, (t, pct, color) in enumerate((('Homework', 0.2, '#4A90D9'), ('Quiz', 0.3, '#E0A126'), ('Test', 0.5, '#8E44AD'))):
        ins('gradebook_assignment_types', ['assignment_type_id', 'staff_id', 'course_id', 'title', 'final_grade_percent', 'sort_order', 'color', 'created_mp'],
            [(type_id, TEACHER, cid, t, pct, i + 1, color, Q1)])
        types[(cid, t)] = type_id
        type_id += 1
sql(f"SELECT setval('gradebook_assignment_types_assignment_type_id_seq', {type_id - 1});")

plans = {  # cp: [(title, type, assigned, due, points, submission)]
    3: [("Proof Worksheet 1", "Homework", "02/03", "02/08", 20, None), ("Quiz 6.1 Triangles", "Quiz", "02/09", "02/12", 25, None),
        ("Ch 5 Test", "Test", "02/16", "02/19", 100, None), ("Proof Worksheet 2", "Homework", "02/22", "02/24", 20, None),
        ("Quiz 6.2 Congruence", "Quiz", "02/24", "02/26", 25, None), ("Proof Worksheet 3", "Homework", "02/26", "03/01", 20, 'Y'),
        ("Ch 6 Review", "Homework", "03/02", "03/04", 10, None)],
    1: [("Linear Equations Practice", "Homework", "02/08", "02/10", 20, None), ("Quiz 7.1", "Quiz", "02/15", "02/17", 25, None),
        ("Ch 6 Test", "Test", "02/22", "02/24", 100, None), ("Systems Worksheet", "Homework", "02/25", "03/01", 20, None)],
    2: [("Linear Equations Practice", "Homework", "02/08", "02/10", 20, None), ("Quiz 7.1", "Quiz", "02/15", "02/17", 25, None),
        ("Ch 6 Test", "Test", "02/22", "02/24", 100, None), ("Systems Worksheet", "Homework", "02/25", "03/01", 20, None)],
    4: [("Proof Worksheet 1", "Homework", "02/03", "02/08", 20, None), ("Ch 5 Test", "Test", "02/16", "02/19", 100, None)],
    5: [("Limits Problem Set", "Homework", "02/01", "02/05", 30, None), ("Derivatives Quiz", "Quiz", "02/12", "02/16", 40, None),
        ("Unit 2 Exam", "Test", "02/23", "02/26", 100, None)],
}
def day(md):
    m, d_ = md.split('/')
    return dt.date(2027, int(m), int(d_)).isoformat()
aid = 1
grade_rows = []
ability = {s[0]: rnd.uniform(0.70, 0.99) for s in students}
for cp, plan in plans.items():
    cid, roster = sections[cp][0], sections[cp][6]
    for title, t, assigned, due, pts, sub in plan:
        ins('gradebook_assignments', ['assignment_id', 'staff_id', 'marking_period_id', 'course_id', 'course_period_id', 'assignment_type_id',
                                      'title', 'assigned_date', 'due_date', 'points', 'submission'],
            [(aid, TEACHER, Q3, None, cp, types[(cid, t)], title, day(assigned), day(due), pts, sub)])
        due_date = dt.date.fromisoformat(day(due))
        for i, s in enumerate(roster):
            if due_date >= SIM_DATE:
                continue                                   # not due yet: ungraded
            if cp == 3 and title == "Proof Worksheet 3" and i >= 12:
                continue                                   # 12 left to score
            if cp == 1 and title == "Systems Worksheet" and i == len(roster) - 1:
                continue                                   # 1 left to score
            v, c = round(min(pts, max(0, rnd.gauss(ability[s], 0.07) * pts))), None
            if cp == 3 and i == 5 and title in ("Proof Worksheet 3", "Proof Worksheet 2"):
                v, c = 0, 'Not turned in'
            if cp == 3 and i == 8 and title == "Quiz 6.2 Congruence":
                v = -1                                     # excused (*)
            if cp == 3 and i == 17 and title == "Proof Worksheet 2":
                v, c = 15, 'Late, -5'
            grade_rows.append((s, cp, aid, v, c))
        aid += 1
sql(f"SELECT setval('gradebook_assignments_assignment_id_seq', {aid - 1});")
ins('gradebook_grades', ['student_id', 'course_period_id', 'assignment_id', 'points', 'comment'], grade_rows)

# Attendance history ----------------------------------------------------------
past = [d_ for d_ in school_days if d_ < SIM_DATE and d_ >= dt.date(2027, 2, 1)]
att, done = [], []
for cp, (cid, short, pk, days, room, scale, roster) in sections.items():
    pid = PERIOD[pk]
    meets = lambda d_: 'MTWHF'[d_.weekday()] in days
    for d_ in past:
        if not meets(d_):
            continue
        done.append((TEACHER, d_.isoformat(), pid, 0))
        for s in roster:
            r = rnd.random()
            code = CODE_ABSENT if r < 0.03 else CODE_TARDY if r < 0.05 else CODE_PRESENT
            att.append((s, d_.isoformat(), pid, code, code, None, None, cp, Q3, None))
    # Today: periods 1, 2 and advisory already taken.
    if cp in (1, 2, 6):
        done.append((TEACHER, SIM_DATE.isoformat(), pid, 0))
        for s in roster:
            att.append((s, SIM_DATE.isoformat(), pid, CODE_PRESENT, CODE_PRESENT, None, None, cp, Q3, None))
# Office entered an excused absence today for Layla Ibrahim (all periods).
ibrahim = students[8][0]
for cp in (3,):
    att.append((ibrahim, SIM_DATE.isoformat(), PERIOD[sections[cp][2]], CODE_EXCUSED, None,
                'Medical appointment, note on file.', 'Y', cp, Q3, None))
ins('attendance_period', ['student_id', 'school_date', 'period_id', 'attendance_code', 'attendance_teacher_code', 'attendance_reason',
                          'admin', 'course_period_id', 'marking_period_id', 'comment'], att)
ins('attendance_completed', ['staff_id', 'school_date', 'period_id', 'table_name'], done)

# A portal note for the bell.
sql(f"""INSERT INTO portal_notes (school_id, syear, title, content, sort_order, published_user, start_date, end_date, published_profiles)
VALUES ({SCHOOL}, {SYEAR}, 'Q3 grades due 03/12', 'Final Q3 grades must be entered by Friday 03/12 at 3:00 PM.', 1, 1, '{SIM_DATE - dt.timedelta(3)}', '2027-03-12', ',teacher,');""")

# Families of the teacher's first 24 students: a home address and phone, two contacts.
# Own random generator: the data above stays the same as before.
frnd = random.Random(99)
MOMS = ['Maria', 'Jennifer', 'Aisha', 'Linda', 'Priya', 'Rachel', 'Elena', 'Grace', 'Nadia', 'Sarah']
DADS = ['James', 'Robert', 'Omar', 'David', 'Raj', 'Michael', 'Luis', 'Daniel', 'Samuel', 'Kevin']
person_id, address_id = 1, 1
for s_id, g, last, first, middle in students[:24]:
    phone = f'(907) 555-{frnd.randint(1000, 9999)}'
    ins('address', ['address_id', 'house_no', 'street', 'city', 'state', 'zipcode', 'phone'],
        [(address_id, frnd.randint(100, 4999), frnd.choice(['Birch St', 'Cushman St', 'Airport Way', 'Gaffney Rd', 'Noble St']), 'Fairbanks', 'AK', '99701', phone)])
    ins('students_join_address', ['student_id', 'address_id', 'residence', 'mailing'], [(s_id, address_id, 'Y', 'Y')])
    for relation, names in (('Mother', MOMS), ('Father', DADS)):
        ins('people', ['person_id', 'last_name', 'first_name'], [(person_id, last, frnd.choice(names))])
        ins('students_join_people', ['student_id', 'person_id', 'address_id', 'custody', 'emergency', 'student_relation'],
            [(s_id, person_id, address_id, 'Y', 'Y', relation)])
        ins('people_join_contacts', ['person_id', 'title', 'value'],
            [(person_id, 'Cell Phone', f'(907) 555-{frnd.randint(1000, 9999)}'),
             (person_id, 'Email', f'{relation.lower()}.{last.lower()}@mail.example')])
        person_id += 1
    address_id += 1
sql(f"SELECT setval('people_person_id_seq', {person_id - 1});")
sql(f"SELECT setval('address_address_id_seq', {address_id - 1});")

# Activate the Next plugin (its API answers only when active).
sql("""UPDATE config SET config_value = 'a:3:{s:23:"Content_Security_Policy";b:1;s:6:"Moodle";b:0;s:4:"Next";b:1;}'
WHERE title = 'PLUGINS' AND school_id = 0;""")

sql('COMMIT;')
print('\n'.join(out))
