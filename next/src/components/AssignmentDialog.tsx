import { useEffect, useState } from 'react';
import { api, ApiError, type AssignmentDetail, type Gradebook } from '../api';
import { Icon } from '../icons';
import { Dialog } from './Dialog';

const NEW_TYPE = -1;

const FIELD_ERRORS: Record<string, string> = {
  title: 'Enter a title.',
  points: 'Enter whole points, 0 to 9999.',
  defaultPoints: 'Enter whole points, * or leave empty.',
  weight: 'Enter a whole weight, 0 to 100.',
  assignedDate: 'Enter a valid date.',
  dueDate: 'Enter a valid date.',
  typeId: 'Pick a category.',
  newType: 'Name the new category.',
  newTypePercent: 'Enter a percent from 0 to 100.',
};

/**
 * Add or edit an assignment (RosarioSIS Grades > Assignments), with delete.
 * assignmentId 0 adds one.
 */
export function AssignmentDialog({
  gradebook,
  assignmentId,
  onClose,
  onSaved,
}: {
  gradebook: Gradebook;
  assignmentId: number;
  onClose: () => void;
  onSaved: (g: Gradebook, message: string, deletedId?: number) => void;
}) {
  const isNew = assignmentId === 0;
  const today = gradebook.today;
  const mp = gradebook.markingPeriod!;
  const [detail, setDetail] = useState<AssignmentDetail | null>(null);
  const [loadError, setLoadError] = useState('');
  const [title, setTitle] = useState('');
  const [typeId, setTypeId] = useState<number>(gradebook.types[0]?.id ?? NEW_TYPE);
  const [newType, setNewType] = useState({ title: '', percent: '' });
  const [pts, setPts] = useState('');
  const [defaultPoints, setDefaultPoints] = useState('');
  const [weight, setWeight] = useState('');
  const [assigned, setAssigned] = useState(today >= mp.startDate && today <= mp.endDate ? today : mp.startDate);
  const [due, setDue] = useState('');
  const [description, setDescription] = useState('');
  const [descriptionChanged, setDescriptionChanged] = useState(false);
  const [allSections, setAllSections] = useState(false);
  const [submission, setSubmission] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [formError, setFormError] = useState('');

  useEffect(() => {
    if (isNew) return;
    let live = true;
    api
      .assignment(gradebook.section.coursePeriodId, mp.id, assignmentId)
      .then(({ assignment: a }) => {
        if (!live) return;
        setDetail(a);
        setTitle(a.title);
        setTypeId(a.typeId);
        setPts(String(a.points));
        setDefaultPoints(a.defaultPoints);
        setWeight(a.weight === null ? '' : String(a.weight));
        setAssigned(a.assignedDate ?? '');
        setDue(a.dueDate ?? '');
        setDescription(a.description);
        setAllSections(a.allSections);
        setSubmission(a.submission);
      })
      .catch(() => live && setLoadError('Could not load this assignment.'));
    return () => {
      live = false;
    };
  }, [assignmentId, isNew, gradebook.section.coursePeriodId, mp.id]);

  async function save(e: React.FormEvent) {
    e.preventDefault();
    const local: Record<string, string> = {};
    if (!title.trim()) local.title = FIELD_ERRORS.title;
    if (!/^\d{1,4}$/.test(pts.trim()) || (gradebook.weightAssignments && Number(pts) < 1)) local.points = FIELD_ERRORS.points;
    if (defaultPoints.trim() && !/^(\*|\d{1,4})$/.test(defaultPoints.trim())) local.defaultPoints = FIELD_ERRORS.defaultPoints;
    if (gradebook.weightAssignments && !/^\d{1,3}$/.test(weight.trim())) local.weight = FIELD_ERRORS.weight;
    if (assigned && due && due < assigned) local.dueDate = 'Due date is before the assigned date.';
    if (typeId === NEW_TYPE && !newType.title.trim()) local.newType = FIELD_ERRORS.newType;
    setErrors(local);
    if (Object.keys(local).length) return;

    setBusy(true);
    setFormError('');
    try {
      const r = await api.saveAssignment({
        coursePeriodId: gradebook.section.coursePeriodId,
        markingPeriodId: mp.id,
        id: assignmentId,
        ...(typeId === NEW_TYPE ? { newType } : { typeId }),
        title: title.trim(),
        points: pts.trim(),
        defaultPoints: defaultPoints.trim(),
        ...(gradebook.weightAssignments ? { weight: weight.trim() } : {}),
        // An existing rich text description is replaced only when edited here.
        ...(isNew || descriptionChanged ? { description } : {}),
        assignedDate: assigned,
        dueDate: due,
        ...(isNew ? { allSections } : {}),
        submission,
      });
      onSaved(r.gradebook, isNew ? `Assignment "${title.trim()}" added.` : `Assignment "${title.trim()}" saved.`);
    } catch (err) {
      if (err instanceof ApiError && err.code === 'bad_field') {
        const f = String(err.body.field);
        setErrors({ [f]: err.body.reason === 'due_before_assigned' ? 'Due date is before the assigned date.' : FIELD_ERRORS[f] ?? 'Check this field.' });
      } else if (err instanceof ApiError && err.code === 'assignment_not_found') {
        setFormError('This assignment no longer exists.');
      } else if (err instanceof ApiError && (err.code === 'bad_csrf_token' || err.code === 'not_logged_in')) {
        setFormError('Your session ended. Reload the page and sign in again.');
      } else {
        setFormError('The assignment was not saved. Try again.');
      }
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    setBusy(true);
    setFormError('');
    try {
      const g = await api.deleteAssignment({ coursePeriodId: gradebook.section.coursePeriodId, markingPeriodId: mp.id, id: assignmentId });
      onSaved(g, `Assignment "${title}" deleted.`, assignmentId);
    } catch {
      setFormError('The assignment was not deleted. Try again.');
      setBusy(false);
    }
  }

  const err = (f: string) => errors[f] && <span className="ferr">{errors[f]}</span>;
  const outOfMp = (d: string) => d && (d < mp.startDate || d > mp.endDate);

  return (
    <Dialog
      title={isNew ? `Add Assignment · ${mp.shortName || mp.title}` : 'Edit Assignment'}
      onClose={onClose}
      width={620}
      footer={
        confirmDelete ? (
          <>
            <span className="grow" style={{ color: '#c62828' }}>
              Delete this assignment{detail?.grades ? ` and its ${detail.grades} grade${detail.grades > 1 ? 's' : ''}` : ''}? This cannot be undone.
            </span>
            <button type="button" className="btn" onClick={() => setConfirmDelete(false)} disabled={busy}>
              Keep it
            </button>
            <button type="button" className="btn danger" onClick={remove} disabled={busy}>
              {busy ? 'Deleting…' : 'Delete'}
            </button>
          </>
        ) : (
          <>
            {!isNew && (
              <button type="button" className="btn" onClick={() => setConfirmDelete(true)} disabled={busy || !detail}>
                Delete
              </button>
            )}
            <span className="grow" />
            <button type="button" className="btn" onClick={onClose} disabled={busy}>
              Cancel
            </button>
            <button className="btn primary" type="submit" form="asgform" disabled={busy || (!isNew && !detail)}>
              {busy ? 'Saving…' : 'Save'}
            </button>
          </>
        )
      }
    >
      {loadError ? (
        <div className="notice err">{loadError}</div>
      ) : !isNew && !detail ? (
        <div className="loading">Loading…</div>
      ) : (
        <form id="asgform" className="form" onSubmit={save} noValidate>
          {formError && <div className="notice err">{formError}</div>}
          <div className="field full">
            <label htmlFor="a-title">Title</label>
            <input id="a-title" className={`input${errors.title ? ' bad' : ''}`} maxLength={100} value={title} onChange={(e) => setTitle(e.target.value)} />
            {err('title')}
          </div>
          <div className="field">
            <label htmlFor="a-type">Category</label>
            <div className="select">
              <select id="a-type" value={typeId} onChange={(e) => setTypeId(Number(e.target.value))} style={{ width: '100%' }}>
                {gradebook.types.map((t) => (
                  <option key={t.id} value={t.id}>
                    {t.title}
                    {gradebook.weighted && t.percent !== null ? ` (${Math.round(t.percent * 100)}%)` : ''}
                  </option>
                ))}
                <option value={NEW_TYPE}>New category…</option>
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
            {err('typeId')}
          </div>
          {typeId === NEW_TYPE ? (
            <div className="field">
              <label htmlFor="a-ntype">New category name</label>
              <div style={{ display: 'flex', gap: 8 }}>
                <input id="a-ntype" className={`input${errors.newType ? ' bad' : ''}`} style={{ flex: 1, minWidth: 0 }} maxLength={100} value={newType.title} onChange={(e) => setNewType({ ...newType, title: e.target.value })} />
                {gradebook.weighted && (
                  <input
                    aria-label="Percent of final grade"
                    placeholder="% of grade"
                    className={`input${errors.newTypePercent ? ' bad' : ''}`}
                    style={{ width: 100 }}
                    inputMode="decimal"
                    value={newType.percent}
                    onChange={(e) => setNewType({ ...newType, percent: e.target.value })}
                  />
                )}
              </div>
              {err('newType')}
              {err('newTypePercent')}
            </div>
          ) : (
            <div />
          )}
          <div className="field">
            <label htmlFor="a-pts">Points</label>
            <input id="a-pts" className={`input${errors.points ? ' bad' : ''}`} inputMode="numeric" value={pts} onChange={(e) => setPts(e.target.value)} />
            {err('points') || <span className="hint">{gradebook.weightAssignments ? 'At least 1.' : 'Enter 0 for an extra credit assignment.'}</span>}
          </div>
          <div className="field">
            <label htmlFor="a-dpts">Default points</label>
            <input id="a-dpts" className={`input${errors.defaultPoints ? ' bad' : ''}`} value={defaultPoints} onChange={(e) => setDefaultPoints(e.target.value)} />
            {err('defaultPoints') || <span className="hint">Suggested in empty grade cells. * for excused.</span>}
          </div>
          {gradebook.weightAssignments && (
            <div className="field">
              <label htmlFor="a-weight">Weight</label>
              <input id="a-weight" className={`input${errors.weight ? ' bad' : ''}`} inputMode="numeric" value={weight} onChange={(e) => setWeight(e.target.value)} />
              {err('weight')}
            </div>
          )}
          {gradebook.weightAssignments && <div />}
          <div className="field">
            <label htmlFor="a-assigned">Assigned</label>
            <input id="a-assigned" type="date" className={`input${errors.assignedDate ? ' bad' : ''}`} value={assigned} onChange={(e) => setAssigned(e.target.value)} />
            {err('assignedDate') || (outOfMp(assigned) && <span className="hint warn">Outside {mp.title}.</span>)}
          </div>
          <div className="field">
            <label htmlFor="a-due">Due</label>
            <input id="a-due" type="date" className={`input${errors.dueDate ? ' bad' : ''}`} value={due} onChange={(e) => setDue(e.target.value)} />
            {err('dueDate') || (outOfMp(due) && <span className="hint warn">Outside {mp.title}.</span>) || <span className="hint">Counts in totals from this date.</span>}
          </div>
          <div className="field full">
            <label htmlFor="a-desc">Description</label>
            <textarea
              id="a-desc"
              className="input"
              rows={4}
              value={description}
              onChange={(e) => {
                setDescription(e.target.value);
                setDescriptionChanged(true);
              }}
            />
            {!isNew && detail && detail.description && !descriptionChanged && <span className="hint">Shown as plain text. Formatting from RosarioSIS is kept unless you edit it.</span>}
          </div>
          <label className="check full">
            <input type="checkbox" checked={allSections} disabled={!isNew} onChange={(e) => setAllSections(e.target.checked)} />
            Apply to all sections of this course{!isNew && ' (set when the assignment is added)'}
          </label>
          <label className="check full">
            <input type="checkbox" checked={submission} onChange={(e) => setSubmission(e.target.checked)} />
            Students can submit online
          </label>
          {detail?.hasFile && <p className="hint full">This assignment has a file attached. Manage it in RosarioSIS.</p>}
        </form>
      )}
    </Dialog>
  );
}
