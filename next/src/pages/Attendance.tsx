import { useEffect, useMemo, useState } from 'react';
import { api, ApiError, type Attendance, type AttendanceCode, type AttendanceStudent, type TcSection } from '../api';
import { Page, useSession } from '../App';
import { StudentCard } from '../components/StudentCard';
import { byLastName, dayMdy, lastFirst } from '../format';
import { navigate, setUnsaved } from '../router';
import { SubjectIcon } from '../components/SubjectIcon';

/** Button colors by RosarioSIS state code: P present, A absent, H half day. A present code that is not the default (Tardy) is yellow. */
function codeColors(code: AttendanceCode, light: boolean): { bg: string; ink: string } {
  if (code.stateCode === 'A') return light ? { bg: '#F6D5D5', ink: '#A32020' } : { bg: '#D32F2F', ink: '#FFFFFF' };
  if (code.stateCode === 'H') return light ? { bg: '#FBE0CC', ink: '#8A3B0B' } : { bg: '#E07B39', ink: '#FFFFFF' };
  if (code.default) return light ? { bg: '#E3EDD3', ink: '#3E6011' } : { bg: '#4F7A16', ink: '#FFFFFF' };
  return light ? { bg: '#FCEBB6', ink: '#6B5200' } : { bg: '#F5B400', ink: '#212121' };
}

function CodeButtons({
  codes,
  value,
  light,
  disabled,
  small,
  studentName,
  onPick,
}: {
  codes: AttendanceCode[];
  value: number | null;
  light: boolean;
  disabled: boolean;
  small?: boolean;
  studentName: string;
  onPick: (id: number) => void;
}) {
  return (
    <div role="radiogroup" aria-label={`Attendance for ${studentName}`} className={`codes${small ? ' sm' : ''}`}>
      {codes.map((c) => {
        const on = value === c.id;
        const col = codeColors(c, light);
        return (
          <button
            key={c.id}
            role="radio"
            aria-checked={on}
            aria-label={c.title}
            title={c.title}
            disabled={disabled}
            onClick={() => onPick(c.id)}
            style={on ? { background: col.bg, color: col.ink } : undefined}
          >
            {c.shortName || c.title.slice(0, 1)}
          </button>
        );
      })}
    </div>
  );
}

