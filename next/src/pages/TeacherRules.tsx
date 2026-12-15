import { useEffect, useState } from 'react';
import { api, type TeacherRule, type TeacherRulesPage as RulesData } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { effectiveRule, teacherLabel } from '../planChecks';
import { Icon } from '../icons';
import { href } from '../router';

const EMPTY: TeacherRule = {
  minSections: null,
  maxSections: null,
  minFree: null,
  maxConsecutive: null,
  unavailablePeriods: null,
  subjects: null,
  exclusiveCourses: null,
};

/**
 * Teacher requirements: shared by every plan of the year, all optional, warnings
 * only. The school default applies to every teacher unless their own value is set.
 */
export function TeacherRulesPage() {
  const [data, setData] = useState<RulesData | null>(null);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<number | null>(null);

  useEffect(() => {
    api
      .teacherRules()
      .then(setData)
      .catch(() => setError('Could not load the teacher requirements.'));
  }, []);

  const title = 'Teacher Requirements';
  if (error) return <Page title={title} area="Scheduling"><div className="panel empty">{error}</div></Page>;
  if (!data) return <Page title={title} area="Scheduling"><div className="panel empty">Loading…</div></Page>;

  const periodNames = (ids: number[] | null) =>
    ids && ids.length ? ids.map((id) => data.periods.find((p) => p.periodId === id)?.shortName || data.periods.find((p) => p.periodId === id)?.title || id).join(', ') : '';
  const subjectNames = (ids: number[] | null) => (ids && ids.length ? ids.map((id) => data.subjects.find((s) => s.subjectId === id)?.title ?? id).join(', ') : '');
  const courseNames = (ids: number[] | null) => (ids && ids.length ? ids.map((id) => data.courses.find((c) => c.courseId === id)?.title ?? id).join(', ') : '');

  const d = data.rules.defaults;
  const num = (own: number | null | undefined, def: number | null) =>
    own !== null && own !== undefined ? <b>{own}</b> : def !== null ? <span className="muted">{def}</span> : <span className="muted">—</span>;

  return (
    <Page title={title} area="Scheduling">
      <div className="panel pad pl-intro">
        <div>
          <a className="pl-back" href={href('/planning')}>
            <Icon name="chevL" size={18} /> Section Planning
          </a>
          <p className="muted">
            Checked in every plan of this school year, as warnings: a plan that breaks them can still be loaded. Grey values come from the school default;
            bold ones are the teacher's own. Sections, free periods and periods in a row are counted in each quarter (or semester), so a semester or quarter
            class only counts while it runs.
          </p>
        </div>
      </div>

      <div className="panel" style={{ marginTop: 12 }}>
        <table className="list pl-rules">
          <thead>
            <tr>
              <th>Teacher</th>
              <th className="num">Min sections</th>
              <th className="num">Max sections</th>
              <th className="num">Min free periods</th>
              <th className="num">Max in a row</th>
              <th>Unavailable periods</th>
              <th>Subjects</th>
              <th>Only they teach</th>
              <th />
            </tr>
          </thead>
          <tbody>
            <tr className="pl-default">
              <td>
                <b>School default</b>
              </td>
              <td className="num">{num(d.minSections, null)}</td>
              <td className="num">{num(d.maxSections, null)}</td>
              <td className="num">{num(d.minFree, null)}</td>
              <td className="num">{num(d.maxConsecutive, null)}</td>
              <td>{periodNames(d.unavailablePeriods) || <span className="muted">—</span>}</td>
              <td className="muted">Any</td>
              <td className="muted">—</td>
              <td className="pl-acts">
                {data.canEdit && (
                  <button type="button" className="linkish" onClick={() => setEdit(0)}>
                    Edit
                  </button>
                )}
              </td>
            </tr>
            {data.teachers.map((t) => {
              const own = data.rules.teachers[String(t.staffId)];
              const eff = effectiveRule(data.rules, t.staffId);
              return (
                <tr key={t.staffId}>
                  <td>{teacherLabel(t)}</td>
                  <td className="num">{num(own?.minSections, d.minSections)}</td>
                  <td className="num">{num(own?.maxSections, d.maxSections)}</td>
                  <td className="num">{num(own?.minFree, d.minFree)}</td>
                  <td className="num">{num(own?.maxConsecutive, d.maxConsecutive)}</td>
                  <td>
                    {own?.unavailablePeriods ? <b>{periodNames(own.unavailablePeriods) || 'None'}</b> : <span className="muted">{periodNames(eff.unavailablePeriods) || '—'}</span>}
                  </td>
                  <td>{subjectNames(eff.subjects) || <span className="muted">Any</span>}</td>
                  <td>{courseNames(eff.exclusiveCourses) || <span className="muted">—</span>}</td>
                  <td className="pl-acts">
                    {data.canEdit && (
                      <button type="button" className="linkish" onClick={() => setEdit(t.staffId)}>
                        Edit
                      </button>
                    )}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>

      {edit !== null && (
        <RuleDialog
          data={data}
          staffId={edit}
          onClose={() => setEdit(null)}
          onSaved={(rules) => {
            setData({ ...data, rules });
            setEdit(null);
          }}
        />
      )}
    </Page>
  );
}

function RuleDialog({ data, staffId, onClose, onSaved }: { data: RulesData; staffId: number; onClose: () => void; onSaved: (r: RulesData['rules']) => void }) {
  const isDefault = staffId === 0;
  const start = isDefault ? data.rules.defaults : data.rules.teachers[String(staffId)] ?? EMPTY;
  const [rule, setRule] = useState<TeacherRule>(start);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const teacher = data.teachers.find((t) => t.staffId === staffId);
  const d = data.rules.defaults;

  const numField = (key: 'minSections' | 'maxSections' | 'minFree' | 'maxConsecutive', label: string) => (
    <div className="field">
      <label htmlFor={`r-${key}`}>{label}</label>
      <input
        id={`r-${key}`}
        className="input"
        type="number"
        min={0}
        max={99}
        value={rule[key] ?? ''}
        placeholder={!isDefault && d[key] !== null ? `Default: ${d[key]}` : 'No limit'}
        onChange={(e) => setRule({ ...rule, [key]: e.target.value === '' ? null : Math.max(0, Number(e.target.value)) })}
      />
    </div>
  );

  const toggle = (key: 'unavailablePeriods' | 'subjects' | 'exclusiveCourses', id: number) => {
    const list = new Set(rule[key] ?? (key === 'unavailablePeriods' && !isDefault ? d.unavailablePeriods ?? [] : []));
    if (list.has(id)) list.delete(id);
    else list.add(id);
    setRule({ ...rule, [key]: [...list] });
  };

  async function save(remove = false) {
    setBusy(true);
    setError('');
    try {
      const r = await api.saveTeacherRule(staffId, remove ? { remove: true } : rule);
      onSaved(r.rules);
    } catch {
      setError('Could not save.');
      setBusy(false);
    }
  }

  const unavailable = new Set(rule.unavailablePeriods ?? (!isDefault ? d.unavailablePeriods ?? [] : []));

  return (
    <Dialog
      title={isDefault ? 'School default' : teacherLabel(teacher)}
      onClose={onClose}
      width={620}
      footer={
        <>
          {!isDefault && data.rules.teachers[String(staffId)] && (
            <button type="button" className="btn" disabled={busy} onClick={() => save(true)}>
              Use the default
            </button>
          )}
          <span className="grow ferr">{error}</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="button" className="btn primary" disabled={busy} onClick={() => save()}>
            Save
          </button>
        </>
      }
    >
      <div className="form">
        {numField('minSections', 'Minimum sections')}
        {numField('maxSections', 'Maximum sections')}
        {numField('minFree', 'Minimum free periods')}
        {numField('maxConsecutive', 'Most periods in a row')}
        <div className="field full">
          <span className="lbl">
            Unavailable periods{' '}
            {!isDefault && rule.unavailablePeriods === null && <span className="hint">(the default; change it to set this teacher's own)</span>}
          </span>
          <div className="pl-checks-grid">
            {data.periods.map((p) => (
              <label key={p.periodId} className="check">
                <input type="checkbox" checked={unavailable.has(p.periodId)} onChange={() => toggle('unavailablePeriods', p.periodId)} /> {p.title}
              </label>
            ))}
          </div>
        </div>
        {!isDefault && (
          <>
            <div className="field full">
              <span className="lbl">
                Subjects they teach <span className="hint">(none checked: any subject)</span>
              </span>
              <div className="pl-checks-grid">
                {data.subjects.map((s) => (
                  <label key={s.subjectId} className="check">
                    <input type="checkbox" checked={(rule.subjects ?? []).includes(s.subjectId)} onChange={() => toggle('subjects', s.subjectId)} /> {s.title}
                  </label>
                ))}
              </div>
            </div>
            <div className="field full">
              <span className="lbl">
                Courses only they teach <span className="hint">(a warning when another teacher has a section of one)</span>
              </span>
              <div className="pl-checks-grid pl-courses-pick">
                {data.subjects.map((s) => {
                  const list = data.courses.filter((c) => c.subjectId === s.subjectId);
                  return list.length ? (
                    <div key={s.subjectId}>
                      <div className="hint">{s.title}</div>
                      {list.map((c) => (
                        <label key={c.courseId} className="check">
                          <input type="checkbox" checked={(rule.exclusiveCourses ?? []).includes(c.courseId)} onChange={() => toggle('exclusiveCourses', c.courseId)} /> {c.title}
                        </label>
                      ))}
                    </div>
                  ) : null;
                })}
              </div>
            </div>
          </>
        )}
      </div>
    </Dialog>
  );
}
