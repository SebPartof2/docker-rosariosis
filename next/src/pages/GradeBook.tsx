import { useEffect, useMemo, useRef, useState } from 'react';
import { api, ApiError, classicUrl, type Gradebook, type GbStudent, type SectionSummary } from '../api';
import { Page } from '../App';
import { AssignmentDialog } from '../components/AssignmentDialog';
import { CategoriesDialog } from '../components/CategoriesDialog';
import { StudentCard } from '../components/StudentCard';
import { byLastName, lastFirst, md, mdy, pct, points } from '../format';
import { Icon } from '../icons';
import { href, navigate, setUnsaved } from '../router';

type Edit = { points?: string; comment?: string };
const key = (sid: number, aid: number) => `${sid}:${aid}`;

/** What RosarioSIS accepts in a grade cell: blank, *, points, 85% or a letter grade (checked by the server). */
function looksValid(v: string): boolean {
  const t = v.trim();
  return t === '' || t === '*' || /^\d+([.,]\d+)?%?$/.test(t) || /^[A-Za-z][A-Za-z+\-]{0,3}$/.test(t);
}

export function GradeBookPage({ coursePeriodId, mp: mpParam }: { coursePeriodId: number; mp?: number }) {
  const [data, setData] = useState<Gradebook | null>(null);
  const [sections, setSections] = useState<SectionSummary[]>([]);
  const [error, setError] = useState('');
  const [edits, setEdits] = useState<Record<string, Edit>>({});
  const [bad, setBad] = useState<Record<string, boolean>>({});
  const [typeFilter, setTypeFilter] = useState(0);
  const [showTotals, setShowTotals] = useState(true);
  const [sel, setSel] = useState<{ sid: number; aid: number } | null>(null);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);
  const [editing, setEditing] = useState<number | null>(null);
  const [categories, setCategories] = useState(false);
  const [card, setCard] = useState<number | null>(null);
  const inputs = useRef(new Map<string, HTMLInputElement>());

  useEffect(() => {
    let live = true;
    api
      .gradebook(coursePeriodId, mpParam)
      .then((d) => live && setData(d))
      .catch((e) =>
        live &&
        setError(
          e instanceof ApiError && e.code === 'no_gradebook'
            ? 'This section has no grade book (no grading scale).'
            : e instanceof ApiError && e.code === 'section_not_found'
              ? 'This section is not one of yours.'
              : e instanceof ApiError && e.code === 'bad_marking_period'
                ? 'That marking period is not one of this school year.'
                : 'Could not load the grade book.',
        ),
      );
    api
      .sections()
      .then((d) => live && setSections(d.sections.filter((s) => s.hasGradebook)))
      .catch(() => {});
    return () => {
      live = false;
    };
  }, [coursePeriodId, mpParam]);

  const dirty = Object.keys(edits).length > 0;
  useEffect(() => {
    setUnsaved(dirty);
    return () => setUnsaved(false);
  }, [dirty]);

  const students = useMemo(() => (data ? [...data.students].sort(byLastName) : []), [data]);
  const types = useMemo(() => new Map((data?.types ?? []).map((t) => [t.id, t])), [data]);
  const assignments = useMemo(() => (data?.assignments ?? []).filter((a) => !typeFilter || a.typeId === typeFilter), [data, typeFilter]);

  if (error) {
    return (
      <Page title="Grade Book">
        <div className="notice err">{error}</div>
      </Page>
    );
  }
  if (!data) {
    return (
      <Page title="Grade Book">
        <div className="loading">Loading…</div>
      </Page>
    );
  }

  const gb = data;
  const original = (s: GbStudent, aid: number) => s.grades[aid];
  const shownPoints = (s: GbStudent, aid: number) => edits[key(s.studentId, aid)]?.points ?? points(original(s, aid)?.points);
  const shownComment = (s: GbStudent, aid: number) => edits[key(s.studentId, aid)]?.comment ?? original(s, aid)?.comment ?? '';

  function setEdit(s: GbStudent, aid: number, change: Edit) {
    const k = key(s.studentId, aid);
    setMessage(null);
    setEdits((prev) => {
      const next = { ...prev, [k]: { ...prev[k], ...change } };
      // Drop edits that are back to the saved value.
      const e = next[k];
      if (e.points !== undefined && e.points.trim() === points(original(s, aid)?.points)) delete e.points;
      if (e.comment !== undefined && e.comment === (original(s, aid)?.comment ?? '')) delete e.comment;
      if (e.points === undefined && e.comment === undefined) delete next[k];
      return next;
    });
    if (change.points !== undefined) setBad((b) => ({ ...b, [k]: !looksValid(change.points!) }));
  }

  function move(si: number, ai: number, dRow: number) {
    const s = students[si + dRow];
    if (!s) return;
    const aid = assignments[ai].id;
    inputs.current.get(key(s.studentId, aid))?.focus();
  }

  async function save() {
    const grades = Object.entries(edits).map(([k, e]) => {
      const [sid, aid] = k.split(':').map(Number);
      return { studentId: sid, assignmentId: aid, ...(e.points !== undefined ? { points: e.points.trim() } : {}), ...(e.comment !== undefined ? { comment: e.comment } : {}) };
    });
    if (!grades.length) return;
    if (Object.entries(bad).some(([k, v]) => v && edits[k])) {
      setMessage({ kind: 'err', text: 'Fix the grades outlined in red: use points, *, a percent like 85% or a letter grade.' });
      return;
    }
    setSaving(true);
    setMessage(null);
    try {
      const d = await api.saveGrades({ coursePeriodId, markingPeriodId: gb.markingPeriod!.id, grades });
      setData(d);
      setEdits({});
      setBad({});
      setUnsaved(false);
      setMessage({ kind: 'ok', text: `${grades.length} grade${grades.length > 1 ? 's' : ''} saved.` });
    } catch (e) {
      if (e instanceof ApiError && e.code === 'bad_points') {
        const k = key(Number(e.body.studentId), Number(e.body.assignmentId));
        setBad((b) => ({ ...b, [k]: true }));
        setMessage({ kind: 'err', text: 'A grade was not understood (outlined in red). Nothing was saved.' });
      } else if (e instanceof ApiError && e.code === 'not_editable') {
        setMessage({ kind: 'err', text: 'Grades for this marking period can no longer be edited.' });
      } else if (e instanceof ApiError && (e.code === 'bad_csrf_token' || e.code === 'not_logged_in')) {
        setMessage({ kind: 'err', text: 'Your session ended. Reload the page and sign in again.' });
      } else {
        setMessage({ kind: 'err', text: 'Grades were not saved. Try again.' });
      }
    } finally {
      setSaving(false);
    }
  }

  const toScore = (aid: number) =>
    gb.assignments.find((a) => a.id === aid)?.due ? students.filter((s) => { const g = s.grades[aid]; return !g || g.points === null; }).length : 0;

  const totalCols = 2 + (gb.showPercent ? 1 : 0) + (gb.showLetter ? 1 : 0);
  const selStudent = sel ? students.find((s) => s.studentId === sel.sid) : undefined;
  const selAssignment = sel ? gb.assignments.find((a) => a.id === sel.aid) : undefined;
  const mp = gb.markingPeriod;
  const readOnly = !gb.editable;
  // Keep the quarter in links only when it is not the current one.
  const mpQuery = mp && mp.id !== gb.currentMarkingPeriodId ? mp.id : undefined;
  const canAdd = gb.canManageAssignments && !!mp;

  function assignmentSaved(g: Gradebook, text: string, deletedId?: number) {
    setData(g);
    setEditing(null);
    if (deletedId) {
      setEdits((prev) => Object.fromEntries(Object.entries(prev).filter(([k]) => !k.endsWith(`:${deletedId}`))));
      if (sel?.aid === deletedId) setSel(null);
    }
    setMessage({ kind: 'ok', text });
  }

  function categoriesChanged(g: Gradebook, text: string, deletedTypeId?: number) {
    setData(g);
    if (deletedTypeId && typeFilter === deletedTypeId) setTypeFilter(0);
    setMessage({ kind: 'ok', text });
  }

  return (
    <Page title="Grade Book">
      <div className="panel pad" style={{ marginBottom: 12 }}>
        <div className="gb-filters">
          <div className="field">
            <label htmlFor="gbsec">Section</label>
            <div className="select">
              <select id="gbsec" value={coursePeriodId} onChange={(e) => navigate(`/gradebook/${e.target.value}`, { mp: mpQuery })} style={{ width: 300 }}>
                {(sections.length ? sections : [{ coursePeriodId, period: '', sectionCode: gb.section.sectionCode, courseTitle: gb.section.courseTitle }]).map((s) => (
                  <option key={s.coursePeriodId} value={s.coursePeriodId}>
                    {s.period ? `${s.period}) ` : ''}
                    {s.sectionCode} {s.courseTitle}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field">
            <label htmlFor="gbcat">Category</label>
            <div className="select">
              <select id="gbcat" value={typeFilter} onChange={(e) => setTypeFilter(Number(e.target.value))} style={{ width: 200 }}>
                <option value={0}>All</option>
                {gb.types.map((t) => (
                  <option key={t.id} value={t.id}>
                    {t.title}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field">
            <label htmlFor="gbmp">Quarter</label>
            <div className="select">
              <select
                id="gbmp"
                value={mp?.id ?? ''}
                onChange={(e) => {
                  const id = Number(e.target.value);
                  navigate(`/gradebook/${coursePeriodId}`, { mp: id !== gb.currentMarkingPeriodId ? id : undefined });
                }}
                style={{ width: 190 }}
              >
                {gb.markingPeriods.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.title}
                    {m.id === gb.currentMarkingPeriodId ? ' (current)' : ''}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          {mp && (
            <div className="mp">
              {mdy(mp.startDate)} – {mdy(mp.endDate)}
            </div>
          )}
        </div>
        <div className="gb-tools">
          {canAdd && (
            <button className="btn link" onClick={() => setEditing(0)}>
              + Add Assignment
            </button>
          )}
          {gb.canManageTypes && (
            <button className="btn" onClick={() => setCategories(true)}>
              Categories{gb.weighted ? ' & weights' : ''}
            </button>
          )}
          {gb.canFinalGrades && (
            <a className="btn" href={href(`/final-grades/${coursePeriodId}`, { mp: mpQuery })}>
              Final Grades
            </a>
          )}
          <button className="btn primary" onClick={save} disabled={!dirty || saving || readOnly}>
            {saving ? 'Saving…' : 'Save'}
          </button>
          {message ? (
            <span role="status" style={{ color: message.kind === 'ok' ? '#2e7d32' : '#c62828' }}>
              {message.text}
            </span>
          ) : dirty ? (
            <span style={{ color: '#616161' }}>
              {Object.keys(edits).length} unsaved change{Object.keys(edits).length > 1 ? 's' : ''}
            </span>
          ) : readOnly ? (
            <span style={{ color: '#c62828' }}>You can not edit these grades.</span>
          ) : null}
        </div>
        {/* Always shown, so selecting a grade never shifts the grid. */}
        <div className="gb-cell-edit">
          <div className="who">
            {selStudent && selAssignment ? (
              <>
                <b>{lastFirst(selStudent)}</b>
                {selAssignment.title} · {selAssignment.points} pts{selAssignment.dueDate ? ` · due ${mdy(selAssignment.dueDate)}` : ''}
              </>
            ) : (
              <>
                <b>Grade comment</b>
                Select a grade to see or add its comment.
              </>
            )}
          </div>
          <div className="field">
            <label htmlFor="gbcmt">Comment</label>
            <textarea
              id="gbcmt"
              readOnly={readOnly || !selStudent || !selAssignment}
              value={selStudent && selAssignment ? shownComment(selStudent, selAssignment.id) : ''}
              onChange={(e) => selStudent && selAssignment && setEdit(selStudent, selAssignment.id, { comment: e.target.value })}
            />
          </div>
          {selStudent && selAssignment && selStudent.grades[selAssignment.id]?.submitted && (
            <a className="btn" href={classicUrl('Grades/Grades.php', { period: coursePeriodId, assignment_id: selAssignment.id })}>
              <Icon name="clip" size={16} color="#1F6DB5" /> View submission
            </a>
          )}
        </div>
      </div>

      {gb.assignments.length === 0 ? (
        <div className="panel empty">
          No assignments in {mp?.title ?? 'this marking period'} yet.
          {canAdd && (
            <div style={{ marginTop: 12 }}>
              <button className="btn primary" onClick={() => setEditing(0)}>
                + Add Assignment
              </button>
            </div>
          )}
        </div>
      ) : (
        <div className="gbwrap">
          <div className="gbscroll">
            <table className="gb">
              <thead>
                <tr>
                  <th scope="col" rowSpan={2} className="stick">
                    <span style={{ display: 'flex', justifyContent: 'space-between', fontSize: 15 }}>
                      Students <span style={{ fontWeight: 400, color: '#616161' }}>{students.length}</span>
                    </span>
                  </th>
                  <th scope="col" rowSpan={2} className="toggle gt">
                    <button aria-expanded={showTotals} aria-label={showTotals ? 'Hide grade totals' : 'Show grade totals'} onClick={() => setShowTotals((v) => !v)}>
                      <Icon name={showTotals ? 'chevL' : 'chevR'} size={16} color="#FFFFFF" />
                      <span>Grade Totals</span>
                    </button>
                  </th>
                  {showTotals && (
                    <>
                      <th scope="colgroup" colSpan={totalCols} className="grp gt">
                        {mp?.shortName || mp?.title} Total
                      </th>
                      {gb.types.length > 0 && (
                        <th scope="colgroup" colSpan={gb.types.length} className="grp gt sep">
                          Categories
                        </th>
                      )}
                    </>
                  )}
                  {assignments.map((a) => {
                    const t = types.get(a.typeId);
                    const n = toScore(a.id);
                    return (
                      <th key={a.id} scope="col" rowSpan={2} className="asg">
                        {gb.canManageAssignments ? (
                          <button className="asg-title" title={`Edit ${a.title}`} onClick={() => setEditing(a.id)}>
                            {a.title}
                          </button>
                        ) : (
                          <b title={a.title}>{a.title}</b>
                        )}
                        <span className="meta">Due: {a.dueDate ? md(a.dueDate) : 'N/A'}</span>
                        <span className="cat">
                          <span className="swatch" style={{ background: t?.color || '#BDBDBD' }} />
                          {t?.title}
                        </span>
                        <span className="meta">Points: {a.points}</span>
                        {n > 0 && <span className="toscore">{n} to score</span>}
                      </th>
                    );
                  })}
                </tr>
                <tr>
                  {showTotals && (
                    <>
                      <th scope="col" className="gt">Points</th>
                      <th scope="col" className="gt">Possible</th>
                      {gb.showPercent && <th scope="col" className="gt">Percent</th>}
                      {gb.showLetter && <th scope="col" className="gt">Letter</th>}
                      {gb.types.map((t, i) => (
                        <th key={t.id} scope="col" className={`gt${i === gb.types.length - 1 ? ' sep' : ''}`} style={{ fontWeight: 400, lineHeight: 1.25 }}>
                          <span style={{ display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                            <span className="swatch" style={{ background: t.color || '#BDBDBD' }} />
                            {t.title}
                          </span>
                          {gb.weighted && t.percent !== null && (
                            <>
                              <br />
                              <span style={{ color: '#616161', fontSize: 12 }}>{Math.round(t.percent * 100)}%</span>
                            </>
                          )}
                        </th>
                      ))}
                    </>
                  )}
                </tr>
              </thead>
              <tbody>
                {students.map((s, si) => {
                  const low = s.total.percent !== null && s.total.percent < 70;
                  return (
                    <tr key={s.studentId}>
                      <th scope="row" className="stick" title={s.name}>
                        <span style={{ display: 'inline-block', width: 24, color: '#424242' }}>{s.grade}</span>
                        <button className="stu" onClick={() => setCard(s.studentId)}>
                          {lastFirst(s)}
                        </button>
                      </th>
                      <td className="gt" style={{ padding: 0, borderRight: '2px solid #1F6DB5' }} />
                      {showTotals && (
                        <>
                          <td className="gt">{s.total.points ?? ''}</td>
                          <td className="gt">{s.total.possible ?? ''}</td>
                          {gb.showPercent && <td className={`gt${low ? ' low' : ''}`}>{pct(s.total.percent)}</td>}
                          {gb.showLetter && (
                            <td className={`gt${low ? ' low' : ''}`} style={{ fontWeight: 700 }}>
                              {s.total.letter ?? ''}
                            </td>
                          )}
                          {gb.types.map((t, i) => (
                            <td key={t.id} className={`gt${i === gb.types.length - 1 ? ' sep' : ''}`}>
                              {pct(s.byType[t.id])}
                            </td>
                          ))}
                        </>
                      )}
                      {assignments.map((a, ai) => {
                        const k = key(s.studentId, a.id);
                        const g = s.grades[a.id];
                        const value = shownPoints(s, a.id);
                        const comment = shownComment(s, a.id);
                        const inactive =
                          !!a.dueDate && ((!!s.activeStart && a.dueDate < s.activeStart) || (!!s.activeEnd && a.dueDate > s.activeEnd));
                        const cls = [
                          'cell',
                          a.due && value === '' ? 'due-empty' : '',
                          inactive ? 'inactive' : '',
                          sel?.sid === s.studentId && sel?.aid === a.id ? 'sel' : '',
                        ].join(' ');
                        return (
                          <td key={a.id} className={cls} title={inactive ? 'Not enrolled when this assignment was due' : undefined}>
                            <input
                              ref={(el) => {
                                if (el) inputs.current.set(k, el);
                                else inputs.current.delete(k);
                              }}
                              aria-label={`${a.title}, ${lastFirst(s)}, out of ${a.points}`}
                              className={[value === '' ? 'blank' : '', edits[k]?.points !== undefined ? 'dirty' : '', bad[k] ? 'bad' : ''].join(' ')}
                              value={value}
                              placeholder={a.defaultPoints ?? undefined}
                              disabled={readOnly}
                              inputMode="decimal"
                              onFocus={(e) => {
                                setSel({ sid: s.studentId, aid: a.id });
                                e.target.select();
                              }}
                              onChange={(e) => setEdit(s, a.id, { points: e.target.value })}
                              onKeyDown={(e) => {
                                if (e.key === 'Enter' || e.key === 'ArrowDown') {
                                  e.preventDefault();
                                  move(si, ai, 1);
                                } else if (e.key === 'ArrowUp') {
                                  e.preventDefault();
                                  move(si, ai, -1);
                                }
                              }}
                            />
                            {comment && <span className="ctri" title={comment} />}
                            {g?.submitted && !comment && (
                              <span className="clip" title="Submitted online">
                                <Icon name="clip" size={16} color="#1F6DB5" />
                              </span>
                            )}
                          </td>
                        );
                      })}
                    </tr>
                  );
                })}
              </tbody>
            </table>
            {students.length === 0 && <div className="empty">No students are scheduled in this section.</div>}
          </div>
        </div>
      )}
      <div className="legend">
        <span>
          <b style={{ fontSize: 15 }}>*</b> Excused, not counted
        </span>
        <span>
          <span style={{ width: 18, height: 14, border: '1px solid #9E9E9E', borderRadius: 2, background: '#FFF8E1' }} />
          Due, not graded yet (counts as 0)
        </span>
        <span>
          <span style={{ position: 'relative', width: 12, height: 12 }}>
            <span style={{ position: 'absolute', top: 0, right: 0, borderLeft: '8px solid transparent', borderTop: '8px solid #1F6DB5' }} />
          </span>
          Has comment
        </span>
        <span>
          <Icon name="clip" size={16} color="#1F6DB5" />
          Submitted online
        </span>
        <span style={{ color: '#757575' }}>Type 85% to enter a percent, or a letter grade. Enter moves down.</span>
      </div>
      {categories && <CategoriesDialog gradebook={gb} onClose={() => setCategories(false)} onChanged={categoriesChanged} />}
      {editing !== null && <AssignmentDialog gradebook={gb} assignmentId={editing} onClose={() => setEditing(null)} onSaved={assignmentSaved} />}
      {card !== null && <StudentCard studentId={card} coursePeriodId={coursePeriodId} onClose={() => setCard(null)} />}
    </Page>
  );
}
