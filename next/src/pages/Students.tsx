import { Fragment, useEffect, useMemo, useState } from 'react';
import {
  api,
  ApiError,
  type StudentClass,
  type StudentCourseBreakdown,
  type StudentGrades,
  type StudentProfile,
  type StudentSearch,
} from '../api';
import { Page } from '../App';
import { StudentGraduation } from '../components/Graduation';
import { Avatar, ContactList } from '../components/StudentCard';
import { SubjectIcon } from '../components/SubjectIcon';
import { lastFirst, md, mdy, pct, points } from '../format';
import { Icon } from '../icons';
import { href, navigate, replaceRoute } from '../router';

const AREA = 'Student Information';

/** "TH" -> "TTh": compact days. */
const shortDays = (days: string) => days.split('').map((c) => (c === 'H' ? 'Th' : c === 'S' ? 'Sa' : c === 'U' ? 'Su' : c)).join('');

const low = (p: number | null | undefined) => p !== null && p !== undefined && p < 70;

// ---------------------------------------------------------------------------
// Search
// ---------------------------------------------------------------------------

/**
 * Student lookup: name, username or student ID, grade level, active only or all.
 * Filters live in the address, so Back from a profile returns to the same list.
 */
export function StudentSearchPage({ q, grade, inactive }: { q: string; grade: number; inactive: boolean }) {
  const [text, setText] = useState(q);
  const [data, setData] = useState<StudentSearch | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    setError('');
    api
      .students(q, grade || undefined, inactive)
      .then((d) => live && setData(d))
      .catch(() => live && setError('Could not search students.'));
    return () => {
      live = false;
    };
  }, [q, grade, inactive]);

  const go = (next: { q?: string; grade?: number; inactive?: boolean }) => {
    const v = { q, grade, inactive, ...next };
    replaceRoute('/students', { q: v.q.trim() || undefined, grade: v.grade || undefined, inactive: v.inactive ? 1 : undefined });
  };

  // Search as you type, after a short pause.
  useEffect(() => {
    if (text.trim() === q.trim()) return;
    const t = window.setTimeout(() => go({ q: text }), 300);
    return () => window.clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [text]);

  return (
    <Page title="Student Search" area={AREA}>
      <div className="panel pad" style={{ marginBottom: 12 }}>
        <form
          className="gb-filters ms-filters"
          style={{ marginBottom: 0 }}
          onSubmit={(e) => {
            e.preventDefault();
            go({ q: text });
          }}
        >
          <div className="field">
            <label htmlFor="stq">Student</label>
            <div className="stu-q">
              <Icon name="search" size={20} color="#616161" />
              <input
                id="stq"
                className="input"
                type="search"
                placeholder="Last name, first name, username or ID"
                value={text}
                onChange={(e) => setText(e.target.value)}
                autoFocus
                autoComplete="off"
              />
            </div>
          </div>
          <div className="field">
            <label htmlFor="stg">Grade</label>
            <div className="select">
              <select id="stg" value={grade} onChange={(e) => go({ grade: Number(e.target.value) })} style={{ width: 160 }}>
                <option value={0}>All grades</option>
                {data?.gradeLevels.map((g) => (
                  <option key={g.id} value={g.id}>
                    {g.title}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field">
            <span className="lbl" id="stst">
              Status
            </span>
            <div className="seg" role="group" aria-labelledby="stst">
              <button type="button" aria-pressed={!inactive} onClick={() => go({ inactive: false })}>
                Active
              </button>
              <button type="button" aria-pressed={inactive} onClick={() => go({ inactive: true })}>
                All
              </button>
            </div>
          </div>
        </form>
      </div>

      {error && <div className="notice err">{error}</div>}
      {!data && !error && <div className="panel empty">Loading…</div>}
      {data && (
        <div className="panel">
          <table className="list stu-list">
            <thead>
              <tr>
                <th style={{ width: 52 }} aria-label="Photo" />
                <th>Student</th>
                <th>Grade</th>
                <th className="hide-sm">Student ID</th>
                <th className="hide-sm">Enrolled</th>
                <th className="hide-sm">Status</th>
              </tr>
            </thead>
            <tbody>
              {data.students.map((s) => (
                <tr key={s.studentId} className={s.active ? undefined : 'inactive'} onClick={() => navigate(`/students/${s.studentId}`)}>
                  <td>
                    <Avatar name={`${s.firstName} ${s.lastName}`} photo={s.photo} size={32} />
                  </td>
                  <td>
                    <a href={href(`/students/${s.studentId}`)} onClick={(e) => e.stopPropagation()}>
                      {lastFirst(s)}
                    </a>
                  </td>
                  <td>{s.grade}</td>
                  <td className="hide-sm mono">{s.studentId}</td>
                  <td className="hide-sm">
                    {mdy(s.start)}
                    {s.end && <> – {mdy(s.end)}</>}
                  </td>
                  <td className="hide-sm">{s.active ? 'Active' : <span className="muted">Inactive</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {data.students.length === 0 && <div className="empty">No students match.</div>}
          <div className="list-ftr">
            {data.total > data.students.length
              ? `Showing the first ${data.students.length} of ${data.total} students. Narrow the search to see others.`
              : `${data.total} ${data.total === 1 ? 'student' : 'students'}`}
          </div>
        </div>
      )}
    </Page>
  );
}

// ---------------------------------------------------------------------------
// Profile
// ---------------------------------------------------------------------------

type Tab = 'summary' | 'schedule' | 'grades' | 'graduation';

const TABS: [Tab, string][] = [
  ['summary', 'Summary'],
  ['schedule', 'Schedule'],
  ['grades', 'Grades'],
  ['graduation', 'Graduation'],
];

/** Student profile: header with identity, then Summary | Schedule | Grades | Graduation. */
export function StudentProfilePage({
  studentId,
  tab,
  mp,
  cp,
  all,
  plan,
}: {
  studentId: number;
  tab: string;
  mp?: number;
  cp?: number;
  all: boolean;
  /** Graduation: another plan to compare with. */
  plan?: number;
}) {
  const [data, setData] = useState<StudentProfile | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    api
      .studentProfile(studentId)
      .then((d) => live && setData(d))
      .catch((e) =>
        live && setError(e instanceof ApiError && e.code === 'student_not_found' ? 'This student is not enrolled in your school this school year.' : 'Could not load the student.'),
      );
    return () => {
      live = false;
    };
  }, [studentId]);

  if (error)
    return (
      <Page title="Student" area={AREA}>
        <div className="notice err">
          {error} <a href={href('/students')}>Back to Student Search</a>
        </div>
      </Page>
    );
  if (!data)
    return (
      <Page title="Student" area={AREA}>
        <div className="panel empty">Loading…</div>
      </Page>
    );

  const tabs = TABS.filter(([t]) => (t === 'schedule' ? data.schedule !== null : t === 'grades' || t === 'graduation' ? data.canGrades : true));
  const current: Tab = tabs.some(([t]) => t === tab) ? (tab as Tab) : 'summary';
  const name = lastFirst(data);

  return (
    <Page title="Student Profile" area={AREA}>
      <div className="panel stu-head">
        <div className="stu-id">
          <Avatar name={`${data.firstName} ${data.lastName}`} photo={data.photo} size={72} />
          <div>
            <div className="stu-name">
              {name}
              <span className={`stu-status${data.active ? '' : ' off'}`}>{data.active ? 'Active' : 'Inactive'}</span>
            </div>
            <dl className="stu-facts">
              <div>
                <dt>Student ID</dt>
                <dd className="mono">{data.studentId}</dd>
              </div>
              {data.gradeLevel && (
                <div>
                  <dt>Grade</dt>
                  <dd>{data.gradeLevel}</dd>
                </div>
              )}
              {data.enrollment?.start && (
                <div>
                  <dt>Enrolled</dt>
                  <dd>
                    {mdy(data.enrollment.start)}
                    {data.enrollment.end && ` – ${mdy(data.enrollment.end)}`}
                  </dd>
                </div>
              )}
              {data.username && (
                <div>
                  <dt>Username</dt>
                  <dd>{data.username}</dd>
                </div>
              )}
            </dl>
          </div>
          <span className="stu-actions">
            <a className="btn" href={href('/students')}>
              Student Search
            </a>
            <a className="btn" href={`/${data.classicUrl}`}>
              <Icon name="open" size={18} /> Open in RosarioSIS
            </a>
          </span>
        </div>
        <div className="tabs" role="tablist">
          {tabs.map(([t, label]) => (
            <button key={t} type="button" role="tab" aria-selected={current === t} onClick={() => navigate(`/students/${studentId}${t === 'summary' ? '' : `/${t}`}`)}>
              {label}
            </button>
          ))}
        </div>
      </div>

      {current === 'summary' && <Summary data={data} />}
      {current === 'schedule' && data.schedule && <Schedule classes={data.schedule} today={data.today} all={all} studentId={studentId} />}
      {current === 'grades' && <Grades key={mp ?? 0} studentId={studentId} mp={mp} cp={cp} />}
      {current === 'graduation' && <StudentGraduation studentId={studentId} plan={plan} />}
    </Page>
  );
}

function Summary({ data }: { data: StudentProfile }) {
  const e = data.enrollment;
  return (
    <div className="stu-grid">
      {e && (
        <section className="panel stu-box">
          <h2>Enrollment</h2>
          <dl className="kv">
            <dt>Status</dt>
            <dd>{data.active ? 'Active' : 'Inactive'}</dd>
            <dt>Grade</dt>
            <dd>{data.gradeLevel ?? <Blank />}</dd>
            <dt>Start date</dt>
            <dd>{e.start ? mdy(e.start) : <Blank />}</dd>
            <dt>Enrollment code</dt>
            <dd>{e.enrollmentCode ?? <Blank />}</dd>
            <dt>End date</dt>
            <dd>{e.end ? mdy(e.end) : <Blank />}</dd>
            <dt>Drop code</dt>
            <dd>{e.dropCode ?? <Blank />}</dd>
            <dt>Calendar</dt>
            <dd>{e.calendar ?? <Blank />}</dd>
            <dt>Username</dt>
            <dd>{data.username ?? <Blank />}</dd>
            <dt>Last login</dt>
            <dd>{data.lastLogin ? mdy(data.lastLogin.slice(0, 10)) : <Blank text="Never" />}</dd>
          </dl>
        </section>
      )}

      {data.categories.map((c) => (
        <section key={c.id} className="panel stu-box">
          <h2>{c.title}</h2>
          <dl className="kv">
            {c.fields.map((f) => (
              <Fragment key={f.id}>
                <dt>{f.title}</dt>
                <dd className={f.type === 'textarea' ? 'pre' : undefined}>{f.value === null ? <Blank /> : f.type === 'date' ? mdy(f.value) : f.value}</dd>
              </Fragment>
            ))}
          </dl>
        </section>
      ))}

      {data.addresses && (
        <section className="panel stu-box">
          <h2>Addresses</h2>
          {data.addresses.length === 0 && <p className="muted">No address on file.</p>}
          {data.addresses.map((a, i) => {
            const tags = [a.residence && 'Residence', a.mailingAddress && 'Mailing', a.busPickup && 'Bus pickup', a.busDropoff && 'Bus drop-off'].filter(Boolean);
            return (
              <div key={i} className="contact">
                <div>
                  {a.address && <div>{a.address}</div>}
                  <div>{[a.city, [a.state, a.zip].filter(Boolean).join(' ')].filter(Boolean).join(', ')}</div>
                </div>
                {a.phone && (
                  <div>
                    Phone <a href={`tel:${a.phone}`}>{a.phone}</a>
                  </div>
                )}
                {a.mailing && (
                  <div className="muted">
                    Mail to: {[a.mailing.address, a.mailing.city, [a.mailing.state, a.mailing.zip].filter(Boolean).join(' ')].filter(Boolean).join(', ')}
                  </div>
                )}
                {tags.length > 0 && (
                  <div className="tags" style={{ marginLeft: 0 }}>
                    {tags.map((t) => (
                      <span key={t as string}>{t}</span>
                    ))}
                  </div>
                )}
              </div>
            );
          })}
        </section>
      )}

      {data.contacts && (
        <section className="panel stu-box">
          <h2>Contacts</h2>
          <ContactList contacts={data.contacts} />
        </section>
      )}
    </div>
  );
}

function Blank({ text = '—' }: { text?: string }) {
  return <span className="muted">{text}</span>;
}

/** In the class on the date: scheduled then, and the class's term is running. */
function inClass(c: StudentClass, date: string): boolean {
  if (c.start && c.start > date) return false;
  if (c.end && c.end < date) return false;
  if (c.term && (c.term.startDate > date || c.term.endDate < date)) return false;
  return true;
}

function Schedule({ classes, today, all, studentId }: { classes: StudentClass[]; today: string; all: boolean; studentId: number }) {
  const shown = all ? classes : classes.filter((c) => inClass(c, today));
  const go = (full: boolean) => replaceRoute(`/students/${studentId}/schedule`, { all: full ? 1 : undefined });

  return (
    <div className="panel">
      <div className="stu-bar">
        <div className="seg" role="group" aria-label="Classes">
          <button type="button" aria-pressed={!all} onClick={() => go(false)}>
            Today
          </button>
          <button type="button" aria-pressed={all} onClick={() => go(true)}>
            Full year
          </button>
        </div>
        <span className="muted">{all ? 'Every class this school year, dropped ones included.' : `Classes on ${mdy(today)}.`}</span>
      </div>
      <table className="list stu-sched">
        <thead>
          <tr>
            <th>Per</th>
            <th>Course</th>
            <th className="hide-sm">Section</th>
            <th>Term</th>
            <th className="hide-sm">Days</th>
            <th>Room</th>
            <th>Teacher</th>
            {all && <th className="hide-sm">Dates</th>}
          </tr>
        </thead>
        <tbody>
          {shown.map((c, i) => {
            const dropped = c.end !== null && c.end < today;
            const done = !dropped && c.term !== null && c.term.endDate < today;
            const later = (c.start !== null && c.start > today) || (c.term !== null && c.term.startDate > today);
            return (
              <tr key={`${c.coursePeriodId}-${i}`} className={dropped ? 'dropped' : undefined}>
                <td>{c.meetings.map((m) => m.period).join(', ') || '—'}</td>
                <td>
                  <span className="with-icon">
                    <SubjectIcon courseTitle={c.courseTitle} subject={c.subject} size={18} />
                    {c.courseTitle}
                  </span>
                  {all && dropped && <span className="tag">Dropped {mdy(c.end)}</span>}
                  {all && done && <span className="tag">Completed</span>}
                  {all && later && <span className="tag">Starts {mdy(c.start && c.term && c.start > c.term.startDate ? c.start : c.term?.startDate ?? c.start)}</span>}
                </td>
                <td className="hide-sm mono">{c.sectionCode}</td>
                <td title={c.term?.title}>{c.term?.shortName || c.term?.title}</td>
                <td className="hide-sm">{[...new Set(c.meetings.map((m) => shortDays(m.days)))].join(' / ')}</td>
                <td>{c.room}</td>
                <td>{c.teacher}</td>
                {all && (
                  <td className="hide-sm">
                    {mdy(c.start)}
                    {c.end && <> – {mdy(c.end)}</>}
                  </td>
                )}
              </tr>
            );
          })}
        </tbody>
      </table>
      {shown.length === 0 && <div className="empty">{all ? 'No classes this school year.' : 'No classes today.'}</div>}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Grades
// ---------------------------------------------------------------------------

/**
 * Where the grades come from: the Student Profile (admins), or an intervention
 * (its team), which also has its own route and no report card.
 */
export interface GradesSource {
  grades: (mp?: number) => Promise<StudentGrades>;
  course: (cp: number, mp: number) => Promise<StudentCourseBreakdown>;
  route: string;
  reportCard: boolean;
  onLoad?: (data: StudentGrades) => void;
}

export function Grades({ studentId, mp, cp, source }: { studentId: number; mp?: number; cp?: number; source?: GradesSource }) {
  const [data, setData] = useState<StudentGrades | null>(null);
  const [error, setError] = useState('');
  const src: GradesSource = source ?? {
    grades: (m) => api.studentGrades(studentId, m),
    course: (c, m) => api.studentCourse(studentId, c, m),
    route: `/students/${studentId}/grades`,
    reportCard: true,
  };

  useEffect(() => {
    let live = true;
    src
      .grades(mp)
      .then((d) => {
        if (!live) return;
        setData(d);
        src.onLoad?.(d);
      })
      .catch(() => live && setError('Could not load grades.'));
    return () => {
      live = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [studentId, mp, src.route]);

  if (error) return <div className="notice err">{error}</div>;
  if (!data) return <div className="panel empty">Loading…</div>;

  const qid = data.markingPeriod.id;
  const go = (q: { mp?: number; cp?: number }) =>
    replaceRoute(src.route, {
      mp: q.mp ?? mp,
      cp: q.cp,
    });

  return (
    <>
      <div className="panel" style={{ marginBottom: 12 }}>
        <div className="stu-bar">
          <div className="seg" role="group" aria-label="Quarter">
            {data.markingPeriods.map((m) => (
              <button key={m.id} type="button" aria-pressed={m.id === qid} title={`${m.title}: ${mdy(m.startDate)} – ${mdy(m.endDate)}`} onClick={() => go({ mp: m.id })}>
                {m.shortName || m.title}
              </button>
            ))}
          </div>
          <span className="muted">
            {data.markingPeriod.title}
            {qid === data.currentMarkingPeriodId && ' (current)'}. Select a course to see its grade book.
          </span>
        </div>
        <table className="list stu-grades">
          <thead>
            <tr>
              <th style={{ width: 48 }}>Per</th>
              <th>Course</th>
              <th className="hide-sm">Teacher</th>
              <th className="num">Grade book</th>
              <th className="num">Posted {data.markingPeriod.shortName}</th>
              <th style={{ width: 36 }} aria-label="Details" />
            </tr>
          </thead>
          <tbody>
            {data.courses.map((c) => {
              const open = c.coursePeriodId === cp;
              return (
                <Fragment key={c.coursePeriodId}>
                  <tr className={`clickable${open ? ' open' : ''}`} onClick={() => go({ cp: open ? undefined : c.coursePeriodId })}>
                    <td>{c.period}</td>
                    <td>
                      <button type="button" className="stu-course" aria-expanded={open}>
                        <SubjectIcon courseTitle={c.courseTitle} subject={c.subject} size={18} />
                        {c.courseTitle}
                      </button>
                      <div className="muted only-sm">{c.teacher}</div>
                    </td>
                    <td className="hide-sm">{c.teacher}</td>
                    <td className={`num${low(c.percent) ? ' low' : ''}`}>
                      <Score letter={c.letter} percent={c.percent} showLetter={data.showLetter} showPercent={data.showPercent} />
                    </td>
                    <td className="num">
                      {c.posted ? <Score letter={c.posted.letter} percent={c.posted.percent} showLetter={data.showLetter} showPercent={data.showPercent} /> : <span className="muted">—</span>}
                    </td>
                    <td>
                      <Icon name={open ? 'chevD' : 'chevR'} size={22} color="#616161" />
                    </td>
                  </tr>
                  {open && (
                    <tr className="stu-break-row">
                      <td colSpan={6}>
                        <Breakdown key={`${c.coursePeriodId}-${qid}`} load={() => src.course(c.coursePeriodId, qid)} />
                      </td>
                    </tr>
                  )}
                </Fragment>
              );
            })}
          </tbody>
        </table>
        {data.courses.length === 0 && <div className="empty">No graded courses in {data.markingPeriod.title}.</div>}
      </div>

      {src.reportCard && <ReportCard data={data} />}
    </>
  );
}

function Score({ letter, percent, showLetter, showPercent }: { letter: string | null; percent: number | null; showLetter: boolean; showPercent: boolean }) {
  const l = showLetter ? letter : null;
  const p = showPercent ? percent : null;
  if (!l && (p === null || p === undefined)) return <span className="muted">—</span>;
  return (
    <>
      {l && <b>{l}</b>}
      {p !== null && p !== undefined && <span className={l ? 'muted pct' : undefined}>{pct(p)}</span>}
    </>
  );
}

const STATUS: Record<StudentCourseBreakdown['assignments'][number]['status'], string> = {
  graded: '',
  excused: 'Excused',
  missing: 'Missing',
  upcoming: 'Not due',
};

/** One course's grade book for the student: categories, then every assignment of the quarter. */
function Breakdown({ load }: { load: () => Promise<StudentCourseBreakdown> }) {
  const [data, setData] = useState<StudentCourseBreakdown | null>(null);
  const [error, setError] = useState('');
  const [category, setCategory] = useState(0);

  useEffect(() => {
    let live = true;
    load()
      .then((d) => live && setData(d))
      .catch(() => live && setError('Could not load this grade book.'));
    return () => {
      live = false;
    };
    // Keyed by course and quarter: loads once.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const types = useMemo(() => new Map((data?.types ?? []).map((t) => [t.id, t])), [data]);

  if (error) return <div className="notice err" style={{ margin: 0 }}>{error}</div>;
  if (!data) return <div className="loading">Loading…</div>;
  if (data.assignments.length === 0) return <div className="muted stu-break-empty">No assignments in this quarter's grade book yet.</div>;

  const shown = category ? data.assignments.filter((a) => a.typeId === category) : data.assignments;
  const missing = data.assignments.filter((a) => a.status === 'missing').length;

  return (
    <div className="stu-break">
      <div className="stu-break-head">
        <span>
          <b>{data.sectionCode}</b> · {data.teacher} · {data.weighted ? 'Weighted by category' : 'Total points'}
        </span>
        {missing > 0 && (
          <span className="stu-missing">
            {missing} missing {missing === 1 ? 'assignment' : 'assignments'} (counted as 0)
          </span>
        )}
      </div>

      <table className="list compact stu-cats">
        <thead>
          <tr>
            <th>Category</th>
            {data.weighted && <th className="num">Weight</th>}
            <th className="num">Points</th>
            <th className="num">Percent</th>
          </tr>
        </thead>
        <tbody>
          {data.types.map((t) => (
            <tr key={t.id} className={`clickable${category === t.id ? ' here' : ''}`} onClick={() => setCategory(category === t.id ? 0 : t.id)} title="Show only this category's assignments">
              <td>
                <span className="cat-dot" style={{ background: t.color || '#9e9e9e' }} />
                {t.title}
              </td>
              {data.weighted && <td className="num">{t.weight !== null ? `${Number((t.weight * 100).toFixed(2))}%` : '—'}</td>}
              <td className="num">{t.points ? `${points(t.points.earned)} / ${points(t.points.possible)}` : '—'}</td>
              <td className={`num${low(t.percent) ? ' low' : ''}`}>{t.percent !== null ? pct(t.percent) : <span className="muted">—</span>}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th>Total</th>
            {data.weighted && <th />}
            <th className="num">{data.total.points ? `${points(data.total.points.earned)} / ${points(data.total.points.possible)}` : '—'}</th>
            <th className={`num${low(data.total.percent) ? ' low' : ''}`}>
              <Score letter={data.total.letter} percent={data.total.percent} showLetter={data.showLetter} showPercent={data.showPercent} />
            </th>
          </tr>
        </tfoot>
      </table>

      <table className="list compact stu-asg">
        <thead>
          <tr>
            <th>Due</th>
            <th>Assignment</th>
            <th className="hide-sm">Category</th>
            <th className="num">Score</th>
            <th className="num">%</th>
            {data.showLetter && <th className="num hide-sm">Letter</th>}
            {data.weightAssignments && <th className="num hide-sm">Weight</th>}
            <th className="hide-sm">Comment</th>
          </tr>
        </thead>
        <tbody>
          {shown.map((a) => {
            const t = types.get(a.typeId);
            const p = a.points !== null && a.points >= 0 && a.possible > 0 ? (100 * a.points) / a.possible : null;
            return (
              <tr key={a.id} className={a.status}>
                <td className="nowrap" title={a.dueDate ? mdy(a.dueDate) : undefined}>{a.dueDate ? md(a.dueDate) : <span className="muted">—</span>}</td>
                <td>
                  {a.title}
                  {STATUS[a.status] && <span className={`asg-status ${a.status}`}>{STATUS[a.status]}</span>}
                  <div className="muted only-sm">{t?.title}</div>
                  {a.comment && <div className="stu-comment only-sm">{a.comment}</div>}
                </td>
                <td className="hide-sm">
                  <span className="cat-dot" style={{ background: t?.color || '#9e9e9e' }} />
                  {t?.title}
                </td>
                <td className="num nowrap">
                  {a.status === 'missing' ? <b className="low">0</b> : a.points === null ? <span className="muted">—</span> : points(a.points)}
                  <span className="muted"> / {points(a.possible)}</span>
                </td>
                <td className={`num${a.status === 'missing' || low(p) ? ' low' : ''}`}>{a.possible === 0 ? 'E/C' : p !== null ? pct(p) : a.status === 'missing' ? pct(0) : ''}</td>
                {data.showLetter && <td className="num hide-sm">{a.letter ?? ''}</td>}
                {data.weightAssignments && <td className="num hide-sm">{a.weight ?? ''}</td>}
                <td className="stu-comment hide-sm">{a.comment}</td>
              </tr>
            );
          })}
        </tbody>
      </table>
      {category > 0 && (
        <button type="button" className="linkish" onClick={() => setCategory(0)}>
          Show all categories
        </button>
      )}
    </div>
  );
}

/** Posted grades of the school year: one row per course, one column per marking period. */
function ReportCard({ data }: { data: StudentGrades }) {
  const rc = data.reportCard;
  return (
    <div className="panel">
      <div className="stu-bar">
        <b>Report card grades</b>
        <span className="muted">Grades teachers posted, by marking period.</span>
      </div>
      {rc.courses.length === 0 ? (
        <div className="empty">No grades posted this school year yet.</div>
      ) : (
        <div className="stu-rc-wrap">
          <table className="list stu-rc">
            <thead>
              <tr>
                <th>Course</th>
                {rc.markingPeriods.map((m) => (
                  <th key={m.id} className={`num${m.type !== 'QTR' ? ' term' : ''}`} title={m.title}>
                    {m.shortName || m.title}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {rc.courses.map((c, i) => (
                <tr key={c.coursePeriodId ?? `t${i}`}>
                  <td>
                    {c.courseTitle}
                    {c.teacher && <div className="muted">{c.teacher}</div>}
                  </td>
                  {rc.markingPeriods.map((m) => {
                    const g = c.grades[m.id];
                    return (
                      <td key={m.id} className={`num${m.type !== 'QTR' ? ' term' : ''}${g && low(g.percent) ? ' low' : ''}`} title={g?.comment || undefined}>
                        {g ? <Score letter={g.letter} percent={g.percent} showLetter={data.showLetter} showPercent={data.showPercent} /> : <span className="muted">—</span>}
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
