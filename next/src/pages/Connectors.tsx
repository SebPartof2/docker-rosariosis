import { useEffect, useMemo, useState } from 'react';
import { ApiError, mcpApi, type Connector, type Connectors, type ConnectorsWithSecret } from '../api';
import { Page, useSession } from '../App';
import { Dialog } from '../components/Dialog';
import { mdy } from '../format';

const ERRORS: Record<string, string> = {
  bad_field: 'Check the name and the teachers.',
  too_many_connectors: 'You have 20 connectors, the most allowed. Delete one first.',
  connector_not_found: 'This connector no longer exists. Reload the page.',
  plugin_inactive: 'Claude connectors are turned off.',
};

function errorText(e: unknown, fallback: string): string {
  return e instanceof ApiError ? ERRORS[e.code] ?? fallback : fallback;
}

function when(ts: string | null): string {
  if (!ts) return 'Never';
  const [d, t = ''] = ts.split(' ');
  return `${mdy(d)} ${t.slice(0, 5)}`.trim();
}

/** Claude connectors: OAuth clients for Claude (Teacher_MCP plugin). */
/** Administrators' permissions, run as the owner rather than as a teacher. */
function ownerParts(c: Connector): string[] {
  return [c.canStudents && 'student profiles and grades', c.canOfficeAttendance && 'office absences', c.canRequests && 'course requests'].filter((x): x is string => !!x);
}

function canText(c: Connector): string {
  const parts = c.teachers.length
    ? ['View', c.canAttendance && 'take attendance', c.canGrades && 'enter grades', c.canMessages && 'read and send messages']
    : [];
  parts.push(
    c.canStudents && 'view student profiles and grades',
    c.canOfficeAttendance && 'add office absences',
    c.canRequests && 'edit course requests',
  );
  const text = parts.filter(Boolean).join(', ');
  return text ? text[0].toUpperCase() + text.slice(1) : 'Nothing';
}

