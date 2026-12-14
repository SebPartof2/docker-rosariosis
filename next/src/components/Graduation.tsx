import { Fragment, useEffect, useState } from 'react';
import { gradApi, type GradAudit, type GradAuditCourse, type GradItem, type GradPartStatus, type GradStatus } from '../api';
import { Icon } from '../icons';
import { href, replaceRoute } from '../router';

/** Credits as written: 1, 0.5, 0.25. */
export function cr(n: number | null | undefined): string {
  if (n === null || n === undefined) return '—';
  return String(Math.round(n * 100) / 100);
}

const STATUS: Record<GradStatus, [string, string]> = {
  complete: ['Complete', 'gr-ok'],
  on_track: ['On track', 'gr-track'],
  behind: ['Behind', 'gr-behind'],
  no_plan: ['No plan', 'gr-none'],
};

const PART: Record<GradPartStatus, [string, string]> = {
  met: ['Met', 'gr-ok'],
  in_progress: ['In progress', 'gr-track'],
  short: ['Short', 'gr-behind'],
  not_yet: ['To do', 'gr-none'],
};

export function GradStatusChip({ status }: { status: GradStatus }) {
  const [label, cls] = STATUS[status];
  return <span className={`gr-chip ${cls}`}>{label}</span>;
}

function PartChip({ status }: { status: GradPartStatus }) {
  const [label, cls] = PART[status];
  return <span className={`gr-chip ${cls}`}>{label}</span>;
}

/** Where the student stands for their grade level. */
function PaceNote({ a }: { a: NonNullable<GradAudit['audit']> }) {
  const p = a.pace;
  if (a.status === 'complete') return null;
  if (p.final) {
    const when = p.grade ? `Final year (grade ${p.grade})` : 'Judged as the final year';
    return a.status === 'behind' && a.short.length > 0 ? (
      <p className="hint warn">
        {when}: short even if every current and requested class is passed: {a.short.join(', ')}.
      </p>
    ) : (
      <p className="hint">{when}: on track to finish if every current and requested class is passed.</p>
    );
  }
  const have = a.earned + a.inProgress;
  const pace = `Year ${p.year} of ${p.years}${p.grade ? ` (grade ${p.grade})` : ''}: ${cr(p.expected)} credits expected by the end of the year`;
  return (
    <>
      <p className={a.status === 'behind' ? 'hint warn' : 'hint'}>
        {pace}; {cr(have)} with current and requested classes{a.status === 'behind' ? `, ${cr((p.expected ?? 0) - have)} behind pace` : ''}.
      </p>
      {a.short.length > 0 && <p className="hint">Still to take before graduation: {a.short.join(', ')}.</p>}
    </>
  );
}

/** Earned (solid) and in progress (light) out of the required credits. */
export function GradBar({ earned, inProgress, required, small = false }: { earned: number; inProgress: number; required: number; small?: boolean }) {
  const max = Math.max(required, earned + inProgress, 0.01);
  const e = Math.min(100, (earned / max) * 100);
  const p = Math.min(100 - e, (inProgress / max) * 100);
  const goal = required > 0 ? Math.min(100, (required / max) * 100) : null;
  return (
    <div className={`gr-bar${small ? ' small' : ''}`} role="img" aria-label={`${cr(earned)} earned, ${cr(inProgress)} in progress, of ${cr(required)} credits`}>
      <span className="e" style={{ width: `${e}%` }} />
      <span className="p" style={{ width: `${p}%` }} />
      {goal !== null && goal < 100 && <i style={{ left: `${goal}%` }} />}
    </div>
  );
}

const schoolYear = (y: number) => `${y}–${String(y + 1).slice(2)}`;

const SOURCE: Record<GradAuditCourse['source'], string> = {
  course: '',
  title: 'Older grade: settings of the course with the same title',
  category: 'Older grade: group from its Credit Category',
  none: 'No credit group: counts as an elective',
};

