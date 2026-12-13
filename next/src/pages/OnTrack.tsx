import { Fragment, useEffect, useMemo, useState } from 'react';
import { api, type OnTrack, type OnTrackClass, type OnTrackStudent } from '../api';
import { Page } from '../App';
import { SubjectIcon } from '../components/SubjectIcon';
import { lastFirst, mdy, pct } from '../format';
import { Icon } from '../icons';
import { href, replaceRoute } from '../router';

type Show = 'all' | 'failing' | 'passing' | 'missing' | 'ungraded';
type Sort = 'name' | 'average' | 'gpa' | 'failing' | 'missing';

const low = (p: number | null | undefined) => p !== null && p !== undefined && p < 70;

const cohortLabel = (n: number | null | undefined) => (n === 12 ? 'Graduation' : n === 8 ? 'Promotion to high school' : 'Promotion');

/**
 * On Track: a grade level's students (8th and 12th first) for a quarter, their
 * average grade and the classes they are failing, with what to follow up on.
 * Filters live in the address so Back from a student returns to the same view.
 */
export function OnTrackPage({ grade, mp, show, course, sort }: { grade?: number; mp?: number; show: string; course?: number; sort: string }) {
  const [data, setData] = useState<OnTrack | null>(null);
  const [error, setError] = useState('');
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState<number | null>(null);

  useEffect(() => {
    let live = true;
    setData(null);
    setError('');
    api
      .onTrack(grade, mp)
      .then((d) => live && setData(d))
      .catch(() => live && setError('Could not load grades for this grade level.'));
    return () => {
      live = false;
    };
  }, [grade, mp]);

  const view: Show = show === 'failing' || show === 'passing' || show === 'missing' || show === 'ungraded' ? show : 'all';
  const order: Sort = sort === 'average' || sort === 'gpa' || sort === 'failing' || sort === 'missing' ? sort : 'name';

  const go = (q: { grade?: number; mp?: number; show?: Show; course?: number | null; sort?: Sort }) => {
    const v = { grade, mp, show: view, course, sort: order, ...q };
    replaceRoute('/on-track', {
      grade: v.grade,
      mp: v.mp,
      show: v.show === 'all' ? undefined : v.show,
      course: v.course ?? undefined,
      sort: v.sort === 'name' ? undefined : v.sort,
    });
  };

  const students = data?.students ?? [];

  const stats = useMemo(() => {
    const averages = students.map((s) => s.average).filter((a): a is number => a !== null);
    const gpas = students.map((s) => s.gpa).filter((a): a is number => a !== null);
    return {
      failing: students.filter((s) => s.failing > 0).length,
      failingClasses: students.reduce((n, s) => n + s.failing, 0),
      missing: students.filter((s) => s.missing > 0).length,
      ungraded: students.filter((s) => s.graded === 0).length,
      average: averages.length ? averages.reduce((a, b) => a + b, 0) / averages.length : null,
      gpa: gpas.length ? gpas.reduce((a, b) => a + b, 0) / gpas.length : null,
      below70: averages.filter((a) => a < 70).length,
    };
  }, [students]);

  // Failing grades by section: where to follow up with teachers.
  const byCourse = useMemo(() => {
    const map = new Map<number, { c: OnTrackClass; failing: number; students: number }>();
    for (const s of students)
      for (const c of s.classes) {
        if (!map.has(c.coursePeriodId)) map.set(c.coursePeriodId, { c, failing: 0, students: 0 });
        const row = map.get(c.coursePeriodId)!;
        row.students++;
        if (c.failing) row.failing++;
      }
    return [...map.values()].filter((r) => r.failing > 0).sort((a, b) => b.failing - a.failing || a.c.courseTitle.localeCompare(b.c.courseTitle));
  }, [students]);

  const shown = useMemo(() => {
    const q = query.trim().toLowerCase();
    const list = students.filter((s) => {
      if (view === 'failing' && !s.failing) return false;
      if (view === 'passing' && (s.failing > 0 || s.graded === 0)) return false;
      if (view === 'missing' && !s.missing) return false;
      if (view === 'ungraded' && s.graded > 0) return false;
      if (course && !s.classes.some((c) => c.coursePeriodId === course && c.failing)) return false;
      if (q && ![s.firstName, s.lastName, s.middleName, String(s.studentId)].some((v) => v.toLowerCase().includes(q))) return false;
      return true;
    });
    const nullsLast = (a: number | null, b: number | null, dir: number) => (a === null ? (b === null ? 0 : 1) : b === null ? -1 : dir * (a - b));
    const byName = (a: OnTrackStudent, b: OnTrackStudent) => a.lastName.localeCompare(b.lastName) || a.firstName.localeCompare(b.firstName);
    return [...list].sort((a, b) => {
      const r =
        order === 'average'
          ? nullsLast(a.average, b.average, 1)
          : order === 'gpa'
            ? nullsLast(a.gpa, b.gpa, 1)
            : order === 'failing'
              ? b.failing - a.failing || nullsLast(a.average, b.average, 1)
              : order === 'missing'
                ? b.missing - a.missing
                : 0;
      return r || byName(a, b);
    });
  }, [students, view, course, query, order]);

  if (error)
    return (
      <Page title="On Track" area="Grades">
        <div className="notice err">{error}</div>
      </Page>
    );

  const key = data?.gradeLevels.filter((l) => l.key) ?? [];
  const others = data?.gradeLevels.filter((l) => !l.key) ?? [];
  const level = data?.gradeLevel;
  const courseRow = course ? byCourse.find((r) => r.c.coursePeriodId === course) : undefined;

  const SortTh = ({ s, children, className }: { s: Sort; children: React.ReactNode; className?: string }) => (
    <th className={className} aria-sort={order === s ? (s === 'name' ? 'ascending' : s === 'failing' || s === 'missing' ? 'descending' : 'ascending') : undefined}>
      <button type="button" className="th-sort" onClick={() => go({ sort: s })}>
        {children}
        {order === s && <span aria-hidden="true">{s === 'failing' || s === 'missing' ? ' ▼' : ' ▲'}</span>}
      </button>
    </th>
  );

  return (
    <Page title="On Track" area="Grades">
      <div className="panel pad" style={{ marginBottom: 12 }}>
        <div className="gb-filters ms-filters">
          <div className="field">
            <span className="lbl" id="otg">
              Grade level
            </span>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              {key.length > 0 && (
                <div className="seg" role="group" aria-labelledby="otg">
                  {key.map((l) => (
                    <button key={l.id} type="button" aria-pressed={level?.id === l.id} onClick={() => go({ grade: l.id, course: null })} title={`${l.students} students`}>
                      {l.title}
                    </button>
                  ))}
                </div>
              )}
              {others.length > 0 && (
                <div className="select">
                  <select
                    aria-label="Other grade level"
                    value={level && !level.key ? level.id : 0}
                    onChange={(e) => Number(e.target.value) && go({ grade: Number(e.target.value), course: null })}
                    style={{ width: 150 }}
                  >
                    <option value={0}>Other grade…</option>
                    {others.map((l) => (
                      <option key={l.id} value={l.id}>
                        {l.title} ({l.students})
                      </option>
                    ))}
                  </select>
                  <Icon name="dropdown" size={24} color="#424242" />
                </div>
              )}
            </div>
          </div>
          {data && (
            <div className="field">
              <span className="lbl" id="otq">
                Quarter
              </span>
              <div className="seg" role="group" aria-labelledby="otq">
                {data.markingPeriods.map((m) => (
                  <button
                    key={m.id}
                    type="button"
                    aria-pressed={m.id === data.markingPeriod.id}
                    title={`${m.title}: ${mdy(m.startDate)} – ${mdy(m.endDate)}`}
                    onClick={() => go({ mp: m.id, course: null })}
                  >
                    {m.shortName || m.title}
                  </button>
                ))}
              </div>
            </div>
          )}
          <div className="field">
            <label htmlFor="otf">Find</label>
            <input id="otf" className="input" type="search" placeholder="Student name or ID" value={query} onChange={(e) => setQuery(e.target.value)} style={{ width: 200 }} />
          </div>
        </div>
        {data && level && (
          <div className="ms-summary ot-summary">
            <span>
              <b>{level.title}</b> · {cohortLabel(level.number)} · {data.markingPeriod.title}
              {data.markingPeriod.id === data.currentMarkingPeriodId && ' (current)'}
            </span>
            <span>
              Grade average <b className={low(stats.average) ? 'low' : undefined}>{stats.average !== null ? pct(stats.average) : '—'}</b>
            </span>
            {stats.gpa !== null && (
              <span>
                Average GPA <b>{stats.gpa.toFixed(2)}</b>
              </span>
            )}
            {stats.below70 > 0 && (
              <span>
                <b>{stats.below70}</b> averaging below 70%
              </span>
            )}
          </div>
        )}
      </div>

      {!data && <div className="panel empty">Loading…</div>}
      {data && !level && <div className="panel empty">This school has no grade levels.</div>}
      {data && level && (
        <>
          <div className="ot-show">
            <span className="lbl" id="otshow">
              Show
            </span>
            <div className="seg ot-seg" role="group" aria-labelledby="otshow">
              {(
                [
                  ['all', 'All students', students.length, ''],
                  ['failing', 'Failing a class', stats.failing, stats.failing ? 'bad' : ''],
                  ['passing', 'Passing every class', students.length - stats.failing - stats.ungraded, ''],
                  ['missing', 'Missing work', stats.missing, stats.missing ? 'warn' : ''],
                  ['ungraded', 'No grades yet', stats.ungraded, ''],
                ] as [Show, string, number, string][]
              ).map(([v, label, n, tone]) => (
                <button key={v} type="button" aria-pressed={view === v && !course} onClick={() => go({ show: v, course: null })}>
                  {label} <span className={`ot-n ${tone}`}>{n}</span>
                </button>
              ))}
            </div>
            {stats.failingClasses > stats.failing && (
              <span className="muted">
                {stats.failingClasses} failing grades among {stats.failing} students
              </span>
            )}
          </div>

          <div className="ot-layout">
            <div className="panel ot-main">
              {courseRow && (
                <div className="notice info" style={{ margin: 12 }}>
                  Students failing {courseRow.c.sectionCode} {courseRow.c.courseTitle} ({courseRow.c.teacher}).{' '}
                  <button type="button" className="linkish" onClick={() => go({ course: null })}>
                    Show all
                  </button>
                </div>
              )}
              <table className="list ot-tbl">
                <thead>
                  <tr>
                    <th style={{ width: 32 }} aria-label="Details" />
                    <SortTh s="name">Student</SortTh>
                    <th className="hide-sm">ID</th>
                    <SortTh s="average" className="num">
                      Average
                    </SortTh>
                    <SortTh s="gpa" className="num hide-sm">
                      GPA
                    </SortTh>
                    <SortTh s="failing">Failing</SortTh>
                    <SortTh s="missing" className="num hide-sm">
                      Missing
                    </SortTh>
                  </tr>
                </thead>
                <tbody>
                  {shown.map((s) => {
                    const isOpen = open === s.studentId;
                    const failing = s.classes.filter((c) => c.failing);
                    return (
                      <Fragment key={s.studentId}>
                        <tr className={`clickable${isOpen ? ' open' : ''}${s.failing ? ' failing' : ''}`} onClick={() => setOpen(isOpen ? null : s.studentId)}>
                          <td>
                            <Icon name={isOpen ? 'chevD' : 'chevR'} size={20} color="#616161" />
                          </td>
                          <td>
                            <a href={href(`/students/${s.studentId}/grades`, { mp: data.markingPeriod.id })} onClick={(e) => e.stopPropagation()}>
                              {lastFirst(s)}
                            </a>
                          </td>
                          <td className="hide-sm mono">{s.studentId}</td>
                          <td className={`num${low(s.average) ? ' low' : ''}`}>
                            {s.average !== null ? pct(s.average) : <span className="muted">—</span>}
                            {s.graded > 0 && <div className="muted ot-sub">{s.graded} {s.graded === 1 ? 'class' : 'classes'}</div>}
                          </td>
                          <td className="num hide-sm">{s.gpa !== null ? s.gpa.toFixed(2) : <span className="muted">—</span>}</td>
                          <td>
                            {s.graded === 0 ? (
                              <span className="muted">No grades</span>
                            ) : failing.length === 0 ? (
                              <span className="ot-ok">
                                <Icon name="check" size={16} /> Passing
                              </span>
                            ) : (
                              <span className="ot-fails">
                                {failing.map((c) => (
                                  <span key={c.coursePeriodId} className="ot-fail" title={`${c.courseTitle} · ${c.teacher}${c.source === 'posted' ? ' · posted grade' : ' · grade book'}`}>
                                    {c.courseTitle} <b>{c.letter ?? ''}</b>
                                    {c.percent !== null && ` ${Math.round(c.percent)}%`}
                                  </span>
                                ))}
                              </span>
                            )}
                          </td>
                          <td className={`num hide-sm${s.missing ? ' warn-n' : ''}`}>{s.missing || <span className="muted">0</span>}</td>
                        </tr>
                        {isOpen && (
                          <tr className="ot-detail-row">
                            <td colSpan={7}>
                              <Classes student={s} mp={data.markingPeriod.id} showLetter={data.showLetter} showPercent={data.showPercent} />
                            </td>
                          </tr>
                        )}
                      </Fragment>
                    );
                  })}
                </tbody>
              </table>
              {shown.length === 0 && (
                <div className="empty">
                  {students.length === 0 ? `No ${level.title} students are enrolled.` : view === 'failing' ? 'No one is failing a class.' : 'No students match.'}
                </div>
              )}
              <div className="list-ftr">
                Showing {shown.length} of {students.length} students. Each class's grade is its posted {data.markingPeriod.shortName} grade, else the grade book now. Failing: the grade earns no credit.
              </div>
            </div>

            <div className="panel ot-side">
              <div className="stu-bar">
                <b>Failing grades by class</b>
              </div>
              {byCourse.length === 0 ? (
                <div className="empty" style={{ padding: '24px 16px' }}>
                  No failing grades in {data.markingPeriod.shortName || data.markingPeriod.title}.
                </div>
              ) : (
                <table className="list compact ot-courses">
                  <tbody>
                    {byCourse.map((r) => (
                      <tr key={r.c.coursePeriodId} className={`clickable${course === r.c.coursePeriodId ? ' here' : ''}`} onClick={() => go({ course: course === r.c.coursePeriodId ? null : r.c.coursePeriodId, show: 'all' })}>
                        <td>
                          <span className="with-icon">
                            <SubjectIcon courseTitle={r.c.courseTitle} subject={r.c.subject} size={16} />
                            {r.c.courseTitle}
                          </span>
                          <div className="muted">
                            {r.c.period && `Per ${r.c.period} · `}
                            {r.c.teacher}
                          </div>
                        </td>
                        <td className="num nowrap">
                          <b className="low">{r.failing}</b>
                          <span className="muted"> of {r.students}</span>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>
          </div>
        </>
      )}
    </Page>
  );
}

/** A student's classes for the quarter, failing ones first, with links to the grade book breakdown. */
function Classes({ student, mp, showLetter, showPercent }: { student: OnTrackStudent; mp: number; showLetter: boolean; showPercent: boolean }) {
  if (student.classes.length === 0) return <div className="muted" style={{ padding: '4px 0 8px' }}>No graded classes this quarter.</div>;
  const classes = [...student.classes].sort((a, b) => Number(b.failing) - Number(a.failing));
  return (
    <table className="list compact ot-classes">
      <thead>
        <tr>
          <th>Per</th>
          <th>Class</th>
          <th className="hide-sm">Teacher</th>
          <th className="num">Grade</th>
          <th className="hide-sm">From</th>
          <th className="num">Missing</th>
          <th aria-label="Grade book" />
        </tr>
      </thead>
      <tbody>
        {classes.map((c) => (
          <tr key={c.coursePeriodId} className={c.failing ? 'failing' : undefined}>
            <td>{c.period}</td>
            <td>
              <span className="with-icon">
                <SubjectIcon courseTitle={c.courseTitle} subject={c.subject} size={16} />
                {c.courseTitle}
              </span>
              {c.failing && <span className="asg-status missing">Failing</span>}
            </td>
            <td className="hide-sm">{c.teacher}</td>
            <td className={`num nowrap${c.failing || low(c.percent) ? ' low' : ''}`}>
              {c.source === null ? (
                <span className="muted">—</span>
              ) : (
                <>
                  {showLetter && c.letter && <b>{c.letter}</b>}
                  {showPercent && c.percent !== null && <span className={showLetter && c.letter ? 'muted pct' : undefined}>{pct(c.percent)}</span>}
                </>
              )}
            </td>
            <td className="hide-sm muted">{c.source === 'posted' ? 'Report card' : c.source === 'gradebook' ? 'Grade book' : ''}</td>
            <td className={`num${c.missing ? ' warn-n' : ''}`}>{c.missing || <span className="muted">0</span>}</td>
            <td className="nowrap">
              <a href={href(`/students/${student.studentId}/grades`, { mp, cp: c.coursePeriodId })}>Grade book</a>
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
