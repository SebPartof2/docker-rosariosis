import { useState } from 'react';
import { api, ApiError, type GbType, type Gradebook } from '../api';
import { Dialog } from './Dialog';

const FIELD_ERRORS: Record<string, string> = {
  title: 'Enter a name.',
  sortOrder: 'Whole number, -9999 to 9999.',
  color: 'Pick a color.',
  percent: 'Percent from 0 to 100.',
};

interface Draft {
  id: number; // 0: new
  title: string;
  sortOrder: string;
  color: string; // '' for none
  percent: string;
}

/** 0.2 -> "20", 0.125 -> "12.5". */
function pctText(fraction: number | null): string {
  return fraction === null ? '' : String(Math.round(fraction * 100000) / 1000);
}

function toDraft(t: GbType): Draft {
  return { id: t.id, title: t.title, sortOrder: t.sortOrder === null ? '' : String(t.sortOrder), color: t.color ?? '', percent: pctText(t.percent) };
}

/**
 * Assignment categories of the section's course (RosarioSIS Grades > Assignments)
 * and the teacher's "Weight grades" setting (Grades > Configuration).
 */
export function CategoriesDialog({
  gradebook,
  onClose,
  onChanged,
}: {
  gradebook: Gradebook;
  onClose: () => void;
  onChanged: (g: Gradebook, message: string, deletedTypeId?: number) => void;
}) {
  const gb = gradebook;
  const mp = gb.markingPeriod!;
  const cp = gb.section.coursePeriodId;
  const [draft, setDraft] = useState<Draft | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [confirmDelete, setConfirmDelete] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [note, setNote] = useState('');

  const weighted = gb.weighted;
  const total = gb.types.reduce((sum, t) => sum + (t.percent ?? 0), 0);
  const totalPct = Math.round(total * 100000) / 1000;
  const missing = gb.types.filter((t) => t.percent === null).length;

  function fail(err: unknown, what: string) {
    if (err instanceof ApiError && err.code === 'bad_field') {
      const f = String(err.body.field);
      setErrors({ [f]: FIELD_ERRORS[f] ?? 'Check this field.' });
    } else if (err instanceof ApiError && err.code === 'type_has_assignments') {
      setError('This category has assignments. Move them to another category or delete them first.');
    } else if (err instanceof ApiError && err.code === 'type_not_found') {
      setError('This category no longer exists or is not yours.');
    } else if (err instanceof ApiError && err.code === 'config_admin_override') {
      setError('Administrators set the gradebook configuration for every teacher.');
    } else if (err instanceof ApiError && (err.code === 'bad_csrf_token' || err.code === 'not_logged_in')) {
      setError('Your session ended. Reload the page and sign in again.');
    } else {
      setError(`${what} Try again.`);
    }
  }

  async function save(e: React.FormEvent) {
    e.preventDefault();
    if (!draft) return;
    const local: Record<string, string> = {};
    if (!draft.title.trim()) local.title = FIELD_ERRORS.title;
    if (draft.sortOrder.trim() && !/^-?\d{1,4}$/.test(draft.sortOrder.trim())) local.sortOrder = FIELD_ERRORS.sortOrder;
    const p = draft.percent.trim().replace('%', '');
    if (p && (!/^\d{1,3}(\.\d{1,3})?$/.test(p) || Number(p) > 100)) local.percent = FIELD_ERRORS.percent;
    setErrors(local);
    if (Object.keys(local).length) return;
    setBusy(true);
    setError('');
    setNote('');
    try {
      const r = await api.saveAssignmentType({
        coursePeriodId: cp,
        markingPeriodId: mp.id,
        id: draft.id,
        title: draft.title.trim(),
        sortOrder: draft.sortOrder.trim(),
        color: draft.color,
        percent: p,
      });
      const text = draft.id ? `Category "${draft.title.trim()}" saved.` : `Category "${draft.title.trim()}" added.`;
      onChanged(r.gradebook, text);
      setNote(text);
      setDraft(null);
    } catch (err) {
      fail(err, 'The category was not saved.');
    } finally {
      setBusy(false);
    }
  }

  async function remove(t: GbType) {
    setBusy(true);
    setError('');
    setNote('');
    try {
      const g = await api.deleteAssignmentType(cp, mp.id, t.id);
      const text = `Category "${t.title}" deleted.`;
      onChanged(g, text, t.id);
      setNote(text);
      setConfirmDelete(null);
    } catch (err) {
      fail(err, 'The category was not deleted.');
    } finally {
      setBusy(false);
    }
  }

  async function setWeighted(on: boolean) {
    setBusy(true);
    setError('');
    setNote('');
    try {
      const g = await api.saveGradebookWeight(cp, mp.id, on);
      const text = on ? 'Grades are now weighted by category.' : 'Grades are no longer weighted: every point counts the same.';
      onChanged(g, text);
      setNote(text);
    } catch (err) {
      fail(err, 'The setting was not saved.');
    } finally {
      setBusy(false);
    }
  }

  function edit(d: Draft) {
    setDraft(d);
    setErrors({});
    setError('');
    setConfirmDelete(null);
  }

  const err = (f: string) => errors[f] && <span className="ferr">{errors[f]}</span>;

  const editRow = (d: Draft) => (
    <tr key={`edit-${d.id || 'new'}`} className="cat-edit">
      <td>
        <div className="cat-color">
          <input type="color" aria-label="Color" value={d.color || '#9e9e9e'} onChange={(e) => setDraft({ ...d, color: e.target.value })} />
          {d.color && (
            <button type="button" className="linkish" onClick={() => setDraft({ ...d, color: '' })}>
              None
            </button>
          )}
        </div>
      </td>
      <td>
        <input className={`input${errors.title ? ' bad' : ''}`} aria-label="Category name" maxLength={100} value={d.title} onChange={(e) => setDraft({ ...d, title: e.target.value })} autoFocus form="catform" />
        {err('title')}
      </td>
      {weighted && (
        <td className="num">
          <span className="cat-pct">
            <input className={`input${errors.percent ? ' bad' : ''}`} aria-label="Percent of final grade" inputMode="decimal" value={d.percent} onChange={(e) => setDraft({ ...d, percent: e.target.value })} form="catform" />%
          </span>
          {err('percent')}
        </td>
      )}
      <td className="num">
        <input className={`input${errors.sortOrder ? ' bad' : ''}`} aria-label="Sort order" inputMode="numeric" value={d.sortOrder} onChange={(e) => setDraft({ ...d, sortOrder: e.target.value })} form="catform" />
        {err('sortOrder')}
      </td>
      <td className="num muted">{d.id ? gb.types.find((t) => t.id === d.id)?.assignments ?? 0 : '–'}</td>
      <td className="acts">
        <button className="btn primary" type="submit" form="catform" disabled={busy}>
          {busy ? 'Saving…' : d.id ? 'Save' : 'Add'}
        </button>
        <button className="btn" type="button" onClick={() => setDraft(null)} disabled={busy}>
          Cancel
        </button>
      </td>
    </tr>
  );

  return (
    <Dialog title={`Categories · ${gb.section.courseTitle}`} onClose={onClose} width={720} footer={<><span className="grow" /><button type="button" className="btn" onClick={onClose}>Done</button></>}>
      <form id="catform" onSubmit={save} noValidate />
      {error && (
        <div className="notice err" role="alert">
          {error}
        </div>
      )}
      {note && !error && (
        <div className="notice ok" role="status">
          {note}
        </div>
      )}

      <div className="cat-weight">
        {gb.canConfigure ? (
          <label className="check">
            <input type="checkbox" checked={weighted} disabled={busy} onChange={(e) => setWeighted(e.target.checked)} />
            <span>
              <b>Weight grades by category</b>
              <span className="hint">
                Each category counts for its percent of the grade, whatever its points. Applies to all your sections (Grades &gt; Configuration).
              </span>
            </span>
          </label>
        ) : (
          <div>
            <b>{weighted ? 'Grades are weighted by category' : 'Grades are not weighted'}</b>
            <span className="hint">Set by administrators in Grades &gt; Configuration.</span>
          </div>
        )}
      </div>

      <table className="tbl cat-tbl">
        <thead>
          <tr>
            <th style={{ width: 96 }}>Color</th>
            <th>Category</th>
            {weighted && (
              <th className="num" style={{ width: 120 }}>
                % of grade
              </th>
            )}
            <th className="num" style={{ width: 84 }}>
              Sort
            </th>
            <th className="num" style={{ width: 96 }}>
              Assignments
            </th>
            <th style={{ width: 170 }} />
          </tr>
        </thead>
        <tbody>
          {gb.types.length === 0 && !draft && (
            <tr>
              <td colSpan={weighted ? 6 : 5} className="muted" style={{ textAlign: 'center', padding: 16 }}>
                No categories yet for this course.
              </td>
            </tr>
          )}
          {gb.types.map((t) =>
            draft?.id === t.id ? (
              editRow(draft)
            ) : (
              <tr key={`row-${t.id}`}>
                <td>
                  <span className="cat-swatch" style={{ background: t.color ?? 'transparent' }} />
                </td>
                <td>
                  {t.title}
                  {!t.own && <span className="tag">Co-teacher's</span>}
                </td>
                {weighted && <td className={`num${t.percent === null ? ' cat-missing' : ''}`}>{t.percent === null ? 'Not set' : `${pctText(t.percent)}%`}</td>}
                <td className="num muted">{t.sortOrder ?? ''}</td>
                <td className="num">{t.assignments}</td>
                <td className="acts">
                  {confirmDelete === t.id ? (
                    <>
                      <button type="button" className="btn danger" onClick={() => remove(t)} disabled={busy}>
                        Delete
                      </button>
                      <button type="button" className="btn" onClick={() => setConfirmDelete(null)} disabled={busy}>
                        Keep
                      </button>
                    </>
                  ) : (
                    t.own && (
                      <>
                        <button type="button" className="btn link" onClick={() => edit(toDraft(t))} disabled={busy}>
                          Edit
                        </button>
                        <button type="button"
                          className="btn link"
                          onClick={() => {
                            setConfirmDelete(t.id);
                            setDraft(null);
                            setError('');
                          }}
                          disabled={busy || t.assignments > 0}
                          title={t.assignments > 0 ? 'Has assignments: move or delete them first' : undefined}
                        >
                          Delete
                        </button>
                      </>
                    )
                  )}
                </td>
              </tr>
            ),
          )}
          {draft?.id === 0 && editRow(draft)}
        </tbody>
        {weighted && gb.types.length > 0 && (
          <tfoot>
            <tr>
              <td />
              <td>Total</td>
              <td className={`num ${Math.abs(totalPct - 100) < 0.001 && !missing ? 'cat-ok' : 'cat-missing'}`}>{totalPct}%</td>
              <td colSpan={3} className="muted">
                {missing ? `${missing} categor${missing > 1 ? 'ies have' : 'y has'} no percent.` : Math.abs(totalPct - 100) < 0.001 ? 'Adds up to 100%.' : 'Should add up to 100%.'}
              </td>
            </tr>
          </tfoot>
        )}
      </table>

      {!draft && (
        <button type="button" className="btn link" style={{ marginTop: 10 }} onClick={() => edit({ id: 0, title: '', sortOrder: '', color: '', percent: '' })} disabled={busy}>
          + Add category
        </button>
      )}
      <p className="hint" style={{ marginTop: 12 }}>
        Categories belong to the course: the same ones show in each of your sections of {gb.section.courseTitle}, in every quarter. Only a category with no assignments can be deleted.
      </p>
    </Dialog>
  );
}
