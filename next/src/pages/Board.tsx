import { useEffect, useMemo, useState } from 'react';
import { api, ApiError, type Board, type BoardSection, type BoardStudent } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { SubjectIcon } from '../components/SubjectIcon';
import { mdy } from '../format';
import { Icon } from '../icons';
import { href, setUnsaved } from '../router';

const AREA = 'Scheduling';

/** Where a student is now (on the board's date). */
type Place = { student: BoardStudent; from: number };

const ERRORS: Record<string, string> = {
  not_in_class: 'no longer in that section on that date',
  class_over: "that section's term ends before the date",
  outside_year: 'the date is outside the school year',
  term_not_running: "the new section's term is not running on that date",
  already_scheduled: 'already in the new section',
  section_not_found: 'a section no longer exists',
  bad_period: 'a section no longer meets this period',
  student_not_found: 'not enrolled this year',
};

const nameOf = (s: BoardStudent) => `${s.lastName}, ${s.firstName}`;

/**
 * Section Board: the sections of one period (Ohana by default). First the period's
 * courses; open one or more to see their sections side by side, then drag students
 * (or select them and use Move to) between sections. Moves stay pending until applied,
 * all on the board's date.
 */
export function BoardPage() {
  const [period, setPeriod] = useState(0);
  const [date, setDate] = useState('');
  const [data, setData] = useState<Board | null>(null);
  const [error, setError] = useState('');
  const [reload, setReload] = useState(0);
  // Open courses (drill-down); empty: the course list.
  const [open, setOpen] = useState<number[]>([]);
  // Pending moves: student → new section.
  const [moves, setMoves] = useState<Map<number, number>>(new Map());
  const [done, setDone] = useState('');
  const [review, setReview] = useState(false);

  useEffect(() => {
    let live = true;
    setError('');
    api
      .board(period || undefined, date || undefined)
      .then((d) => {
        if (!live) return;
        setData(d);
        setPeriod(d.periodId);
        setDate(d.date);
      })
      .catch((e) => live && setError(e instanceof ApiError && (e.code === 'not_allowed' || e.code === 'admins_only') ? 'You do not have access to Scheduling > Schedule.' : 'Could not load the board.'));
    return () => {
      live = false;
    };
  }, [period, date, reload]);

  useEffect(() => {
    setUnsaved(moves.size > 0);
    return () => setUnsaved(false);
  }, [moves]);

  const places = useMemo(() => {
    const m = new Map<number, Place>();
    for (const c of data?.courses ?? []) for (const s of c.sections) for (const st of s.students) m.set(st.studentId, { student: st, from: s.coursePeriodId });
    return m;
  }, [data]);

  const sections = useMemo(() => {
    const m = new Map<number, BoardSection & { courseTitle: string; courseId: number }>();
    for (const c of data?.courses ?? []) for (const s of c.sections) m.set(s.coursePeriodId, { ...s, courseTitle: c.title, courseId: c.courseId });
    return m;
  }, [data]);

  /** Students in a section with the pending moves applied. */
  const roster = (cp: number) => {
    const list: { student: BoardStudent; movedFrom?: number }[] = [];
    for (const p of places.values()) {
      const to = moves.get(p.student.studentId) ?? p.from;
      if (to === cp) list.push({ student: p.student, movedFrom: to !== p.from ? p.from : undefined });
    }
    return list.sort((a, b) => nameOf(a.student).localeCompare(nameOf(b.student)));
  };

  const move = (ids: number[], to: number) => {
    setDone('');
    setMoves((old) => {
      const m = new Map(old);
      for (const id of ids) {
        const p = places.get(id);
        if (!p) continue;
        if (p.from === to) m.delete(id);
        else m.set(id, to);
      }
      return m;
    });
  };

  const discardFirst = () => !moves.size || window.confirm(`Discard ${moves.size} pending ${moves.size === 1 ? 'move' : 'moves'}?`);

  const period_ = data?.periods.find((p) => p.periodId === data.periodId);
  const periodName = period_ ? (period_.title === period_.shortName ? period_.title : `${period_.title} (${period_.shortName})`) : '';
  const openCourses = (data?.courses ?? []).filter((c) => open.includes(c.courseId));

  return (
    <Page title="Section Board" area={AREA}>
      <div className="panel bd-bar">
        <div className="field">
          <label htmlFor="bdp">Period</label>
          <span className="select">
            <select
              id="bdp"
              value={period}
              onChange={(e) => {
                if (!discardFirst()) return;
                setMoves(new Map());
                setOpen([]);
                setPeriod(Number(e.target.value));
              }}
            >
              {data?.periods.map((p) => (
                <option key={p.periodId} value={p.periodId}>
                  {p.title === p.shortName ? p.title : `${p.shortName} · ${p.title}`}
                </option>
              ))}
            </select>
            <Icon name="dropdown" size={24} />
          </span>
        </div>
        <div className="field">
          <label htmlFor="bdd">Date</label>
          <input
            id="bdd"
            type="date"
            className="input"
            value={date}
            required
            onChange={(e) => {
              if (!e.target.value || !discardFirst()) return;
              setMoves(new Map());
              setDate(e.target.value);
            }}
          />
        </div>
        <span className="muted bd-hint">
          Rosters on {date ? mdy(date) : '…'}
          {data?.canEdit ? '. Moves take effect that day.' : '. You can look but not move: you cannot edit Scheduling > Schedule.'}
        </span>
      </div>

      {done && (
        <div className="notice ok" role="status">
          <Icon name="check" size={20} /> {done}
        </div>
      )}
      {error && <div className="notice err">{error}</div>}
      {!data && !error && <div className="panel empty">Loading…</div>}

      {data && !open.length && (
        <CourseList
          data={data}
          periodName={periodName}
          moves={moves}
          places={places}
          sections={sections}
          onOpen={(ids) => setOpen(ids)}
        />
      )}

      {data && open.length > 0 && (
        <>
          <div className="bd-crumb">
            <button type="button" className="bd-back" onClick={() => setOpen([])}>
              ‹ All {periodName} courses
            </button>
            <span className="sep">›</span>
            <b>{openCourses.map((c) => c.title).join(', ')}</b>
            <AddCourse data={data} open={open} onAdd={(id) => setOpen((o) => [...o, id])} />
          </div>
          <SectionColumns
            data={data}
            courses={openCourses}
            sections={sections}
            roster={roster}
            moves={moves}
            onMove={move}
          />
        </>
      )}

      {moves.size > 0 && !review && (
        <div className="bd-pending" role="region" aria-label="Pending moves">
          <b>
            {moves.size} {moves.size === 1 ? 'move' : 'moves'} pending
          </b>
          <span className="muted">from {mdy(date)}</span>
          <span className="grow" />
          <button type="button" className="btn" onClick={() => discardFirst() && setMoves(new Map())}>
            Discard
          </button>
          <button type="button" className="btn primary" onClick={() => setReview(true)}>
            Review and apply
          </button>
        </div>
      )}

      {review && data && (
        <ReviewDialog
          data={data}
          moves={moves}
          places={places}
          sections={sections}
          onClose={() => setReview(false)}
          onUndo={(id) => move([id], places.get(id)!.from)}
          onDone={(n) => {
            setReview(false);
            setMoves(new Map());
            setDone(`Moved ${n} ${n === 1 ? 'student' : 'students'} from ${mdy(data.date)}. Their old sections end ${mdy(dayBefore(data.date))}.`);
            setReload((r) => r + 1);
          }}
        />
      )}
    </Page>
  );
}

