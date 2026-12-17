import { useEffect, useState } from 'react';
import { api, type DeptCopy, type Department, type DepartmentsPage as DeptData } from '../api';
import { Page } from '../App';
import { Dialog } from '../components/Dialog';
import { Icon } from '../icons';
import { schoolYear } from '../format';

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
  const [copying, setCopying] = useState(false);
  const [done, setDone] = useState('');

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
          their name. Members are for this school year: a new year starts with last year&rsquo;s, and Copy from last year adds anyone missing.
        </p>
        {data.canEdit && (
          <div className="dp-btns">
            <button type="button" className="btn" onClick={() => setCopying(true)}>
              Copy from last year
            </button>
            <button type="button" className="btn primary" onClick={() => setNaming({ title: '' })}>
              New department
            </button>
          </div>
        )}
      </div>
      {error && <p className="ferr">{error}</p>}
      {done && (
        <div className="notice ok" role="status" style={{ marginTop: 12 }}>
          <Icon name="check" size={20} /> {done}
        </div>
      )}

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
      {copying && (
        <CopyDialog
          onClose={() => setCopying(false)}
          onDone={(page, message) => {
            setData(page);
            setCopying(false);
            setDone(message);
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

/**
 * Copy from last year: last year's members missing this year (matched to this
 * year's account by Rollover's link, else by username), with their leads.
 * Also clears members whose account is no longer in this year.
 */
function CopyDialog({ onClose, onDone }: { onClose: () => void; onDone: (page: DeptData, message: string) => void }) {
  const [data, setData] = useState<DeptCopy | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api
      .departmentCopy()
      .then(setData)
      .catch(() => setError('Could not load last year\u2019s members.'));
  }, []);

  const from = data ? schoolYear(data.from) : '';
  const nothing = !!data && !data.add.length && !data.orphaned;

  async function apply() {
    setBusy(true);
    setError('');
    try {
      const r = await api.departmentCopyApply();
      onDone(
        r.page,
        [
          `${r.added} ${r.added === 1 ? 'person' : 'people'} added from ${from}.`,
          r.removed > 0 && `${r.removed} leftover ${r.removed === 1 ? 'entry' : 'entries'} cleared.`,
        ]
          .filter(Boolean)
          .join(' '),
      );
    } catch {
      setError('Nothing was changed. Try again.');
      setBusy(false);
    }
  }

  return (
    <Dialog
      title={data ? `Copy members from ${from}` : 'Copy from last year'}
      onClose={onClose}
      width={680}
      footer={
        <>
          <span className="grow muted">{data && 'Members already in stay as they are.'}</span>
          <button type="button" className="btn" onClick={onClose}>
            {nothing ? 'Close' : 'Cancel'}
          </button>
          {data && !nothing && data.canEdit && (
            <button type="button" className="btn primary" disabled={busy} onClick={apply}>
              {busy ? 'Saving…' : `Add ${data.add.length} ${data.add.length === 1 ? 'person' : 'people'}`}
            </button>
          )}
        </>
      }
    >
      {error && <div className="notice err">{error}</div>}
      {!data && !error && <p className="muted">Loading…</p>}
      {data && (
        <>
          {nothing && (
            <p>
              {data.already > 0
                ? `Everyone from ${from} who has an account this year is already in their departments.`
                : `No department members in ${from} to copy.`}
            </p>
          )}
          {data.add.length > 0 && (
            <section className="ru-sec">
              <h3>
                To add <span className="muted">· {data.add.length}</span>
              </h3>
              <table className="list ru-tbl dp-copy">
                <thead>
                  <tr>
                    <th>Department</th>
                    <th>Person</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {data.add.map((m) => (
                    <tr key={`${m.departmentId}-${m.staffId}`}>
                      <td>{m.department}</td>
                      <td>
                        <b>{m.name}</b>
                      </td>
                      <td>{m.lead && <span className="dp-lead">Lead</span>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {data.already > 0 && <p className="muted dp-copy-note">{data.already} already in their departments this year.</p>}
            </section>
          )}
          {data.orphaned > 0 && (
            <section className="ru-sec">
              <h3>Leftover entries</h3>
              <p className="muted">
                {data.orphaned} {data.orphaned === 1 ? 'member entry points' : 'member entries point'} to an account no longer in this year (Rollover remade the
                year&rsquo;s accounts). {data.orphaned === 1 ? 'It is' : 'They are'} cleared.
              </p>
            </section>
          )}
          {data.noAccount.length > 0 && (
            <section className="ru-sec">
              <h3>
                Skipped: no account this year <span className="muted">· {data.noAccount.length}</span>
              </h3>
              <p className="muted">
                No admin or teacher account at this school this year: not rolled yet, or their profile or school changed. Roll new users from the notice
                on Section Planning, then copy again.
              </p>
              <table className="list ru-tbl dp-copy">
                <tbody>
                  {data.noAccount.map((m, i) => (
                    <tr key={i}>
                      <td>{m.department}</td>
                      <td>{m.name}</td>
                      <td className="mono">{m.username}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </section>
          )}
        </>
      )}
    </Dialog>
  );
}
