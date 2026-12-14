import { Fragment, useEffect, useMemo, useState } from 'react';
import {
  ApiError,
  gradApi,
  type GradCourse,
  type GradGradeLevel,
  type GradGroup,
  type GradOutcome,
  type GradReport,
  type GradPaceSettings,
  type GradPlan,
  type GradRequirement,
  type GradRequirementKind,
  type GradSub,
  type GradSetup,
  type GradStudents,
  type GradTag,
} from '../api';
import { Page } from '../App';
import { cr, GradBar, GradStatusChip } from '../components/Graduation';
import { lastFirst, mdy } from '../format';
import { Icon } from '../icons';
import { href, navigate, replaceRoute, setUnsaved } from '../router';

const AREA = 'Grades';

type Tab = 'plans' | 'courses' | 'students' | 'report';

const TABS: [Tab, string][] = [
  ['plans', 'Plans'],
  ['courses', 'Credit Groups & Courses'],
  ['students', 'Students'],
  ['report', 'Graduation Report'],
];

const ERRORS: Record<string, string> = {
  not_allowed: 'Your RosarioSIS profile does not allow this.',
  title_required: 'Give the plan a name.',
  duplicate_title: 'Two entries have the same name.',
  group_used_twice: 'A credit group can serve only one requirement.',
  electives_twice: 'A plan has at most one Electives requirement.',
  requirement_needs_group: 'Each credit group requirement needs at least one credit group.',
  requirement_needs_tag: 'Each tag requirement needs at least one tag.',
  subrequirement_needs_tag: 'Each subrequirement needs at least one tag.',
  bad_field: 'Something is missing or not valid: check names and credits.',
  plan_not_found: 'This plan no longer exists.',
  grade_not_found: 'This grade level has no graduation report.',
};

function errorText(e: unknown, fallback: string): string {
  return e instanceof ApiError ? ERRORS[e.code] ?? fallback : fallback;
}

/** Graduation requirements: plans, credit groups and course settings, students' plans. */
export function GraduationPage({
  tab,
  grade,
  plan,
  q,
  sort,
  show,
}: {
  tab: string;
  grade?: number;
  plan?: number;
  q: string;
  sort?: string;
  show?: string;
}) {
  const [data, setData] = useState<GradSetup | null>(null);
  const [error, setError] = useState('');
  const current: Tab = TABS.some(([t]) => t === tab) ? (tab as Tab) : 'plans';

  useEffect(() => {
    gradApi
      .setup()
      .then(setData)
      .catch((e) => setError(errorText(e, 'Could not load graduation requirements.')));
  }, []);

  if (error) return <Page title="Graduation" area={AREA}><div className="notice err">{error}</div></Page>;
  if (!data) return <Page title="Graduation" area={AREA}><div className="panel empty">Loading…</div></Page>;

  return (
    <Page title="Graduation" area={AREA}>
      <div className="panel gr-head no-print">
        <p className="muted">
          Credits come from posted grades in RosarioSIS, including transfer grades typed in Edit Report Card Grades. Each course belongs to a credit group;
          plans ask for credits by group, and subrequirements ask for courses with a tag. Classes in progress show what a student will have if they pass.
        </p>
        <div className="tabs" role="tablist">
          {TABS.map(([t, label]) => (
            <button key={t} type="button" role="tab" aria-selected={current === t} onClick={() => navigate(t === 'plans' ? '/graduation' : `/graduation/${t}`)}>
              {label}
            </button>
          ))}
        </div>
      </div>
      {current === 'plans' && <PlansTab data={data} onChange={setData} />}
      {current === 'courses' && <CoursesTab data={data} onChange={setData} />}
      {current === 'students' && <StudentsTab grade={grade} plan={plan} q={q} />}
      {current === 'report' && <ReportTab grade={grade} sort={sort === 'rank' ? 'rank' : 'alpha'} all={show === 'all'} />}
    </Page>
  );
}

// ---------------------------------------------------------------------------
// Plans
// ---------------------------------------------------------------------------