function dayBefore(date: string) {
  const d = new Date(`${date}T12:00:00`);
  d.setDate(d.getDate() - 1);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

type SectionMap = Map<number, BoardSection & { courseTitle: string; courseId: number }>;

/** The period's courses with their sections; open one, or tick several and open them together. */
function CourseList({
  data,
  periodName,
  moves,
  places,
  sections,
  onOpen,
}: {
  data: Board;
  periodName: string;
  moves: Map<number, number>;
  places: Map<number, Place>;
  sections: SectionMap;
  onOpen: (ids: number[]) => void;
}) {
  const [ticked, setTicked] = useState<number[]>([]);

  // Pending moves in or out of each course.
  const pending = new Map<number, number>();
  for (const [id, to] of moves) {
    const from = sections.get(places.get(id)!.from)!.courseId;
    const into = sections.get(to)!.courseId;
    pending.set(from, (pending.get(from) ?? 0) + 1);
    if (into !== from) pending.set(into, (pending.get(into) ?? 0) + 1);
  }

  if (!data.courses.length)
    return <div className="panel empty">No sections meet {periodName || 'this period'} on {mdy(data.date)}.</div>;

  return (
    <div className="panel">
      <div className="stu-bar">
        <span className="muted">
          {data.courses.length} {data.courses.length === 1 ? 'course' : 'courses'} meet {periodName}. Open a course to move students between its sections; tick several to
          move students between courses.
        </span>
        <span className="grow" />
        <button type="button" className="btn" disabled={ticked.length < 2} onClick={() => onOpen(ticked)}>
          Open {ticked.length > 1 ? ticked.length : ''} together
        </button>
        <button type="button" className="btn" onClick={() => onOpen(data.courses.map((c) => c.courseId))}>
          Open all
        </button>
      </div>
      <div className="bd-courses">
        {data.courses.map((c) => {
          const total = c.sections.reduce((n, s) => n + s.students.length, 0);
          const on = ticked.includes(c.courseId);
          return (
            <div key={c.courseId} className={`bd-course${on ? ' on' : ''}`}>
              <label className="bd-tick" title="Open together with other courses">
                <input type="checkbox" checked={on} onChange={() => setTicked((t) => (on ? t.filter((x) => x !== c.courseId) : [...t, c.courseId]))} />
              </label>
              <button type="button" className="bd-open" onClick={() => onOpen([c.courseId])}>
                <span className="bd-ctitle">
                  <SubjectIcon courseTitle={c.title} subject={c.subject} size={22} />
                  <b>{c.title}</b>
                  {pending.get(c.courseId) ? <span className="tag pend">{pending.get(c.courseId)} pending</span> : null}
                </span>
                <span className="muted">
                  {c.sections.length} {c.sections.length === 1 ? 'section' : 'sections'} · {total} students
                </span>
                <span className="bd-secs">
                  {c.sections.map((s) => (
                    <span key={s.coursePeriodId} className="bd-sec">
                      <span className="mono">{s.sectionCode}</span>
                      <span className="bd-teacher">{s.teacher}</span>
                      <SeatCount n={s.students.length} seats={s.seats} />
                    </span>
                  ))}
                </span>
              </button>
            </div>
          );
        })}
      </div>
    </div>
  );
}

function SeatCount({ n, seats, delta = 0 }: { n: number; seats: number | null; delta?: number }) {
  const over = seats !== null && n > seats;
  return (
    <span className={`bd-count${over ? ' over' : ''}`} title={seats !== null ? `${n} of ${seats} seats` : `${n} students`}>
      {n}
      {seats !== null && <span className="muted">/{seats}</span>}
      {delta !== 0 && <span className={`bd-delta ${delta > 0 ? 'up' : 'down'}`}>{delta > 0 ? `+${delta}` : delta}</span>}
    </span>
  );
}

/** Add another course of the period to the open board. */
function AddCourse({ data, open, onAdd }: { data: Board; open: number[]; onAdd: (id: number) => void }) {
  const rest = data.courses.filter((c) => !open.includes(c.courseId));
  if (!rest.length) return null;
  return (
    <span className="select bd-add">
      <select value="" aria-label="Add a course to the board" onChange={(e) => Number(e.target.value) && onAdd(Number(e.target.value))}>
        <option value="">+ Add course</option>
        {rest.map((c) => (
          <option key={c.courseId} value={c.courseId}>
            {c.title}
          </option>
        ))}
      </select>
      <Icon name="dropdown" size={24} />
    </span>
  );
}

/** The open courses' sections side by side; drag students between them, or select and Move to. */
function SectionColumns({
  data,
  courses,
  sections,
  roster,
  moves,
  onMove,
}: {
  data: Board;
  courses: Board['courses'];
  sections: SectionMap;
  roster: (cp: number) => { student: BoardStudent; movedFrom?: number }[];
  moves: Map<number, number>;
  onMove: (ids: number[], to: number) => void;
}) {
  const [selected, setSelected] = useState<number[]>([]);
  const [filter, setFilter] = useState('');
  const [over, setOver] = useState(0);
  const [dragging, setDragging] = useState<number[]>([]);
  const edit = data.canEdit;
  const q = filter.trim().toLowerCase();

  const toggle = (id: number) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

  const drop = (to: number) => {
    if (dragging.length) onMove(dragging, to);
    setSelected([]);
    setDragging([]);
    setOver(0);
  };

  return (
    <>
      <div className="bd-tools">
        <div className="stu-q bd-find">
          <Icon name="search" size={20} color="#616161" />
          <input className="input" type="search" placeholder="Find a student" value={filter} onChange={(e) => setFilter(e.target.value)} aria-label="Find a student" />
        </div>
        {edit && selected.length > 0 ? (
          <div className="bd-sel">
            <b>{selected.length} selected</b>
            <span className="select">
              <select
                value=""
                aria-label="Move the selected students to"
                onChange={(e) => {
                  const to = Number(e.target.value);
                  if (!to) return;
                  onMove(selected, to);
                  setSelected([]);
                }}
              >
                <option value="">Move to…</option>
                {data.courses.map((c) => (
                  <optgroup key={c.courseId} label={c.title}>
                    {c.sections.map((s) => (
                      <option key={s.coursePeriodId} value={s.coursePeriodId}>
                        {s.sectionCode} · {s.teacher}
                      </option>
                    ))}
                  </optgroup>
                ))}
              </select>
              <Icon name="dropdown" size={24} />
            </span>
            <button type="button" className="btn" onClick={() => setSelected([])}>
              Clear
            </button>
          </div>
        ) : (
          <span className="muted">{edit ? 'Drag students to another section, or click to select several.' : ''}</span>
        )}
      </div>

      {courses.map((c) => (
        <section key={c.courseId} className="bd-group">
          {courses.length > 1 && (
            <h2 className="bd-gtitle">
              <SubjectIcon courseTitle={c.title} subject={c.subject} size={20} /> {c.title}
            </h2>
          )}
          <div className="bd-cols">
            {c.sections.map((s) => {
              const list = roster(s.coursePeriodId);
              const delta = list.length - s.students.length;
              return (
                <div
                  key={s.coursePeriodId}
                  className={`bd-col${over === s.coursePeriodId ? ' over' : ''}`}
                  onDragOver={(e) => {
                    if (!dragging.length) return;
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'move';
                    if (over !== s.coursePeriodId) setOver(s.coursePeriodId);
                  }}
                  onDragLeave={(e) => {
                    if (!e.currentTarget.contains(e.relatedTarget as Node)) setOver(0);
                  }}
                  onDrop={(e) => {
                    e.preventDefault();
                    drop(s.coursePeriodId);
                  }}
                >
                  <div className="bd-chead">
                    <div>
                      <b className="mono">{s.sectionCode}</b> <span className="bd-teacher">{s.teacher}</span>
                      <div className="muted">
                        {s.room ? `Rm ${s.room}` : ''}
                        {s.room && s.term ? ' · ' : ''}
                        {s.term}
                      </div>
                    </div>
                    <SeatCount n={list.length} seats={s.seats} delta={delta} />
                  </div>
                  <ul className="bd-list">
                    {list.map(({ student, movedFrom }) => {
                      const id = student.studentId;
                      const sel = selected.includes(id);
                      const hit = q && `${student.firstName} ${student.lastName} ${student.lastName}, ${student.firstName} ${id}`.toLowerCase().includes(q);
                      return (
                        <li
                          key={id}
                          className={`bd-chip${sel ? ' sel' : ''}${movedFrom ? ' moved' : ''}${hit ? ' hit' : ''}${q && !hit ? ' dim' : ''}`}
                          draggable={edit}
                          onDragStart={(e) => {
                            const ids = sel ? selected : [id];
                            setDragging(ids);
                            e.dataTransfer.effectAllowed = 'move';
                            e.dataTransfer.setData('text/plain', ids.join(','));
                          }}
                          onDragEnd={() => {
                            setDragging([]);
                            setOver(0);
                          }}
                        >
                          <button type="button" className="bd-who" disabled={!edit} onClick={() => toggle(id)} aria-pressed={sel} title={`Student ${id}`}>
                            <span className="bd-name">{nameOf(student)}</span>
                            {student.grade && <span className="muted">{student.grade}</span>}
                          </button>
                          {movedFrom && (
                            <span className="bd-from" title={`Moving from ${sections.get(movedFrom)?.courseTitle} ${sections.get(movedFrom)?.sectionCode}`}>
                              from {sections.get(movedFrom)?.sectionCode}
                              <button type="button" className="bd-undo" aria-label={`Undo the move of ${nameOf(student)}`} onClick={() => onMove([id], movedFrom)}>
                                <Icon name="close" size={14} />
                              </button>
                            </span>
                          )}
                          <a className="bd-link" href={href(`/students/${id}/schedule`)} target="_blank" rel="noreferrer" title="Student schedule (new tab)" aria-label={`${nameOf(student)}'s schedule`}>
                            <Icon name="open" size={14} />
                          </a>
                        </li>
                      );
                    })}
                    {list.length === 0 && <li className="bd-empty muted">No students</li>}
                  </ul>
                </div>
              );
            })}
          </div>
        </section>
      ))}
      {moves.size > 0 && <div className="bd-space" />}
    </>
  );
}

/** The pending moves, then apply them all at once. */
function ReviewDialog({
  data,
  moves,
  places,
  sections,
  onClose,
  onUndo,
  onDone,
}: {
  data: Board;
  moves: Map<number, number>;
  places: Map<number, Place>;
  sections: SectionMap;
  onClose: () => void;
  onUndo: (id: number) => void;
  onDone: (n: number) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [failed, setFailed] = useState<Map<number, string>>(new Map());

  const rows = [...moves].map(([id, to]) => ({ id, place: places.get(id)!, from: sections.get(places.get(id)!.from)!, to: sections.get(to)! }));
  rows.sort((a, b) => nameOf(a.place.student).localeCompare(nameOf(b.place.student)));
  const full = [...new Set(rows.map((r) => r.to.coursePeriodId))]
    .map((cp) => sections.get(cp)!)
    .filter((s) => s.seats !== null && s.students.length + rows.filter((r) => r.to.coursePeriodId === s.coursePeriodId).length - rows.filter((r) => r.from.coursePeriodId === s.coursePeriodId).length > s.seats);
  const crossCourse = rows.some((r) => r.from.courseId !== r.to.courseId);

  useEffect(() => {
    if (!moves.size) onClose();
  }, [moves, onClose]);

  async function apply() {
    setBusy(true);
    setError('');
    setFailed(new Map());
    try {
      const r = await api.boardMove({
        periodId: data.periodId,
        date: data.date,
        moves: rows.map((x) => ({ studentId: x.id, fromCoursePeriodId: x.from.coursePeriodId, toCoursePeriodId: x.to.coursePeriodId })),
      });
      onDone(r.moved);
    } catch (e) {
      if (e instanceof ApiError && e.code === 'moves_failed') {
        const list = (e.body.failed as { studentId: number; error: string }[]) ?? [];
        setFailed(new Map(list.map((f) => [f.studentId, ERRORS[f.error] ?? f.error])));
        setError(`${list.length === 1 ? 'One move' : `${list.length} moves`} cannot be done (below). Nothing was saved: undo ${list.length === 1 ? 'it' : 'them'} or reload the board, then apply again.`);
      } else setError(e instanceof ApiError && e.code === 'not_allowed' ? 'You cannot edit Scheduling > Schedule.' : 'The moves did not go through. Nothing was saved.');
      setBusy(false);
    }
  }

  return (
    <Dialog
      title={`Move ${rows.length} ${rows.length === 1 ? 'student' : 'students'}`}
      onClose={onClose}
      width={760}
      footer={
        <>
          <span className="grow muted">
            Old sections end {mdy(dayBefore(data.date))}; new ones start {mdy(data.date)}.
          </span>
          <button type="button" className="btn" onClick={onClose}>
            Back to board
          </button>
          <button type="button" className="btn primary" disabled={busy || !rows.length} onClick={apply}>
            {busy ? 'Moving…' : `Apply ${rows.length} ${rows.length === 1 ? 'move' : 'moves'}`}
          </button>
        </>
      }
    >
      {error && <div className="notice err">{error}</div>}
      {full.length > 0 && (
        <div className="notice warn">
          <Icon name="warn" size={20} /> Over seats after these moves: {full.map((s) => `${s.sectionCode} (${s.teacher})`).join(', ')}.
        </div>
      )}
      {crossCourse && <p className="muted bd-note">Moves to another course also swap the student's course request.</p>}
      <table className="list bd-review">
        <thead>
          <tr>
            <th>Student</th>
            <th>From</th>
            <th>To</th>
            <th aria-label="Undo" />
          </tr>
        </thead>
        <tbody>
          {rows.map((r) => (
            <tr key={r.id} className={failed.has(r.id) ? 'bad' : undefined}>
              <td>
                <b>{nameOf(r.place.student)}</b> <span className="muted">{r.id}</span>
                {failed.has(r.id) && <div className="bd-err">{failed.get(r.id)}</div>}
              </td>
              <td>
                <span className="mono">{r.from.sectionCode}</span> {r.from.teacher}
                {r.from.courseId !== r.to.courseId && <div className="muted">{r.from.courseTitle}</div>}
              </td>
              <td>
                <span className="mono">{r.to.sectionCode}</span> {r.to.teacher}
                {r.from.courseId !== r.to.courseId && <div className="muted">{r.to.courseTitle}</div>}
              </td>
              <td>
                <button type="button" className="btn bd-sm" onClick={() => onUndo(r.id)}>
                  Undo
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </Dialog>
  );
}