export function AttendancePage({
  coursePeriodId,
  date,
  periodId,
  categoryId,
}: {
  coursePeriodId: number;
  date: string;
  periodId?: number;
  categoryId?: number;
}) {
  const session = useSession();
  const [data, setData] = useState<Attendance | null>(null);
  const [error, setError] = useState('');
  const [day, setDay] = useState<TcSection[]>([]);
  // Marks the teacher picked (or saved) and comments, by student ID.
  const [marks, setMarks] = useState<Record<number, number>>({});
  const [comments, setComments] = useState<Record<number, string>>({});
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);
  const [card, setCard] = useState<number | null>(null);

  function apply(d: Attendance) {
    setData(d);
    const m: Record<number, number> = {};
    const c: Record<number, string> = {};
    for (const s of d.students) {
      if (s.codeId) m[s.studentId] = s.codeId;
      c[s.studentId] = s.comment;
    }
    setMarks(m);
    setComments(c);
  }

  useEffect(() => {
    let live = true;
    api
      .attendance(coursePeriodId, date, periodId, categoryId)
      .then((d) => live && apply(d))
      .catch((e) => live && setError(e instanceof ApiError && e.code === 'section_not_found' ? 'This section is not one of yours.' : 'Could not load attendance.'));
    api
      .teachingCenter(date)
      .then((d) => live && setDay(d.sections.filter((s) => s.attendance)))
      .catch(() => {});
    return () => {
      live = false;
    };
  }, [coursePeriodId, date, periodId, categoryId]);

  const students = useMemo(() => (data ? [...data.students].sort(byLastName) : []), [data]);

  const dirty = useMemo(() => {
    if (!data) return false;
    return data.students.some((s) => (marks[s.studentId] ?? null) !== s.codeId || (comments[s.studentId] ?? '') !== s.comment);
  }, [data, marks, comments]);

  useEffect(() => {
    setUnsaved(dirty);
    return () => setUnsaved(false);
  }, [dirty]);

  const effective = (s: AttendanceStudent) => marks[s.studentId] ?? s.preselectedCodeId;

  const counts = useMemo(() => {
    const out: Record<number, number> = {};
    for (const s of students) {
      const c = effective(s);
      if (c) out[c] = (out[c] ?? 0) + 1;
    }
    return out;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [students, marks]);

  async function save() {
    if (!data) return;
    const missing = students.filter((s) => !effective(s));
    if (missing.length) {
      setMessage({ kind: 'err', text: `Pick a code for ${missing.map(lastFirst).join(', ')}.` });
      return;
    }
    setSaving(true);
    setMessage(null);
    try {
      const d = await api.saveAttendance({
        coursePeriodId,
        date: data.date,
        periodId: data.periodId,
        categoryId: data.categoryId,
        entries: students.map((s) => ({ studentId: s.studentId, codeId: effective(s)!, comment: comments[s.studentId] ?? '' })),
      });
      apply(d);
      setUnsaved(false);
      setMessage({ kind: 'ok', text: `Attendance saved for ${students.length} students.` });
    } catch (e) {
      const code = e instanceof ApiError ? e.code : '';
      setMessage({
        kind: 'err',
        text:
          code === 'not_editable'
            ? 'You can no longer edit attendance for this date.'
            : code === 'bad_csrf_token' || code === 'not_logged_in'
              ? 'Your session ended. Reload the page and sign in again.'
              : 'Attendance was not saved. Try again.',
      });
    } finally {
      setSaving(false);
    }
  }

  function changeDate(d: string) {
    if (d) navigate(`/attendance/${coursePeriodId}`, { date: d });
  }

  if (error) {
    return (
      <Page title="Attendance">
        <div className="notice err">{error}</div>
      </Page>
    );
  }
  if (!data) {
    return (
      <Page title="Attendance">
        <div className="loading">Loading…</div>
      </Page>
    );
  }

  const isToday = data.date === session.today;
  const defaultCode = data.codes.find((c) => c.default);
  const periodName = day.find((s) => s.coursePeriodId === coursePeriodId)?.period ?? data.periods.find((p) => p.id === data.periodId)?.title;
  const readOnly = !data.editable;

  return (
    <Page title="Attendance">
      <div className="panel" style={{ padding: 20, marginBottom: 0 }}>
        <div className="att-top">
          <div className="field">
            <label htmlFor="attdate">Date</label>
            <div className="att-note">
              {isToday ? 'Today' : <span className="no">{dayMdy(data.date)} is not today</span>}
              {data.canTake && (
                <>
                  {' · '}
                  {data.editable ? <span className="yes">You can edit this attendance</span> : <span className="no">You cannot edit this attendance</span>}
                </>
              )}
            </div>
            <input id="attdate" type="date" className="input" value={data.date} onChange={(e) => changeDate(e.target.value)} style={{ width: 200 }} />
          </div>
          {day.length > 0 && (
            <div className="field">
              <span className="lbl">Period</span>
              <div role="group" aria-label="Period" className="seg">
                {day.map((s) => (
                  <button
                    key={`${s.coursePeriodId}-${s.periodId}`}
                    aria-pressed={s.coursePeriodId === coursePeriodId && s.periodId === data.periodId}
                    title={`${s.courseTitle} (${s.sectionCode})${s.attendance?.taken ? ' · taken' : ''}`}
                    onClick={() => navigate(`/attendance/${s.coursePeriodId}`, { date: data.date, period: s.periodId })}
                  >
                    {s.period}
                  </button>
                ))}
              </div>
            </div>
          )}
          {data.periods.length > 1 && (
            <div className="field">
              <label htmlFor="attper">Meeting</label>
              <div className="select">
                <select id="attper" value={data.periodId} onChange={(e) => navigate(`/attendance/${coursePeriodId}`, { date: data.date, period: e.target.value })}>
                  {data.periods.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.title}
                    </option>
                  ))}
                </select>
              </div>
            </div>
          )}
        </div>

        {!data.canTake ? (
          <div className="notice warn" role="status">
            <span className="dot" />
            <span>{data.warnings.join(' ')}</span>
          </div>
        ) : data.taken ? (
          <div className="notice ok" role="status">
            <span>Attendance taken for period {periodName}.</span>
          </div>
        ) : (
          <div className="notice warn" role="status">
            <span className="dot" />
            <span>
              Attendance not taken yet for period {periodName}.
              {defaultCode && (
                <>
                  {' '}
                  Unmarked students are saved as <b>{defaultCode.title}</b>.
                </>
              )}
            </span>
          </div>
        )}

        <section className="sec" aria-label={`${data.section.sectionCode} ${data.section.courseTitle}`}>
          <div className="sec-hdr">
            <h2 className="with-icon">
              <SubjectIcon courseTitle={data.section.courseTitle} size={22} />
              {data.section.sectionCode} {data.section.courseTitle}
            </h2>
          </div>
          {data.categories.length > 1 && (
            <div className="tabs" role="tablist">
              {data.categories.map((c) => (
                <button
                  key={c.id}
                  role="tab"
                  aria-selected={c.id === data.categoryId}
                  onClick={() => navigate(`/attendance/${coursePeriodId}`, { date: data.date, period: data.periodId, category: c.id })}
                >
                  {c.title}
                </button>
              ))}
            </div>
          )}

          {data.canTake && (
            <>
              <div className="hide-sm" style={{ overflowX: 'auto' }}>
                <table className="att" style={{ minWidth: 760 }}>
                  <thead>
                    <tr>
                      <th scope="col" style={{ width: '32%' }}>
                        STUDENTS
                        <span style={{ display: 'block', fontWeight: 400 }}>{students.length}</span>
                      </th>
                      <th scope="col" style={{ width: '22%', textAlign: 'center' }}>
                        <span className="code-counts">
                          {data.codes.map((c) => (
                            <span key={c.id}>{c.title.toUpperCase()}</span>
                          ))}
                        </span>
                        <span className="code-counts" style={{ fontWeight: 400 }}>
                          {data.codes.map((c) => (
                            <span key={c.id}>{counts[c.id] ?? 0}</span>
                          ))}
                        </span>
                      </th>
                      <th scope="col" style={{ width: '13%' }}>
                        OFFICE
                      </th>
                      <th scope="col" style={{ width: '33%' }}>
                        TEACHER COMMENT
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    {students.map((s) => {
                      const name = lastFirst(s);
                      return (
                        <tr key={s.studentId}>
                          <th scope="row">
                            <span className="gl">{s.grade}</span>
                            <button className="stu" onClick={() => setCard(s.studentId)}>
                              {name}
                            </button>
                          </th>
                          <td style={{ textAlign: 'center' }}>
                            <CodeButtons
                              codes={data.codes}
                              value={effective(s)}
                              light={!marks[s.studentId]}
                              disabled={readOnly}
                              studentName={name}
                              onPick={(id) => setMarks((m) => ({ ...m, [s.studentId]: id }))}
                            />
                          </td>
                          <td>
                            {s.office && (
                              <span className="office">
                                <span className="chip" title={s.office.title ?? ''}>
                                  {s.office.shortName || s.office.title}
                                </span>
                                {s.office.comment && <span>{s.office.comment}</span>}
                              </span>
                            )}
                            {s.dailyComment && <span className="office"><span>Day: {s.dailyComment}</span></span>}
                          </td>
                          <td>
                            <textarea
                              className={`cmt${comments[s.studentId] ? ' has' : ''}`}
                              aria-label={`Comment for ${name}`}
                              rows={1}
                              maxLength={100}
                              readOnly={readOnly}
                              value={comments[s.studentId] ?? ''}
                              onChange={(e) => setComments((c) => ({ ...c, [s.studentId]: e.target.value }))}
                            />
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
              <ul className="att-list">
                <li className="lhdr">
                  <span>STUDENTS {students.length}</span>
                  <span>{data.codes.map((c) => `${c.shortName} ${counts[c.id] ?? 0}`).join(' · ')}</span>
                </li>
                {students.map((s) => {
                  const name = lastFirst(s);
                  return (
                    <li key={s.studentId}>
                      <div className="row">
                        <span className="nm">
                          <span className="gl">{s.grade}</span>
                          <button className="stu" onClick={() => setCard(s.studentId)}>
                            {name}
                          </button>
                        </span>
                        <CodeButtons
                          codes={data.codes}
                          value={effective(s)}
                          light={!marks[s.studentId]}
                          disabled={readOnly}
                          small
                          studentName={name}
                          onPick={(id) => setMarks((m) => ({ ...m, [s.studentId]: id }))}
                        />
                      </div>
                      <div className="note">
                        {s.office && (
                          <div>
                            <span className="chip">{s.office.shortName || s.office.title}</span> Office: {s.office.comment}
                          </div>
                        )}
                        <textarea
                          className={`cmt${comments[s.studentId] ? ' has' : ''}`}
                          aria-label={`Comment for ${name}`}
                          rows={1}
                          maxLength={100}
                          placeholder="Comment"
                          readOnly={readOnly}
                          value={comments[s.studentId] ?? ''}
                          onChange={(e) => setComments((c) => ({ ...c, [s.studentId]: e.target.value }))}
                        />
                      </div>
                    </li>
                  );
                })}
              </ul>
              {students.length === 0 && <div className="empty">No students are scheduled in this section on this date.</div>}
            </>
          )}
        </section>
      </div>
      {data.canTake && data.editable && students.length > 0 && (
        <div className="savebar">
          <button className="btn primary big" onClick={save} disabled={saving}>
            {saving ? 'Saving…' : 'Save'}
          </button>
          {message ? (
            <span className={`msg ${message.kind}`} role="status">
              {message.text}
            </span>
          ) : (
            dirty && <span className="msg">Unsaved changes</span>
          )}
        </div>
      )}
      {card !== null && <StudentCard studentId={card} coursePeriodId={coursePeriodId} onClose={() => setCard(null)} />}
    </Page>
  );
}
