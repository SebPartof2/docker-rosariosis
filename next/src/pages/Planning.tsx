import { Fragment, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import {
  api,
  ApiError,
  planUnlocked,
  planUnlockOnExit,
  type MsPeriod,
  type MsTerm,
  type PlanCourse,
  type PlanData,
  type PlanLock,
  type PlanOp,
  type PlanPreview,
  type PlanPreviewSection,
  type PlanSection,
  type PlanSummary,
  type PlanTeacher,
} from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { RollUsersNotice } from '../components/RollUsers';
import { CoursePicker } from '../components/CoursePicker';
import { SubjectIcon, subjectColor } from '../components/SubjectIcon';
import { mdy, meetingDays, schoolYear } from '../format';
import { Icon } from '../icons';
import {
  effectiveRule,
  KIND_LABEL,
  requirementProblems,
  runChecks,
  teacherLabel,
  teacherOption,
  departmentsLabel,
  departmentChoices,
  inDepartment,
  teacherLoad,
  termOverlaps,
  teachingPeriods,
  type CheckInput,
  type Issue,
  type IssueKind,
} from '../planChecks';
import { href, navigate, replaceRoute } from '../router';

const AREA = 'Scheduling';
const LOCK_IDLE_MS = 15 * 60 * 1000;


/** "2026-12-13 08:24:31.9" -> "12/13/2026 8:24 AM". */
export function stamp(ts: string | null | undefined): string {
  if (!ts) return '';
  const [d, t = ''] = ts.split(' ');
  const [h, m] = t.split(':').map(Number);
  if (Number.isNaN(h)) return mdy(d);
  return `${mdy(d)} ${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
}

const shortDays = (days: string) => days.split('').map((c) => (c === 'H' ? 'Th' : c === 'S' ? 'Sa' : c === 'U' ? 'Su' : c)).join('');
const EVERY_DAY = 'MTWHF';
/** Smallest row of the planning grid, and smallest course chip in a box (px). */
const ROW_MIN = 28;
/** Smallest row when the grid does not fit the screen. */
const ROW_FREE = 52;
const CHIP_MIN = 16;

function newToken(): string {
  const c = window.crypto as Crypto & { randomUUID?: () => string };
  if (c.randomUUID) return c.randomUUID();
  return Array.from(c.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}

// Plans list ---------------------------------------------------------------------

/** Load plans of the school year: drafts first, then the archive of loaded plans. */
export function PlansPage() {
  const [data, setData] = useState<Awaited<ReturnType<typeof api.plans>> | null>(null);
  const [error, setError] = useState('');
  const [dialog, setDialog] = useState<{ kind: 'new' } | { kind: 'rename'; plan: PlanSummary } | { kind: 'delete'; plan: PlanSummary } | null>(null);

  const load = useCallback(() => {
    planUnlocked()
      .then(() => api.plans())
      .then(setData)
      .catch(() => setError('Could not load the plans.'));
  }, []);

  useEffect(load, [load]);

  if (error) return <Page title="Section Planning" area={AREA}><div className="panel empty">{error}</div></Page>;
  if (!data) return <Page title="Section Planning" area={AREA}><div className="panel empty">Loading…</div></Page>;

  const drafts = data.plans.filter((p) => p.status === 'draft');
  const loaded = data.plans.filter((p) => p.status === 'loaded');

  return (
    <Page title="Section Planning" area={AREA}>
      <RollUsersNotice />
      {data.courseExpress.problems.map((p) => (
        <div key={p} className="notice warn">
          <span className="dot" /> {p} Plans can be drafted, but not loaded until this is fixed.
        </div>
      ))}

      <div className="panel pad pl-intro">
        <div>
          <b>Load plans for {schoolYear(data.syear)}</b>
          <p className="muted">
            Draft the sections of the year away from the live schedule, then load one: it replaces the {data.liveSections} live sections. Seats, days
            and the other section settings come from Course Express.
          </p>
        </div>
        <div className="pl-intro-btns">
          <a className="btn" href={href('/planning/requirements')}>
            Teacher requirements
          </a>
          {data.canEdit && (
            <button type="button" className="btn primary" onClick={() => setDialog({ kind: 'new' })}>
              New plan
            </button>
          )}
        </div>
      </div>

      <div className="panel" style={{ marginTop: 12 }}>
        <div className="pl-hdr">Drafts ({drafts.length})</div>
        {drafts.length === 0 ? (
          <div className="empty">No drafts. {data.canEdit && 'Start a new plan: every plan starts blank.'}</div>
        ) : (
          <table className="list pl-tbl">
            <thead>
              <tr>
                <th>Plan</th>
                <th className="num">Sections</th>
                <th>Last change</th>
                <th>Created by</th>
                <th>Editing now</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {drafts.map((p) => (
                <tr key={p.id}>
                  <td>
                    <a href={href(`/planning/${p.id}`)}>
                      <b>{p.title}</b>
                    </a>
                    {p.notes && <div className="muted pl-notes">{p.notes}</div>}
                  </td>
                  <td className="num">{p.sections}</td>
                  <td className="nowrap">{stamp(p.updatedAt)}</td>
                  <td>{p.createdBy}</td>
                  <td>{p.lock ? <span className="pl-locked">{p.lock.name}</span> : <span className="muted">—</span>}</td>
                  <td className="pl-acts">
                    <a className="btn" href={href(`/planning/${p.id}/load`)}>
                      Review &amp; load
                    </a>
                    {data.canEdit && (
                      <>
                        <button type="button" className="linkish" onClick={() => setDialog({ kind: 'rename', plan: p })}>
                          Rename
                        </button>
                        <button type="button" className="linkish danger" onClick={() => setDialog({ kind: 'delete', plan: p })}>
                          Delete
                        </button>
                      </>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      <div className="panel" style={{ marginTop: 12 }}>
        <div className="pl-hdr">Loaded ({loaded.length})</div>
        {loaded.length === 0 ? (
          <div className="empty">No plan has been loaded this year.</div>
        ) : (
          <table className="list pl-tbl">
            <thead>
              <tr>
                <th>Plan</th>
                <th className="num">Sections</th>
                <th>Loaded</th>
                <th>By</th>
                <th>Result</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {loaded.map((p) => (
                <tr key={p.id}>
                  <td>
                    <a href={href(`/planning/${p.id}`)}>{p.title}</a>
                    {p.notes && <div className="muted pl-notes">{p.notes}</div>}
                  </td>
                  <td className="num">{p.sections}</td>
                  <td className="nowrap">{stamp(p.loadedAt)}</td>
                  <td>{p.loadedBy}</td>
                  <td className="muted">
                    {p.loadSummary &&
                      `${p.loadSummary.create} created · ${p.loadSummary.update} updated · ${p.loadSummary.delete} deleted · ${p.loadSummary.kept} kept`}
                  </td>
                  <td className="pl-acts">
                    {data.canEdit && (
                      <button type="button" className="linkish danger" onClick={() => setDialog({ kind: 'delete', plan: p })}>
                        Delete
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {dialog?.kind === 'new' && (
        <PlanTitleDialog
          heading="New plan"
          submit="Create plan"
          onClose={() => setDialog(null)}
          onSave={async (title, notes) => {
            const { id } = await api.planCreate(title, notes);
            navigate(`/planning/${id}`);
          }}
        />
      )}
      {dialog?.kind === 'rename' && (
        <PlanTitleDialog
          heading="Rename plan"
          submit="Save"
          plan={dialog.plan}
          onClose={() => setDialog(null)}
          onSave={async (title, notes) => {
            await api.planRename(dialog.plan.id, title, notes);
            setDialog(null);
            load();
          }}
        />
      )}
      {dialog?.kind === 'delete' && (
        <DeletePlanDialog
          plan={dialog.plan}
          onClose={() => setDialog(null)}
          onDeleted={() => {
            setDialog(null);
            load();
          }}
        />
      )}
    </Page>
  );
}

function PlanTitleDialog({
  heading,
  submit,
  plan,
  onClose,
  onSave,
}: {
  heading: string;
  submit: string;
  plan?: PlanSummary;
  onClose: () => void;
  onSave: (title: string, notes: string) => Promise<void>;
}) {
  const [title, setTitle] = useState(plan?.title ?? '');
  const [notes, setNotes] = useState(plan?.notes ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function save(e: React.FormEvent) {
    e.preventDefault();
    if (!title.trim()) return setError('Give the plan a name.');
    setBusy(true);
    try {
      await onSave(title.trim(), notes.trim());
    } catch {
      setError('Could not save. Try again.');
      setBusy(false);
    }
  }

  return (
    <Dialog
      title={heading}
      onClose={onClose}
      width={480}
      footer={
        <>
          <span className="grow ferr">{error}</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" form="pltitle" className="btn primary" disabled={busy}>
            {submit}
          </button>
        </>
      }
    >
      <form id="pltitle" className="form" onSubmit={save}>
        <div className="field full">
          <label htmlFor="plt">Name</label>
          <input id="plt" className="input" maxLength={100} value={title} onChange={(e) => setTitle(e.target.value)} placeholder="2026-27 master schedule" />
        </div>
        <div className="field full">
          <label htmlFor="pln">Notes</label>
          <textarea id="pln" className="input" rows={3} maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>
        {!plan && <p className="hint full">A new plan starts blank: add sections by course, or straight onto the grid.</p>}
      </form>
    </Dialog>
  );
}

function DeletePlanDialog({ plan, onClose, onDeleted }: { plan: PlanSummary; onClose: () => void; onDeleted: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  return (
    <Dialog
      title="Delete plan"
      onClose={onClose}
      width={460}
      footer={
        <>
          <span className="grow ferr">{error}</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button
            type="button"
            className="btn danger"
            disabled={busy}
            onClick={async () => {
              setBusy(true);
              try {
                await api.planDelete(plan.id);
                onDeleted();
              } catch (e) {
                setError(e instanceof ApiError && e.code === 'plan_locked' ? 'Someone is editing this plan right now.' : 'Could not delete the plan.');
                setBusy(false);
              }
            }}
          >
            Delete
          </button>
        </>
      }
    >
      <p>
        Delete <b>{plan.title}</b> and its {plan.sections} sections?
        {plan.status === 'loaded' ? ' The live schedule it loaded stays as it is.' : ' This cannot be undone.'}
      </p>
    </Dialog>
  );
}

// Editing lock -------------------------------------------------------------------

type LockMode = 'starting' | 'edit' | 'locked' | 'idle' | 'lost' | 'readonly';

/**
 * One editor at a time: take the plan's lock, keep it while the page is used,
 * let it go after 15 minutes without activity and when leaving.
 */
function usePlanLock(planId: number, wanted: boolean) {
  const token = useMemo(newToken, []);
  // The token this tab held before a reload: the lock is still ours.
  const lockKey = `next-plan-lock-${planId}`;
  const [mode, setMode] = useState<LockMode>('starting');
  const [holder, setHolder] = useState<PlanLock | null>(null);
  const lastActive = useRef(Date.now());
  const modeRef = useRef(mode);
  modeRef.current = mode;

  const fail = useCallback((e: unknown) => {
    if (e instanceof ApiError && (e.code === 'plan_locked' || e.code === 'lock_lost')) {
      const plan = e.body.plan as PlanSummary | undefined;
      setHolder(plan?.lock ?? null);
      setMode(e.code === 'plan_locked' ? 'locked' : 'lost');
      return true;
    }
    if (e instanceof ApiError && e.code === 'plan_loaded') {
      setMode('readonly');
      return true;
    }
    return false;
  }, []);

  const acquire = useCallback(
    async (takeover = false) => {
      try {
        let previous: string | null = null;
        try {
          previous = sessionStorage.getItem(lockKey);
        } catch {
          // Storage blocked: a reload waits for the old lock like another tab.
        }
        const r = await api.planLock(planId, token, takeover, previous && previous !== token ? previous : undefined);
        try {
          sessionStorage.setItem(lockKey, token);
        } catch {
          // Same as above.
        }
        lastActive.current = Date.now();
        setHolder(r.plan.lock);
        setMode('edit');
      } catch (e) {
        if (!fail(e)) setMode('readonly');
      }
    },
    [planId, token, fail, lockKey],
  );

  useEffect(() => {
    if (wanted) acquire();
  }, [wanted, acquire]);

  useEffect(() => {
    const active = () => {
      lastActive.current = Date.now();
    };
    const events = ['pointerdown', 'keydown', 'dragstart', 'wheel'];
    events.forEach((ev) => window.addEventListener(ev, active, { passive: true }));
    return () => events.forEach((ev) => window.removeEventListener(ev, active));
  }, []);

  useEffect(() => {
    if (mode !== 'edit') return;
    const timer = window.setInterval(async () => {
      if (Date.now() - lastActive.current > LOCK_IDLE_MS) {
        planUnlockOnExit(planId, token);
        setMode('idle');
        return;
      }
      try {
        await api.planHeartbeat(planId, token);
      } catch (e) {
        fail(e);
      }
    }, 60_000);
    return () => window.clearInterval(timer);
  }, [mode, planId, token, fail]);

  useEffect(() => {
    const bye = () => {
      if (modeRef.current === 'edit') planUnlockOnExit(planId, token);
    };
    window.addEventListener('pagehide', bye);
    return () => {
      window.removeEventListener('pagehide', bye);
      bye();
    };
  }, [planId, token]);

  return { token, mode, holder, acquire, fail };
}

function LockBanner({ lock, plan, canEdit }: { lock: ReturnType<typeof usePlanLock>; plan: PlanSummary; canEdit: boolean }) {
  const [confirm, setConfirm] = useState(false);
  if (plan.status === 'loaded')
    return (
      <div className="notice info">
        Loaded into the live schedule on {stamp(plan.loadedAt)} by {plan.loadedBy}. Loaded plans are kept read-only, as a record.
      </div>
    );
  if (!canEdit) return <div className="notice info">You can look at plans. Changing them needs edit rights to Scheduling &gt; Courses.</div>;
  const takeOver = (
    <>
      <button type="button" className="btn" onClick={() => setConfirm(true)}>
        Take over
      </button>
      {confirm && (
        <Dialog
          title="Take over this plan?"
          onClose={() => setConfirm(false)}
          width={460}
          footer={
            <>
              <span className="grow" />
              <button type="button" className="btn" onClick={() => setConfirm(false)}>
                Cancel
              </button>
              <button
                type="button"
                className="btn primary"
                onClick={() => {
                  setConfirm(false);
                  lock.acquire(true);
                }}
              >
                Take over
              </button>
            </>
          }
        >
          <p>
            {lock.holder?.name ?? 'Someone'} is editing this plan. Taking over stops their editing: what they changed is already saved, but their next
            change will not be.
          </p>
        </Dialog>
      )}
    </>
  );
  if (lock.mode === 'locked')
    return (
      <div className="notice warn pl-lock">
        <span className="dot" />
        <span className="grow">
          Being edited by <b>{lock.holder?.name ?? 'another window'}</b>
          {lock.holder?.at && ` (active ${stamp(lock.holder.at)})`}. You see it read-only; it refreshes every 30 seconds.
        </span>
        {takeOver}
      </div>
    );
  if (lock.mode === 'lost')
    return (
      <div className="notice warn pl-lock">
        <span className="dot" />
        <span className="grow">
          {lock.holder ? (
            <>
              <b>{lock.holder.name}</b> took over this plan.
            </>
          ) : (
            'Your editing session ended.'
          )}{' '}
          Your changes until then are saved.
        </span>
        {lock.holder ? takeOver : <button type="button" className="btn" onClick={() => lock.acquire()}>Edit again</button>}
      </div>
    );
  if (lock.mode === 'idle')
    return (
      <div className="notice info pl-lock">
        <span className="grow">Editing paused after 15 minutes without activity, so others can open this plan.</span>
        <button type="button" className="btn" onClick={() => lock.acquire()}>
          Resume editing
        </button>
      </div>
    );
  return null;
}

// Editor -------------------------------------------------------------------------

type View = 'grid' | 'courses' | 'checks';

interface HistoryEntry {
  label: string;
  undo: PlanOp[];
  redo: PlanOp[];
}

interface AddTarget {
  courseId?: number;
  teacherId?: number | null;
  periodId?: number | null;
  termId?: number;
}

/**
 * Plan editor: the grid (teachers by periods), the courses (requests against
 * sections), and the checks. Every change saves at once; undo and redo work for
 * the session.
 */
export function PlanEditorPage({ planId, view: viewParam, term: termParam, dept: deptParam }: { planId: number; view?: string; term?: number; dept?: number }) {
  const [data, setData] = useState<PlanData | null>(null);
  const [sections, setSections] = useState<PlanSection[]>([]);
  const [error, setError] = useState('');
  const [saveError, setSaveError] = useState('');
  const [pending, setPending] = useState(0);
  const [history, setHistory] = useState<{ past: HistoryEntry[]; future: HistoryEntry[] }>({ past: [], future: [] });
  const [open, setOpen] = useState<number | null>(null);
  const [add, setAdd] = useState<AddTarget | null>(null);
  const [highlight, setHighlight] = useState<Set<number>>(new Set());
  const [query, setQuery] = useState('');
  const [allPeriods, setAllPeriods] = useState(true);
  // Fit to screen (default): equal fixed rows, extra sections behind "+N". Off: rows grow.
  const [fitGrid, setFitGrid] = useState(() => localStorage.getItem('next.planFit') !== 'off');
  const toggleFit = (on: boolean) => {
    setFitGrid(on);
    try {
      localStorage.setItem('next.planFit', on ? 'on' : 'off');
    } catch {
      // Private mode: the choice lasts for this page only.
    }
  };
  const view: View = viewParam === 'courses' || viewParam === 'checks' ? viewParam : 'grid';
  const termFilter = termParam ?? 0;

  const loadedFirst = useRef(false);
  const [wantLock, setWantLock] = useState(false);
  const lock = usePlanLock(planId, wantLock);
  const editable = !!data && data.canEdit && data.plan.status === 'draft' && lock.mode === 'edit';

  const reload = useCallback(async () => {
    try {
      const d = await api.plan(planId, lock.token);
      setData(d);
      setSections(d.sections);
      if (!loadedFirst.current) {
        loadedFirst.current = true;
        setWantLock(d.canEdit && d.plan.status === 'draft');
      }
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'plan_not_found' ? 'This plan does not exist (any more).' : 'Could not load the plan.');
    }
  }, [planId, lock.token]);

  useEffect(() => {
    reload();
  }, [reload]);

  // Read-only while someone else edits: follow their changes.
  useEffect(() => {
    if (lock.mode !== 'locked') return;
    const t = window.setInterval(reload, 30_000);
    return () => window.clearInterval(t);
  }, [lock.mode, reload]);

  // Taking the lock back: start from the saved plan, with a fresh history.
  const prevMode = useRef(lock.mode);
  useEffect(() => {
    if (lock.mode === 'edit' && prevMode.current !== 'edit' && prevMode.current !== 'starting') {
      reload();
      setHistory({ past: [], future: [] });
    }
    prevMode.current = lock.mode;
  }, [lock.mode, reload]);

  const queue = useRef<Promise<unknown>>(Promise.resolve());

  const merge = (changed: PlanSection[]) =>
    setSections((list) => {
      const byId = new Map(list.map((s) => [s.id, s]));
      for (const s of changed) byId.set(s.id, s);
      return [...byId.values()].sort((a, b) => a.id - b.id);
    });

  const localApply = (list: PlanSection[], ops: PlanOp[]) =>
    list.map((s) => {
      let out = s;
      for (const op of ops) {
        if (op.op === 'create' || op.sectionId !== s.id) continue;
        if (op.op === 'delete') out = { ...out, deleted: true };
        else if (op.op === 'restore') out = { ...out, deleted: false };
        else {
          const { op: _op, sectionId: _id, ...rest } = op;
          out = { ...out, ...rest };
        }
      }
      return out;
    });

  /** Send operations; record them for undo unless replaying history. */
  const send = useCallback(
    (ops: PlanOp[], label: string, record: 'new' | 'undo' | 'redo', entry?: HistoryEntry) => {
      if (!editable || !ops.length) return;
      const current = sections;
      const byId = new Map(current.map((s) => [s.id, s]));
      // Inverse of updates, deletes and restores, from the state before them.
      const inverse: PlanOp[] = [];
      for (const op of ops) {
        if (op.op === 'create') continue;
        const before = byId.get(op.sectionId);
        if (!before) continue;
        if (op.op === 'delete') inverse.unshift({ op: 'restore', sectionId: op.sectionId });
        else if (op.op === 'restore') inverse.unshift({ op: 'delete', sectionId: op.sectionId });
        else {
          const back: PlanOp = { op: 'update', sectionId: op.sectionId };
          for (const k of ['courseId', 'termId', 'periodId', 'teacherId'] as const) if (k in op) (back as Record<string, unknown>)[k] = before[k];
          inverse.unshift(back);
        }
      }
      setSections((list) => localApply(list, ops));
      setPending((n) => n + 1);
      setSaveError('');
      queue.current = queue.current
        .then(() => api.planSections(planId, lock.token, ops))
        .then((r) => {
          merge(r.sections);
          const created = Object.values(r.created);
          if (record === 'new') {
            const undoOps: PlanOp[] = [...created.map((id) => ({ op: 'delete' as const, sectionId: id })), ...inverse];
            const redoOps: PlanOp[] = [...ops.filter((o) => o.op !== 'create'), ...created.map((id) => ({ op: 'restore' as const, sectionId: id }))];
            setHistory((h) => ({ past: [...h.past.slice(-99), { label, undo: undoOps, redo: redoOps }], future: [] }));
          } else if (entry) {
            setHistory((h) =>
              record === 'undo'
                ? { past: h.past.slice(0, -1), future: [...h.future, entry] }
                : { past: [...h.past, entry], future: h.future.slice(0, -1) },
            );
          }
        })
        .catch((e) => {
          if (!lock.fail(e)) setSaveError('A change could not be saved. The plan was reloaded.');
          reload();
        })
        .finally(() => setPending((n) => n - 1));
    },
    [editable, sections, planId, lock, reload],
  );

  const undo = useCallback(() => {
    const entry = history.past[history.past.length - 1];
    if (entry && pending === 0) send(entry.undo, entry.label, 'undo', entry);
  }, [history, pending, send]);
  const redo = useCallback(() => {
    const entry = history.future[history.future.length - 1];
    if (entry && pending === 0) send(entry.redo, entry.label, 'redo', entry);
  }, [history, pending, send]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT')) return;
      if (!(e.ctrlKey || e.metaKey)) return;
      if (e.key.toLowerCase() === 'z' && !e.shiftKey) {
        e.preventDefault();
        undo();
      } else if (e.key.toLowerCase() === 'y' || (e.key.toLowerCase() === 'z' && e.shiftKey)) {
        e.preventDefault();
        redo();
      }
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [undo, redo]);

  const active = useMemo(() => sections.filter((s) => !s.deleted), [sections]);

  const ref = useMemo(() => {
    if (!data) return null;
    return {
      courses: new Map(data.courses.map((c) => [c.courseId, c])),
      terms: new Map(data.terms.map((t) => [t.id, t])),
      teachers: new Map(data.teachers.map((t) => [t.staffId, t])),
      subjects: new Map(data.subjects.map((s) => [s.subjectId, s.title])),
    };
  }, [data]);

  const checkInput: CheckInput | null = useMemo(
    () =>
      data && ref
        ? {
            sections: active,
            courses: ref.courses,
            terms: ref.terms,
            periods: data.periods,
            teachers: ref.teachers,
            rules: data.rules,
            requests: data.requests,
            subjects: ref.subjects,
          }
        : null,
    [data, ref, active],
  );

  const issues = useMemo(() => (checkInput ? runChecks(checkInput) : []), [checkInput]);
  const blockers = issues.filter((i) => i.level === 'blocker');
  const warnings = issues.filter((i) => i.level === 'warning');

  const go = (q: { view?: View; term?: number; dept?: number }) => {
    const v = { view, term: termFilter, dept: deptFilter, ...q };
    replaceRoute(`/planning/${planId}`, { view: v.view === 'grid' ? undefined : v.view, term: v.term || undefined, dept: v.dept || undefined });
  };

  if (error) return <Page title="Section Planning" area={AREA}><div className="panel empty">{error} <a href={href('/planning')}>All plans</a></div></Page>;
  if (!data || !ref || !checkInput) return <Page title="Section Planning" area={AREA}><div className="panel empty">Loading…</div></Page>;

  const openSection = open ? active.find((s) => s.id === open) : undefined;
  const deptChoices = departmentChoices(data.teachers);
  // A department gone from the plan's teachers (link from earlier): show everyone.
  const deptFilter = deptParam === -1 || deptChoices.some((d) => d.id === deptParam) ? (deptParam ?? 0) : 0;
  const lastLabel = history.past[history.past.length - 1]?.label;
  const nextLabel = history.future[history.future.length - 1]?.label;

  return (
    <Page title={data.plan.title} area={AREA}>
      <LockBanner lock={lock} plan={data.plan} canEdit={data.canEdit} />
      {saveError && <div className="notice err">{saveError}</div>}

      <div className="panel pad pl-bar">
        <div className="pl-bar-row">
          <a className="pl-back" href={href('/planning')}>
            <Icon name="chevL" size={18} /> Plans
          </a>
          <div className="seg" role="group" aria-label="View">
            {(['grid', 'courses', 'checks'] as View[]).map((v) => (
              <button key={v} type="button" aria-pressed={view === v} onClick={() => go({ view: v })}>
                {v === 'grid' ? 'Grid' : v === 'courses' ? 'Courses' : 'Checks'}
                {v === 'checks' && issues.length > 0 && <span className={`pl-n${blockers.length ? ' bad' : ''}`}>{issues.length}</span>}
              </button>
            ))}
          </div>
          <div className="select">
            <select aria-label="Term" value={termFilter} onChange={(e) => go({ term: Number(e.target.value) })}>
              <option value={0}>All terms</option>
              {data.terms.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.title}
                </option>
              ))}
            </select>
            <Icon name="dropdown" size={24} color="#424242" />
          </div>
          {view === 'grid' && deptChoices.length > 0 && (
            <div className="select">
              <select aria-label="Department" value={deptFilter} onChange={(e) => go({ dept: Number(e.target.value) })}>
                <option value={0}>All departments</option>
                {deptChoices.map((d) => (
                  <option key={d.id} value={d.id}>
                    {d.sub ? `\u00a0\u00a0\u00a0${d.label}` : d.label}
                  </option>
                ))}
                <option value={-1}>No department</option>
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          )}
          <input className="input pl-find" type="search" placeholder="Find teacher or course" value={query} onChange={(e) => setQuery(e.target.value)} />
          <span className="grow" />
          {editable && (
            <>
              <button type="button" className="btn" disabled={!lastLabel || pending > 0} onClick={undo} title={lastLabel ? `Undo: ${lastLabel} (Ctrl+Z)` : 'Nothing to undo'}>
                Undo
              </button>
              <button type="button" className="btn" disabled={!nextLabel || pending > 0} onClick={redo} title={nextLabel ? `Redo: ${nextLabel} (Ctrl+Y)` : 'Nothing to redo'}>
                Redo
              </button>
              <button type="button" className="btn" onClick={() => setAdd({ termId: termFilter || undefined })}>
                Add sections
              </button>
            </>
          )}
          {data.plan.status === 'draft' && (
            <a className="btn primary" href={href(`/planning/${planId}/load`)}>
              Review &amp; load
            </a>
          )}
        </div>
        <div className="pl-bar-info">
          <span>
            <b>{active.length}</b> sections
          </span>
          <span>
            <b>{active.filter((s) => !s.teacherId || !s.periodId).length}</b> not placed
          </span>
          <span className={blockers.length ? 'pl-bad' : ''}>
            <b>{blockers.length}</b> blocking
          </span>
          <span>
            <b>{warnings.length}</b> warnings
          </span>
          {editable && <span className="muted">{pending > 0 ? 'Saving…' : 'All changes saved'}</span>}
          {highlight.size > 0 && (
            <button type="button" className="linkish" onClick={() => setHighlight(new Set())}>
              Clear highlight ({highlight.size})
            </button>
          )}
          {view === 'grid' && (
            <label
              className="check pl-allper"
              title={editable ? 'Drag a section to move it. Click an empty cell to add one there.' : undefined}
            >
              <input type="checkbox" checked={allPeriods} onChange={(e) => setAllPeriods(e.target.checked)} /> Show every period
            </label>
          )}
          {view === 'grid' && (
            <label className="check pl-fitchk" title="Every row the same height, sized to the screen. Off: rows grow to show every section.">
              <input type="checkbox" checked={fitGrid} onChange={(e) => toggleFit(e.target.checked)} /> Fit to screen
            </label>
          )}
        </div>
      </div>

      {view === 'grid' && (
        <PlanGrid
          data={data}
          sections={active}
          input={checkInput}
          issues={issues}
          termFilter={termFilter}
          deptFilter={deptFilter}
          query={query}
          allPeriods={allPeriods}
          fit={fitGrid}
          highlight={highlight}
          editable={editable}
          onOpen={setOpen}
          onAdd={setAdd}
          onMove={(s, teacherId, periodId) => {
            const course = ref.courses.get(s.courseId)?.title ?? 'section';
            send([{ op: 'update', sectionId: s.id, teacherId, periodId }], `Move ${course}`, 'new');
          }}
        />
      )}
      {view === 'courses' && (
        <PlanCourses
          data={data}
          sections={active}
          query={query}
          termFilter={termFilter}
          editable={editable}
          onAdd={setAdd}
          onChange={(ops, label) => send(ops, label, 'new')}
        />
      )}
      {view === 'checks' && (
        <PlanChecks
          blockers={blockers}
          warnings={warnings}
          onShow={(ids) => {
            setHighlight(new Set(ids));
            go({ view: 'grid' });
          }}
        />
      )}

      {openSection && (
        <SectionDialog
          s={openSection}
          data={data}
          issues={issues.filter((i) => i.sectionIds.includes(openSection.id))}
          editable={editable}
          onClose={() => setOpen(null)}
          onChange={(ops, label) => send(ops, label, 'new')}
          onDuplicate={() => {
            send([{ op: 'create', key: 'dup', courseId: openSection.courseId, termId: openSection.termId, periodId: null, teacherId: openSection.teacherId }], 'Duplicate section', 'new');
          }}
          onDelete={() => {
            send([{ op: 'delete', sectionId: openSection.id }], `Delete ${ref.courses.get(openSection.courseId)?.title ?? 'section'}`, 'new');
            setOpen(null);
          }}
        />
      )}
      {add && (
        <AddSectionsDialog
          data={data}
          sections={active}
          target={add}
          onClose={() => setAdd(null)}
          onAdd={(ops, label) => {
            send(ops, label, 'new');
            setAdd(null);
          }}
        />
      )}
    </Page>
  );
}

// Grid view ----------------------------------------------------------------------

function PlanGrid({
  data,
  sections,
  input,
  issues,
  termFilter,
  deptFilter,
  query,
  allPeriods,
  fit,
  highlight,
  editable,
  onOpen,
  onAdd,
  onMove,
}: {
  data: PlanData;
  sections: PlanSection[];
  input: CheckInput;
  issues: Issue[];
  termFilter: number;
  /** Department or sub-department ID, -1 for teachers without one, 0 for all. */
  deptFilter: number;
  query: string;
  allPeriods: boolean;
  /** Equal rows fitted to the screen; off: rows as tall as their sections. */
  fit: boolean;
  highlight: Set<number>;
  editable: boolean;
  onOpen: (id: number) => void;
  onAdd: (t: AddTarget) => void;
  onMove: (s: PlanSection, teacherId: number | null, periodId: number | null) => void;
}) {
  const draggingRef = useRef<number | null>(null);
  const setDragging = (id: number | null) => {
    draggingRef.current = id;
  };
  const [over, setOver] = useState<string | null>(null);
  const term = termFilter ? input.terms.get(termFilter) : undefined;
  const q = query.trim().toLowerCase();

  const shown = sections.filter((s) => !term || termOverlaps(input.terms.get(s.termId), term));
  const teaching = teachingPeriods(sections, data.periods);
  // Unchecked "Show every period": only the periods with a planned section.
  const used = data.periods.filter((p) => sections.some((s) => s.periodId === p.periodId));
  const periods: (MsPeriod | null)[] = [...(allPeriods || used.length === 0 ? data.periods : used), null];

  const matches = (s: PlanSection) => {
    if (!q) return true;
    const c = input.courses.get(s.courseId);
    const t = s.teacherId ? input.teachers.get(s.teacherId) : undefined;
    return [c?.title, c?.shortName, t?.firstName, t?.lastName].some((v) => v && v.toLowerCase().includes(q));
  };

  const rows: { key: string; teacher: PlanTeacher | null }[] = [
    { key: 'none', teacher: null },
    ...data.teachers.map((t) => ({ key: `t${t.staffId}`, teacher: t })),
  ].filter((r) => {
    // The "No teacher" row stays: its sections are the ones to place.
    if (r.teacher && !inDepartment(r.teacher, deptFilter)) return false;
    if (!q) return true;
    if (r.teacher && `${r.teacher.firstName} ${r.teacher.lastName}`.toLowerCase().includes(q)) return true;
    return shown.some((s) => (s.teacherId ?? null) === (r.teacher?.staffId ?? null) && matches(s));
  });

  const doubleIds = new Set(issues.filter((i) => i.kind === 'double-booked').flatMap((i) => i.sectionIds));
  const sectionIssues = new Map<number, Issue[]>();
  for (const i of issues) if (i.scope === 'section') for (const id of i.sectionIds) sectionIssues.set(id, [...(sectionIssues.get(id) ?? []), i]);

  // Fit the grid to the screen: equal rows sharing the height left below it.
  const wrapRef = useRef<HTMLDivElement>(null);
  const [rowH, setRowH] = useState(48);
  const [wrapH, setWrapH] = useState<number | null>(null);
  useLayoutEffect(() => {
    const el = wrapRef.current;
    if (!el) return;
    const measure = () => {
      const table = el.querySelector('table');
      const head = table?.tHead?.getBoundingClientRect().height ?? 0;
      const foot = table?.tFoot?.getBoundingClientRect().height ?? 0;
      const top = el.getBoundingClientRect().top + window.scrollY;
      // Below: the page's bottom padding.
      const room = Math.max(240, window.innerHeight - top - 36);
      if (!fit) {
        // Rows grow; the grid scrolls inside the screen, headers stay.
        setRowH(ROW_FREE);
        setWrapH(room);
        return;
      }
      const row = Math.max(ROW_MIN, Math.floor((room - head - foot - 2) / Math.max(1, rows.length)));
      setRowH(row);
      setWrapH(Math.min(room, head + foot + row * rows.length + 2));
    };
    measure();
    const ro = new ResizeObserver(measure);
    ro.observe(document.body);
    window.addEventListener('resize', measure);
    return () => {
      ro.disconnect();
      window.removeEventListener('resize', measure);
    };
  }, [rows.length, periods.length, fit]);
  // Chips that fit in a box; beyond that a "+N" badge in its corner.
  const boxH = rowH - 7;
  const fits = fit ? Math.max(1, Math.floor((boxH + 2) / (CHIP_MIN + 2))) : Infinity;

  const drop = (id: number, teacherId: number | null, periodId: number | null) => {
    const s = sections.find((x) => x.id === id);
    setDragging(null);
    setOver(null);
    if (!s || ((s.teacherId ?? null) === teacherId && (s.periodId ?? null) === periodId)) return;
    onMove(s, teacherId, periodId);
  };

  return (
    <div className="panel pl-grid-wrap">
      <div className="ms-wrap pl-fit" ref={wrapRef} style={wrapH ? { height: wrapH } : undefined}>
        <table className={`ms pl-grid${data.teachers.some((t) => t.departments?.length) ? ' pl-depts' : ''}${fit ? '' : ' pl-free'}`} style={{ '--cols': periods.length, '--row-h': `${rowH}px` } as React.CSSProperties}>
          <thead>
            <tr>
              <th className="ms-corner" scope="col">
                Teacher <span className="muted">({rows.length - (rows[0]?.teacher === null ? 1 : 0)})</span>
              </th>
              {periods.map((p) => (
                <th key={p ? p.periodId : 'none'} scope="col" className={p ? undefined : 'pl-noper'}>
                  <span className="ms-per">{p ? p.shortName || p.title : '—'}</span>
                  <span className="ms-pertitle">{p ? p.title : 'No period'}</span>
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => {
              const staffId = r.teacher?.staffId ?? null;
              const load = staffId ? teacherLoad(staffId, sections, teaching, input.terms, term) : null;
              const problems = staffId ? requirementProblems(staffId, input, teaching) : [];
              const rule = staffId ? effectiveRule(data.rules, staffId) : null;
              const unavailable = new Set(rule?.unavailablePeriods ?? []);
              return (
                <tr key={r.key} className={r.teacher ? undefined : 'pl-unassigned'}>
                  <th scope="row" className="ms-rowhdr">
                    {(() => {
                      const name = r.teacher ? teacherLabel(r.teacher) : 'Unassigned';
                      const dept = departmentsLabel(r.teacher);
                      // Free periods are counted in each term: a range when they differ (semester or quarter classes).
                      const count = load
                        ? `${load.sections} section${load.sections === 1 ? '' : 's'} · ${load.free === load.freeMax ? load.free : `${load.free}–${load.freeMax}`} free`
                        : `${shown.filter((s) => !s.teacherId).length} without a teacher`;
                      const byTerm =
                        load && load.slices.length > 1
                          ? load.slices.map((l) => `${l.term?.shortName || l.term?.title}: ${l.sections} section${l.sections === 1 ? '' : 's'}, ${l.free} free`)
                          : [];
                      const tip = [name, departmentsLabel(r.teacher, true), count, ...byTerm].filter(Boolean).join('\n');
                      const flag = problems.length > 0 && (
                        <span className="pl-flag" title={problems.map((p) => p.text).join('\n')}>
                          {' '}
                          ⚠ {problems.length}
                        </span>
                      );
                      // Short rows: the name only; the counts in its tooltip.
                      // Departments come right after the name, so who fits what is visible.
                      // Short rows: one line; the rest in the tooltip.
                      if (rowH < 38)
                        return (
                          <div className="pl-rowbox" title={tip}>
                            <b>
                              {name}
                              {dept && <span className="pl-dept"> · {dept}</span>}
                              {flag}
                            </b>
                          </div>
                        );
                      if (!dept)
                        return (
                          <div className="pl-rowbox" title={tip}>
                            <b>{name}</b>
                            <span>
                              {count}
                              {flag}
                            </span>
                          </div>
                        );
                      return (
                        <div className="pl-rowbox" title={tip}>
                          <b>
                            {name}
                            {rowH < 54 && flag}
                          </b>
                          <span className="pl-dept">{dept}</span>
                          {rowH >= 54 && (
                            <span>
                              {count}
                              {flag}
                            </span>
                          )}
                        </div>
                      );
                    })()}
                  </th>
                  {periods.map((p) => {
                    const periodId = p?.periodId ?? null;
                    const key = `${r.key}:${periodId ?? 'none'}`;
                    const here = shown.filter((s) => (s.teacherId ?? null) === staffId && (s.periodId ?? null) === periodId && matches(s));
                    const conflict = here.some((s) => doubleIds.has(s.id));
                    const cls = [
                      conflict ? 'conflict' : '',
                      periodId && unavailable.has(periodId) ? 'pl-unavail' : '',
                      over === key ? 'pl-over' : '',
                      editable ? 'pl-cell' : '',
                    ]
                      .filter(Boolean)
                      .join(' ');
                    return (
                      <td
                        key={key}
                        className={cls || undefined}
                        title={periodId && unavailable.has(periodId) ? 'Unavailable period for this teacher' : undefined}
                        onDragOver={(e) => {
                          if (!editable) return;
                          e.preventDefault();
                          e.dataTransfer.dropEffect = 'move';
                          if (over !== key) setOver(key);
                        }}
                        onDragLeave={() => over === key && setOver(null)}
                        onDrop={(e) => {
                          e.preventDefault();
                          if (!editable) return;
                          drop(Number(e.dataTransfer.getData('text/plain')) || draggingRef.current || 0, staffId, periodId);
                        }}
                        onClick={(e) => {
                          const t = e.target as HTMLElement;
                          if (!editable || (t !== e.currentTarget && !t.classList.contains('pl-box'))) return;
                          onAdd({ teacherId: staffId, periodId, termId: termFilter || undefined });
                        }}
                      >
                        <div className="pl-box">
                        {here.slice(0, fits).map((s) => (
                          <PlanChip
                            key={s.id}
                            s={s}
                            input={input}
                            issues={sectionIssues.get(s.id) ?? []}
                            highlight={highlight.has(s.id)}
                            editable={editable}
                            onOpen={() => onOpen(s.id)}
                            onDragStart={() => setDragging(s.id)}
                            onDragEnd={() => {
                              setDragging(null);
                              setOver(null);
                            }}
                          />
                        ))}
                        {here.length > fits && (
                          <button
                            type="button"
                            className="pl-more"
                            title={here
                              .slice(fits)
                              .map((s) => input.courses.get(s.courseId)?.title ?? '')
                              .join('\n')}
                            onClick={() => onOpen(here[fits].id)}
                          >
                            +{here.length - fits}
                          </button>
                        )}
                        </div>
                      </td>
                    );
                  })}
                </tr>
              );
            })}
          </tbody>
          <tfoot>
            <tr>
              <th scope="row" className="ms-rowhdr">
                <b>Sections</b>
                <span>Seats</span>
              </th>
              {periods.map((p) => {
                const here = shown.filter((s) => (s.periodId ?? null) === (p?.periodId ?? null));
                const seats = here.reduce((n, s) => n + (input.courses.get(s.courseId)?.settings.seats ?? 0), 0);
                return (
                  <td key={p ? p.periodId : 'none'}>
                    <b>{here.length}</b>
                    <span>{seats}</span>
                  </td>
                );
              })}
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  );
}

function PlanChip({
  s,
  input,
  issues,
  highlight,
  editable,
  onOpen,
  onDragStart,
  onDragEnd,
}: {
  s: PlanSection;
  input: CheckInput;
  issues: Issue[];
  highlight: boolean;
  editable: boolean;
  onOpen: () => void;
  onDragStart: () => void;
  onDragEnd: () => void;
}) {
  const c = input.courses.get(s.courseId);
  const term = input.terms.get(s.termId);
  const days = c?.settings.days ?? '';
  const warn = issues.length > 0;
  return (
    <button
      type="button"
      className={`ms-chip pl-chip${highlight ? ' pl-hl' : ''}${warn ? ' pl-warn' : ''}`}
      style={{ borderLeftColor: subjectColor(c?.subjectId ?? 0) }}
      draggable={editable}
      onDragStart={(e) => {
        e.dataTransfer.setData('text/plain', String(s.id));
        e.dataTransfer.effectAllowed = 'move';
        onDragStart();
      }}
      onDragEnd={onDragEnd}
      onClick={onOpen}
      title={[c?.title, ...issues.map((i) => `⚠ ${KIND_LABEL[i.kind]}: ${i.text}`)].filter(Boolean).join('\n')}
    >
      <span className="ms-chip-title">
        <SubjectIcon courseTitle={c?.title ?? ''} subject={input.subjects.get(c?.subjectId ?? 0) ?? ''} size={14} />
        <span>{c?.title ?? `Course ${s.courseId}`}</span>
      </span>
      <span className="ms-chip-meta">
        {c?.settings.seats !== null && c?.settings.seats !== undefined && <span className="ms-seats">{c.settings.seats} seats</span>}
        {term && term.type !== 'FY' && <span className="ms-tag">{term.shortName}</span>}
        {days && days !== EVERY_DAY && <span className="ms-tag">{shortDays(days)}</span>}
        {warn && <span className="ms-tag pl-tag-warn">⚠</span>}
      </span>
    </button>
  );
}

// Courses view -------------------------------------------------------------------

type CourseFilter = 'all' | 'requested' | 'short';

function PlanCourses({
  data,
  sections,
  query,
  termFilter,
  editable,
  onAdd,
  onChange,
}: {
  data: PlanData;
  sections: PlanSection[];
  query: string;
  termFilter: number;
  editable: boolean;
  onAdd: (t: AddTarget) => void;
  onChange: (ops: PlanOp[], label: string) => void;
}) {
  const [filter, setFilter] = useState<CourseFilter>('all');
  const [open, setOpen] = useState<Set<number>>(new Set());
  const q = query.trim().toLowerCase();

  const rows = data.courses
    .map((c) => {
      const list = sections.filter((s) => s.courseId === c.courseId);
      const seats = c.settings.seats === null ? null : c.settings.seats * list.length;
      return { c, list, seats, short: seats !== null && c.requests > seats };
    })
    .filter((r) => {
      if (q && !`${r.c.title} ${r.c.shortName}`.toLowerCase().includes(q)) return false;
      if (filter === 'requested') return r.c.requests > 0;
      if (filter === 'short') return r.short || (r.c.requests > 0 && r.list.length === 0);
      return true;
    });

  const bySubject = new Map<number, typeof rows>();
  for (const r of rows) bySubject.set(r.c.subjectId, [...(bySubject.get(r.c.subjectId) ?? []), r]);
  const subjects = new Map(data.subjects.map((s) => [s.subjectId, s.title]));
  const terms = new Map(data.terms.map((t) => [t.id, t]));

  const counts = {
    all: data.courses.length,
    requested: data.courses.filter((c) => c.requests > 0).length,
    short: data.courses.filter((c) => {
      const n = sections.filter((s) => s.courseId === c.courseId).length;
      return c.requests > 0 && (n === 0 || (c.settings.seats !== null && c.settings.seats * n < c.requests));
    }).length,
  };

  const toggle = (id: number) =>
    setOpen((o) => {
      const n = new Set(o);
      if (n.has(id)) n.delete(id);
      else n.add(id);
      return n;
    });

  return (
    <div className="panel">
      <div className="pl-grid-tools">
        <div className="seg" role="group" aria-label="Courses shown">
          {(['all', 'requested', 'short'] as CourseFilter[]).map((f) => (
            <button key={f} type="button" aria-pressed={filter === f} onClick={() => setFilter(f)}>
              {f === 'all' ? 'All courses' : f === 'requested' ? 'Requested' : 'Short of seats'} <span className="pl-n">{counts[f]}</span>
            </button>
          ))}
        </div>
        <span className="muted">Requests come from Scheduling &gt; Requests (Request Express). Seats are the Course Express seats of each section.</span>
      </div>
      <table className="list pl-courses">
        <thead>
          <tr>
            <th>Course</th>
            <th className="num">Requests</th>
            <th className="num">Sections</th>
            <th className="num">Seats</th>
            <th className="num">Open seats</th>
            <th>Each section</th>
            <th className="num">Live now</th>
            <th />
          </tr>
        </thead>
        {[...bySubject.entries()].map(([subjectId, list]) => (
          <tbody key={subjectId}>
            <tr className="pl-subj">
              <td colSpan={8}>{subjects.get(subjectId) ?? 'No subject'}</td>
            </tr>
            {list.map(({ c, list: secs, seats, short }) => {
              const isOpen = open.has(c.courseId);
              const balance = seats === null ? null : seats - c.requests;
              return (
                <Fragment key={c.courseId}>
                  <tr className={`clickable${isOpen ? ' open' : ''}`} onClick={() => toggle(c.courseId)}>
                    <td>
                      <span className="pl-course">
                        <Icon name={isOpen ? 'chevD' : 'chevR'} size={18} color="#616161" />
                        <b>{c.title}</b> <span className="muted">{c.shortName}</span>
                      </span>
                    </td>
                    <td className="num">{c.requests || <span className="muted">0</span>}</td>
                    <td className="num">{secs.length}</td>
                    <td className="num">{seats === null ? <span className="muted">no limit</span> : seats}</td>
                    <td className={`num${short || (c.requests > 0 && !secs.length) ? ' low' : ''}`}>
                      {balance === null ? '' : balance > 0 ? `+${balance}` : balance}
                    </td>
                    <td className="muted">
                      <CourseSettingsLine c={c} />
                    </td>
                    <td className="num muted">{c.liveSections}</td>
                    <td className="pl-acts" onClick={(e) => e.stopPropagation()}>
                      {editable && (
                        <button type="button" className="btn" onClick={() => onAdd({ courseId: c.courseId, termId: termFilter || undefined })}>
                          Add
                        </button>
                      )}
                    </td>
                  </tr>
                  {isOpen && (
                    <tr className="pl-sub-row">
                      <td colSpan={8}>
                        {secs.length === 0 ? (
                          <div className="muted">No sections planned.</div>
                        ) : (
                          <table className="list compact pl-sub">
                            <thead>
                              <tr>
                                <th>Term</th>
                                <th>Period</th>
                                <th>Teacher</th>
                                <th />
                              </tr>
                            </thead>
                            <tbody>
                              {secs.map((s) => (
                                <tr key={s.id}>
                                  <td>
                                    <TermSelect terms={data.terms} value={s.termId} disabled={!editable} onChange={(termId) => onChange([{ op: 'update', sectionId: s.id, termId }], `Change term of ${c.title}`)} />
                                  </td>
                                  <td>
                                    <PeriodSelect periods={data.periods} value={s.periodId} disabled={!editable} onChange={(periodId) => onChange([{ op: 'update', sectionId: s.id, periodId }], `Change period of ${c.title}`)} />
                                  </td>
                                  <td>
                                    <TeacherSelect teachers={data.teachers} value={s.teacherId} disabled={!editable} onChange={(teacherId) => onChange([{ op: 'update', sectionId: s.id, teacherId }], `Change teacher of ${c.title}`)} />
                                  </td>
                                  <td className="pl-acts">
                                    {editable && (
                                      <button type="button" className="linkish danger" onClick={() => onChange([{ op: 'delete', sectionId: s.id }], `Delete ${c.title}`)}>
                                        Remove
                                      </button>
                                    )}
                                    {terms.get(s.termId) === undefined && <span className="ferr">Term no longer exists</span>}
                                  </td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        )}
                      </td>
                    </tr>
                  )}
                </Fragment>
              );
            })}
          </tbody>
        ))}
      </table>
      {rows.length === 0 && <div className="empty">No courses match.</div>}
    </div>
  );
}

function CourseSettingsLine({ c }: { c: PlanCourse }) {
  if (c.settings.problems.length) return <span className="ferr">{c.settings.problems[0]}</span>;
  const s = c.settings;
  return (
    <>
      {s.seats === null ? 'no seat limit' : `${s.seats} seats`} · {s.days === EVERY_DAY ? 'every day' : meetingDays(s.days)}
      {s.sets.length > 0 && <span className="tag">{s.sets.join(', ')}</span>}
    </>
  );
}

function TermSelect({ terms, value, onChange, disabled, id }: { terms: MsTerm[]; value: number; onChange: (v: number) => void; disabled?: boolean; id?: string }) {
  return (
    <div className="select">
      <select id={id} value={value} disabled={disabled} onChange={(e) => onChange(Number(e.target.value))}>
        {terms.map((t) => (
          <option key={t.id} value={t.id}>
            {t.title}
          </option>
        ))}
      </select>
      <Icon name="dropdown" size={24} color="#424242" />
    </div>
  );
}

function PeriodSelect({ periods, value, onChange, disabled, id }: { periods: MsPeriod[]; value: number | null; onChange: (v: number | null) => void; disabled?: boolean; id?: string }) {
  return (
    <div className="select">
      <select id={id} value={value ?? 0} disabled={disabled} onChange={(e) => onChange(Number(e.target.value) || null)}>
        <option value={0}>No period</option>
        {periods.map((p) => (
          <option key={p.periodId} value={p.periodId}>
            {p.title}
          </option>
        ))}
      </select>
      <Icon name="dropdown" size={24} color="#424242" />
    </div>
  );
}

function TeacherSelect({ teachers, value, onChange, disabled, id }: { teachers: PlanTeacher[]; value: number | null; onChange: (v: number | null) => void; disabled?: boolean; id?: string }) {
  return (
    <div className="select">
      <select id={id} value={value ?? 0} disabled={disabled} onChange={(e) => onChange(Number(e.target.value) || null)}>
        <option value={0}>Unassigned</option>
        {teachers.map((t) => (
          <option key={t.staffId} value={t.staffId}>
            {teacherOption(t)}
          </option>
        ))}
      </select>
      <Icon name="dropdown" size={24} color="#424242" />
    </div>
  );
}

// Checks view --------------------------------------------------------------------

function PlanChecks({ blockers, warnings, onShow }: { blockers: Issue[]; warnings: Issue[]; onShow: (ids: number[]) => void }) {
  const groups = (list: Issue[]) => {
    const map = new Map<IssueKind, Issue[]>();
    for (const i of list) map.set(i.kind, [...(map.get(i.kind) ?? []), i]);
    return [...map.entries()];
  };
  const item = (i: Issue, n: number) => (
    <li key={n}>
      <div className="pl-issue">
        <span className="grow">
          {i.text}
          {i.detail && <span className="muted"> — {i.detail}</span>}
        </span>
        {i.sectionIds.length > 0 && (
          <button type="button" className="linkish" onClick={() => onShow(i.sectionIds)}>
            Show on grid
          </button>
        )}
      </div>
      {i.students && (
        <details className="pl-students">
          <summary>Students</summary>
          {i.students.map((s) => `${s.name} (${s.grade})`).join(' · ')}
        </details>
      )}
    </li>
  );
  return (
    <div className="pl-checks">
      <div className="panel">
        <div className="pl-hdr">
          Blocking the load ({blockers.length}) <span className="muted">— fix these before loading</span>
        </div>
        {blockers.length === 0 ? (
          <div className="empty">Nothing blocks the load.</div>
        ) : (
          groups(blockers).map(([kind, list]) => (
            <section key={kind} className="pl-check-grp bad">
              <h3>{KIND_LABEL[kind]}</h3>
              <ul>{list.map(item)}</ul>
            </section>
          ))
        )}
      </div>
      <div className="panel">
        <div className="pl-hdr">
          Warnings ({warnings.length}) <span className="muted">— the plan can still be loaded</span>
        </div>
        {warnings.length === 0 ? (
          <div className="empty">No warnings.</div>
        ) : (
          groups(warnings).map(([kind, list]) => (
            <section key={kind} className="pl-check-grp">
              <h3>
                {KIND_LABEL[kind]} ({list.length})
              </h3>
              <ul>{list.map(item)}</ul>
            </section>
          ))
        )}
      </div>
    </div>
  );
}

// Dialogs ------------------------------------------------------------------------

function SectionDialog({
  s,
  data,
  issues,
  editable,
  onClose,
  onChange,
  onDuplicate,
  onDelete,
}: {
  s: PlanSection;
  data: PlanData;
  issues: Issue[];
  editable: boolean;
  onClose: () => void;
  onChange: (ops: PlanOp[], label: string) => void;
  onDuplicate: () => void;
  onDelete: () => void;
}) {
  const c = data.courses.find((x) => x.courseId === s.courseId);
  const subject = data.subjects.find((x) => x.subjectId === c?.subjectId)?.title ?? '';
  const name = c?.title ?? 'Section';
  return (
    <Dialog
      side
      title="Planned section"
      onClose={onClose}
      width={440}
      footer={
        editable ? (
          <>
            <button type="button" className="btn danger" onClick={onDelete}>
              Delete
            </button>
            <span className="grow" />
            <button type="button" className="btn" onClick={onDuplicate}>
              Duplicate
            </button>
            <button type="button" className="btn primary" onClick={onClose}>
              Done
            </button>
          </>
        ) : undefined
      }
    >
      <div className="ms-panel">
        <div className="ms-panel-hdr">
          <span className="tile-art" style={{ background: subjectColor(c?.subjectId ?? 0), width: 52, height: 52, margin: 0 }}>
            <SubjectIcon courseTitle={name} subject={subject} size={28} />
          </span>
          <div>
            <h2>{name}</h2>
            <span className="muted">
              {c?.shortName} · {subject}
            </span>
          </div>
        </div>
        <div className="form pl-form">
          <div className="field full">
            <label htmlFor="psc">Course</label>
            {editable ? (
              <CoursePicker
                id="psc"
                courses={data.courses}
                subjects={data.subjects}
                value={s.courseId}
                meta={(x) => (x.requests ? `${x.requests} req.` : null)}
                onChange={(courseId) => courseId !== s.courseId && onChange([{ op: 'update', sectionId: s.id, courseId }], `Change course of ${name}`)}
              />
            ) : (
              <span>{name}</span>
            )}
          </div>
          <div className="field">
            <label htmlFor="pst">Term</label>
            <TermSelect id="pst" terms={data.terms} value={s.termId} disabled={!editable} onChange={(termId) => onChange([{ op: 'update', sectionId: s.id, termId }], `Change term of ${name}`)} />
          </div>
          <div className="field">
            <label htmlFor="psp">Period</label>
            <PeriodSelect id="psp" periods={data.periods} value={s.periodId} disabled={!editable} onChange={(periodId) => onChange([{ op: 'update', sectionId: s.id, periodId }], `Change period of ${name}`)} />
          </div>
          <div className="field full">
            <label htmlFor="psteach">Teacher</label>
            <TeacherSelect id="psteach" teachers={data.teachers} value={s.teacherId} disabled={!editable} onChange={(teacherId) => onChange([{ op: 'update', sectionId: s.id, teacherId }], `Change teacher of ${name}`)} />
          </div>
        </div>

        {c && <SettingsFacts c={c} />}

        {issues.length > 0 && (
          <section>
            <h3>Checks</h3>
            <ul className="pl-issue-list">
              {issues.map((i, n) => (
                <li key={n} className={i.level === 'blocker' ? 'bad' : undefined}>
                  <b>{KIND_LABEL[i.kind]}:</b> {i.text}
                  {i.detail && <span className="muted"> — {i.detail}</span>}
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </Dialog>
  );
}

/** What Course Express gives the section when loaded. */
function SettingsFacts({ c }: { c: PlanCourse }) {
  const s = c.settings;
  return (
    <section>
      <h3>From Course Express {s.sets.length > 0 && <span className="tag">{s.sets.join(', ')}</span>}</h3>
      {s.problems.length > 0 && (
        <div className="notice err" style={{ marginBottom: 8 }}>
          {s.problems.join(' ')}
        </div>
      )}
      <dl className="ms-facts">
        <dt>Seats</dt>
        <dd>{s.seats ?? 'No limit'}</dd>
        <dt>Meets</dt>
        <dd>{s.days ? meetingDays(s.days) : 'no days set'}</dd>
        <dt>Attendance</dt>
        <dd>{s.attendance ? 'Takes attendance' : 'No attendance'}</dd>
        <dt>Grading</dt>
        <dd>{s.gradeScale ?? 'Not graded'}</dd>
        <dt>Calendar</dt>
        <dd>{s.calendar ?? '—'}</dd>
        <dt>Credits</dt>
        <dd>{c.credits ?? '—'}</dd>
        <dt>Counts for</dt>
        <dd>{[s.classRank && 'Class rank', s.honorRoll && 'Honor roll'].filter(Boolean).join(', ') || 'Neither rank nor honor roll'}</dd>
      </dl>
    </section>
  );
}

function AddSectionsDialog({
  data,
  sections,
  target,
  onClose,
  onAdd,
}: {
  data: PlanData;
  sections: PlanSection[];
  target: AddTarget;
  onClose: () => void;
  onAdd: (ops: PlanOp[], label: string) => void;
}) {
  const fy = data.terms.find((t) => t.type === 'FY')?.id ?? data.terms[0]?.id ?? 0;
  const [courseId, setCourseId] = useState(target.courseId ?? 0);
  const [termId, setTermId] = useState(target.termId ?? fy);
  const [count, setCount] = useState(1);
  const [teacherId, setTeacherId] = useState<number | null>(target.teacherId ?? null);
  const [periodId, setPeriodId] = useState<number | null>(target.periodId ?? null);
  const c = data.courses.find((x) => x.courseId === courseId);
  const planned = sections.filter((s) => s.courseId === courseId).length;
  const suggest = c && c.settings.seats && c.requests ? Math.max(0, Math.ceil(c.requests / c.settings.seats) - planned) : 0;
  const plannedOf = useMemo(() => {
    const n = new Map<number, number>();
    sections.forEach((x) => !x.deleted && n.set(x.courseId, (n.get(x.courseId) ?? 0) + 1));
    return n;
  }, [sections]);
  // Requested courses whose planned seats fall short, most students waiting first.
  const short = useMemo(
    () =>
      data.courses
        .map((x) => ({ x, waiting: x.requests - (x.settings.seats ?? Infinity) * (plannedOf.get(x.courseId) ?? 0) }))
        .filter((r) => r.x.requests > 0 && r.waiting > 0)
        .sort((a, b) => b.waiting - a.waiting)
        .slice(0, 8)
        .map((r) => r.x.courseId),
    [data.courses, plannedOf],
  );

  function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!c) return;
    const n = Math.max(1, Math.min(20, count));
    const ops: PlanOp[] = Array.from({ length: n }, (_, i) => ({ op: 'create', key: `n${i}`, courseId, termId, teacherId, periodId }));
    onAdd(ops, `Add ${n} ${c.title}`);
  }

  return (
    <Dialog
      title="Add sections"
      onClose={onClose}
      width={640}
      footer={
        <>
          <span className="grow" />
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" form="pladd" className="btn primary" disabled={!c}>
            Add {count > 1 ? `${count} sections` : 'section'}
          </button>
        </>
      }
    >
      <form id="pladd" className="form" onSubmit={submit}>
        <div className="field full">
          <label htmlFor="pac">Course</label>
          <CoursePicker
            id="pac"
            courses={data.courses}
            subjects={data.subjects}
            value={courseId}
            onChange={setCourseId}
            meta={(x) => {
              const n = plannedOf.get(x.courseId) ?? 0;
              return x.requests || n ? `${x.requests} req. · ${n} planned` : null;
            }}
            spotlight={{ title: 'Needs sections', hint: 'requests over planned seats', courseIds: short }}
          />
          {c && (
            <span className="hint">
              {c.requests} request{c.requests === 1 ? '' : 's'} · {planned} planned
              {c.settings.seats !== null && ` · ${c.settings.seats * planned} seats`}
              {suggest > 0 && (
                <>
                  {' · '}
                  <button type="button" className="linkish" onClick={() => setCount(suggest)}>
                    {suggest} more to cover requests
                  </button>
                </>
              )}
            </span>
          )}
        </div>
        <div className="field">
          <label htmlFor="pat">Term</label>
          <TermSelect id="pat" terms={data.terms} value={termId} onChange={setTermId} />
        </div>
        <div className="field">
          <label htmlFor="pan">How many</label>
          <input id="pan" className="input" type="number" min={1} max={20} value={count} onChange={(e) => setCount(Number(e.target.value) || 1)} />
        </div>
        <div className="field">
          <label htmlFor="pateach">Teacher</label>
          <TeacherSelect id="pateach" teachers={data.teachers} value={teacherId} onChange={setTeacherId} />
        </div>
        <div className="field">
          <label htmlFor="pap">Period</label>
          <PeriodSelect id="pap" periods={data.periods} value={periodId} onChange={setPeriodId} />
        </div>
        {c && c.settings.problems.length > 0 && <div className="notice err">{c.settings.problems.join(' ')} The plan can't be loaded until this is fixed.</div>}
        {c && !c.settings.problems.length && (
          <p className="hint full">
            Course Express: <CourseSettingsLine c={c} />. Teacher and period can stay empty for now.
          </p>
        )}
      </form>
    </Dialog>
  );
}

// Load ---------------------------------------------------------------------------

type LoadTab = 'changes' | 'students' | 'settings';

/** Review what loading does to the live schedule, then load it (all or nothing). */
export function PlanLoadPage({ planId }: { planId: number }) {
  const [preview, setPreview] = useState<PlanPreview | null>(null);
  const [error, setError] = useState('');
  const [tab, setTab] = useState<LoadTab>('changes');
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState<null | { create: number; update: number; delete: number; kept: number; renamed: number }>(null);
  const [wanted, setWanted] = useState(false);
  const lock = usePlanLock(planId, wanted);

  const load = useCallback(async () => {
    try {
      const p = await api.planPreview(planId, lock.token);
      setPreview(p);
      setWanted(p.canEdit && p.plan.status === 'draft');
    } catch (e) {
      setError(
        e instanceof ApiError && e.code === 'plan_loaded'
          ? 'This plan is already loaded.'
          : e instanceof ApiError && e.code === 'plan_not_found'
            ? 'This plan does not exist (any more).'
            : 'Could not review the plan.',
      );
    }
  }, [planId, lock.token]);

  useEffect(() => {
    load();
  }, [load]);

  async function run() {
    setBusy(true);
    try {
      const r = await api.planLoad(planId, lock.token);
      setDone(r.summary);
      setConfirm(false);
    } catch (e) {
      setConfirm(false);
      if (!lock.fail(e)) setError(e instanceof ApiError && e.code === 'plan_blocked' ? 'Something now blocks the load. Review the plan again.' : 'The load failed: nothing was changed.');
      load();
    } finally {
      setBusy(false);
    }
  }

  const title = preview ? `Load: ${preview.plan.title}` : 'Load plan';

  if (done)
    return (
      <Page title={title} area={AREA}>
        <div className="notice ok">
          Loaded. {done.create} sections created, {done.update} updated, {done.delete} deleted, {done.kept} kept; {done.renamed} renamed to Section 1…N. The plan
          is archived. Run the Scheduler separately when you are ready.
        </div>
        <div className="panel pad pl-intro-btns">
          <a className="btn primary" href={href('/')}>
            Open the Master Schedule
          </a>
          <a className="btn" href={href('/planning')}>
            Back to plans
          </a>
        </div>
      </Page>
    );
  if (error && !preview) return <Page title={title} area={AREA}><div className="panel empty">{error} <a href={href('/planning')}>All plans</a></div></Page>;
  if (!preview) return <Page title={title} area={AREA}><div className="panel empty">Reviewing the plan against the live schedule…</div></Page>;

  const p = preview;
  const blocked = p.blockers.length > 0;
  const after = p.liveSections - p.counts.delete + p.counts.create;
  const canLoad = !blocked && lock.mode === 'edit' && !busy;

  return (
    <Page title={title} area={AREA}>
      <LockBanner lock={lock} plan={p.plan} canEdit={p.canEdit} />
      {error && <div className="notice err">{error}</div>}
      {blocked && (
        <div className="notice err pl-blockers">
          <div>
            <b>This plan can't be loaded yet:</b>
            <ul>
              {p.blockers.map((b, i) => (
                <li key={i}>{b.text}</li>
              ))}
            </ul>
            <a href={href(`/planning/${planId}`, { view: 'checks' })}>Fix them in the plan</a>
          </div>
        </div>
      )}

      <div className="panel pad pl-bar">
        <div className="pl-bar-row">
          <a className="pl-back" href={href(`/planning/${planId}`)}>
            <Icon name="chevL" size={18} /> Back to the plan
          </a>
          <span className="grow" />
          <button type="button" className="btn" onClick={load}>
            Review again
          </button>
          <button type="button" className="btn primary" disabled={!canLoad} onClick={() => setConfirm(true)}>
            Load into the live schedule
          </button>
        </div>
        <table className="list compact pl-what">
          <tbody>
            <tr>
              <td className="num">
                <b>{p.counts.create}</b>
              </td>
              <td>new sections created, with Course Express settings</td>
            </tr>
            <tr>
              <td className="num">
                <b>{p.counts.update}</b>
              </td>
              <td>live sections updated in place: teacher, period, days and settings change; their students stay</td>
            </tr>
            <tr>
              <td className="num">
                <b className={p.counts.delete ? 'low' : undefined}>{p.counts.delete}</b>
              </td>
              <td>
                live sections deleted{p.losing.length > 0 && <>, <b>{p.losing.length}</b> student{p.losing.length === 1 ? '' : 's'} lose a class</>}
              </td>
            </tr>
            <tr>
              <td className="num">
                <b>{p.counts.kept}</b>
              </td>
              <td>live sections kept although not in the plan: they have grades, attendance or assignments</td>
            </tr>
            <tr>
              <td className="num">
                <b className={p.clashes.length ? 'low' : undefined}>{p.clashes.length}</b>
              </td>
              <td>new clashes in students' schedules</td>
            </tr>
          </tbody>
        </table>
        <p className="muted pl-after">
          {p.liveSections} live sections now → {after} after the load. Every course's sections are then named Section 1…N in period order. The Scheduler is not
          run.
        </p>
      </div>

      <div className="panel" style={{ marginTop: 12 }}>
        <div className="tabs" role="tablist">
          {(['changes', 'students', 'settings'] as LoadTab[]).map((t) => (
            <button key={t} type="button" role="tab" aria-selected={tab === t} onClick={() => setTab(t)}>
              {t === 'changes' ? 'Sections' : t === 'students' ? `Students (${p.losing.length + p.clashes.length})` : 'Settings'}
            </button>
          ))}
        </div>
        {tab === 'changes' && (
          <div className="pl-load-body">
            <PreviewTable heading="Updated in place" rows={p.update} kind="update" />
            <PreviewTable heading="Created" rows={p.create} kind="create" />
            <PreviewTable heading="Deleted" rows={p.delete} kind="delete" />
            <PreviewTable heading="Kept (grades, attendance or assignments)" rows={p.kept} kind="kept" />
          </div>
        )}
        {tab === 'students' && (
          <div className="pl-load-body">
            <h3>Lose a class ({p.losing.length})</h3>
            {p.losing.length === 0 ? (
              <p className="muted">No student loses a class.</p>
            ) : (
              <table className="list compact">
                <tbody>
                  {p.losing.map((s) => (
                    <tr key={s.studentId}>
                      <td>{s.name}</td>
                      <td style={{ width: 50 }}>{s.grade}</td>
                      <td className="muted">{s.courses.join(', ')}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
            <h3>New clashes ({p.clashes.length})</h3>
            {p.clashes.length === 0 ? (
              <p className="muted">No student gets two classes at the same time.</p>
            ) : (
              <table className="list compact">
                <tbody>
                  {p.clashes.map((s, i) => (
                    <tr key={i}>
                      <td>{s.name}</td>
                      <td style={{ width: 50 }}>{s.grade}</td>
                      <td>
                        {s.a} and {s.b} <span className="muted">({s.period})</span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        )}
        {tab === 'settings' && (
          <div className="pl-load-body">
            <table className="list compact">
              <thead>
                <tr>
                  <th>Course</th>
                  <th className="num">Seats</th>
                  <th>Days</th>
                  <th>Attendance</th>
                  <th>Grading</th>
                  <th>Calendar</th>
                  <th>Rank / honor roll</th>
                  <th>Override sets</th>
                </tr>
              </thead>
              <tbody>
                {p.settings.map((s) => (
                  <tr key={s.courseId}>
                    <td>{s.courseTitle}</td>
                    <td className="num">{s.seats ?? '—'}</td>
                    <td>{s.days === EVERY_DAY ? 'Every day' : meetingDays(s.days)}</td>
                    <td>{s.attendance ? 'Yes' : 'No'}</td>
                    <td>{s.gradeScale ?? 'Not graded'}</td>
                    <td>{s.calendar ?? '—'}</td>
                    <td>{[s.classRank && 'Rank', s.honorRoll && 'Honor roll'].filter(Boolean).join(', ') || '—'}</td>
                    <td>{s.problems.length ? <span className="ferr">{s.problems.join(' ')}</span> : s.sets.join(', ') || <span className="muted">—</span>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {confirm && (
        <Dialog
          title="Load this plan?"
          onClose={() => !busy && setConfirm(false)}
          width={500}
          footer={
            <>
              <span className="grow" />
              <button type="button" className="btn" disabled={busy} onClick={() => setConfirm(false)}>
                Cancel
              </button>
              <button type="button" className="btn danger" disabled={busy} onClick={run}>
                {busy ? 'Loading…' : 'Load plan'}
              </button>
            </>
          }
        >
          <p>
            <b>{p.plan.title}</b> becomes the live schedule:
          </p>
          <ul>
            <li>{p.counts.create} sections created</li>
            <li>{p.counts.update} sections updated (students stay)</li>
            <li>
              {p.counts.delete} sections deleted{p.losing.length > 0 && ` (${p.losing.length} students lose a class)`}
            </li>
            <li>{p.counts.kept} sections kept</li>
          </ul>
          <p>It runs as one step: if anything fails, nothing changes. It can't be undone afterwards.</p>
        </Dialog>
      )}
    </Page>
  );
}

function PreviewTable({ heading, rows, kind }: { heading: string; rows: PlanPreviewSection[]; kind: 'create' | 'update' | 'delete' | 'kept' }) {
  const [all, setAll] = useState(false);
  const list = all ? rows : rows.slice(0, 25);
  const why = (p: string[] | undefined) => (p ?? []).map((x) => (x === 'grades' ? 'grades' : x === 'attendance' ? 'attendance' : 'assignments')).join(', ');
  return (
    <section className="pl-prev">
      <h3>
        {heading} ({rows.length})
      </h3>
      {rows.length === 0 ? (
        <p className="muted">None.</p>
      ) : (
        <table className="list compact">
          <thead>
            <tr>
              <th>Course</th>
              <th>Term</th>
              {kind === 'create' || kind === 'update' ? (
                <>
                  <th>Teacher</th>
                  <th>Period</th>
                </>
              ) : (
                <th>Section now</th>
              )}
              {kind !== 'create' && <th className="num">Students</th>}
              {kind === 'update' && <th>Changes</th>}
              {kind === 'kept' && <th>Has</th>}
            </tr>
          </thead>
          <tbody>
            {list.map((r, i) => (
              <tr key={i}>
                <td>{r.courseTitle}</td>
                <td>{r.term}</td>
                {kind === 'create' || kind === 'update' ? (
                  <>
                    <td>{r.teacher}</td>
                    <td>{r.period}</td>
                  </>
                ) : (
                  <td className="muted">{r.title}</td>
                )}
                {kind !== 'create' && <td className="num">{r.students}</td>}
                {kind === 'update' && <td className="muted">{r.changes?.length ? r.changes.join('; ') : 'Settings only'}</td>}
                {kind === 'kept' && <td>{why(r.protected)}</td>}
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {rows.length > 25 && (
        <button type="button" className="linkish" onClick={() => setAll(!all)}>
          {all ? 'Show fewer' : `Show all ${rows.length}`}
        </button>
      )}
    </section>
  );
}

export function PlanNotFound({ children }: { children?: ReactNode }) {
  return (
    <Page title="Section Planning" area={AREA}>
      <div className="panel empty">
        {children ?? 'This page does not exist.'} <a href={href('/planning')}>All plans</a>
      </div>
    </Page>
  );
}