export function ConnectorsPage() {
  const session = useSession();
  const [data, setData] = useState<Connectors | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editing, setEditing] = useState<Connector | 'new' | null>(null);
  const [secret, setSecret] = useState<{ connector: Connector; secret: string; isNew: boolean } | null>(null);
  const [busy, setBusy] = useState(0);

  useEffect(() => {
    let live = true;
    mcpApi
      .list()
      .then((d) => live && setData(d))
      .catch((e) => live && setError(errorText(e, 'Could not load your connectors.')));
    return () => {
      live = false;
    };
  }, []);

  function showSecret(d: ConnectorsWithSecret, isNew: boolean) {
    setData(d);
    const c = d.connectors.find((x) => x.id === d.id);
    if (c && d.clientSecret) setSecret({ connector: c, secret: d.clientSecret, isNew });
  }

  async function act(c: Connector, what: 'secret' | 'disconnect' | 'delete') {
    const ask = {
      secret: `Make a new client secret for "${c.title}"? The current secret stops working: update it in Claude's connector settings.`,
      disconnect: `Sign Claude out of "${c.title}"? Claude must connect again (Connect in Claude's settings) before it can use RosarioSIS.`,
      delete: `Delete "${c.title}"? Claude loses access at once. Remove the connector in Claude too.`,
    }[what];
    if (!window.confirm(ask)) return;
    setBusy(c.id);
    setNotice('');
    setError('');
    try {
      if (what === 'secret') showSecret(await mcpApi.newSecret(c.id), false);
      else if (what === 'disconnect') {
        setData(await mcpApi.disconnect(c.id));
        setNotice(`Claude was signed out of "${c.title}".`);
      } else {
        setData(await mcpApi.remove(c.id));
        setNotice(`"${c.title}" was deleted.`);
      }
    } catch (e) {
      setError(errorText(e, 'Could not save. Try again.'));
    } finally {
      setBusy(0);
    }
  }

  const admin = session.user.profile === 'admin';

  return (
    <Page title="Claude Connectors" area="Tools">
      {error && <div className="notice err">{error}</div>}
      {notice && <div className="notice ok">{notice}</div>}
      <div className="panel pad conn-intro">
        <p>
          A connector lets Claude work in RosarioSIS {admin ? 'as the teachers you pick' : 'as you'}: look up sections, rosters, students, attendance and
          grades, and, if you allow it, take attendance and enter grades. Claude has the same permissions as {admin ? 'those teachers' : 'you'} in RosarioSIS.
          {admin && ' You can also let Claude view any student\'s profile and grades, add office absences, and view and edit course requests; that runs as you, with your permissions.'}
        </p>
        <ol>
          <li>Click <b>New connector</b> below and copy the details it shows.</li>
          <li>
            In Claude, open <b>Settings › Connectors</b> and click <b>Add custom connector</b>. Paste the server URL, then open <b>Advanced settings</b> and paste
            the client ID and client secret.
          </li>
          <li>
            Click <b>Connect</b> in Claude and approve on the RosarioSIS page that opens{admin ? ', signed in as yourself' : ''}.
          </li>
        </ol>
        {data && (
          <div className="conn-url">
            <span className="lbl">Server URL</span>
            <CopyField value={data.serverUrl} />
          </div>
        )}
        <p className="hint">Student information Claude reads is sent to Anthropic. Follow your school's rules on sharing student records.</p>
      </div>

      <div className="panel" style={{ marginTop: 16 }}>
        <div className="sec-hdr">
          <h2 style={{ fontSize: 20 }}>Your connectors</h2>
          <button type="button" className="btn primary" disabled={!data} onClick={() => setEditing('new')}>
            New connector
          </button>
        </div>
        {!data && !error && <div className="loading">Loading…</div>}
        {data && data.connectors.length === 0 && <div className="empty" style={{ padding: 20 }}>No connectors yet.</div>}
        {data && data.connectors.length > 0 && (
          <table className="list conn-tbl">
            <thead>
              <tr>
                <th>Connector</th>
                <th>Acts as</th>
                <th>Claude can</th>
                <th className="hide-sm">Status</th>
                <th className="hide-sm">Last used</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {data.connectors.map((c) => (
                <tr key={c.id}>
                  <td>
                    <b>{c.title}</b>
                    <div className="hint mono">{c.clientId}</div>
                  </td>
                  <td>
                    {c.teachers.length ? (
                      c.teachers.map((t) => t.name).join(', ')
                    ) : ownerParts(c).length ? (
                      <span className="hint">You ({ownerParts(c).join(', ')} only)</span>
                    ) : (
                      <span className="hint warn">No teacher</span>
                    )}
                  </td>
                  <td>{canText(c)}</td>
                  <td className="hide-sm">
                    {!c.usable ? (
                      <span className="hint warn">Expired (new school year): make a new one</span>
                    ) : c.connected ? (
                      <span className="conn-on">Connected</span>
                    ) : (
                      <span className="hint">Not connected</span>
                    )}
                  </td>
                  <td className="hide-sm">{when(c.lastUsedAt)}</td>
                  <td className="conn-actions">
                    <button type="button" className="linkish" disabled={busy === c.id} onClick={() => setEditing(c)}>
                      Edit
                    </button>
                    <button type="button" className="linkish" disabled={busy === c.id} onClick={() => act(c, 'secret')}>
                      New secret
                    </button>
                    {c.connected && (
                      <button type="button" className="linkish" disabled={busy === c.id} onClick={() => act(c, 'disconnect')}>
                        Sign Claude out
                      </button>
                    )}
                    <button type="button" className="linkish danger" disabled={busy === c.id} onClick={() => act(c, 'delete')}>
                      Delete
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {editing && data && (
        <ConnectorDialog
          data={data}
          connector={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={(d, isNew) => {
            setEditing(null);
            if (isNew) showSecret(d, true);
            else {
              setData(d);
              setNotice('Connector saved. Changes apply to Claude right away.');
            }
          }}
        />
      )}
      {secret && data && <SecretDialog {...secret} serverUrl={data.serverUrl} onClose={() => setSecret(null)} />}
    </Page>
  );
}

function ConnectorDialog({
  data,
  connector,
  onClose,
  onSaved,
}: {
  data: Connectors;
  connector: Connector | null;
  onClose: () => void;
  onSaved: (d: ConnectorsWithSecret, isNew: boolean) => void;
}) {
  const [title, setTitle] = useState(connector?.title ?? 'Claude');
  const [teacherIds, setTeacherIds] = useState<number[]>(connector?.teachers.map((t) => t.id) ?? []);
  const [canAttendance, setCanAttendance] = useState(connector?.canAttendance ?? false);
  const [canMessages, setCanMessages] = useState(connector?.canMessages ?? false);
  const [canGrades, setCanGrades] = useState(connector?.canGrades ?? false);
  const [canRequests, setCanRequests] = useState(connector?.canRequests ?? false);
  const [canStudents, setCanStudents] = useState(connector?.canStudents ?? false);
  const [canOfficeAttendance, setCanOfficeAttendance] = useState(connector?.canOfficeAttendance ?? false);
  const [filter, setFilter] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const shown = useMemo(() => {
    const f = filter.trim().toLowerCase();
    return f ? data.teachers.filter((t) => t.name.toLowerCase().includes(f)) : data.teachers;
  }, [data.teachers, filter]);

  function toggle(id: number) {
    setTeacherIds((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]));
  }

  async function save(e: React.FormEvent) {
    e.preventDefault();
    if (!title.trim()) return setError('Give the connector a name.');
    if (data.chooseTeachers && !teacherIds.length && !canRequests && !canStudents && !canOfficeAttendance)
      return setError('Pick at least one teacher, or allow student profiles, office absences or course requests.');
    setBusy(true);
    setError('');
    try {
      const d = await mcpApi.save({
        id: connector?.id,
        title: title.trim(),
        teacherIds,
        canGrades,
        canAttendance,
        canMessages,
        canRequests,
        canStudents,
        canOfficeAttendance,
      });
      onSaved(d, !connector);
    } catch (err) {
      setError(errorText(err, 'Could not save. Try again.'));
      setBusy(false);
    }
  }

  return (
    <Dialog
      title={connector ? 'Edit connector' : 'New connector'}
      onClose={onClose}
      width={560}
      footer={
        <>
          <span className="grow" />
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" form="connform" className="btn primary" disabled={busy}>
            {busy ? 'Saving…' : connector ? 'Save' : 'Create connector'}
          </button>
        </>
      }
    >
      <form id="connform" className="form" onSubmit={save} noValidate>
        {error && <div className="notice err">{error}</div>}
        <div className="field full">
          <label htmlFor="c-title">Name</label>
          <input id="c-title" className="input" maxLength={100} value={title} onChange={(e) => setTitle(e.target.value)} />
          <span className="hint">Shown on the approval page. Use the same name in Claude.</span>
        </div>
        {data.chooseTeachers && (
          <div className="field full">
            <span className="lbl">Acts as ({teacherIds.length} selected)</span>
            <input className="input" placeholder="Find a teacher" value={filter} onChange={(e) => setFilter(e.target.value)} />
            <div className="conn-pick" role="group" aria-label="Teachers">
              {shown.map((t) => (
                <label key={t.id} className="check">
                  <input type="checkbox" checked={teacherIds.includes(t.id)} onChange={() => toggle(t.id)} />
                  {t.name}
                </label>
              ))}
              {!shown.length && <span className="hint">No teacher found.</span>}
            </div>
            <span className="hint">Claude works as each of these teachers, with their permissions. You approve the connection, signed in as yourself.</span>
          </div>
        )}
        <div className="field full">
          <span className="lbl">Claude can</span>
          <label className="check">
            <input type="checkbox" checked disabled />
            View sections, rosters, students, attendance, grade books and final grades
          </label>
          <label className="check">
            <input type="checkbox" checked={canAttendance} onChange={(e) => setCanAttendance(e.target.checked)} />
            Take attendance
          </label>
          <label className="check">
            <input type="checkbox" checked={canGrades} onChange={(e) => setCanGrades(e.target.checked)} />
            Enter grades, add and edit assignments and categories, post final grades
          </label>
          <label className="check">
            <input type="checkbox" checked={canMessages} onChange={(e) => setCanMessages(e.target.checked)} />
            Read and send {data.chooseTeachers ? "the teachers'" : 'your'} internal messages (Messages)
          </label>
          {data.chooseTeachers && (
            <>
              <label className="check">
                <input type="checkbox" checked={canStudents} onChange={(e) => setCanStudents(e.target.checked)} />
                View any student's profile, schedule, grades and graduation audit (Students &gt; Student Info, Grades &gt; Student Grades)
              </label>
              <label className="check">
                <input type="checkbox" checked={canOfficeAttendance} onChange={(e) => setCanOfficeAttendance(e.target.checked)} />
                View any student's attendance and add office absences (Attendance &gt; Add Absences)
              </label>
              <label className="check">
                <input type="checkbox" checked={canRequests} onChange={(e) => setCanRequests(e.target.checked)} />
                View and edit students' course requests (Scheduling &gt; Requests)
              </label>
              <span className="hint">
                These run as you, with your RosarioSIS permissions, not as a teacher. With any of them on, the teacher list can stay empty.
              </span>
            </>
          )}
        </div>
      </form>
    </Dialog>
  );
}

function SecretDialog({
  connector,
  secret,
  isNew,
  serverUrl,
  onClose,
}: {
  connector: Connector;
  secret: string;
  isNew: boolean;
  serverUrl: string;
  onClose: () => void;
}) {
  return (
    <Dialog
      title={isNew ? 'Connector created' : 'New client secret'}
      onClose={onClose}
      width={600}
      footer={
        <>
          <span className="grow hint">The client secret is shown only now.</span>
          <button type="button" className="btn primary" onClick={onClose}>
            Done
          </button>
        </>
      }
    >
      <div className="conn-secret">
        <p>
          {isNew ? (
            <>
              In Claude, open <b>Settings › Connectors › Add custom connector</b>. Name it <b>{connector.title}</b>, paste the server URL, and under{' '}
              <b>Advanced settings</b> paste the client ID and secret. Then click <b>Connect</b>.
            </>
          ) : (
            <>
              Paste the new secret in Claude's settings for <b>{connector.title}</b> (edit the connector, Advanced settings), then connect again.
            </>
          )}
        </p>
        <div className="field">
          <span className="lbl">Server URL</span>
          <CopyField value={serverUrl} />
        </div>
        <div className="field">
          <span className="lbl">OAuth client ID</span>
          <CopyField value={connector.clientId} />
        </div>
        <div className="field">
          <span className="lbl">OAuth client secret</span>
          <CopyField value={secret} />
        </div>
      </div>
    </Dialog>
  );
}

function CopyField({ value }: { value: string }) {
  const [copied, setCopied] = useState(false);

  async function copy(e: React.MouseEvent<HTMLButtonElement>) {
    const input = e.currentTarget.previousElementSibling as HTMLInputElement | null;
    try {
      await navigator.clipboard.writeText(value);
    } catch {
      input?.select();
      document.execCommand('copy');
    }
    setCopied(true);
    window.setTimeout(() => setCopied(false), 1500);
  }

  return (
    <div className="copy">
      <input className="input mono" readOnly value={value} onFocus={(e) => e.currentTarget.select()} />
      <button type="button" className="btn" onClick={copy}>
        {copied ? 'Copied' : 'Copy'}
      </button>
    </div>
  );
}
