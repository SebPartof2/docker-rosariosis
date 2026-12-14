import { Fragment, useEffect, useMemo, useState } from 'react';
import { api, classicUrl, type MasterSchedule, type MasterSection, type MsSection, type MsTeacher } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { NewSectionDialog } from '../components/NewSectionDialog';
import { SubjectIcon } from '../components/SubjectIcon';
import { lastFirst, mdy, meetingDays } from '../format';
import { Icon } from '../icons';
import { subjectColor } from '../components/SubjectIcon';
import { departmentsLabel } from '../planChecks';
import { navigate } from '../router';

type Rows = 'teachers' | 'rooms' | 'courses';


const EVERY_DAY = 'MTWHF';
/** "TH" -> "TTh", "MWF" -> "MWF": compact days for a grid cell. */
const shortDays = (days: string) => days.split('').map((c) => (c === 'H' ? 'Th' : c === 'S' ? 'Sa' : c === 'U' ? 'Su' : c)).join('');

const teacherName = (t: MsTeacher | undefined) => (t ? `${t.lastName}, ${t.firstName}` : 'No teacher');
const teacherShort = (t: MsTeacher | undefined) => (t ? [t.title, t.lastName].filter(Boolean).join(' ') : 'No teacher');

/** Two sections clash when they meet on a common day during overlapping terms. */
function clash(a: MsSection, b: MsSection, periodId: number): boolean {
  if (a.term.startDate > b.term.endDate || b.term.startDate > a.term.endDate) return false;
  const da = a.meetings.filter((m) => m.periodId === periodId).map((m) => m.days).join('');
  const db = b.meetings.filter((m) => m.periodId === periodId).map((m) => m.days).join('');
  return [...da].some((d) => db.includes(d));
}

interface Row {
  key: string;
  label: string;
  sub: string;
  /** sub is the teacher's departments; subTitle their full names. */
  dept?: boolean;
  subTitle?: string;
  sections: MsSection[];
}

/**
 * Master schedule: one row per teacher (or room, or course), one column per period.
 * Read-only; a section opens a side panel with its details and roster.
 */
