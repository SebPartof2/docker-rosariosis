import { useEffect, useMemo, useState } from 'react';
import { api, ApiError, classicUrl, type FinalGrades, type FinalGradesStudent, type SectionSummary } from '../api';
import { Page } from '../App';
import { StudentCard } from '../components/StudentCard';
import { byLastName, lastFirst, mdy, pct } from '../format';
import { Icon } from '../icons';
import { href, navigate, setUnsaved } from '../router';

/** A changed row. gradeId null + percent '' clears the grade. */
type Edit = { gradeId?: number | null; percent?: string; comment?: string };

/**
 * Final grades (report card grades) for a grading period, as RosarioSIS
 * Grades > Input Final Grades: letter, percent and comment per student,
 * filled in one click from the grade book.
 */
export function FinalGradesPage({ coursePeriodId, mp: mpParam }: { coursePeriodId: number; mp?: number }) {
  const [data, setData] = useState<FinalGrades | null>(null);
  const [sections, setSections] = useState<SectionSummary[]>([]);
  const [error, setError] = useState('');
  const [edits, setEdits] = useState<Record<number, Edit>>({});
  const [bad, setBad] = useState<Record<number, string>>({});
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);
  const [card, setCard] = useState<number | null>(null);

  useEffect(() => {
    let live = true;
    api
      .finalGrades(coursePeriodId, mpParam)
      .then((d) => live && setData(d))
      .catch(
        (e) =>
          live &&
          setError(
            e instanceof ApiError && e.code === 'no_gradebook'
              ? 'This section has no grading scale, so it takes no final grades.'
              : e instanceof ApiError && e.code === 'section_not_found'
                ? 'This section is not one of yours.'
                : e instanceof ApiError && e.code === 'not_allowed'
                  ? 'Your profile cannot enter final grades.'
                  : e instanceof ApiError && (e.code === 'bad_marking_period' || e.code === 'no_grading_period')
                    ? 'This section has no grading period for that marking period.'
                    : 'Could not load final grades.',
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
  const scale = useMemo(() => new Map((data?.grades ?? []).map((g) => [g.id, g])), [data]);

  if (error)
    return (
      <Page title="Final Grades">
        <div className="notice err">{error}</div>
      </Page>
    );
  if (!data)
    return (
      <Page title="Final Grades">
        <div className="loading">Loading…</div>
      </Page>
    );

  const fg = data;
  const mp = fg.markingPeriod;
  const readOnly = !fg.editable;

  const shownGradeId = (s: FinalGradesStudent) => {
    const e = edits[s.studentId];
    if (e && 'gradeId' in e) return e.gradeId ?? null;
    if (e?.percent !== undefined) return null; // Letter comes from the percent on save.
    return s.gradeId;
  };
  const shownPercent = (s: FinalGradesStudent) => edits[s.studentId]?.percent ?? (s.percent === null ? '' : String(s.percent));
  const shownComment = (s: FinalGradesStudent) => edits[s.studentId]?.comment ?? s.comment;

  /** The edit, or undefined when it is back to what is saved. */
  function normalize(s: FinalGradesStudent, e: Edit): Edit | undefined {
    const out: Edit = { ...e };
    const savedPercent = s.percent === null ? '' : String(s.percent);
    const gradeTouched = 'gradeId' in out || out.percent !== undefined;
    if (gradeTouched) {
      const typed = (out.percent ?? '').trim().replace('%', '');
      const sameLetter = 'gradeId' in out && (out.gradeId ?? null) === s.gradeId && (typed === '' || typed === savedPercent);
      const samePercent = !('gradeId' in out) && typed === savedPercent && typed !== '';
      const bothCleared = 'gradeId' in out && out.gradeId === null && typed === '' && s.gradeId === null && s.percent === null;
      if (sameLetter || samePercent || bothCleared) {
        delete out.gradeId;
        delete out.percent;
      }
    }
    if (out.comment !== undefined && out.comment === s.comment) delete out.comment;
    return Object.keys(out).length ? out : undefined;
  }

  function change(s: FinalGradesStudent, update: (e: Edit) => Edit) {
    setMessage(null);
    setEdits((prev) => {
      const next = { ...prev };
      const e = normalize(s, update({ ...prev[s.studentId] }));
      if (e) next[s.studentId] = e;
      else delete next[s.studentId];
      return next;
    });
  }

  function pickGrade(s: FinalGradesStudent, value: string) {
    // A letter picked: RosarioSIS sets its percent from the grading scale.
    change(s, (e) => ({ ...e, gradeId: value ? Number(value) : null, percent: '' }));
    setBad((b) => ({ ...b, [s.studentId]: '' }));
  }

  function typePercent(s: FinalGradesStudent, value: string) {
    const v = value.trim().replace('%', '');
    // A percent typed: RosarioSIS picks the letter from it.
    change(s, (e) => {
      const out: Edit = { ...e, percent: value };
      delete out.gradeId;
      if (v === '') out.gradeId = null;
      return out;
    });
    setBad((b) => ({ ...b, [s.studentId]: v === '' || /^\d+(\.\d+)?$/.test(v) ? '' : 'Enter a number.' }));
  }

  function useGradebook() {
    const next: Record<number, Edit> = { ...edits };
    let n = 0;
    for (const s of students) {
      if (!s.calculated) continue;
      const percent = s.calculated.percent === null ? '' : String(s.calculated.percent);
      if (s.calculated.gradeId === s.gradeId && percent === (s.percent === null ? '' : String(s.percent))) {
        if (next[s.studentId]) {
          delete next[s.studentId].gradeId;
          delete next[s.studentId].percent;
          if (next[s.studentId].comment === undefined) delete next[s.studentId];
        }
        continue;
      }
      next[s.studentId] = { ...next[s.studentId], gradeId: s.calculated.gradeId, percent };
      n++;
    }
    setEdits(next);
    setBad({});
    const any = students.some((s) => s.calculated);
    setMessage(
      !any
        ? { kind: 'err', text: `The grade book has no grades for ${mp.title}.` }
        : { kind: 'ok', text: n ? `Filled ${n} grade${n > 1 ? 's' : ''} from the grade book. Review, then Save.` : 'Final grades already match the grade book.' },
    );
  }

  async function save() {
    if (Object.values(bad).some(Boolean)) {
      setMessage({ kind: 'err', text: 'Fix the percents outlined in red.' });
      return;
    }
    const grades = Object.entries(edits).map(([sid, e]) => ({
      studentId: Number(sid),
      ...('gradeId' in e || e.percent !== undefined ? { gradeId: e.gradeId ?? null, percent: (e.percent ?? '').trim().replace('%', '') } : {}),
      ...(e.comment !== undefined ? { comment: e.comment } : {}),
    }));
    if (!grades.length) return;
    setSaving(true);
    setMessage(null);
    try {
      const d = await api.saveFinalGrades({ coursePeriodId, markingPeriodId: mp.id, grades });
      setData(d);
      setEdits({});
      setBad({});
      setUnsaved(false);
      setMessage({ kind: 'ok', text: `${grades.length} final grade${grades.length > 1 ? 's' : ''} saved.${d.completed ? ' Grades are complete.' : ''}` });
    } catch (e) {
      if (e instanceof ApiError && ['bad_percent', 'no_grade_for_percent', 'bad_grade'].includes(e.code)) {
        const sid = Number(e.body.studentId);
        setBad((b) => ({ ...b, [sid]: e.code === 'no_grade_for_percent' ? 'No grade on the scale for this percent.' : 'Not a valid grade.' }));
        setMessage({ kind: 'err', text: 'A grade was not accepted (outlined in red). Nothing was saved.' });
      } else if (e instanceof ApiError && e.code === 'not_editable') {
        setMessage({ kind: 'err', text: `Final grades for ${mp.title} can not be edited now.` });
      } else if (e instanceof ApiError && (e.code === 'bad_csrf_token' || e.code === 'not_logged_in')) {
        setMessage({ kind: 'err', text: 'Your session ended. Reload the page and sign in again.' });
      } else {
        setMessage({ kind: 'err', text: 'Final grades were not saved. Try again.' });
      }
    } finally {
      setSaving(false);
    }
  }

  const posting = mp.postStart ? `Grade posting ${mdy(mp.postStart)} – ${mdy(mp.postEnd)}` : 'No grade posting dates';
  const missing = students.filter((s) => shownGradeId(s) === null && !(edits[s.studentId]?.percent ?? '').trim()).length;

  return (
    <Page title="Final Grades">
      <div className="panel pad" style={{ marginBottom: 12 }}>
        <div className="gb-filters">
          <div className="field">
            <label htmlFor="fgsec">Section</label>
            <div className="select">
              <select id="fgsec" value={coursePeriodId} onChange={(e) => navigate(`/final-grades/${e.target.value}`, { mp: mpParam })} style={{ width: 300 }}>
                {(sections.length ? sections : [{ coursePeriodId, period: '', sectionCode: fg.section.sectionCode, courseTitle: fg.section.courseTitle }]).map((s) => (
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
            <label htmlFor="fgmp">Grading period</label>
            <div className="select">
              <select id="fgmp" value={mp.id} onChange={(e) => navigate(`/final-grades/${coursePeriodId}`, { mp: e.target.value })} style={{ width: 170 }}>
                {fg.markingPeriods.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.title}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="mp">{posting}</div>
        </div>
        <div className={`notice ${fg.completed ? 'ok' : readOnly ? 'info' : 'warn'}`} style={{ margin: '12px 0' }}>
          {!fg.completed && <span className="dot" />}
          <span>
            {fg.completed ? 'These grades are complete.' : `These grades are not complete${missing ? `: ${missing} student${missing > 1 ? 's' : ''} without a grade` : ''}.`}{' '}
            {readOnly ? 'You can not edit them now.' : 'You can edit them.'}
          </span>
        </div>
        <div className="gb-tools">
          {!readOnly && (
            <button className="btn" onClick={useGradebook}>
              Use grade book grades
            </button>
          )}
          <a className="btn" href={href(`/gradebook/${coursePeriodId}`)}>
            Grade Book
          </a>
          <a className="btn" href={classicUrl('Grades/InputFinalGrades.php', { period: coursePeriodId, mp: mp.id })} title="Report card comment codes and other options">
            Comment codes
          </a>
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
          ) : null}
        </div>
      </div>

      <div className="panel" style={{ overflowX: 'auto' }}>
        <table className="list fg">
          <thead>
            <tr>
              <th>Student ({students.length})</th>
              <th title="What the grade book calculates for this grading period">Grade book</th>
              {fg.showLetter && <th>Grade</th>}
              {fg.showPercent && <th>Percent</th>}
              <th style={{ width: '40%' }}>Comment</th>
            </tr>
          </thead>
          <tbody>
            {students.map((s) => {
              const e = edits[s.studentId];
              const gid = shownGradeId(s);
              const c = s.calculated;
              const differs = !!c && gid !== null && c.gradeId !== gid;
              return (
                <tr key={s.studentId} className={e ? 'changed' : undefined}>
                  <td>
                    <button className="stu" onClick={() => setCard(s.studentId)}>
                      {lastFirst(s)}
                    </button>
                    <span className="muted"> {s.grade}</span>
                  </td>
                  <td className="calc">
                    {c ? (
                      <>
                        <b>{scale.get(c.gradeId)?.title}</b> {pct(c.percent)}
                      </>
                    ) : (
                      <span className="muted">—</span>
                    )}
                  </td>
                  {fg.showLetter && (
                    <td>
                      <div className="select">
                        <select
                          aria-label={`Grade for ${lastFirst(s)}`}
                          className={differs ? 'differs' : undefined}
                          value={gid ?? ''}
                          disabled={readOnly}
                          onChange={(ev) => pickGrade(s, ev.target.value)}
                          title={differs ? 'Differs from the grade book' : undefined}
                        >
                          <option value="">{e?.percent ? 'From percent' : ''}</option>
                          {fg.grades.map((g) => (
                            <option key={g.id} value={g.id}>
                              {g.title}
                            </option>
                          ))}
                        </select>
                        <Icon name="dropdown" size={24} color="#424242" />
                      </div>
                    </td>
                  )}
                  {fg.showPercent && (
                    <td>
                      <input
                        aria-label={`Percent for ${lastFirst(s)}`}
                        className={`input pctin${bad[s.studentId] ? ' bad' : ''}`}
                        inputMode="decimal"
                        value={shownPercent(s)}
                        disabled={readOnly}
                        placeholder={gid !== null && e?.gradeId !== undefined ? 'From grade' : ''}
                        title={bad[s.studentId] || undefined}
                        onChange={(ev) => typePercent(s, ev.target.value)}
                      />
                    </td>
                  )}
                  <td className="cmt">
                    <input
                      aria-label={`Comment for ${lastFirst(s)}`}
                      placeholder="Comment"
                      className="input"
                      style={{ width: '100%' }}
                      maxLength={500}
                      value={shownComment(s)}
                      disabled={readOnly}
                      onChange={(ev) => change(s, (e) => ({ ...e, comment: ev.target.value }))}
                    />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
        {students.length === 0 && <div className="empty">No students are scheduled in this section.</div>}
      </div>
      <div className="legend">
        <span>Pick a letter, or type a percent and the letter comes from the grading scale.</span>
        <span>
          <span style={{ width: 14, height: 14, border: '2px solid #f5b400', borderRadius: 2 }} /> Differs from the grade book
        </span>
      </div>
      {card !== null && <StudentCard studentId={card} coursePeriodId={coursePeriodId} onClose={() => setCard(null)} />}
    </Page>
  );
}
