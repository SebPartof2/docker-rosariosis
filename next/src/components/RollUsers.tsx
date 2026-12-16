import { useEffect, useState } from 'react';
import { api, ApiError, type RollUsers } from '../api';
import { schoolYear } from '../format';
import { Dialog } from './Dialog';
import { Icon } from '../icons';

const PROFILE: Record<string, string> = { admin: 'Administrator', teacher: 'Teacher', parent: 'Parent', none: 'No access' };

/**
 * Section Planning: users added after Rollover (no account next year), and users
 * changed since. Rolls the ones picked without RosarioSIS's Rollover, which
 * would roll courses again (deleting next year's sections and requests).
 */
export function RollUsersNotice() {
  const [data, setData] = useState<RollUsers | null>(null);
  const [open, setOpen] = useState(false);
  const [done, setDone] = useState('');

  useEffect(() => {
    api
      .rollUsers()
      .then(setData)
      .catch(() => undefined);
  }, []);

  if (!data || !data.to) return null;

  const n = data.missing.length;
  const c = data.changed.length;

  return (
    <>
      {done && (
        <div className="notice ok" role="status">
          <Icon name="check" size={20} /> {done}
        </div>
      )}
      {(n > 0 || c > 0) && (
        <div className="notice info ru-notice">
          <Icon name="person" size={20} />
          <span className="grow">
            {n > 0 && (
              <>
                <b>
                  {n} {n === 1 ? 'user' : 'users'} of {schoolYear(data.from!)}
                </b>{' '}
                {n === 1 ? 'is' : 'are'} not in {schoolYear(data.to)} yet
              </>
            )}
            {n > 0 && c > 0 && '; '}
            {c > 0 && (
              <>
                {c} {c === 1 ? 'user has' : 'users have'} changed since Rollover
              </>
            )}
            .
          </span>
          <button type="button" className="btn" onClick={() => setOpen(true)}>
            Review
          </button>
        </div>
      )}
      {open && (
        <RollDialog
          data={data}
          onClose={() => setOpen(false)}
          onDone={(r, message) => {
            setData(r);
            setOpen(false);
            setDone(message);
          }}
        />
      )}
    </>
  );
}

function RollDialog({ data, onClose, onDone }: { data: RollUsers; onClose: () => void; onDone: (r: RollUsers, message: string) => void }) {
  const [roll, setRoll] = useState<number[]>(data.missing.map((u) => u.staffId));
  const [update, setUpdate] = useState<number[]>([]);
  const [departments, setDepartments] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const to = schoolYear(data.to!);

  const toggle = (list: number[], set: (l: number[]) => void, id: number) => set(list.includes(id) ? list.filter((x) => x !== id) : [...list, id]);

  async function apply() {
    setBusy(true);
    setError('');
    try {
      const r = await api.rollUsersApply({ staffIds: roll, updateIds: update, departments });
      onDone(
        r,
        [
          r.rolled && `${r.rolled} ${r.rolled === 1 ? 'user' : 'users'} added to ${to}${departments ? ', with their departments' : ''}.`,
          r.updated && `${r.updated} ${r.updated === 1 ? 'user' : 'users'} updated in ${to}.`,
        ]
          .filter(Boolean)
          .join(' '),
      );
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'not_allowed' ? 'You cannot edit School > Rollover.' : 'Nothing was changed. Try again.');
      setBusy(false);
    }
  }

  const has = data.missing.some((u) => u.departments);

  return (
    <Dialog
      title={`Users for ${to}`}
      onClose={onClose}
      width={720}
      footer={
        <>
          <span className="grow muted">Only these users change: courses, sections and requests are not touched.</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          {data.canEdit && (
            <button type="button" className="btn primary" disabled={busy || (!roll.length && !update.length)} onClick={apply}>
              {busy ? 'Saving…' : 'Apply'}
            </button>
          )}
        </>
      }
    >
      {error && <div className="notice err">{error}</div>}
      {!data.canEdit && <div className="notice warn">You can look but not change: you cannot edit School &gt; Rollover.</div>}

      {data.missing.length > 0 && (
        <section className="ru-sec">
          <h3>
            Not in {to} <span className="muted">· added after Rollover</span>
          </h3>
          <p className="muted">Each gets an account in {to}, as Rollover makes it: same login, profile and permissions.</p>
          <table className="list ru-tbl">
            <thead>
              <tr>
                <th style={{ width: 36 }}>
                  <input
                    type="checkbox"
                    aria-label="All"
                    checked={roll.length === data.missing.length}
                    onChange={() => setRoll(roll.length === data.missing.length ? [] : data.missing.map((u) => u.staffId))}
                  />
                </th>
                <th>User</th>
                <th>Username</th>
                <th>Profile</th>
                <th>Departments</th>
              </tr>
            </thead>
            <tbody>
              {data.missing.map((u) => (
                <tr key={u.staffId} onClick={() => toggle(roll, setRoll, u.staffId)}>
                  <td>
                    <input type="checkbox" aria-label={u.name} checked={roll.includes(u.staffId)} onChange={() => toggle(roll, setRoll, u.staffId)} onClick={(e) => e.stopPropagation()} />
                  </td>
                  <td>
                    <b>{u.name}</b>
                  </td>
                  <td className="mono">{u.username}</td>
                  <td>{PROFILE[u.profile] ?? u.profile}</td>
                  <td>{u.departments || <span className="muted">—</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {has && (
            <label className="ru-check">
              <input type="checkbox" checked={departments} onChange={(e) => setDepartments(e.target.checked)} /> Add them to their departments in {to} too
            </label>
          )}
        </section>
      )}

      {data.changed.length > 0 && (
        <section className="ru-sec">
          <h3>
            Changed since Rollover <span className="muted">· optional</span>
          </h3>
          <p className="muted">Copy this year's details to their {to} account.</p>
          <table className="list ru-tbl">
            <thead>
              <tr>
                <th style={{ width: 36 }}>
                  <input
                    type="checkbox"
                    aria-label="All"
                    checked={update.length === data.changed.length}
                    onChange={() => setUpdate(update.length === data.changed.length ? [] : data.changed.map((u) => u.staffId))}
                  />
                </th>
                <th>User</th>
                <th>Changed</th>
              </tr>
            </thead>
            <tbody>
              {data.changed.map((u) => (
                <tr key={u.staffId} onClick={() => toggle(update, setUpdate, u.staffId)}>
                  <td>
                    <input type="checkbox" aria-label={u.name} checked={update.includes(u.staffId)} onChange={() => toggle(update, setUpdate, u.staffId)} onClick={(e) => e.stopPropagation()} />
                  </td>
                  <td>
                    <b>{u.name}</b>
                  </td>
                  <td>{u.changes.join(', ')}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}
    </Dialog>
  );
}
