import { Fragment, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { api, ApiError, ivApi, type Intervention, type IvList, type IvStaff, type StudentGrades, type StudentListItem } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { Avatar } from '../components/StudentCard';
import { lastFirst, mdy, pct } from '../format';
import { Icon } from '../icons';
import { href, navigate, replaceRoute } from '../router';
import { refreshUnread } from '../unread';
import { Grades, type GradesSource } from './Students';

const AREA = 'Student Information';

const ERRORS: Record<string, string> = {
  already_open: 'This student already has an open intervention.',
  student_not_found: 'No student with this ID in the school this year.',
  bad_staff: 'Choose a staff member of the school.',
  bad_date: 'Enter a valid date.',
  intervention_closed: 'This intervention is closed.',
  accommodations_not_allowed: 'Only the case manager and intervenists can change accommodations.',
  body_required: 'Write something first.',
  body_too_long: 'Too long.',
  admins_only: 'Only administrators can do this.',
};

const errorText = (e: unknown, fallback: string) => (e instanceof ApiError && ERRORS[e.code]) || fallback;

/** "2026-12-15 16:50:25.8" (real time) -> parts. */
function stamp(ts: string) {
  const [d, t = '0:0'] = ts.split(' ');
  const [y, m, day] = d.split('-').map(Number);
  const [h, min] = t.split(':').map(Number);
  return { date: new Date(y, m - 1, day), iso: d, time: `${((h + 11) % 12) + 1}:${String(min).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}` };
}

const realToday = () => {
  const n = new Date();
  return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}`;
};

function dayLabel(iso: string): string {
  const today = realToday();
  const y = new Date();
  y.setDate(y.getDate() - 1);
  const yesterday = `${y.getFullYear()}-${String(y.getMonth() + 1).padStart(2, '0')}-${String(y.getDate()).padStart(2, '0')}`;
  if (iso === today) return 'Today';
  if (iso === yesterday) return 'Yesterday';
  const [yy, mm, dd] = iso.split('-').map(Number);
  return new Date(yy, mm - 1, dd).toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', ...(yy !== new Date().getFullYear() ? { year: 'numeric' } : {}) });
}

function shortWhen(ts: string): string {
  const s = stamp(ts);
  return s.iso === realToday() ? s.time : mdy(s.iso);
}

const staffName = (s: IvStaff) => `${s.lastName}, ${s.firstName}`;

// ---------------------------------------------------------------------------
// List
// ---------------------------------------------------------------------------

export function InterventionsPage({ status, q }: { status: 'open' | 'closed' | 'all'; q: string }) {
  const [data, setData] = useState<IvList | null>(null);
  const [error, setError] = useState('');
  const [text, setText] = useState(q);
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    let live = true;
    ivApi
      .list(status, q)
      .then((d) => live && setData(d))
      .catch(() => live && setError('Could not load interventions.'));
    return () => {
      live = false;
    };
  }, [status, q]);

  useEffect(() => {
    if (text === q) return;
    const t = window.setTimeout(() => replaceRoute('/interventions', { status: status === 'open' ? undefined : status, q: text.trim() || undefined }), 300);
    return () => window.clearTimeout(t);
  }, [text, q, status]);

  return (
    <Page title="Interventions" area={AREA}>
      {error && <div className="notice err">{error}</div>}
      <div className="panel">
        <div className="iv-bar">
          <div className="stu-q">
            <Icon name="search" size={20} color="#616161" />
            <input className="input" type="search" placeholder="Student name or ID" value={text} onChange={(e) => setText(e.target.value)} aria-label="Search" />
          </div>
          <div className="seg" role="group" aria-label="Status">
            {(['open', 'closed', 'all'] as const).map((s) => (
              <button key={s} type="button" aria-pressed={status === s} onClick={() => replaceRoute('/interventions', { status: s === 'open' ? undefined : s, q: q || undefined })}>
                {s === 'open' ? 'Open' : s === 'closed' ? 'Closed' : 'All'}
              </button>
            ))}
          </div>
          {data?.canManage && (
            <button type="button" className="btn primary iv-new" onClick={() => setCreating(true)}>
              <Icon name="add" size={18} /> New intervention
            </button>
          )}
        </div>
        {!data ? (
          !error && <div className="empty">Loading…</div>
        ) : data.interventions.length === 0 ? (
          <div className="empty">{q ? 'No interventions match.' : status === 'closed' ? 'No closed interventions.' : 'No open interventions.'}</div>
        ) : (
          <table className="list iv-list">
            <thead>
              <tr>
                <th>Student</th>
                <th className="hide-sm">ID</th>
                <th className="hide-sm">Grade</th>
                <th>Started</th>
                <th className="hide-sm">Case manager</th>
                <th className="num hide-sm">Notes</th>
                <th className="hide-sm">Last note</th>
              </tr>
            </thead>
            <tbody>
              {data.interventions.map((i) => (
                <tr key={i.id} className={`clickable${i.unread ? ' iv-unread' : ''}`} onClick={() => navigate(`/interventions/${i.id}`)}>
                  <td>
                    <a href={href(`/interventions/${i.id}`)} onClick={(e) => e.stopPropagation()}>
                      {i.name}
                    </a>
                    {i.status === 'closed' && <span className="tag">Closed</span>}
                    {i.unread > 0 && <span className="iv-badge">{i.unread}</span>}
                  </td>
                  <td className="hide-sm mono">{i.studentId}</td>
                  <td className="hide-sm">{i.grade}</td>
                  <td>{mdy(i.startDate)}</td>
                  <td className="hide-sm">{i.caseManager}</td>
                  <td className="num hide-sm">{i.notes}</td>
                  <td className="hide-sm">{i.lastNoteAt ? `${shortWhen(i.lastNoteAt)} · ${i.lastNoteBy}` : <span className="muted">—</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>
      {creating && data && <NewIntervention staff={data.staff} today={data.today} onClose={() => setCreating(false)} />}
    </Page>
  );
}

function NewIntervention({ staff, today, onClose }: { staff: IvStaff[]; today: string; onClose: () => void }) {
  const [student, setStudent] = useState<StudentListItem | null>(null);
  const [date, setDate] = useState(today);
  const [manager, setManager] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [openId, setOpenId] = useState(0);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (!student || !manager || !date) return;
    setBusy(true);
    setError('');
    try {
      const r = await ivApi.create({ studentId: student.studentId, startDate: date, caseManagerId: manager });
      navigate(`/interventions/${r.id}`);
    } catch (err) {
      setError(errorText(err, 'Could not create the intervention.'));
      if (err instanceof ApiError && err.code === 'already_open') setOpenId(Number(err.body.id) || 0);
      setBusy(false);
    }
  };

  return (
    <Dialog
      title="New intervention"
      onClose={onClose}
      width={520}
      footer={
        <>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" form="iv-new" className="btn primary" disabled={busy || !student || !manager || !date}>
            Create
          </button>
        </>
      }
    >
      <form id="iv-new" onSubmit={submit}>
        <div className="field">
          <label htmlFor="iv-stu">Student</label>
          {student ? (
            <div className="iv-chosen">
              <Avatar name={`${student.firstName} ${student.lastName}`} photo={student.photo} size={32} />
              <div>
                <b>{lastFirst(student)}</b>
                <div className="muted">
                  {student.studentId}
                  {student.grade && <> · Grade {student.grade}</>}
                </div>
              </div>
              <button type="button" className="btn" onClick={() => setStudent(null)}>
                Change
              </button>
            </div>
          ) : (
            <StudentSearch onPick={setStudent} />
          )}
        </div>
        <div className="field">
          <label htmlFor="iv-date">Start date</label>
          <input id="iv-date" className="input" type="date" value={date} onChange={(e) => setDate(e.target.value)} style={{ maxWidth: 200 }} required />
        </div>
        <div className="field">
          <label htmlFor="iv-cm">Case manager</label>
          <span className="select iv-select">
            <select id="iv-cm" value={manager} onChange={(e) => setManager(Number(e.target.value))} required>
              <option value={0}>Choose…</option>
              {staff.map((s) => (
                <option key={s.staffId} value={s.staffId}>
                  {staffName(s)}
                </option>
              ))}
            </select>
            <Icon name="dropdown" size={24} color="#616161" />
          </span>
        </div>
        {error && (
          <div className="notice err" style={{ margin: 0 }}>
            {error} {openId > 0 && <a href={href(`/interventions/${openId}`)}>Open it</a>}
          </div>
        )}
      </form>
    </Dialog>
  );
}

function StudentSearch({ onPick }: { onPick: (s: StudentListItem) => void }) {
  const [text, setText] = useState('');
  const [results, setResults] = useState<StudentListItem[] | null>(null);
  const [active, setActive] = useState(0);

  useEffect(() => {
    const q = text.trim();
    if (!q) {
      setResults(null);
      return;
    }
    let live = true;
    const t = window.setTimeout(() => {
      api
        .students(q)
        .then((d) => {
          if (!live) return;
          setResults(d.students.slice(0, 8));
          setActive(0);
        })
        .catch(() => live && setResults([]));
    }, 250);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [text]);

  return (
    <div className="iv-find">
      <input
        id="iv-stu"
        className="input"
        type="search"
        placeholder="Student ID or name"
        autoComplete="off"
        value={text}
        onChange={(e) => setText(e.target.value)}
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
            onPick(results[active]);
          }
        }}
      />
      {results && (
        <ul className="qs-results iv-results" role="listbox">
          {results.map((s, i) => (
            <li key={s.studentId} role="option" aria-selected={i === active}>
              <button type="button" className={i === active ? 'on' : undefined} onMouseEnter={() => setActive(i)} onClick={() => onPick(s)}>
                <Avatar name={`${s.firstName} ${s.lastName}`} photo={s.photo} size={28} />
                <span>{lastFirst(s)}</span>
                <span className="muted">
                  {s.studentId}
                  {s.grade && <> · Gr {s.grade}</>}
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

// ---------------------------------------------------------------------------
// One intervention
// ---------------------------------------------------------------------------

export function InterventionPage({ id, mp, cp }: { id: number; mp?: number; cp?: number }) {
  const [data, setData] = useState<Intervention | null>(null);
  const [error, setError] = useState('');
  const [average, setAverage] = useState<{ percent: number | null; courses: number; quarter: string } | null>(null);
  const [dialog, setDialog] = useState<'' | 'add' | 'manager' | 'close'>('');
  const [notice, setNotice] = useState('');

  useEffect(() => {
    let live = true;
    ivApi
      .get(id)
      .then((d) => {
        if (!live) return;
        setData(d);
        refreshUnread();
      })
      .catch((e) => live && setError(e instanceof ApiError && e.status === 404 ? 'This intervention does not exist, or you are not on its team.' : 'Could not load the intervention.'));
    return () => {
      live = false;
    };
  }, [id]);

  const source = useMemo<GradesSource>(
    () => ({
      grades: (m) => ivApi.grades(id, m),
      course: (c, m) => ivApi.course(id, c, m),
      route: `/interventions/${id}`,
      reportCard: false,
      onLoad: (g: StudentGrades) => {
        const a = (g as StudentGrades & { average?: { percent: number | null; courses: number } }).average;
        if (a) setAverage({ ...a, quarter: g.markingPeriod.shortName || g.markingPeriod.title });
      },
    }),
    [id],
  );

  const run = async (p: Promise<Intervention>, fallback: string) => {
    setNotice('');
    try {
      setData(await p);
      return true;
    } catch (e) {
      setNotice(errorText(e, fallback));
      return false;
    }
  };

  if (error)
    return (
      <Page title="Intervention" area={AREA}>
        <div className="panel empty">
          {error} <a href={href('/interventions')}>Go to Interventions</a>
        </div>
      </Page>
    );
  if (!data)
    return (
      <Page title="Intervention" area={AREA}>
        <div className="panel empty">Loading…</div>
      </Page>
    );

  const s = data.student;
  const open = data.status === 'open';

  return (
    <>
      <div className="pagehdr">
        <h1>Intervention</h1>
        <div className="crumbs hide-sm">
          <a href={href('/interventions')}>Interventions</a>
          <span className="sep">›</span>
          {s.name}
        </div>
      </div>
      <div className="content">
        {notice && <div className="notice err">{notice}</div>}
        {!open && (
          <div className="notice">
            Closed {data.closedAt ? mdy(data.closedAt.split(' ')[0]) : ''}
            {data.closedBy && <> by {data.closedBy}</>}. Read-only.
          </div>
        )}
        <div className="panel stu-head iv-head">
          <div className="stu-id">
            <Avatar name={`${s.firstName} ${s.lastName}`} photo={s.photo} size={72} />
            <div>
              <div className="stu-name">
                {s.name}
                {!open && <span className="stu-status off">Closed</span>}
              </div>
              <dl className="stu-facts">
                <div>
                  <dt>Student ID</dt>
                  <dd className="mono">{s.studentId}</dd>
                </div>
                {s.grade && (
                  <div>
                    <dt>Grade</dt>
                    <dd>{s.grade}</dd>
                  </div>
                )}
                <div>
                  <dt>Program</dt>
                  <dd>{s.program ?? '—'}</dd>
                </div>
                <div>
                  <dt>Position</dt>
                  <dd>{s.position ?? '—'}</dd>
                </div>
                <div>
                  <dt>Started</dt>
                  <dd>{mdy(data.startDate)}</dd>
                </div>
              </dl>
            </div>
            <span className="stu-actions">
              {data.can.manage && (
                <>
                  <a className="btn" href={href(`/students/${s.studentId}`)}>
                    Student Profile
                  </a>
                  {open ? (
                    <button type="button" className="btn" onClick={() => setDialog('close')}>
                      Close
                    </button>
                  ) : (
                    <button type="button" className="btn" onClick={() => run(ivApi.update({ id, status: 'open' }), 'Could not reopen it.')}>
                      Reopen
                    </button>
                  )}
                </>
              )}
            </span>
          </div>
          <dl className="iv-place">
            <div>
              <dt>Dorm</dt>
              <dd>{data.dorm ?? '—'}</dd>
            </div>
            <div>
              <dt>DA</dt>
              <dd>{data.da ?? '—'}</dd>
            </div>
            <div>
              <dt>Ohana</dt>
              <dd>{data.ohana ?? '—'}</dd>
            </div>
            <div>
              <dt>Average{average ? ` · ${average.quarter}` : ''}</dt>
              <dd className={average?.percent !== null && average?.percent !== undefined && average.percent < 70 ? 'low' : undefined}>
                {average?.percent !== null && average?.percent !== undefined ? (
                  <>
                    {pct(average.percent)} <span className="muted iv-of">{average.courses} {average.courses === 1 ? 'class' : 'classes'}</span>
                  </>
                ) : (
                  '—'
                )}
              </dd>
            </div>
          </dl>
        </div>

        <div className="iv-grades">
          <Grades studentId={s.studentId} mp={mp} cp={cp} source={source} />
        </div>

        <div className="iv-cols">
          <Log data={data} onChange={(p) => run(p, 'Could not add the note.')} />
          <div className="iv-side">
            <Accommodations data={data} onChange={(p, f) => run(p, f)} />
            <Team data={data} onAdd={() => setDialog('add')} onManager={() => setDialog('manager')} onRemove={(staffId) => run(ivApi.update({ id, removeStaffId: staffId }), 'Could not remove them.')} />
          </div>
        </div>
      </div>

      {dialog === 'add' && (
        <StaffDialog
          title="Add intervenist"
          staff={data.staff.filter((x) => !data.team.some((m) => m.staffId === x.staffId && (m.intervenist || m.caseManager)))}
          action="Add"
          onClose={() => setDialog('')}
          onPick={async (staffId) => (await run(ivApi.update({ id, addStaffId: staffId }), 'Could not add them.')) && setDialog('')}
        />
      )}
      {dialog === 'manager' && (
        <StaffDialog
          title="Case manager"
          staff={data.staff.filter((x) => x.staffId !== data.caseManager.staffId)}
          action="Change"
          onClose={() => setDialog('')}
          onPick={async (staffId) => (await run(ivApi.update({ id, caseManagerId: staffId }), 'Could not change the case manager.')) && setDialog('')}
        />
      )}
      {dialog === 'close' && (
        <Dialog
          title="Close intervention?"
          onClose={() => setDialog('')}
          width={440}
          footer={
            <>
              <button type="button" className="btn" onClick={() => setDialog('')}>
                Cancel
              </button>
              <button
                type="button"
                className="btn primary"
                onClick={async () => (await run(ivApi.update({ id, status: 'closed' }), 'Could not close it.')) && setDialog('')}
              >
                Close intervention
              </button>
            </>
          }
        >
          <p style={{ margin: 0 }}>It becomes read-only. You can reopen it later.</p>
        </Dialog>
      )}
    </>
  );
}

function Log({ data, onChange }: { data: Intervention; onChange: (p: Promise<Intervention>) => Promise<boolean> }) {
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);

  const send = async (e: FormEvent) => {
    e.preventDefault();
    if (!text.trim()) return;
    setBusy(true);
    if (await onChange(ivApi.note(data.id, text))) setText('');
    setBusy(false);
  };

  let lastDay = '';

  return (
    <div className="panel iv-log-panel">
      <div className="iv-ph">
        <h2>Log</h2>
        <span className="muted">{data.notes.length}</span>
      </div>
      {data.can.note && (
        <form className="iv-compose" onSubmit={send}>
          <textarea
            className="input"
            placeholder="Add a note"
            value={text}
            maxLength={10000}
            onChange={(e) => setText(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) send(e);
            }}
          />
          <div className="iv-compose-row">
            <button type="submit" className="btn primary" disabled={busy || !text.trim()}>
              Post
            </button>
          </div>
        </form>
      )}
      {data.notes.length === 0 ? (
        <div className="empty">No notes yet.</div>
      ) : (
        <ul className="iv-log">
          {data.notes.map((n) => {
            const st = stamp(n.createdAt);
            const head = st.iso !== lastDay;
            lastDay = st.iso;
            return (
              <Fragment key={n.id}>
                {head && <li className="iv-day">{dayLabel(st.iso)}</li>}
                <li className="iv-note">
                  <Avatar name={n.by} size={32} />
                  <div className="iv-note-body">
                    <div className="iv-meta">
                      <b>{n.by}</b>
                      {n.role && <span className={`tag iv-role ${roleClass(n.role)}`}>{n.role}</span>}
                      <span className="muted">{st.time}</span>
                    </div>
                    <p>{n.body}</p>
                  </div>
                </li>
              </Fragment>
            );
          })}
        </ul>
      )}
    </div>
  );
}

const roleClass = (role: string) => (role === 'Case manager' ? 'cm' : role === 'Intervenist' ? 'ivn' : '');

function Accommodations({ data, onChange }: { data: Intervention; onChange: (p: Promise<Intervention>, fallback: string) => Promise<boolean> }) {
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);

  const add = async (e: FormEvent) => {
    e.preventDefault();
    if (!text.trim()) return;
    setBusy(true);
    if (await onChange(ivApi.addAccommodation(data.id, text), 'Could not add it.')) setText('');
    setBusy(false);
  };

  return (
    <div className="panel">
      <div className="iv-ph">
        <h2>Accommodations</h2>
        <span className="muted">{data.accommodations.length}</span>
      </div>
      {data.accommodations.length === 0 && <div className="empty">None.</div>}
      <ul className="iv-acc">
        {data.accommodations.map((a) => (
          <li key={a.id}>
            <div className="iv-acc-t">
              {a.body}
              <small>
                {a.by} · {mdy(a.createdAt.split(' ')[0])}
              </small>
            </div>
            {data.can.accommodations && (
              <button type="button" className="iv-x" aria-label={`Remove ${a.body}`} title="Remove" onClick={() => onChange(ivApi.removeAccommodation(data.id, a.id), 'Could not remove it.')}>
                <Icon name="close" size={18} />
              </button>
            )}
          </li>
        ))}
      </ul>
      {data.can.accommodations && (
        <form className="iv-add" onSubmit={add}>
          <input className="input" placeholder="Add an accommodation" value={text} maxLength={500} onChange={(e) => setText(e.target.value)} aria-label="New accommodation" />
          <button type="submit" className="btn" disabled={busy || !text.trim()}>
            Add
          </button>
        </form>
      )}
    </div>
  );
}

function Team({ data, onAdd, onManager, onRemove }: { data: Intervention; onAdd: () => void; onManager: () => void; onRemove: (staffId: number) => void }) {
  const manage = data.can.manage && data.status === 'open';
  const cm = data.team.filter((m) => m.caseManager);
  const ivs = data.team.filter((m) => m.intervenist && !m.caseManager);
  const teachers = data.team.filter((m) => !m.caseManager && !m.intervenist);
  const classes = (m: Intervention['team'][number]) => m.classes.map((c) => `${c.period} · ${c.courseTitle}`).join(', ');

  return (
    <div className="panel">
      <div className="iv-ph">
        <h2>Team</h2>
        <span className="muted">{data.team.length}</span>
        {manage && (
          <button type="button" className="btn iv-ph-btn" onClick={onAdd}>
            <Icon name="add" size={16} /> Intervenist
          </button>
        )}
      </div>
      <ul className="iv-team">
        <li className="iv-sec">Case manager</li>
        {cm.map((m) => (
          <li key={m.staffId}>
            <Avatar name={m.name} size={30} />
            <span className="iv-who">
              {m.name}
              {m.classes.length > 0 && <small>{classes(m)}</small>}
            </span>
            {manage && (
              <button type="button" className="linkish" onClick={onManager}>
                Change
              </button>
            )}
          </li>
        ))}
        {(ivs.length > 0 || manage) && <li className="iv-sec">Intervenists</li>}
        {ivs.map((m) => (
          <li key={m.staffId}>
            <Avatar name={m.name} size={30} />
            <span className="iv-who">
              {m.name}
              {m.classes.length > 0 && <small>{classes(m)}</small>}
            </span>
            {manage && (
              <button type="button" className="iv-x" aria-label={`Remove ${m.name}`} title="Remove" onClick={() => onRemove(m.staffId)}>
                <Icon name="close" size={18} />
              </button>
            )}
          </li>
        ))}
        {manage && ivs.length === 0 && <li className="muted iv-none">None yet.</li>}
        {teachers.length > 0 && <li className="iv-sec">Teachers</li>}
        {teachers.map((m) => (
          <li key={m.staffId}>
            <Avatar name={m.name} size={30} />
            <span className="iv-who">
              {m.name}
              <small>{classes(m)}</small>
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
}

function StaffDialog({ title, staff, action, onClose, onPick }: { title: string; staff: IvStaff[]; action: string; onClose: () => void; onPick: (staffId: number) => void }) {
  const [text, setText] = useState('');
  const [chosen, setChosen] = useState(0);
  const input = useRef<HTMLInputElement>(null);
  const words = text.toLowerCase().split(/[\s,]+/).filter(Boolean);
  const shown = staff.filter((s) => words.every((w) => `${s.firstName} ${s.lastName}`.toLowerCase().includes(w)));

  return (
    <Dialog
      title={title}
      onClose={onClose}
      width={460}
      footer={
        <>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="button" className="btn primary" disabled={!chosen} onClick={() => onPick(chosen)}>
            {action}
          </button>
        </>
      }
    >
      <input ref={input} className="input" type="search" placeholder="Search staff" value={text} onChange={(e) => setText(e.target.value)} aria-label="Search staff" style={{ width: '100%' }} />
      <ul className="iv-pick">
        {shown.map((s) => (
          <li key={s.staffId}>
            <button type="button" className={chosen === s.staffId ? 'on' : undefined} onClick={() => setChosen(s.staffId)} onDoubleClick={() => onPick(s.staffId)}>
              <Avatar name={`${s.firstName} ${s.lastName}`} size={28} />
              <span>{staffName(s)}</span>
              {s.profile === 'admin' && <span className="muted">Admin</span>}
            </button>
          </li>
        ))}
        {shown.length === 0 && <li className="muted iv-none">No one matches.</li>}
      </ul>
    </Dialog>
  );
}
