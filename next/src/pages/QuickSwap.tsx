import { useEffect, useRef, useState } from 'react';
import { api, ApiError, type StudentListItem, type SwapOption, type SwapOptions, type SwapSection, type SwapStudent } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { Avatar } from '../components/StudentCard';
import { SubjectIcon } from '../components/SubjectIcon';
import { dayMdy, lastFirst, mdy, meetingDays } from '../format';
import { Icon } from '../icons';
import { href, replaceRoute } from '../router';

const AREA = 'Scheduling';

type Picked = { cls: SwapStudent['classes'][number]; periodId: number };

/**
 * Quick Swap: pick a student, select a class in one of their periods, set the
 * switch date, then pick another section that meets that period.
 */
export function QuickSwapPage({ studentId }: { studentId?: number }) {
  const [data, setData] = useState<SwapStudent | null>(null);
  const [error, setError] = useState('');
  const [picked, setPicked] = useState<Picked | null>(null);
  const [done, setDone] = useState('');
  const [reload, setReload] = useState(0);

  useEffect(() => {
    setData(null);
    setError('');
    if (!studentId) return;
    let live = true;
    api
      .quickSwapStudent(studentId)
      .then((d) => live && setData(d))
      .catch((e) =>
        live && setError(e instanceof ApiError && e.code === 'student_not_found' ? 'This student is not enrolled in the school this year.' : e instanceof ApiError && e.code === 'not_allowed' ? 'You do not have access to Scheduling > Schedule.' : 'Could not load the student.'),
      );
    return () => {
      live = false;
    };
  }, [studentId, reload]);

  // A new student: forget the last swap's message.
  useEffect(() => setDone(''), [studentId]);

  return (
    <Page title="Quick Swap" area={AREA}>
      <div className="panel pad" style={{ marginBottom: 12 }}>
        <StudentPicker student={data?.student ?? null} studentId={studentId} />
      </div>

      {done && (
        <div className="notice ok" role="status">
          <Icon name="check" size={20} /> {done}
        </div>
      )}
      {error && <div className="notice err">{error}</div>}
      {studentId && !data && !error && <div className="panel empty">Loading…</div>}
      {data && <PeriodTable data={data} onPick={(p) => setPicked(p)} />}

      {data && picked && (
        <SwapDialog
          data={data}
          picked={picked}
          onClose={() => setPicked(null)}
          onDone={(message) => {
            setPicked(null);
            setDone(message);
            setReload((n) => n + 1);
          }}
        />
      )}
    </Page>
  );
}