/**
 * Graduation tab of the student profile: the student's plan (or another one, to
 * compare), requirement by requirement, then every course with its credits.
 */
export function StudentGraduation({ studentId, plan }: { studentId: number; plan?: number }) {
  const [data, setData] = useState<GradAudit | null>(null);
  const [error, setError] = useState('');
  const [open, setOpen] = useState<Record<string, boolean>>({});
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');

  const load = () =>
    gradApi
      .audit(studentId, plan)
      .then(setData)
      .catch(() => setError('Could not load the graduation audit.'));

  useEffect(() => {
    setData(null);
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [studentId, plan]);

  if (error) return <div className="notice err">{error}</div>;
  if (!data) return <div className="panel empty">Loading…</div>;

  const courseOf = new Map(data.courses.map((c) => [c.key, c]));
  const groupName = (id: number | null) => (id ? data.groups.find((g) => g.id === id)?.title ?? '' : '');
  const tagNames = (ids: number[]) => ids.map((id) => data.tags.find((t) => t.id === id)?.title).filter(Boolean).join(', ');

  async function assign(planId: number | null) {
    setBusy(true);
    setNotice('');
    try {
      await gradApi.assign([studentId], planId);
      setNotice(planId ? 'Plan assigned.' : 'Plan removed.');
      if (plan) replaceRoute(`/students/${studentId}/graduation`);
      else await load();
    } catch {
      setNotice('Could not change the plan.');
    }
    setBusy(false);
  }

  const a = data.audit;
  const toggle = (id: string) => setOpen((o) => ({ ...o, [id]: !o[id] }));

  const items = (list: GradItem[]) => (
    <table className="gr-items">
      <tbody>
        {list.map((it) => {
          const c = courseOf.get(it.key);
          if (!c) return null;
          return (
            <tr key={it.key}>
              <td className="muted">{schoolYear(c.syear)}</td>
              <td>{c.courseTitle}</td>
              <td className="muted hide-sm">{c.term}</td>
              <td className="num">
                {it.earned > 0 && <span>{cr(it.earned)} earned</span>}
                {it.earned > 0 && it.inProgress > 0 && ' + '}
                {it.inProgress > 0 && <span className="muted">{cr(it.inProgress)} in progress</span>}
              </td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );

  return (
    <>
      {notice && <div className="notice ok">{notice}</div>}
      <div className="panel pad gr-top">
        <div className="gr-plan-row">
          <div className="field">
            <label htmlFor="gr-plan">Graduation plan</label>
            <div className="select">
              <select
                id="gr-plan"
                value={data.plan?.id ?? 0}
                onChange={(e) => {
                  const id = Number(e.target.value);
                  replaceRoute(`/students/${studentId}/graduation`, { plan: id && id !== data.assignedPlanId ? id : undefined });
                }}
                style={{ minWidth: 260 }}
              >
                {!data.assignedPlanId && <option value={0}>No plan assigned</option>}
                {data.plans.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.title} ({cr(p.totalCredits)} credits){p.id === data.assignedPlanId ? ' — assigned' : ''}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          {data.canAssign && data.plan && data.whatIf && (
            <button type="button" className="btn primary" disabled={busy} onClick={() => assign(data.plan!.id)}>
              Assign this plan
            </button>
          )}
          {data.canAssign && data.assignedPlanId && !data.whatIf && (
            <button type="button" className="btn" disabled={busy} onClick={() => window.confirm('Take this student off their plan?') && assign(null)}>
              Remove plan
            </button>
          )}
          {data.canSetup && (
            <a className="btn" href={href('/graduation')}>
              Graduation setup
            </a>
          )}
        </div>
        {data.whatIf && (
          <div className="notice info" style={{ margin: '12px 0 0' }}>
            {data.assignedPlanId ? 'Comparing with another plan: the student stays on their own until you assign this one.' : 'Checking a plan the student is not on.'}
          </div>
        )}
        {!data.plans.length && (
          <p className="muted" style={{ margin: '12px 0 0' }}>
            No graduation plans yet. {data.canSetup ? <a href={href('/graduation')}>Create one in Graduation.</a> : 'An administrator creates them in Graduation.'}
          </p>
        )}
        {a && data.plan && (
          <div className="gr-summary">
            <div className="gr-summary-head">
              <GradStatusChip status={a.status} />
              <span className="gr-big">
                <b>{cr(a.earned)}</b> of {cr(a.required)} credits earned
              </span>
              {a.inProgress > 0 && <span className="muted">{cr(a.inProgress)} in progress</span>}
              {a.needed > 0 && <span className="gr-need">{cr(a.needed)} more needed</span>}
            </div>
            <GradBar earned={a.earned} inProgress={a.inProgress} required={a.required} />
            <PaceNote a={a} />
            {data.plan.description && <p className="muted" style={{ margin: '8px 0 0' }}>{data.plan.description}</p>}
          </div>
        )}
      </div>

      {a && (
        <div className="panel" style={{ marginTop: 12 }}>
          <table className="list gr-reqs">
            <thead>
              <tr>
                <th>Requirement</th>
                <th className="num">Required</th>
                <th className="num">Earned</th>
                <th className="num hide-sm">In progress</th>
                <th className="num">Needed</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              {a.requirements.map((r) => {
                const isOpen = !!open[r.id];
                const groups =
                  r.kind === 'electives'
                    ? 'Credits no other requirement took'
                    : r.kind === 'tags'
                      ? `Courses tagged ${tagNames(r.tagIds)}`
                      : r.groupIds.map(groupName).join(', ');
                return (
                  <Fragment key={r.id}>
                    <tr className="clickable" onClick={() => toggle(r.id)}>
                      <td>
                        <button type="button" className="stu-course" aria-expanded={isOpen}>
                          <Icon name={isOpen ? 'chevD' : 'chevR'} size={20} color="#616161" />
                          <b>{r.title}</b>
                        </button>
                        {groups !== r.title && <div className="hint">{groups}</div>}
                      </td>
                      <td className="num">{cr(r.credits)}</td>
                      <td className="num">{cr(r.earned)}</td>
                      <td className="num hide-sm">{r.inProgress ? cr(r.inProgress) : <span className="muted">—</span>}</td>
                      <td className="num">{r.needed ? <b>{cr(r.needed)}</b> : <span className="muted">—</span>}</td>
                      <td>
                        <PartChip status={r.status} />
                      </td>
                    </tr>
                    {isOpen && (
                      <tr className="gr-open">
                        <td colSpan={6}>{r.items.length ? items(r.items) : <span className="muted">No courses yet.</span>}</td>
                      </tr>
                    )}
                    {r.subs.map((s) => {
                      const subOpen = !!open[s.id];
                      return (
                        <Fragment key={s.id}>
                          <tr className="gr-sub clickable" onClick={() => toggle(s.id)}>
                            <td>
                              <button type="button" className="stu-course" aria-expanded={subOpen}>
                                <Icon name={subOpen ? 'chevD' : 'chevR'} size={18} color="#757575" />
                                {s.title}
                              </button>
                              <div className="hint">Courses tagged {tagNames(s.tagIds)}</div>
                            </td>
                            <td className="num">{cr(s.credits)}</td>
                            <td className="num">{cr(s.earned)}</td>
                            <td className="num hide-sm">{s.inProgress ? cr(s.inProgress) : <span className="muted">—</span>}</td>
                            <td className="num">{s.needed ? <b>{cr(s.needed)}</b> : <span className="muted">—</span>}</td>
                            <td>
                              <PartChip status={s.status} />
                            </td>
                          </tr>
                          {subOpen && (
                            <tr className="gr-open gr-sub">
                              <td colSpan={6}>{s.items.length ? items(s.items) : <span className="muted">No courses yet.</span>}</td>
                            </tr>
                          )}
                        </Fragment>
                      );
                    })}
                  </Fragment>
                );
              })}
              {a.extra.length > 0 && (
                <>
                  <tr className="clickable" onClick={() => toggle('extra')}>
                    <td>
                      <button type="button" className="stu-course" aria-expanded={!!open.extra}>
                        <Icon name={open.extra ? 'chevD' : 'chevR'} size={20} color="#616161" />
                        Beyond the requirements
                      </button>
                      <div className="hint">Counts toward the total only</div>
                    </td>
                    <td className="num muted">—</td>
                    <td className="num">{cr(a.extra.reduce((s, i) => s + i.earned, 0))}</td>
                    <td className="num hide-sm">{a.extra.some((i) => i.inProgress > 0) ? cr(a.extra.reduce((s, i) => s + i.inProgress, 0)) : '—'}</td>
                    <td />
                    <td />
                  </tr>
                  {open.extra && (
                    <tr className="gr-open">
                      <td colSpan={6}>{items(a.extra)}</td>
                    </tr>
                  )}
                </>
              )}
              <tr className="gr-total">
                <td>
                  <b>Total credits</b>
                </td>
                <td className="num">
                  <b>{cr(a.required)}</b>
                </td>
                <td className="num">
                  <b>{cr(a.earned)}</b>
                </td>
                <td className="num hide-sm">{a.inProgress ? cr(a.inProgress) : '—'}</td>
                <td className="num">{a.needed ? <b>{cr(a.needed)}</b> : '—'}</td>
                <td />
              </tr>
            </tbody>
          </table>
        </div>
      )}

      <div className="panel" style={{ marginTop: 12 }}>
        <div className="gr-h">
          <h2>Courses</h2>
          <span className="muted">Posted grades of every year, this year's classes and requested courses. Credits not posted yet are in progress.</span>
        </div>
        {data.courses.length ? (
          <table className="list gr-courses">
            <thead>
              <tr>
                <th>Year</th>
                <th>Course</th>
                <th className="hide-sm">Term</th>
                <th>Grade</th>
                <th>Credit group</th>
                <th className="num">Earned</th>
                <th className="num hide-sm">In progress</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {data.courses.map((c) => (
                <tr key={c.key} className={c.state === 'repeat' ? 'gr-dim' : ''}>
                  <td className="muted">{schoolYear(c.syear)}</td>
                  <td>
                    {c.courseTitle}
                    {c.otherSchool && <span className="tag">Other school</span>}
                    {c.requested && <span className="tag">Requested</span>}
                  </td>
                  <td className="hide-sm muted">{c.term}</td>
                  <td>{c.letter ?? <span className="muted">—</span>}</td>
                  <td title={SOURCE[c.source]}>
                    {groupName(c.groupId) || <span className="muted">None</span>}
                    {c.tagIds.length > 0 && <div className="hint">{tagNames(c.tagIds)}</div>}
                    {(c.source === 'title' || c.source === 'category') && <div className="hint">{c.source === 'title' ? 'By course title' : 'By Credit Category'}</div>}
                  </td>
                  <td className="num">{c.attempted ? `${cr(c.earned)} / ${cr(c.attempted)}` : '—'}</td>
                  <td className="num hide-sm">{c.inProgress ? cr(c.inProgress) : '—'}</td>
                  <td>
                    {c.state === 'repeat' && <span className="tag">Retake: not counted</span>}
                    {c.state === 'failed' && <span className="tag gr-tag-bad">No credit</span>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : (
          <div className="empty">No posted grades or credit-bearing classes yet.</div>
        )}
        <p className="hint" style={{ padding: '0 16px 12px', margin: 0 }}>
          Earned shows credits earned of credits attempted. A course retaken without being repeatable counts once: the attempt with the most credits.
        </p>
      </div>
    </>
  );
}
