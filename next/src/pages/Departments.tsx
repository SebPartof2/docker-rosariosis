import { useEffect, useState } from 'react';
import { api, type Department, type DepartmentsPage as DeptData } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { Icon } from '../icons';

type Staff = DeptData['staff'][number];

const staffName = (s: Staff | undefined) => (s ? `${s.lastName}, ${s.firstName}` : 'Unknown');

/**
 * Staff departments and sub-departments, with leads. Shown next to each teacher
 * in Section Planning and the Master Schedule. Membership is per school year.
 */
export function DepartmentsPage() {
  const [data, setData] = useState<DeptData | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [naming, setNaming] = useState<{ id?: number; parentId?: number | null; title: string } | null>(null);
  const [deleting, setDeleting] = useState<Department | null>(null);

  useEffect(() => {
    api
      .departments()
      .then(setData)
      .catch(() => setError('Could not load the departments.'));
  }, []);

  const title = 'Departments';
  if (error && !data) return <Page title={title} area="Users"><div className="panel empty">{error}</div></Page>;
  if (!data) return <Page title={title} area="Users"><div className="panel empty">Loading…</div></Page>;

  const staff = new Map(data.staff.map((s) => [s.staffId, s]));
  const top = data.departments.filter((d) => !d.parentId);
  const subsOf = (id: number) => data.departments.filter((d) => d.parentId === id);
  const assigned = new Set(data.departments.flatMap((d) => d.members.map((m) => m.staffId)));
  const unassigned = data.staff.filter((s) => !assigned.has(s.staffId));

  async function run(p: Promise<DeptData>) {
    setBusy(true);
    setError('');
    try {
      setData(await p);
    } catch {
      setError('Could not save. Try again.');
    }
    setBusy(false);
  }

  const member = (d: Department, staffId: number, isMember: boolean, lead: boolean) =>
    run(api.departmentMember({ departmentId: d.id, staffId, member: isMember, lead }));

  const block = (d: Department, sub: boolean) => {
    const inDept = new Set(d.members.map((m) => m.staffId));
    const subs = sub ? [] : subsOf(d.id);
    return (
      <section key={d.id} className={sub ? 'dp-sub' : 'panel dp-dept'}>
        <div className="dp-head">
          <h2>
            {d.title}
            <span className="muted dp-count">
              {d.members.length} {d.members.length === 1 ? 'person' : 'people'}
              {subs.length > 0 && ` · ${subs.length} sub-department${subs.length === 1 ? '' : 's'}`}
            </span>
          </h2>
          {data.canEdit && (
            <div className="dp-acts">
              {!sub && (
                <button type="button" className="linkish" onClick={() => setNaming({ parentId: d.id, title: '' })}>
                  Add sub-department
                </button>
              )}
              <button type="button" className="linkish" onClick={() => setNaming({ id: d.id, title: d.title })}>
                Rename
              </button>
              <button type="button" className="linkish" onClick={() => setDeleting(d)}>
                Delete
              </button>
            </div>
          )}
        </div>
        <ul className="dp-members">
          {d.members.map((m) => (
            <li key={m.staffId} className={m.lead ? 'lead' : undefined}>
              <span className="dp-name">
                {staffName(staff.get(m.staffId))}
                {staff.get(m.staffId)?.profile === 'admin' && <span className="muted"> · Admin</span>}
              </span>
              {m.lead && !data.canEdit && <span className="dp-lead">Lead</span>}
              {data.canEdit && (
                <>
                  <label className="check dp-leadbox">
                    <input type="checkbox" checked={m.lead} disabled={busy} onChange={(e) => member(d, m.staffId, true, e.target.checked)} />{' '}
                    {sub ? 'Sub-department lead' : 'Department lead'}
                  </label>
                  <button type="button" className="dp-x" title="Remove from the department" aria-label={`Remove ${staffName(staff.get(m.staffId))}`} disabled={busy} onClick={() => member(d, m.staffId, false, false)}>
                    <Icon name="close" size={16} />
                  </button>
                </>
              )}
            </li>
          ))}
          {d.members.length === 0 && <li className="muted dp-none">No one yet.</li>}
        </ul>
        {data.canEdit && (
          <div className="select dp-add">
            <select
              aria-label={`Add someone to ${d.title}`}
              value={0}
              disabled={busy}
              onChange={(e) => {
                const id = Number(e.target.value);
                if (id) member(d, id, true, false);
              }}
            >
              <option value={0}>Add someone…</option>
              {data.staff
                .filter((s) => !inDept.has(s.staffId))
                .map((s) => (
                  <option key={s.staffId} value={s.staffId}>
                    {staffName(s)}
                    {assigned.has(s.staffId) ? '' : ' (no department)'}
                  </option>
                ))}
            </select>
            <Icon name="dropdown" size={24} color="#424242" />
          </div>
        )}
        {subs.length > 0 && <div className="dp-subs">{subs.map((s) => block(s, true))}</div>}
      </section>
    );
  };

  return (
    <Page title={title} area="Users">
      <div className="panel pad dp-intro">
        <p className="muted">
          Departments and sub-departments of the school, with their leads. Section Planning and the Master Schedule show each teacher&rsquo;s departments next to
          their name. Members are for this school year: a new year starts with last year&rsquo;s.
        </p>
        {data.canEdit && (
          <button type="button" className="btn primary" onClick={() => setNaming({ title: '' })}>
            New department
          </button>
        )}
      </div>
      {error && <p className="ferr">{error}</p>}

      {top.length === 0 ? (
        <div className="panel empty" style={{ marginTop: 12 }}>
          No departments yet.
        </div>
      ) : (
        <div className="dp-list">{top.map((d) => block(d, false))}</div>
      )}

      {data.departments.length > 0 && unassigned.length > 0 && (
        <div className="panel pad dp-unassigned">
          <b>Not in a department ({unassigned.length})</b>
          <p className="muted">{unassigned.map(staffName).join(' · ')}</p>
        </div>
      )}

      {naming && (
        <NameDialog
          start={naming}
          parent={naming.parentId ? data.departments.find((d) => d.id === naming.parentId)?.title : undefined}
          onClose={() => setNaming(null)}
          onSave={async (t) => {
            setData(await api.departmentSave({ ...naming, title: t }));
            setNaming(null);
          }}
        />
      )}
      {deleting && (
        <Dialog
          title={`Delete ${deleting.title}?`}
          onClose={() => setDeleting(null)}
          width={460}
          footer={
            <>
              <span className="grow" />
              <button type="button" className="btn" onClick={() => setDeleting(null)}>
                Cancel
              </button>
              <button
                type="button"
                className="btn danger"
                disabled={busy}
                onClick={async () => {
                  await run(api.departmentDelete(deleting.id));
                  setDeleting(null);
                }}
              >
                Delete
              </button>
            </>
          }
        >
          <p>
            {subsOf(deleting.id).length > 0
              ? `Its ${subsOf(deleting.id).length} sub-department${subsOf(deleting.id).length === 1 ? '' : 's'} and every year's members go too.`
              : "Its members, in every school year, are removed from it. The staff themselves aren't changed."}
          </p>
        </Dialog>
      )}
    </Page>
  );
}

function NameDialog({
  start,
  parent,
  onClose,
  onSave,
}: {
  start: { id?: number; title: string };
  parent?: string;
  onClose: () => void;
  onSave: (title: string) => Promise<void>;
}) {
  const [title, setTitle] = useState(start.title);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function save(e: React.FormEvent) {
    e.preventDefault();
    if (!title.trim()) return setError('Give it a name.');
    setBusy(true);
    try {
      await onSave(title.trim());
    } catch {
      setError('Could not save. Try again.');
      setBusy(false);
    }
  }

  return (
    <Dialog
      title={start.id ? 'Rename' : parent ? `New sub-department of ${parent}` : 'New department'}
      onClose={onClose}
      width={440}
      footer={
        <>
          <span className="grow ferr">{error}</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" form="dpname" className="btn primary" disabled={busy}>
            {start.id ? 'Save' : 'Create'}
          </button>
        </>
      }
    >
      <form id="dpname" className="form" onSubmit={save}>
        <div className="field full">
          <label htmlFor="dpn">Name</label>
          <input id="dpn" className="input" maxLength={100} value={title} onChange={(e) => setTitle(e.target.value)} placeholder={parent ? 'Football' : 'Athletics'} />
        </div>
      </form>
    </Dialog>
  );
}