/** Find a student by name or ID; the chosen one goes in the address. */
function StudentPicker({ student, studentId }: { student: SwapStudent['student'] | null; studentId?: number }) {
  const [text, setText] = useState('');
  const [results, setResults] = useState<StudentListItem[] | null>(null);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const q = text.trim();
    if (!q) {
      setResults(null);
      return;
    }
    let live = true;
    const t = window.setTimeout(() => {
      api
        .students(q, undefined, true)
        .then((d) => {
          if (!live) return;
          setResults(d.students.slice(0, 12));
          setActive(0);
        })
        .catch(() => live && setResults([]));
    }, 250);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [text]);

  useEffect(() => {
    const close = (e: MouseEvent) => {
      if (box.current && !box.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);

  const choose = (id: number) => {
    setText('');
    setOpen(false);
    replaceRoute('/quick-swap', { student: id });
  };

  if (studentId && student)
    return (
      <div className="qs-who">
        <Avatar name={student.name} photo={student.photo} size={44} />
        <div>
          <b>
            <a href={href(`/students/${student.studentId}/schedule`)}>{student.lastFirst}</a>
          </b>
          <span className="muted">
            Student {student.studentId}
            {student.grade && <> · Grade {student.grade}</>}
            {!student.active && <> · Inactive</>}
          </span>
        </div>
        <button type="button" className="btn" onClick={() => replaceRoute('/quick-swap')}>
          Change student
        </button>
      </div>
    );

  return (
    <div className="field qs-find" ref={box}>
      <label htmlFor="qsq">Student</label>
      <div className="stu-q">
        <Icon name="search" size={20} color="#616161" />
        <input
          id="qsq"
          className="input"
          type="search"
          placeholder="Last name, first name or student ID"
          autoComplete="off"
          autoFocus
          value={text}
          role="combobox"
          aria-expanded={open && !!results}
          aria-controls="qs-results"
          onChange={(e) => {
            setText(e.target.value);
            setOpen(true);
          }}
          onFocus={() => setOpen(true)}
          onKeyDown={(e) => {
            if (!results?.length) return;
            if (e.key === 'ArrowDown') {
              e.preventDefault();
              setActive((a) => Math.min(a + 1, results.length - 1));
            } else if (e.key === 'ArrowUp') {
              e.preventDefault();
              setActive((a) => Math.max(a - 1, 0));
            } else if (e.key === 'Enter') {
              e.preventDefault();
              choose(results[active].studentId);
            }
          }}
        />
      </div>
      {open && results && (
        <ul className="qs-results" id="qs-results" role="listbox">
          {results.map((s, i) => (
            <li key={s.studentId} role="option" aria-selected={i === active}>
              <button type="button" className={i === active ? 'on' : undefined} onMouseEnter={() => setActive(i)} onClick={() => choose(s.studentId)}>
                <Avatar name={`${s.firstName} ${s.lastName}`} photo={s.photo} size={28} />
                <span>{lastFirst(s)}</span>
                <span className="muted">
                  {s.studentId}
                  {s.grade && <> · Gr {s.grade}</>}
                  {!s.active && <> · Inactive</>}
                </span>
              </button>
            </li>
          ))}
          {results.length === 0 && <li className="muted qs-none">No students match.</li>}
        </ul>
      )}
    </div>
  );
}

/** The student's periods, each with the classes in it; a class opens the swap. */
function PeriodTable({ data, onPick }: { data: SwapStudent; onPick: (p: Picked) => void }) {
  const byPeriod = new Map<number, SwapStudent['classes']>();
  for (const c of data.classes) for (const m of c.meetings) byPeriod.set(m.periodId, [...(byPeriod.get(m.periodId) ?? []), c]);
  const periods = data.periods.filter((p) => byPeriod.has(p.periodId) || !['FD', 'AM', 'PM'].includes(p.shortName));

  return (
    <div className="panel">
      <div className="stu-bar">
        <span className="muted">
          {data.canEdit
            ? 'Select a class to swap it for another section in the same period.'
            : 'You can look but not swap: you cannot edit Scheduling > Schedule.'}{' '}
          Classes from {mdy(data.today)} on.
        </span>
      </div>
      <table className="list qs-periods">
        <thead>
          <tr>
            <th style={{ width: 64 }}>Per</th>
            <th>Class</th>
          </tr>
        </thead>
        <tbody>
          {periods.map((p) => {
            const classes = byPeriod.get(p.periodId) ?? [];
            return (
              <tr key={p.periodId}>
                <td title={p.title}>
                  <b>{p.shortName}</b>
                </td>
                <td>
                  {classes.length === 0 && <span className="muted">—</span>}
                  <div className="qs-classes">
                    {classes.map((c) => {
                      const m = c.meetings.find((x) => x.periodId === p.periodId)!;
                      return (
                        <button
                          key={`${c.coursePeriodId}-${c.start}`}
                          type="button"
                          className="qs-class"
                          disabled={!data.canEdit}
                          onClick={() => onPick({ cls: c, periodId: p.periodId })}
                        >
                          <SubjectIcon courseTitle={c.courseTitle} subject={c.subject} size={20} />
                          <span className="qs-main">
                            <b>{c.courseTitle}</b>
                            <span className="muted">
                              <span className="mono">{c.sectionCode}</span> · {c.teacher}
                              {c.room && <> · Rm {c.room}</>} · {c.term.shortName} · {meetingDays(m.days)}
                            </span>
                          </span>
                          {c.start > data.today && <span className="tag">Starts {mdy(c.start)}</span>}
                          {c.end && <span className="tag">Until {mdy(c.end)}</span>}
                          {data.canEdit && <Icon name="swap" size={20} color="#1f6fb2" />}
                        </button>
                      );
                    })}
                  </div>
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
      {data.classes.length === 0 && <div className="empty">No classes from today on.</div>}
    </div>
  );
}

const ERRORS: Record<string, string> = {
  bad_date: 'Enter a valid date.',
  not_in_class: 'The student is not in this class on that date (dropped before it?).',
  class_over: "That date is after the class's term ends.",
  outside_year: 'That date is outside the school year.',
  term_not_running: "That section's term is not running on the switch date.",
  already_scheduled: 'The student is already in that section on the switch date.',
  not_allowed: 'You cannot edit Scheduling > Schedule.',
  section_not_found: 'That section no longer exists.',
  bad_period: 'That section no longer meets this period.',
};

const errorText = (e: unknown, fallback: string) => (e instanceof ApiError && e.code && ERRORS[e.code]) || fallback;

function sectionLine(s: SwapSection) {
  return `${s.courseTitle} (${s.sectionCode}, ${s.teacher})`;
}

/** Switch date, then the sections to swap to, then confirm. */
function SwapDialog({ data, picked, onClose, onDone }: { data: SwapStudent; picked: Picked; onClose: () => void; onDone: (message: string) => void }) {
  const { cls, periodId } = picked;
  const period = data.periods.find((p) => p.periodId === periodId);
  const [date, setDate] = useState(cls.start > data.today ? cls.start : data.today);
  const [options, setOptions] = useState<SwapOptions | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [choice, setChoice] = useState(0);
  const [filter, setFilter] = useState('');
  const [busy, setBusy] = useState(false);

  async function find(e?: React.FormEvent) {
    e?.preventDefault();
    setError('');
    setLoading(true);
    try {
      setOptions(await api.quickSwapOptions(data.student.studentId, cls.coursePeriodId, periodId, date));
      setChoice(0);
      setFilter('');
    } catch (err) {
      setError(errorText(err, 'Could not load the sections.'));
    } finally {
      setLoading(false);
    }
  }

  const chosen = options?.options.find((o) => o.coursePeriodId === choice) ?? null;

  async function swap() {
    if (!options || !chosen) return;
    setBusy(true);
    setError('');
    try {
      const r = await api.quickSwap({
        studentId: data.student.studentId,
        fromCoursePeriodId: cls.coursePeriodId,
        toCoursePeriodId: chosen.coursePeriodId,
        periodId,
        date: options.date,
      });
      const req =
        chosen.courseId === options.from.courseId
          ? ''
          : ` Request for ${options.from.courseTitle} ${r.requestRemoved ? 'removed' : 'was not there'}; ${chosen.courseTitle} ${r.requestAdded ? 'requested' : 'already requested'}.`;
      onDone(
        `${data.student.name}: ${r.removedOld ? `removed from ${options.from.courseTitle}` : `dropped ${options.from.courseTitle} on ${mdy(r.dropDate)}`}, in ${chosen.courseTitle} (${chosen.sectionCode}) from ${mdy(options.date)}.${req}`,
      );
    } catch (err) {
      setError(errorText(err, 'The swap did not go through. Nothing was changed.'));
      setBusy(false);
    }
  }

  const q = filter.trim().toLowerCase();
  const shown = options?.options.filter((o) => !q || `${o.courseTitle} ${o.sectionCode} ${o.teacher} ${o.subject}`.toLowerCase().includes(q)) ?? [];
  const same = shown.filter((o) => o.sameCourse);
  const subject = shown.filter((o) => !o.sameCourse && o.sameSubject);
  const other = shown.filter((o) => !o.sameCourse && !o.sameSubject);
  const warnings = chosen
    ? [
        chosen.full && `${chosen.sectionCode} is full (${chosen.seats?.filled}/${chosen.seats?.total} seats).`,
        ...chosen.conflicts.map((c) => `Meets at the same time as ${c}.`),
        chosen.inCourse && `The student already takes ${chosen.courseTitle} in another section.`,
        options && !options.enrolled && `The student is not enrolled in the school on ${mdy(options.date)}.`,
      ].filter(Boolean)
    : [];

  return (
    <Dialog
      title={`Swap ${cls.courseTitle} · Period ${period?.shortName ?? ''}`}
      onClose={onClose}
      width={720}
      footer={
        <>
          <span className="grow muted">{options ? `${options.options.length} ${options.options.length === 1 ? 'section meets' : 'sections meet'} period ${period?.shortName} on ${mdy(options.date)}` : ''}</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          {options && (
            <button type="button" className="btn primary" disabled={!chosen || chosen.scheduled || busy} onClick={swap}>
              {busy ? 'Swapping…' : warnings.length ? 'Swap anyway' : 'Swap'}
            </button>
          )}
        </>
      }
    >
      <div className="qs-from">
        <SubjectIcon courseTitle={cls.courseTitle} subject={cls.subject} size={22} />
        <div>
          <b>{data.student.name}</b> in <b>{cls.courseTitle}</b>
          <div className="muted">
            <span className="mono">{cls.sectionCode}</span> · {cls.teacher} · {cls.term.shortName} · since {mdy(cls.start)}
            {cls.end && <> · until {mdy(cls.end)}</>}
          </div>
        </div>
      </div>

      <form className="qs-date" onSubmit={find}>
        <div className="field">
          <label htmlFor="qsdate">Switch date</label>
          <input
            id="qsdate"
            type="date"
            className="input"
            value={date}
            required
            onChange={(e) => {
              setDate(e.target.value);
              setOptions(null);
              setChoice(0);
            }}
          />
        </div>
        <button type="submit" className="btn primary" disabled={!date || loading}>
          {loading ? 'Finding…' : options ? 'Find again' : 'Find sections'}
        </button>
        {date && <span className="muted">First day in the new section. The old one ends the day before.</span>}
      </form>

      {error && <div className="notice err">{error}</div>}

      {options && (
        <>
          {options.options.length > 8 && (
            <div className="stu-q qs-filter">
              <Icon name="search" size={18} color="#616161" />
              <input className="input" type="search" placeholder="Filter by course, section or teacher" value={filter} onChange={(e) => setFilter(e.target.value)} />
            </div>
          )}
          {options.options.length === 0 && <div className="empty">No other section meets period {period?.shortName} on {mdy(options.date)}.</div>}
          <div className="qs-opts" role="radiogroup" aria-label="Section to swap to">
            {same.length > 0 && <h3>Other sections of {options.from.courseTitle}</h3>}
            {same.map((o) => (
              <OptionRow key={o.coursePeriodId} o={o} periodId={periodId} checked={choice === o.coursePeriodId} onPick={setChoice} />
            ))}
            {subject.length > 0 && <h3>{options.from.subject ? `Other ${options.from.subject} courses` : 'Same subject'}</h3>}
            {subject.map((o) => (
              <OptionRow key={o.coursePeriodId} o={o} periodId={periodId} checked={choice === o.coursePeriodId} onPick={setChoice} />
            ))}
            {other.length > 0 && <h3>{same.length + subject.length > 0 ? 'Other subjects' : 'Other courses'} in period {period?.shortName}</h3>}
            {other.map((o) => (
              <OptionRow key={o.coursePeriodId} o={o} periodId={periodId} checked={choice === o.coursePeriodId} onPick={setChoice} />
            ))}
            {options.options.length > 0 && shown.length === 0 && <div className="empty">No section matches the filter.</div>}
          </div>

          {chosen && (
            <div className="qs-summary">
              <h3>This will</h3>
              <ul>
                <li>
                  {options.removesOld ? (
                    <>
                      Remove {sectionLine(options.from)}: the student would not have started it yet.
                    </>
                  ) : (
                    <>
                      Drop {sectionLine(options.from)}, last day <b>{dayMdy(options.dropDate)}</b>.
                    </>
                  )}
                </li>
                <li>
                  Enroll in {sectionLine(chosen)} from <b>{dayMdy(options.date)}</b>.
                </li>
                <li>
                  {chosen.courseId === options.from.courseId ? (
                    <>Keep the course request for {chosen.courseTitle}.</>
                  ) : (
                    <>
                      Remove the course request for {options.from.courseTitle} and request {chosen.courseTitle}.
                    </>
                  )}
                </li>
              </ul>
              {warnings.map((w) => (
                <div key={w as string} className="notice warn">
                  <Icon name="warn" size={18} /> {w}
                </div>
              ))}
            </div>
          )}
        </>
      )}
    </Dialog>
  );
}

function OptionRow({ o, periodId, checked, onPick }: { o: SwapOption; periodId: number; checked: boolean; onPick: (id: number) => void }) {
  const here = o.meetings.find((m) => m.periodId === periodId);
  const also = o.meetings.filter((m) => m.periodId !== periodId);
  return (
    <label className={`qs-opt${checked ? ' on' : ''}${o.scheduled ? ' off' : ''}`}>
      <input type="radio" name="qs-opt" checked={checked} disabled={o.scheduled} onChange={() => onPick(o.coursePeriodId)} />
      <SubjectIcon courseTitle={o.courseTitle} subject={o.subject} size={20} />
      <span className="qs-main">
        <b>
          {o.courseTitle} <span className="mono muted">{o.sectionCode}</span>
        </b>
        <span className="muted">
          {o.teacher}
          {o.room && <> · Rm {o.room}</>} · {o.term.shortName} · {here ? meetingDays(here.days) : ''}
          {also.length > 0 && <> · also meets {also.map((m) => m.period).join(', ')}</>}
        </span>
      </span>
      <span className="qs-flags">
        {o.scheduled && <span className="tag">Already in it</span>}
        {o.inCourse && <span className="tag">Takes this course</span>}
        {o.conflicts.length > 0 && <span className="tag warn" title={o.conflicts.join('\n')}>Conflict</span>}
        {o.seats && (
          <span className={`qs-seats${o.full ? ' full' : ''}`} title="Filled seats on the switch date / total seats">
            {o.seats.filled}/{o.seats.total}
          </span>
        )}
      </span>
    </label>
  );
}