function PlansTab({ data, onChange }: { data: GradSetup; onChange: (d: GradSetup) => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function duplicate(id: number) {
    setBusy(true);
    setError('');
    try {
      const { plan } = await gradApi.plan(id);
      const copy = await gradApi.savePlan({
        title: `Copy of ${plan.title}`.slice(0, 100),
        description: plan.description,
        totalCredits: plan.totalCredits,
        pace: plan.pace,
        requirements: plan.requirements.map((r) => ({ ...r, id: undefined, subs: r.subs.map((s) => ({ ...s, id: undefined })) })),
      });
      navigate(`/graduation/plans/${copy.plan.id}`);
    } catch (e) {
      setError(errorText(e, 'Could not copy the plan.'));
      setBusy(false);
    }
  }

  async function remove(p: GradSetup['plans'][number]) {
    if (!window.confirm(`Delete the plan "${p.title}"?${p.students ? ` Its ${p.students} student(s) will have no plan.` : ''}`)) return;
    setBusy(true);
    setError('');
    try {
      await gradApi.deletePlan(p.id);
      onChange(await gradApi.setup());
    } catch (e) {
      setError(errorText(e, 'Could not delete the plan.'));
    }
    setBusy(false);
  }

  return (
    <div className="panel" style={{ marginTop: 12 }}>
      <div className="gr-h">
        <h2>Diploma plans</h2>
        {data.canSetup && (
          <a className="btn primary" href={href('/graduation/plans/new')}>
            New plan
          </a>
        )}
      </div>
      {error && <div className="notice err" style={{ margin: '0 16px 12px' }}>{error}</div>}
      {!data.groups.length && (
        <div className="notice info" style={{ margin: '0 16px 12px' }}>
          Start with the credit groups and course settings in <a href={href('/graduation/courses')}>Credit Groups &amp; Courses</a>: plans ask for credits by group.
        </div>
      )}
      {data.plans.length ? (
        <table className="list">
          <thead>
            <tr>
              <th>Plan</th>
              <th className="num">Credits</th>
              <th className="num">Requirements</th>
              <th className="num">Students</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {data.plans.map((p) => (
              <tr key={p.id}>
                <td>
                  <a href={href(`/graduation/plans/${p.id}`)}>
                    <b>{p.title}</b>
                  </a>
                  {p.description && <div className="hint">{p.description}</div>}
                </td>
                <td className="num">{cr(p.totalCredits)}</td>
                <td className="num">{p.requirements}</td>
                <td className="num">
                  <a href={href('/graduation/students', { plan: p.id })}>{p.students}</a>
                </td>
                <td className="pl-acts">
                  <a href={href(`/graduation/plans/${p.id}`)}>{data.canSetup ? 'Edit' : 'View'}</a>
                  {data.canSetup && (
                    <>
                      <button type="button" className="linkish" disabled={busy} onClick={() => duplicate(p.id)}>
                        Duplicate
                      </button>
                      <button type="button" className="linkish danger" disabled={busy} onClick={() => remove(p)}>
                        Delete
                      </button>
                    </>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <div className="empty">No plans yet.</div>
      )}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Credit groups, tags, courses
// ---------------------------------------------------------------------------

type ListItem = { id?: number; title: string; code?: string; key: number };

let nextKey = 1;

/** Editable list of groups or tags: names in order, saved as a whole. */
function ListEditor({
  title,
  help,
  items,
  withCode,
  canEdit,
  onSave,
}: {
  title: string;
  help: string;
  items: (GradGroup | GradTag)[];
  withCode: boolean;
  canEdit: boolean;
  onSave: (list: ListItem[]) => Promise<void>;
}) {
  const initial = () => items.map((i) => ({ id: i.id, title: i.title, code: 'code' in i ? i.code : '', key: nextKey++ }));
  const [list, setList] = useState<ListItem[]>(initial);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const dirty = JSON.stringify(list.map(({ key: _k, ...r }) => r)) !== JSON.stringify(initial().map(({ key: _k, ...r }) => r));

  useEffect(() => setList(initial()), [items]); // eslint-disable-line react-hooks/exhaustive-deps

  const set = (key: number, patch: Partial<ListItem>) => setList((l) => l.map((i) => (i.key === key ? { ...i, ...patch } : i)));
  const move = (index: number, by: number) =>
    setList((l) => {
      const next = [...l];
      const [item] = next.splice(index, 1);
      next.splice(index + by, 0, item);
      return next;
    });

  async function save() {
    if (list.some((i) => !i.title.trim())) return setError('Every entry needs a name.');
    const removed = items.filter((i) => !list.some((l) => l.id === i.id));
    if (removed.length && !window.confirm(`Delete ${removed.map((r) => r.title).join(', ')}? Courses and plans lose ${removed.length > 1 ? 'them' : 'it'}.`)) return;
    setBusy(true);
    setError('');
    try {
      await onSave(list);
    } catch (e) {
      setError(errorText(e, 'Could not save.'));
    }
    setBusy(false);
  }

  return (
    <section className="panel gr-list">
      <div className="gr-h">
        <h2>{title}</h2>
      </div>
      <p className="hint" style={{ margin: '0 16px 8px' }}>{help}</p>
      <table className="list compact">
        <tbody>
          {list.map((i, index) => (
            <tr key={i.key}>
              <td>
                <input className="input" value={i.title} maxLength={100} disabled={!canEdit} aria-label="Name" onChange={(e) => set(i.key, { title: e.target.value })} style={{ width: '100%' }} />
              </td>
              {withCode && (
                <td style={{ width: 110 }}>
                  <input
                    className="input mono"
                    value={i.code}
                    maxLength={10}
                    disabled={!canEdit}
                    aria-label="Credit Category code"
                    placeholder="Code"
                    onChange={(e) => set(i.key, { code: e.target.value })}
                    style={{ width: '100%' }}
                  />
                </td>
              )}
              {canEdit && (
                <td className="gr-acts">
                  <button type="button" className="btn" disabled={index === 0} aria-label="Move up" onClick={() => move(index, -1)}>
                    ↑
                  </button>
                  <button type="button" className="btn" disabled={index === list.length - 1} aria-label="Move down" onClick={() => move(index, 1)}>
                    ↓
                  </button>
                  <button type="button" className="btn" aria-label="Remove" onClick={() => setList((l) => l.filter((x) => x.key !== i.key))}>
                    ✕
                  </button>
                </td>
              )}
            </tr>
          ))}
        </tbody>
      </table>
      {!list.length && <div className="empty" style={{ padding: 16 }}>None yet.</div>}
      {canEdit && (
        <div className="gr-list-ftr">
          <button type="button" className="btn" onClick={() => setList((l) => [...l, { title: '', code: '', key: nextKey++ }])}>
            Add
          </button>
          <span className="grow" />
          {error && <span className="ferr">{error}</span>}
          {dirty && (
            <button type="button" className="btn" onClick={() => setList(initial())}>
              Discard
            </button>
          )}
          <button type="button" className="btn primary" disabled={!dirty || busy} onClick={save}>
            Save
          </button>
        </div>
      )}
    </section>
  );
}

type CourseEdit = Pick<GradCourse, 'groupId' | 'tagIds' | 'repeatable'>;

function CoursesTab({ data, onChange }: { data: GradSetup; onChange: (d: GradSetup) => void }) {
  const [edits, setEdits] = useState<Record<number, CourseEdit>>({});
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<[string, string]>(['', '']);
  const changed = Object.keys(edits).length;

  useEffect(() => {
    setUnsaved(changed > 0);
    return () => setUnsaved(false);
  }, [changed]);

  const value = (c: GradCourse): CourseEdit => edits[c.courseId] ?? { groupId: c.groupId, tagIds: c.tagIds, repeatable: c.repeatable };

  function change(c: GradCourse, patch: Partial<CourseEdit>) {
    setEdits((all) => {
      const next = { ...value(c), ...patch };
      const same = next.groupId === c.groupId && next.repeatable === c.repeatable && [...next.tagIds].sort().join() === [...c.tagIds].sort().join() && c.mapped && !c.inherited;
      const copy = { ...all };
      if (same) delete copy[c.courseId];
      else copy[c.courseId] = next;
      return copy;
    });
    setMsg(['', '']);
  }

  async function save() {
    setBusy(true);
    try {
      const d = await gradApi.saveCourses(Object.entries(edits).map(([id, e]) => ({ courseId: Number(id), ...e })));
      setEdits({});
      onChange(d);
      setMsg(['ok', `Saved ${changed} course${changed > 1 ? 's' : ''}.`]);
    } catch (e) {
      setMsg(['err', errorText(e, 'Could not save the courses.')]);
    }
    setBusy(false);
  }

  const bySubject = useMemo(
    () => data.subjects.map((s) => ({ ...s, courses: data.courses.filter((c) => c.subjectId === s.id) })).filter((s) => s.courses.length),
    [data],
  );
  const unmapped = data.courses.filter((c) => !c.mapped && !edits[c.courseId]).length;

  const saveList = (key: 'groups' | 'tags') => async (list: ListItem[]) => {
    const body = list.map((i) => (key === 'groups' ? { id: i.id, title: i.title.trim(), code: (i.code ?? '').trim() } : { id: i.id, title: i.title.trim() }));
    onChange(await gradApi.saveLists({ [key]: body }));
  };

  return (
    <>
      <div className="gr-lists">
        <ListEditor
          title="Credit groups"
          help="Each course belongs to one group (English, Math…). The code matches the Credit Category of transfer grades typed in Edit Report Card Grades."
          items={data.groups}
          withCode
          canEdit={data.canSetup}
          onSave={saveList('groups')}
        />
        <ListEditor
          title="Course tags"
          help="Labels for subrequirements: US History, Algebra I, Lab Science… A course can have several."
          items={data.tags}
          withCode={false}
          canEdit={data.canSetup}
          onSave={saveList('tags')}
        />
      </div>

      <div className="panel" style={{ marginTop: 12 }}>
        <div className="gr-h">
          <h2>This year's courses</h2>
          <span className="muted">
            Settings carry over to the same course in later years. A course with no group counts as an elective.
            {unmapped > 0 && ` ${unmapped} course${unmapped > 1 ? 's have' : ' has'} no settings yet.`}
          </span>
        </div>
        <table className="list compact gr-ctbl">
          <thead>
            <tr>
              <th>Course</th>
              <th className="num">Credits</th>
              <th>Credit group</th>
              <th>Tags</th>
              <th title="Retaking it earns credit again (Band, PE…)">Repeatable</th>
            </tr>
          </thead>
          <tbody>
            {bySubject.map((s) => (
              <Fragment key={s.id}>
                <tr className="gr-subj">
                  <td colSpan={2}>
                    <b>{s.title || 'No subject'}</b>
                  </td>
                  <td colSpan={3}>
                    {data.canSetup && data.groups.length > 0 && (
                      <div className="select">
                        <select
                          aria-label={`Credit group for every ${s.title} course`}
                          value=""
                          onChange={(e) => {
                            const id = e.target.value === 'none' ? null : Number(e.target.value);
                            s.courses.forEach((c) => change(c, { groupId: id }));
                          }}
                        >
                          <option value="">Set every course to…</option>
                          {data.groups.map((g) => (
                            <option key={g.id} value={g.id}>
                              {g.title}
                            </option>
                          ))}
                          <option value="none">No group</option>
                        </select>
                        <Icon name="dropdown" size={24} color="#424242" />
                      </div>
                    )}
                  </td>
                </tr>
                {s.courses.map((c) => {
                  const v = value(c);
                  return (
                    <tr key={c.courseId} className={edits[c.courseId] ? 'changed' : ''}>
                      <td>
                        {c.title}
                        {c.shortName && <span className="muted mono"> {c.shortName}</span>}
                        {!c.mapped && !edits[c.courseId] && <span className="tag">Not set</span>}
                        {c.inherited && !edits[c.courseId] && <span className="tag" title="Taken from the same course in another school year">From another year</span>}
                      </td>
                      <td className="num">{cr(c.credits)}</td>
                      <td>
                        <div className="select">
                          <select
                            aria-label={`Credit group of ${c.title}`}
                            value={v.groupId ?? 0}
                            disabled={!data.canSetup}
                            onChange={(e) => change(c, { groupId: Number(e.target.value) || null })}
                          >
                            <option value={0}>No group</option>
                            {data.groups.map((g) => (
                              <option key={g.id} value={g.id}>
                                {g.title}
                              </option>
                            ))}
                          </select>
                          <Icon name="dropdown" size={24} color="#424242" />
                        </div>
                      </td>
                      <td>
                        <div className="gr-tags">
                          {data.tags.map((t) => {
                            const on = v.tagIds.includes(t.id);
                            return (
                              <button
                                key={t.id}
                                type="button"
                                className={`gr-tagbtn${on ? ' on' : ''}`}
                                aria-pressed={on}
                                disabled={!data.canSetup}
                                onClick={() => change(c, { tagIds: on ? v.tagIds.filter((x) => x !== t.id) : [...v.tagIds, t.id] })}
                              >
                                {t.title}
                              </button>
                            );
                          })}
                          {!data.tags.length && <span className="muted">—</span>}
                        </div>
                      </td>
                      <td>
                        <input type="checkbox" checked={v.repeatable} disabled={!data.canSetup} aria-label={`${c.title} is repeatable`} onChange={(e) => change(c, { repeatable: e.target.checked })} />
                      </td>
                    </tr>
                  );
                })}
              </Fragment>
            ))}
          </tbody>
        </table>
        {!data.courses.length && <div className="empty">No courses this school year.</div>}
      </div>

      {data.canSetup && (changed > 0 || msg[0]) && (
        <div className="savebar">
          <button type="button" className="btn primary" disabled={!changed || busy} onClick={save}>
            Save {changed || ''} change{changed === 1 ? '' : 's'}
          </button>
          {changed > 0 && (
            <button type="button" className="btn" onClick={() => setEdits({})}>
              Discard
            </button>
          )}
          <span className={`msg ${msg[0]}`}>{msg[1]}</span>
        </div>
      )}
    </>
  );
}

// ---------------------------------------------------------------------------
// Students
// ---------------------------------------------------------------------------

function StudentsTab({ grade, plan, q }: { grade?: number; plan?: number; q: string }) {
  const [data, setData] = useState<GradStudents | null>(null);
  const [error, setError] = useState('');
  const [selected, setSelected] = useState<Set<number>>(new Set());
  const [target, setTarget] = useState(0);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [text, setText] = useState(q);

  const load = () =>
    gradApi
      .students(grade, plan, q)
      .then((d) => {
        setData(d);
        setSelected(new Set());
      })
      .catch((e) => setError(errorText(e, 'Could not load the students.')));

  useEffect(() => {
    setData(null);
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [grade, plan, q]);

  const go = (p: { grade?: number; plan?: number; q?: string }) =>
    replaceRoute('/graduation/students', { grade: p.grade ?? grade, plan: 'plan' in p ? p.plan : plan, q: 'q' in p ? p.q : q });

  async function assign(planId: number | null) {
    setBusy(true);
    setNotice('');
    try {
      const r = await gradApi.assign([...selected], planId);
      setNotice(`${r.assigned} student${r.assigned > 1 ? 's' : ''} ${planId ? `assigned to ${data?.plans.find((p) => p.id === planId)?.title}` : 'taken off their plan'}.`);
      await load();
    } catch (e) {
      setNotice(errorText(e, 'Could not change the plans.'));
    }
    setBusy(false);
  }

  const planName = (id: number | null) => (id ? data?.plans.find((p) => p.id === id)?.title ?? '' : '');
  const rows = data?.students ?? [];
  const allOn = rows.length > 0 && rows.every((s) => selected.has(s.studentId));
  const counts = useMemo(() => {
    const c = { complete: 0, on_track: 0, behind: 0, no_plan: 0 };
    rows.forEach((s) => c[s.status]++);
    return c;
  }, [rows]);

  return (
    <div className="panel" style={{ marginTop: 12 }}>
      <div className="gr-filters">
        <div className="select">
          <select aria-label="Grade level" value={grade ?? 0} onChange={(e) => go({ grade: Number(e.target.value) || undefined })}>
            <option value={0}>All grades</option>
            {data?.gradeLevels.map((g) => (
              <option key={g.id} value={g.id}>
                {g.title}
              </option>
            ))}
          </select>
          <Icon name="dropdown" size={24} color="#424242" />
        </div>
        <div className="select">
          <select aria-label="Plan" value={plan ?? 0} onChange={(e) => go({ plan: Number(e.target.value) || undefined })}>
            <option value={0}>Every plan</option>
            <option value={-1}>No plan</option>
            {data?.plans.map((p) => (
              <option key={p.id} value={p.id}>
                {p.title}
              </option>
            ))}
          </select>
          <Icon name="dropdown" size={24} color="#424242" />
        </div>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            go({ q: text.trim() || undefined });
          }}
        >
          <input className="input" type="search" placeholder="Name or student ID" value={text} onChange={(e) => setText(e.target.value)} aria-label="Find a student" />
        </form>
        {data && (
          <span className="muted gr-counts">
            {rows.length} students: {counts.complete} complete, {counts.on_track} on track, {counts.behind} behind, {counts.no_plan} with no plan
          </span>
        )}
      </div>

      {notice && <div className="notice ok" style={{ margin: '0 16px 12px' }}>{notice}</div>}
      {error && <div className="notice err" style={{ margin: '0 16px 12px' }}>{error}</div>}

      {data?.canAssign && selected.size > 0 && (
        <div className="gr-bulk">
          <b>{selected.size} selected</b>
          <div className="select">
            <select aria-label="Plan to assign" value={target} onChange={(e) => setTarget(Number(e.target.value))}>
              <option value={0}>Choose a plan…</option>
              {data.plans.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.title}
                </option>
              ))}
            </select>
            <Icon name="dropdown" size={24} color="#424242" />
          </div>
          <button type="button" className="btn primary" disabled={!target || busy} onClick={() => assign(target)}>
            Assign plan
          </button>
          <button type="button" className="btn" disabled={busy} onClick={() => window.confirm(`Take ${selected.size} student(s) off their plan?`) && assign(null)}>
            Remove plan
          </button>
        </div>
      )}

      {!data ? (
        <div className="empty">Loading…</div>
      ) : rows.length ? (
        <table className="list gr-stu">
          <thead>
            <tr>
              {data.canAssign && (
                <th style={{ width: 36 }}>
                  <input
                    type="checkbox"
                    aria-label="Select every student"
                    checked={allOn}
                    onChange={() => setSelected(allOn ? new Set() : new Set(rows.map((s) => s.studentId)))}
                  />
                </th>
              )}
              <th>Student</th>
              <th>Grade</th>
              <th>Plan</th>
              <th className="hide-sm">Credits</th>
              <th className="num">Earned</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.studentId} className={selected.has(s.studentId) ? 'here' : ''}>
                {data.canAssign && (
                  <td>
                    <input
                      type="checkbox"
                      aria-label={`Select ${lastFirst(s)}`}
                      checked={selected.has(s.studentId)}
                      onChange={() =>
                        setSelected((all) => {
                          const next = new Set(all);
                          if (next.has(s.studentId)) next.delete(s.studentId);
                          else next.add(s.studentId);
                          return next;
                        })
                      }
                    />
                  </td>
                )}
                <td>
                  <a href={href(`/students/${s.studentId}/graduation`)}>{lastFirst(s)}</a>
                </td>
                <td>{s.grade}</td>
                <td>{planName(s.planId) || <span className="muted">—</span>}</td>
                <td className="hide-sm" style={{ width: 200 }}>
                  {s.required !== null && <GradBar earned={s.earned} inProgress={s.inProgress} required={s.required} small />}
                </td>
                <td className="num">
                  {cr(s.earned)}
                  {s.required !== null && <span className="muted"> / {cr(s.required)}</span>}
                  {s.inProgress > 0 && <div className="hint">+{cr(s.inProgress)} in progress</div>}
                </td>
                <td
                  title={
                    s.pace && !s.pace.final
                      ? `Year ${s.pace.year} of ${s.pace.years}: ${cr(s.pace.expected)} credits expected by the end of the year`
                      : s.short.length
                        ? `Short: ${s.short.join(', ')}`
                        : undefined
                  }
                >
                  <GradStatusChip status={s.status} />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <div className="empty">No students match.</div>
      )}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Graduation report
// ---------------------------------------------------------------------------

const OUTCOME: Record<GradOutcome, string> = {
  next_grade: 'Next grade',
  retain: 'Retain',
  do_not_enroll: 'Do not enroll',
  other_school: 'Other school',
  not_set: 'Not set',
};

/** "12th grade", or the title alone when it says grade ("Grade 12"). */
const gradeName = (title: string, word = 'grade') => (/grade/i.test(title) ? title : `${title} ${word}`);

const gpa = (n: number | null) => (n === null ? '—' : n.toFixed(2));

/** The 8th or 12th grade class: who graduates, GPA and class rank; prints as the official list. */
function ReportTab({ grade, sort, all }: { grade?: number; sort: 'alpha' | 'rank'; all: boolean }) {
  const [data, setData] = useState<GradReport | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    setData(null);
    setError('');
    gradApi
      .report(grade)
      .then(setData)
      .catch((e) => setError(errorText(e, 'Could not load the graduation report.')));
  }, [grade]);

  const go = (p: { grade?: number; sort?: string; show?: string }) =>
    replaceRoute('/graduation/report', {
      grade: p.grade ?? grade,
      sort: ('sort' in p ? p.sort : sort) === 'rank' ? 'rank' : undefined,
      show: ('show' in p ? p.show : all ? 'all' : undefined) || undefined,
    });

  const rows = useMemo(() => {
    const list = (data?.students ?? []).filter((s) => all || s.graduating);
    const alpha = (a: (typeof list)[number], b: (typeof list)[number]) => lastFirst(a).localeCompare(lastFirst(b));
    return [...list].sort((a, b) =>
      sort === 'rank' ? (a.rank ?? Infinity) - (b.rank ?? Infinity) || alpha(a, b) : alpha(a, b),
    );
  }, [data, sort, all]);

  if (error) return <div className="notice err" style={{ marginTop: 12 }}>{error}</div>;
  if (!data) return <div className="panel empty" style={{ marginTop: 12 }}>Loading…</div>;
  if (!data.grade)
    return (
      <div className="panel empty" style={{ marginTop: 12 }}>
        No 8th or 12th grade level found. The report looks for 8 or 12 in a grade level's short name or title (School &gt; Grade Levels).
      </div>
    );

  const g = data.grade;
  const promotion = g.kind === 'promotion';
  const graduates = data.students.filter((s) => s.graduating).length;
  const plans = data.plans ?? [];
  const showReq = data.students.some((s) => s.planId !== null);
  const planName = (id: number | null) => plans.find((p) => p.id === id)?.title ?? '';

  return (
    <div className="panel gr-report" style={{ marginTop: 12 }}>
      <div className="gr-filters no-print">
        <div className="select">
          <select aria-label="Grade level" value={g.id} onChange={(e) => go({ grade: Number(e.target.value) })}>
            {data.gradeLevels.map((l) => (
              <option key={l.id} value={l.id}>
                {gradeName(l.title)}
              </option>
            ))}
          </select>
          <Icon name="dropdown" size={24} color="#424242" />
        </div>
        <div className="seg" role="group" aria-label="Order">
          <button type="button" aria-pressed={sort === 'alpha'} onClick={() => go({ sort: 'alpha' })}>
            Alphabetical
          </button>
          <button type="button" aria-pressed={sort === 'rank'} onClick={() => go({ sort: 'rank' })}>
            Class rank
          </button>
        </div>
        <div className="select">
          <select aria-label="Students" value={all ? 'all' : ''} onChange={(e) => go({ show: e.target.value })}>
            <option value="">Graduating students</option>
            <option value="all">Whole class</option>
          </select>
          <Icon name="dropdown" size={24} color="#424242" />
        </div>
        <button type="button" className="btn" style={{ marginLeft: 'auto' }} onClick={() => window.print()}>
          Print
        </button>
      </div>

      <div className="gr-report-head">
        <div className="gr-report-school">
          {data.title} · {data.yearTitle}
        </div>
        <h2>
          {gradeName(g.title, 'Grade')} Graduation Report{sort === 'rank' ? ': Class Rank' : ''}
        </h2>
        <div className="muted">
          {graduates} of {data.students.length} students graduating
          {promotion ? ' (Rolling option: next grade)' : ' (Rolling option: do not enroll after this school year)'} · Class enrolled on{' '}
          {mdy(data.asOf)}
        </div>
      </div>

      {rows.length ? (
        <table className="list gr-rep">
          <thead>
            <tr>
              <th className="num" style={{ width: 40 }}>
                #
              </th>
              <th>Student</th>
              <th className="hide-sm">Student ID</th>
              <th className="num">Class rank</th>
              <th className="num">GPA</th>
              <th className="num hide-sm">Unweighted</th>
              <th className="num">Credits</th>
              {showReq && <th className="hide-sm">Requirements</th>}
              {all && <th>Next year</th>}
            </tr>
          </thead>
          <tbody>
            {rows.map((s, i) => (
              <tr key={s.studentId} className={all && !s.graduating ? 'gr-rep-not' : ''}>
                <td className="num muted">{i + 1}</td>
                <td>
                  <a href={href(`/students/${s.studentId}/graduation`)}>{lastFirst(s)}</a>
                </td>
                <td className="hide-sm">{s.studentId}</td>
                <td className="num">
                  {s.rank !== null ? (
                    <>
                      {s.rank}
                      <span className="muted"> of {data.classSize}</span>
                    </>
                  ) : (
                    <span className="muted">—</span>
                  )}
                </td>
                <td className="num">
                  <b>{gpa(s.gpa)}</b>
                </td>
                <td className="num hide-sm">{gpa(s.unweightedGpa)}</td>
                <td className="num">
                  {cr(s.earned)}
                  {s.inProgress > 0 && <span className="muted"> +{cr(s.inProgress)}</span>}
                </td>
                {showReq && (
                  <td className="hide-sm" title={planName(s.planId)}>
                    {s.planId !== null ? <GradStatusChip status={s.status} /> : <span className="muted">No plan</span>}
                  </td>
                )}
                {all && (
                  <td>
                    {s.graduating ? <b>Graduating</b> : <span className="muted">Not graduating</span>}
                    <div className="hint">{s.outcome === 'other_school' ? s.nextSchool || OUTCOME.other_school : OUTCOME[s.outcome]}</div>
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <div className="empty">
          {all
            ? `No students in ${gradeName(g.title)}.`
            : `No student in ${gradeName(g.title)} is graduating yet: set their Rolling / Retention Options to "${promotion ? 'Next grade at current school' : 'Do not enroll after this school year'}" in their enrollment.`}
        </div>
      )}

      <p className="hint gr-report-foot">
        GPA: every posted grade through {data.yearTitle}, transfer grades included, weighted by credits attempted, on a {gpa(data.gpaScale ?? 4)} scale.
        Class rank: weighted GPA of the courses that affect class rank, among the {data.classSize} students in {gradeName(g.title)} with one; ties share a rank.
        Credits: earned{rows.some((s) => s.inProgress > 0) ? ', + in progress' : ''}.
      </p>
      <div className="gr-sign print-only">
        <div>Principal</div>
        <div>Registrar</div>
        <div>Date</div>
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------
// Plan editor
// ---------------------------------------------------------------------------

type EditReq = Omit<GradRequirement, 'subs'> & { key: number; subs: (GradSub & { key: number })[] };

const blankPace: GradPaceSettings = { finalGradeId: null, years: 4, checkpoints: {} };

const blankPlan = { title: '', description: '', totalCredits: 0, pace: blankPace };

/** Create or edit a plan: requirements in order, each with its groups and subrequirements. */
export function GradPlanEditorPage({ planId }: { planId: number }) {
  const [groups, setGroups] = useState<GradGroup[]>([]);
  const [tags, setTags] = useState<GradTag[]>([]);
  const [levels, setLevels] = useState<GradGradeLevel[]>([]);
  const [canEdit, setCanEdit] = useState(false);
  const [head, setHead] = useState(blankPlan);
  const [reqs, setReqs] = useState<EditReq[]>([]);
  const [saved, setSaved] = useState('');
  const [loaded, setLoaded] = useState(false);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [students, setStudents] = useState(0);

  const snapshot = (h: typeof head, r: EditReq[]) =>
    JSON.stringify([h, r.map(({ key: _k, subs, ...x }) => ({ ...x, subs: subs.map(({ key: _s, ...y }) => y) }))]);

  function fill(plan: GradPlan | null) {
    const h = plan
      ? { title: plan.title, description: plan.description, totalCredits: plan.totalCredits, pace: { ...blankPace, ...plan.pace, checkpoints: { ...plan.pace?.checkpoints } } }
      : blankPlan;
    const r = (plan?.requirements ?? []).map((x) => ({ ...x, tagIds: x.tagIds ?? [], key: nextKey++, subs: x.subs.map((s) => ({ ...s, key: nextKey++ })) }));
    setHead(h);
    setReqs(r);
    setSaved(snapshot(h, r));
    setStudents(plan?.students ?? 0);
  }

  useEffect(() => {
    (planId
      ? gradApi.plan(planId).then((d) => {
          setGroups(d.groups);
          setTags(d.tags);
          setLevels(d.gradeLevels);
          setCanEdit(d.canSetup);
          fill(d.plan);
        })
      : gradApi.setup().then((d) => {
          setGroups(d.groups);
          setTags(d.tags);
          setLevels(d.gradeLevels);
          setCanEdit(d.canSetup);
          fill(null);
        })
    )
      .then(() => setLoaded(true))
      .catch((e) => setError(errorText(e, 'Could not load the plan.')));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [planId]);

  const dirty = loaded && snapshot(head, reqs) !== saved;

  useEffect(() => {
    setUnsaved(dirty);
    return () => setUnsaved(false);
  }, [dirty]);

  const setReq = (key: number, patch: Partial<EditReq>) => setReqs((all) => all.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  const moveReq = (index: number, by: number) =>
    setReqs((all) => {
      const next = [...all];
      const [r] = next.splice(index, 1);
      next.splice(index + by, 0, r);
      return next;
    });

  const groupOwner = new Map<number, number>();
  reqs.forEach((r) => r.kind === 'groups' && r.groupIds.forEach((g) => groupOwner.set(g, r.key)));
  const hasElectives = reqs.some((r) => r.kind === 'electives');
  const sum = reqs.reduce((s, r) => s + (Number(r.credits) || 0), 0);
  const unused = groups.filter((g) => !groupOwner.has(g.id));

  const checks: string[] = [];
  if (head.totalCredits > 0 && sum > head.totalCredits + 0.001) checks.push(`The requirements add up to ${cr(sum)} credits, more than the plan's total of ${cr(head.totalCredits)}.`);
  if (head.totalCredits > sum + 0.001) checks.push(`${cr(head.totalCredits - sum)} of the ${cr(head.totalCredits)} credits can come from any course.`);
  reqs.forEach((r) => {
    const subSum = r.subs.reduce((s, x) => s + (Number(x.credits) || 0), 0);
    if (subSum > (Number(r.credits) || 0) + 0.001) checks.push(`${r.title || 'A requirement'}: its subrequirements ask for ${cr(subSum)} credits, more than its ${cr(r.credits)}.`);
  });
  if (unused.length && !reqs.some((r) => r.kind === 'tags'))
    checks.push(`Courses in ${unused.map((g) => g.title).join(', ')} serve no requirement: they ${hasElectives ? 'count as electives' : 'count toward the total only'}.`);

  // The plan's grade levels: the last `years` grades up to the final one.
  const finalIndex = head.pace.finalGradeId ? levels.findIndex((l) => l.id === head.pace.finalGradeId) : levels.length - 1;
  const paceLevels = finalIndex < 0 ? [] : levels.slice(Math.max(0, finalIndex - head.pace.years + 1), finalIndex + 1);
  const setPace = (patch: Partial<GradPaceSettings>) => setHead({ ...head, pace: { ...head.pace, ...patch } });

  async function save() {
    setBusy(true);
    setError('');
    try {
      const body = {
        id: planId || undefined,
        title: head.title.trim(),
        description: head.description.trim(),
        totalCredits: Number(head.totalCredits) || 0,
        pace: head.pace,
        requirements: reqs.map(({ key: _k, subs, ...r }) => ({
          ...r,
          title: r.title.trim(),
          credits: Number(r.credits) || 0,
          subs: subs.map(({ key: _s, ...s }) => ({ ...s, title: s.title.trim(), credits: Number(s.credits) || 0 })),
        })),
      };
      const { plan } = await gradApi.savePlan(body);
      fill(plan);
      if (!planId) {
        setUnsaved(false);
        replaceRoute(`/graduation/plans/${plan.id}`);
      }
    } catch (e) {
      const at = e instanceof ApiError && typeof e.body.index === 'number' ? ` (requirement ${Number(e.body.index) + 1})` : '';
      setError(errorText(e, 'Could not save the plan.') + at);
    }
    setBusy(false);
  }

  const title = planId ? 'Graduation Plan' : 'New Graduation Plan';
  if (error && !loaded) return <Page title={title} area={AREA}><div className="notice err">{error}</div></Page>;
  if (!loaded) return <Page title={title} area={AREA}><div className="panel empty">Loading…</div></Page>;

  const addReq = (kind: GradRequirementKind) =>
    setReqs((all) => [...all, { key: nextKey++, title: kind === 'electives' ? 'Electives' : '', kind, credits: 1, groupIds: [], tagIds: [], subs: [] }]);

  return (
    <Page title={title} area={AREA}>
      <div className="panel pad pl-intro">
        <div>
          <a className="pl-back" href={href('/graduation')}>
            <Icon name="chevL" size={18} /> Graduation
          </a>
          <p className="muted">
            A credit group requirement takes its groups' courses, a tag requirement courses with one of its tags. Each credit serves one requirement: a course that
            fits several goes where it covers the most, moving to make room for courses taken later. The order below only breaks ties. Whatever is left goes to
            Electives.
            Subrequirements look at the requirement's courses that have one of their tags; one course's credits serve one subrequirement.
            {students > 0 && ` ${students} student${students > 1 ? 's follow' : ' follows'} this plan: changes apply to them at once.`}
          </p>
        </div>
      </div>

      <div className="panel pad gr-form" style={{ marginTop: 12 }}>
        <div className="field grow">
          <label htmlFor="gp-title">Name</label>
          <input id="gp-title" className="input" maxLength={100} value={head.title} disabled={!canEdit} onChange={(e) => setHead({ ...head, title: e.target.value })} />
        </div>
        <div className="field">
          <label htmlFor="gp-total">Total credits</label>
          <input
            id="gp-total"
            className="input"
            type="number"
            min={0}
            max={200}
            step={0.25}
            value={head.totalCredits}
            disabled={!canEdit}
            onChange={(e) => setHead({ ...head, totalCredits: e.target.value === '' ? 0 : Number(e.target.value) })}
            style={{ width: 110 }}
          />
        </div>
        <div className="field" style={{ flexBasis: '100%' }}>
          <label htmlFor="gp-desc">Description</label>
          <input id="gp-desc" className="input" maxLength={2000} value={head.description} disabled={!canEdit} placeholder="Who follows it: class of 2027 onward, late arrivals…" onChange={(e) => setHead({ ...head, description: e.target.value })} />
        </div>
      </div>

      <div className="panel pad" style={{ marginTop: 12 }}>
        <div className="gr-h" style={{ padding: 0 }}>
          <h2>Pace</h2>
          <span className="muted">
            Before the final year, a student is on track when credits earned and in progress reach what is expected by the end of their grade. In the final year, every
            requirement must be met by the current and requested classes.
          </span>
        </div>
        <div className="gr-form" style={{ padding: 0, marginTop: 10 }}>
          <div className="field">
            <label htmlFor="gp-final">Final grade level</label>
            <select
              id="gp-final"
              className="input"
              value={head.pace.finalGradeId ?? 0}
              disabled={!canEdit}
              onChange={(e) => setPace({ finalGradeId: Number(e.target.value) || null })}
            >
              <option value={0}>Last grade level{levels.length ? ` (${levels[levels.length - 1].title})` : ''}</option>
              {levels.map((l) => (
                <option key={l.id} value={l.id}>
                  {l.title}
                </option>
              ))}
            </select>
          </div>
          <div className="field">
            <label htmlFor="gp-years">Years</label>
            <input
              id="gp-years"
              className="input"
              type="number"
              min={1}
              max={8}
              value={head.pace.years}
              disabled={!canEdit}
              onChange={(e) => setPace({ years: Math.min(8, Math.max(1, Number(e.target.value) || 1)) })}
              style={{ width: 80 }}
            />
          </div>
        </div>
        {paceLevels.length > 1 && (
          <table className="list compact gr-pace" style={{ marginTop: 10 }}>
            <thead>
              <tr>
                <th>Credits expected by the end of</th>
                {paceLevels.slice(0, -1).map((l) => (
                  <th key={l.id} className="num">
                    {l.title}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              <tr>
                <td className="muted">Blank: an even share of the total per year</td>
                {paceLevels.slice(0, -1).map((l, i) => {
                  const even = Math.round(((head.totalCredits * (i + 1 + head.pace.years - paceLevels.length)) / head.pace.years) * 100) / 100;
                  const value = head.pace.checkpoints[String(l.id)];
                  return (
                    <td key={l.id} className="num">
                      <input
                        className="input"
                        type="number"
                        min={0}
                        max={200}
                        step={0.25}
                        aria-label={`Credits expected by the end of ${l.title}`}
                        placeholder={cr(even)}
                        value={value ?? ''}
                        disabled={!canEdit}
                        onChange={(e) => {
                          const checkpoints = { ...head.pace.checkpoints };
                          if (e.target.value === '') delete checkpoints[String(l.id)];
                          else checkpoints[String(l.id)] = Number(e.target.value);
                          setPace({ checkpoints });
                        }}
                        style={{ width: 80 }}
                      />
                    </td>
                  );
                })}
              </tr>
            </tbody>
          </table>
        )}
      </div>

      {reqs.map((r, index) => (
        <section key={r.key} className="panel gr-req">
          <div className="gr-req-head">
            <span className="gr-req-n">{index + 1}</span>
            <input className="input grow" aria-label="Requirement name" placeholder="Requirement name" maxLength={100} value={r.title} disabled={!canEdit} onChange={(e) => setReq(r.key, { title: e.target.value })} />
            <label className="gr-credits">
              <input
                className="input"
                type="number"
                min={0.25}
                max={200}
                step={0.25}
                aria-label="Credits"
                value={r.credits}
                disabled={!canEdit}
                onChange={(e) => setReq(r.key, { credits: e.target.value === '' ? 0 : Number(e.target.value) })}
              />
              credits
            </label>
            {canEdit && (
              <span className="gr-acts">
                <button type="button" className="btn" disabled={index === 0} aria-label="Move up" onClick={() => moveReq(index, -1)}>
                  ↑
                </button>
                <button type="button" className="btn" disabled={index === reqs.length - 1} aria-label="Move down" onClick={() => moveReq(index, 1)}>
                  ↓
                </button>
                <button type="button" className="btn" aria-label="Remove requirement" onClick={() => setReqs((all) => all.filter((x) => x.key !== r.key))}>
                  ✕
                </button>
              </span>
            )}
          </div>
          {r.kind === 'electives' ? (
            <p className="muted gr-req-body">Electives: every credit no other requirement took.</p>
          ) : (
            <div className="gr-req-body">
              <div className="gr-kind" role="group" aria-label="Counts courses by">
                <span className="lbl">Counts courses by</span>
                {(['groups', 'tags'] as const).map((k) => (
                  <label key={k} className="check">
                    <input type="radio" name={`kind-${r.key}`} checked={r.kind === k} disabled={!canEdit} onChange={() => setReq(r.key, { kind: k })} />
                    {k === 'groups' ? 'Credit group' : 'Tag'}
                  </label>
                ))}
              </div>
              {r.kind === 'tags' ? (
                <div className="gr-tags">
                  {tags.map((t) => {
                    const on = r.tagIds.includes(t.id);
                    return (
                      <button
                        key={t.id}
                        type="button"
                        className={`gr-tagbtn${on ? ' on' : ''}`}
                        aria-pressed={on}
                        disabled={!canEdit}
                        onClick={() => setReq(r.key, { tagIds: on ? r.tagIds.filter((x) => x !== t.id) : [...r.tagIds, t.id] })}
                      >
                        {t.title}
                      </button>
                    );
                  })}
                  {!tags.length && (
                    <span className="muted">
                      No tags yet: <a href={href('/graduation/courses')}>add them</a>.
                    </span>
                  )}
                </div>
              ) : (
              <div className="gr-tags">
                {groups.map((g) => {
                  const on = r.groupIds.includes(g.id);
                  const other = !on && groupOwner.has(g.id);
                  return (
                    <button
                      key={g.id}
                      type="button"
                      className={`gr-tagbtn${on ? ' on' : ''}`}
                      aria-pressed={on}
                      disabled={!canEdit || other}
                      title={other ? `Used by ${reqs.find((x) => x.key === groupOwner.get(g.id))?.title || 'another requirement'}` : undefined}
                      onClick={() => setReq(r.key, { groupIds: on ? r.groupIds.filter((x) => x !== g.id) : [...r.groupIds, g.id] })}
                    >
                      {g.title}
                    </button>
                  );
                })}
                {!groups.length && (
                  <span className="muted">
                    No credit groups yet: <a href={href('/graduation/courses')}>add them</a>.
                  </span>
                )}
              </div>
              )}
            </div>
          )}
          {r.subs.length > 0 && (
            <table className="list compact gr-subs">
              <tbody>
                {r.subs.map((s) => {
                  const setSub = (patch: Partial<typeof s>) => setReq(r.key, { subs: r.subs.map((x) => (x.key === s.key ? { ...x, ...patch } : x)) });
                  return (
                    <tr key={s.key}>
                      <td style={{ width: 24 }} className="muted">
                        ↳
                      </td>
                      <td style={{ width: '28%' }}>
                        <input className="input" aria-label="Subrequirement name" placeholder="US History" maxLength={100} value={s.title} disabled={!canEdit} onChange={(e) => setSub({ title: e.target.value })} style={{ width: '100%' }} />
                      </td>
                      <td style={{ width: 150 }}>
                        <label className="gr-credits">
                          <input
                            className="input"
                            type="number"
                            min={0.25}
                            max={200}
                            step={0.25}
                            aria-label="Subrequirement credits"
                            value={s.credits}
                            disabled={!canEdit}
                            onChange={(e) => setSub({ credits: e.target.value === '' ? 0 : Number(e.target.value) })}
                          />
                          credits
                        </label>
                      </td>
                      <td>
                        <div className="gr-tags">
                          <span className="muted">Tagged:</span>
                          {tags.map((t) => {
                            const on = s.tagIds.includes(t.id);
                            return (
                              <button
                                key={t.id}
                                type="button"
                                className={`gr-tagbtn${on ? ' on' : ''}`}
                                aria-pressed={on}
                                disabled={!canEdit}
                                onClick={() => setSub({ tagIds: on ? s.tagIds.filter((x) => x !== t.id) : [...s.tagIds, t.id] })}
                              >
                                {t.title}
                              </button>
                            );
                          })}
                          {!tags.length && (
                            <span className="muted">
                              No tags yet: <a href={href('/graduation/courses')}>add them</a>.
                            </span>
                          )}
                        </div>
                      </td>
                      {canEdit && (
                        <td style={{ width: 50 }}>
                          <button type="button" className="btn" aria-label="Remove subrequirement" onClick={() => setReq(r.key, { subs: r.subs.filter((x) => x.key !== s.key) })}>
                            ✕
                          </button>
                        </td>
                      )}
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
          {canEdit && (
            <div className="gr-req-ftr">
              <button type="button" className="linkish" onClick={() => setReq(r.key, { subs: [...r.subs, { key: nextKey++, title: '', credits: 1, tagIds: [] }] })}>
                Add subrequirement
              </button>
            </div>
          )}
        </section>
      ))}

      {canEdit && (
        <div className="gr-add">
          <button type="button" className="btn" onClick={() => addReq('groups')}>
            Add requirement
          </button>
          {!hasElectives && (
            <button type="button" className="btn" onClick={() => addReq('electives')}>
              Add electives
            </button>
          )}
        </div>
      )}

      {checks.length > 0 && (
        <div className="panel pad gr-checks">
          <b>Checks</b>
          <ul>
            {checks.map((c) => (
              <li key={c}>{c}</li>
            ))}
          </ul>
        </div>
      )}

      {canEdit && (
        <div className="savebar">
          <button type="button" className="btn primary" disabled={(!dirty && planId > 0) || busy} onClick={save}>
            {planId ? 'Save plan' : 'Create plan'}
          </button>
          <a className="btn" href={href('/graduation')}>
            {dirty ? 'Cancel' : 'Back'}
          </a>
          <span className={`msg ${error ? 'err' : ''}`}>{error || (dirty ? 'Unsaved changes.' : planId ? 'All changes saved.' : '')}</span>
        </div>
      )}
    </Page>
  );
}