export function MasterSchedulePage({ mp, rows: rowsParam, subject: subjectParam }: { mp?: number; rows?: string; subject?: number }) {
  const [data, setData] = useState<MasterSchedule | null>(null);
  const [error, setError] = useState('');
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState<number | null>(null);
  const [newSection, setNewSection] = useState<{ teacherId?: number; periodId?: number } | null>(null);
  const [version, setVersion] = useState(0);
  const rows: Rows = rowsParam === 'rooms' || rowsParam === 'courses' ? rowsParam : 'teachers';
  const subjectId = subjectParam ?? 0;

  useEffect(() => {
    let live = true;
    api
      .masterSchedule(mp)
      .then((d) => live && setData(d))
      .catch(() => live && setError('Could not load the master schedule.'));
    return () => {
      live = false;
    };
  }, [mp, version]);

  const go = (q: { mp?: number; rows?: Rows; subject?: number }) => {
    const next = { mp: mp, rows, subject: subjectId || undefined, ...q };
    navigate('/', {
      mp: next.mp && data && next.mp !== data.terms.find((t) => t.current && t.type === 'QTR')?.id ? next.mp : undefined,
      rows: next.rows === 'teachers' ? undefined : next.rows,
      subject: next.subject || undefined,
    });
  };

  const teachers = useMemo(() => new Map((data?.teachers ?? []).map((t) => [t.staffId, t])), [data]);

  // Columns: periods that have a section this term, in bell order.
  const periods = useMemo(() => {
    if (!data) return [];
    const used = new Set(data.sections.flatMap((s) => s.meetings.map((m) => m.periodId)));
    return data.periods.filter((p) => used.has(p.periodId));
  }, [data]);

  const visible = useMemo(() => {
    if (!data) return [];
    const q = query.trim().toLowerCase();
    return data.sections.filter((s) => {
      if (subjectId && s.subjectId !== subjectId) return false;
      if (!q) return true;
      const t = teachers.get(s.teacherId);
      const t2 = s.secondaryTeacherId ? teachers.get(s.secondaryTeacherId) : undefined;
      return [s.courseTitle, s.sectionCode, s.room ?? '', t?.firstName, t?.lastName, t2?.lastName, departmentsLabel(t, true), departmentsLabel(t2, true)]
        .some((v) => v && v.toLowerCase().includes(q));
    });
  }, [data, query, subjectId, teachers]);

  const grid: Row[] = useMemo(() => {
    const map = new Map<string, Row>();
    const add = (key: string, label: string, s: MsSection) => {
      if (!map.has(key)) map.set(key, { key, label, sub: '', sections: [] });
      map.get(key)!.sections.push(s);
    };
    for (const s of visible) {
      if (rows === 'teachers') {
        add(`t${s.teacherId}`, teacherName(teachers.get(s.teacherId)), s);
        if (s.secondaryTeacherId) add(`t${s.secondaryTeacherId}`, teacherName(teachers.get(s.secondaryTeacherId)), s);
      } else if (rows === 'rooms') add(`r${s.room ?? ''}`, s.room ? s.room : 'No room', s);
      else add(`c${s.courseId}`, s.courseTitle, s);
    }
    const out = [...map.values()];
    for (const r of out) {
      const teacher = rows === 'teachers' ? teachers.get(Number(r.key.slice(1))) : undefined;
      const depts = departmentsLabel(teacher, true);
      if (rows === 'courses') r.sub = r.sections[0].subject;
      else if (depts) {
        r.sub = depts;
        r.subTitle = depts;
        r.dept = true;
      }
      else {
        // Most-taught subject first.
        const count = new Map<string, number>();
        for (const s of r.sections) if (s.subject) count.set(s.subject, (count.get(s.subject) ?? 0) + 1);
        const subjects = [...count.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).map(([t]) => t);
        r.sub = subjects.slice(0, 2).join(', ') + (subjects.length > 2 ? ` +${subjects.length - 2}` : '');
      }
    }
    return out.sort((a, b) => (a.label === 'No room' ? 1 : b.label === 'No room' ? -1 : a.label.localeCompare(b.label, undefined, { numeric: true })));
  }, [visible, rows, teachers]);

  if (error) return <Page title="Master Schedule" area="Scheduling"><div className="panel empty">{error}</div></Page>;
  if (!data) return <Page title="Master Schedule" area="Scheduling"><div className="panel empty">Loading…</div></Page>;

  const seats = visible.reduce((n, s) => n + s.filledSeats, 0);
  const capacity = visible.reduce((n, s) => n + (s.totalSeats ?? 0), 0);
  const conflictCells = new Set<string>();
  if (rows !== 'courses')
    for (const r of grid)
      for (const p of periods) {
        const here = r.sections.filter((s) => s.meetings.some((m) => m.periodId === p.periodId));
        if (here.some((a, i) => here.slice(i + 1).some((b) => clash(a, b, p.periodId)))) conflictCells.add(`${r.key}:${p.periodId}`);
      }

  const rowNoun = rows === 'teachers' ? 'Teacher' : rows === 'rooms' ? 'Room' : 'Course';
  const groups: [string, string][] = [['FY', 'Full year'], ['SEM', 'Semesters'], ['QTR', 'Quarters']];

  return (
    <Page title="Master Schedule" area="Scheduling">
      <div className="panel pad" style={{ marginBottom: 12 }}>
        <div className="gb-filters ms-filters">
          <div className="field">
            <label htmlFor="msterm">Term</label>
            <div className="select">
              <select id="msterm" value={data.term.id} onChange={(e) => go({ mp: Number(e.target.value) })} style={{ width: 200 }}>
                {groups.map(([type, label]) => (
                  <optgroup key={type} label={label}>
                    {data.terms.filter((t) => t.type === type).map((t) => (
                      <option key={t.id} value={t.id}>
                        {t.title}
                        {t.current ? ' (current)' : ''}
                      </option>
                    ))}
                  </optgroup>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field">
            <label htmlFor="mssub">Subject</label>
            <div className="select">
              <select id="mssub" value={subjectId} onChange={(e) => go({ subject: Number(e.target.value) })} style={{ width: 220 }}>
                <option value={0}>All subjects</option>
                {data.subjects.map((s) => (
                  <option key={s.subjectId} value={s.subjectId}>
                    {s.title}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field">
            <span className="lbl" id="msrows">Rows</span>
            <div className="seg" role="group" aria-labelledby="msrows">
              {(['teachers', 'rooms', 'courses'] as Rows[]).map((r) => (
                <button key={r} aria-pressed={rows === r} onClick={() => go({ rows: r })}>
                  {r[0].toUpperCase() + r.slice(1)}
                </button>
              ))}
            </div>
          </div>
          <div className="field">
            <label htmlFor="msq">Find</label>
            <input id="msq" className="input" type="search" placeholder="Teacher, course, room" value={query} onChange={(e) => setQuery(e.target.value)} style={{ width: 220 }} />
          </div>
          <div className="field ms-new">
            <button type="button" className="btn" onClick={() => setNewSection({})}>
              New section
            </button>
          </div>
        </div>
        <div className="ms-summary">
          <span>
            <b>{visible.length}</b> sections
          </span>
          <span>
            <b>{new Set(visible.flatMap((s) => [s.teacherId, s.secondaryTeacherId].filter(Boolean))).size}</b> teachers
          </span>
          <span>
            <b>{seats.toLocaleString()}</b> of {capacity.toLocaleString()} seats filled
          </span>
          <span className="muted">
            {data.term.title}: {mdy(data.term.startDate)} – {mdy(data.term.endDate)}
          </span>
          {conflictCells.size > 0 && (
            <span className="ms-conflict-note">
              <span className="swatch" /> {conflictCells.size} double-booked {conflictCells.size === 1 ? 'slot' : 'slots'}
            </span>
          )}
        </div>
      </div>

      {grid.length === 0 ? (
        <div className="panel empty">No sections match.</div>
      ) : (
        <div className="panel ms-wrap">
          <table className="ms" style={{ "--cols": periods.length } as React.CSSProperties}>
            <thead>
              <tr>
                <th className="ms-corner" scope="col">
                  {rowNoun} <span className="muted">({grid.length})</span>
                </th>
                {periods.map((p) => (
                  <th key={p.periodId} scope="col">
                    <span className="ms-per">{p.shortName || p.title}</span>
                    <span className="ms-pertitle">{p.title}</span>
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {grid.map((r) => (
                <tr key={r.key}>
                  <th scope="row" className="ms-rowhdr">
                    <b>{r.label}</b>
                    <span className={r.dept ? 'ms-dept' : undefined} title={r.subTitle}>
                      {r.sub}
                    </span>
                  </th>
                  {periods.map((p) => {
                    const here = r.sections.filter((s) => s.meetings.some((m) => m.periodId === p.periodId));
                    const conflict = conflictCells.has(`${r.key}:${p.periodId}`);
                    const addable = rows === 'teachers' && here.length === 0 && r.key.startsWith('t');
                    return (
                      <td
                        key={p.periodId}
                        className={conflict ? 'conflict' : addable ? 'ms-empty' : undefined}
                        title={conflict ? 'Double-booked: these sections meet at the same time' : addable ? 'New section here' : undefined}
                        onClick={addable ? () => setNewSection({ teacherId: Number(r.key.slice(1)), periodId: p.periodId }) : undefined}
                      >
                        {here.map((s) => (
                          <Chip key={s.coursePeriodId} s={s} rows={rows} periodId={p.periodId} teachers={teachers} rowKey={r.key} onOpen={() => setOpen(s.coursePeriodId)} />
                        ))}
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr>
                <th scope="row" className="ms-rowhdr">
                  <b>Sections</b>
                  <span>Students / seats</span>
                </th>
                {periods.map((p) => {
                  const here = visible.filter((s) => s.meetings.some((m) => m.periodId === p.periodId));
                  return (
                    <td key={p.periodId}>
                      <b>{here.length}</b>
                      <span>
                        {here.reduce((n, s) => n + s.filledSeats, 0)} / {here.reduce((n, s) => n + (s.totalSeats ?? 0), 0)}
                      </span>
                    </td>
                  );
                })}
              </tr>
            </tfoot>
          </table>
        </div>
      )}

      {open && <SectionPanel coursePeriodId={open} mp={data.term.id} teachersById={teachers} onClose={() => setOpen(null)} />}
      {newSection && (
        <NewSectionDialog
          schedule={data}
          teacherId={newSection.teacherId}
          periodId={newSection.periodId}
          onClose={() => setNewSection(null)}
          onCreated={(cp) => {
            setNewSection(null);
            setVersion((v) => v + 1);
            setOpen(cp);
          }}
        />
      )}
    </Page>
  );
}

function Chip({
  s,
  rows,
  periodId,
  teachers,
  rowKey,
  onOpen,
}: {
  s: MsSection;
  rows: Rows;
  periodId: number;
  teachers: Map<number, MsTeacher>;
  rowKey: string;
  onOpen: () => void;
}) {
  const days = s.meetings.filter((m) => m.periodId === periodId).map((m) => m.days).join('');
  const full = s.totalSeats !== null && s.filledSeats >= s.totalSeats;
  const ratio = s.totalSeats ? Math.min(1, s.filledSeats / s.totalSeats) : 0;
  const coTeacher = rows === 'teachers' && s.secondaryTeacherId !== null && rowKey === `t${s.secondaryTeacherId}`;
  const teacher = teacherShort(teachers.get(s.teacherId));
  const line2 =
    rows === 'teachers'
      ? [s.sectionCode, s.room && `Rm ${s.room}`].filter(Boolean).join(' · ')
      : rows === 'rooms'
        ? `${teacher} · ${s.sectionCode}`
        : [teacher, s.room && `Rm ${s.room}`].filter(Boolean).join(' · ');
  return (
    <button className="ms-chip" style={{ borderLeftColor: subjectColor(s.subjectId) }} onClick={onOpen} title={`${s.courseTitle} ${s.sectionCode}`}>
      <span className="ms-chip-title">
        <SubjectIcon courseTitle={s.courseTitle} subject={s.subject} size={14} />
        <span>{s.courseTitle}</span>
      </span>
      <span className="ms-chip-sub">{line2}</span>
      <span className="ms-chip-meta">
        <span className={`ms-seats${full ? ' full' : ''}`}>
          {s.filledSeats}
          {s.totalSeats !== null && `/${s.totalSeats}`}
        </span>
        {s.totalSeats !== null && (
          <span className="ms-bar" aria-hidden="true">
            <span style={{ width: `${ratio * 100}%`, background: full ? '#c62828' : ratio >= 0.9 ? '#e08a00' : '#5b8c2a' }} />
          </span>
        )}
        {s.term.type !== 'FY' && <span className="ms-tag">{s.term.shortName}</span>}
        {days && days !== EVERY_DAY && <span className="ms-tag">{shortDays(days)}</span>}
        {coTeacher && <span className="ms-tag">Co-teach</span>}
      </span>
    </button>
  );
}

function SectionPanel({
  coursePeriodId,
  mp,
  teachersById,
  onClose,
}: {
  coursePeriodId: number;
  mp: number;
  teachersById: Map<number, MsTeacher>;
  onClose: () => void;
}) {
  const [d, setD] = useState<MasterSection | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    setD(null);
    api
      .masterSection(coursePeriodId, mp)
      .then((x) => live && setD(x))
      .catch(() => live && setError('Could not load this section.'));
    return () => {
      live = false;
    };
  }, [coursePeriodId, mp]);

  const s = d?.section;
  const periodTitle = (id: number) => d?.periods.find((p) => p.periodId === id)?.title ?? `Period ${id}`;
  const teacherList = d?.teachers ?? [];
  const main = s ? teacherList.find((t) => t.staffId === s.teacherId) ?? teachersById.get(s.teacherId) : undefined;
  const second = s?.secondaryTeacherId ? teacherList.find((t) => t.staffId === s.secondaryTeacherId) : undefined;

  return (
    <Dialog side title="Section" onClose={onClose} width={460}>
      {error && <p className="muted">{error}</p>}
      {!d && !error && <p className="muted">Loading…</p>}
      {s && d && (
        <div className="ms-panel">
          <div className="ms-panel-hdr">
            <span className="tile-art" style={{ background: subjectColor(s.subjectId), width: 52, height: 52, margin: 0 }}>
              <SubjectIcon courseTitle={s.courseTitle} subject={s.subject} size={28} />
            </span>
            <div>
              <h2>{s.courseTitle}</h2>
              <span className="muted">
                {s.sectionCode} · {s.subject}
              </span>
            </div>
          </div>

          <dl className="ms-facts">
            <dt>Teacher</dt>
            <dd>
              <TeacherLine t={main} />
              {second && (
                <div>
                  <TeacherLine t={second} /> <span className="muted">(secondary)</span>
                </div>
              )}
            </dd>
            <dt>Meets</dt>
            <dd>
              {s.meetings.length === 0
                ? 'No periods set'
                : s.meetings.map((m, i) => (
                    <div key={i}>
                      {periodTitle(m.periodId)} · {meetingDays(m.days)}
                    </div>
                  ))}
            </dd>
            <dt>Room</dt>
            <dd>{s.room || <span className="muted">None</span>}</dd>
            <dt>Term</dt>
            <dd>
              {s.term.title} <span className="muted">({mdy(s.term.startDate)} – {mdy(s.term.endDate)})</span>
            </dd>
            <dt>Seats</dt>
            <dd>
              {s.filledSeats}
              {s.totalSeats !== null ? ` of ${s.totalSeats} filled` : ' students (no seat limit)'}{' '}
              <span className="muted">on {mdy(s.seatsDate)}</span>
            </dd>
            {s.credits !== null && (
              <>
                <dt>Credits</dt>
                <dd>{s.credits}</dd>
              </>
            )}
            <dt>Takes</dt>
            <dd>{[s.takesAttendance && 'Attendance', s.hasGrades && 'Grades'].filter(Boolean).join(', ') || <span className="muted">No attendance or grades</span>}</dd>
            {s.genderRestriction && (
              <>
                <dt>Restricted to</dt>
                <dd>{s.genderRestriction === 'M' ? 'Male students' : s.genderRestriction === 'F' ? 'Female students' : s.genderRestriction}</dd>
              </>
            )}
          </dl>

          <a className="btn" href={`/${d.classicUrl}`}>
            <Icon name="open" size={18} color="#616161" /> Edit in RosarioSIS
          </a>

          {d.canSeeStudents && (
            <section>
              <h3>Students ({d.students.length})</h3>
              {d.students.length === 0 ? (
                <p className="muted">No students scheduled on {mdy(s.seatsDate)}.</p>
              ) : (
                <table className="list compact">
                  <tbody>
                    {d.students.map((st, i) => (
                      <tr key={st.studentId}>
                        <td className="muted" style={{ width: 28 }}>
                          {i + 1}
                        </td>
                        <td>
                          <a href={classicUrl('Students/Student.php', { student_id: st.studentId })}>{lastFirst(st)}</a>
                        </td>
                        <td style={{ width: 40 }}>{st.grade}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </section>
          )}
        </div>
      )}
    </Dialog>
  );
}

function TeacherLine({ t }: { t: MsTeacher | undefined }) {
  if (!t) return <span className="muted">No teacher</span>;
  return (
    <Fragment>
      {[t.title, t.firstName, t.lastName].filter(Boolean).join(' ')}
      {t.email && (
        <>
          {' · '}
          <a href={`mailto:${t.email}`}>{t.email}</a>
        </>
      )}
    </Fragment>
  );
}
