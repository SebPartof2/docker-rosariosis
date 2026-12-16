import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { api, ApiError, type MsgRecipients, type MsgStudentAccount, type MsgThread, type MsgThreadSummary, type StudentListItem } from '../api';
import { Page, useSession } from '../App';
import { Avatar, StudentCard } from '../components/StudentCard';
import { Icon } from '../icons';
import { bodyParts } from '../format';
import { href, navigate, replaceRoute, setUnsaved } from '../router';
import { refreshUnread, setUnread, useUnread } from '../unread';

type Box = 'inbox' | 'starred' | 'sent' | 'archived';

const BOXES: { box: Box; label: string; empty: string }[] = [
  { box: 'inbox', label: 'Inbox', empty: 'No messages yet. A conversation you start shows here once someone answers.' },
  { box: 'starred', label: 'Starred', empty: 'No starred conversations.' },
  { box: 'sent', label: 'Sent', empty: 'You have not written any message yet.' },
  { box: 'archived', label: 'Archived', empty: 'No archived conversations.' },
];

/** "3:05 PM" today, "Dec 14" this year, else "12/14/2025". */
function when(ts: string, today: string): string {
  const [d, t = ''] = ts.split(' ');
  const [y, m, day] = d.split('-').map(Number);
  const [h, min] = t.split(':').map(Number);
  if (d === today) return `${((h + 11) % 12) + 1}:${String(min).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
  const month = new Date(y, m - 1, day).toLocaleString('en-US', { month: 'short' });
  return y === Number(today.slice(0, 4)) ? `${month} ${day}` : `${m}/${day}/${y}`;
}

/** Full date and time, for tooltips and message headers. */
function whenLong(ts: string): string {
  const [d, t = ''] = ts.split(' ');
  const [y, m, day] = d.split('-').map(Number);
  const [h, min] = t.split(':').map(Number);
  const date = new Date(y, m - 1, day).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
  return `${date}, ${((h + 11) % 12) + 1}:${String(min).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
}

const names = (people: { name: string }[]) => (people.length ? people.map((p) => p.name).join(', ') : 'Only you');

/** The real date (messages carry real times, not the school's simulated date). */
function realToday(): string {
  const n = new Date();
  return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}`;
}

/**
 * Internal messages between the school's teachers and administrators:
 * conversation list on the left, the open conversation (or a new message) on the right.
 */
export function MessagesPage({ thread, box = 'inbox', q = '' }: { thread?: number | 'new' | 'accounts'; box?: Box; q?: string }) {
  const session = useSession();
  const [threads, setThreads] = useState<MsgThreadSummary[] | null>(null);
  const [error, setError] = useState('');
  const [query, setQuery] = useState(q);
  // A star toggled in the list, for the open conversation's header.
  const [starred, setStarred] = useState<{ id: number; starred: boolean } | null>(null);
  const unread = useUnread();
  const today = realToday();

  // Reload the list when the box, the search or the unread count change (a new message arrived).
  useEffect(() => {
    let live = true;
    const t = window.setTimeout(
      () =>
        api
          .messages(box, q)
          .then((r) => {
            if (!live) return;
            setThreads(r.threads);
            setUnread(r.unread);
          })
          .catch(() => live && setError('Could not load your messages.')),
      q ? 250 : 0,
    );
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [box, q, unread]);

  const go = (path: string, extra: Record<string, string | undefined> = {}) => navigate(path, { box: box === 'inbox' ? undefined : box, q: q || undefined, ...extra });

  const list = (
    <div className={`panel msg-list${thread ? ' has-open' : ''}`}>
      <div className="msg-tools">
        <button type="button" className="btn primary" onClick={() => go('/messages/new')}>
          <Icon name="mail" size={18} /> New message
        </button>
        {session.user.profile === 'admin' && (
          <button type="button" className="btn" aria-pressed={thread === 'accounts'} onClick={() => go('/messages/accounts')}>
            <Icon name="person" size={18} /> Student accounts
          </button>
        )}
        <div className="seg" role="group" aria-label="Folder">
          {BOXES.map((b) => (
            <button key={b.box} type="button" aria-pressed={box === b.box} onClick={() => navigate('/messages', { box: b.box === 'inbox' ? undefined : b.box })}>
              {b.label}
            </button>
          ))}
        </div>
        <input
          className="input msg-search"
          type="search"
          placeholder="Search messages"
          aria-label="Search messages"
          value={query}
          onChange={(e) => {
            setQuery(e.target.value);
            replaceRoute(thread ? `/messages/${thread}` : '/messages', { box: box === 'inbox' ? undefined : box, q: e.target.value || undefined });
          }}
        />
      </div>
      {error && !threads && <div className="empty">{error}</div>}
      {!threads && !error && <div className="empty">Loading…</div>}
      {threads && threads.length === 0 && (
        <div className="empty">{q ? 'No conversation matches.' : BOXES.find((b) => b.box === box)?.empty}</div>
      )}
      {threads && threads.length > 0 && (
        <ul className="msg-threads">
          {threads.map((t) => (
            <li key={t.id}>
              <a
                href={href(`/messages/${t.id}`, { box: box === 'inbox' ? undefined : box, q: q || undefined })}
                className={`${t.unread ? 'unread' : ''}${t.id === thread ? ' current' : ''}`}
                aria-current={t.id === thread ? 'page' : undefined}
              >
                <span className="msg-who">{names(t.participants)}</span>
                <span className="msg-when" title={whenLong(t.lastMessageAt)}>
                  {when(t.lastMessageAt, today)}
                </span>
                <span className="msg-subject">{t.subject}</span>
                {t.unread > 0 && <span className="msg-badge">{t.unread}</span>}
                {t.last && (
                  <span className="msg-snippet">
                    {t.last.mine ? 'You: ' : t.participants.length > 1 ? `${t.last.name.split(' ')[0]}: ` : ''}
                    {t.last.body}
                  </span>
                )}
              </a>
              <StarButton
                className="msg-row-star"
                starred={t.starred}
                onChange={(starred) => {
                  setThreads((list) => (list ? (box === 'starred' && !starred ? list.filter((x) => x.id !== t.id) : list.map((x) => (x.id === t.id ? { ...x, starred } : x))) : list));
                  setStarred({ id: t.id, starred });
                }}
                threadId={t.id}
              />
            </li>
          ))}
        </ul>
      )}
    </div>
  );

  return (
    <Page title="Messages" area="Communication">
      <div className={`msg-layout${thread ? ' open' : ''}`}>
        {list}
        <div className="panel msg-pane">
          {thread === 'new' ? (
            <Compose onSent={(t) => go(`/messages/${t.id}`)} onCancel={() => go('/messages')} />
          ) : thread === 'accounts' ? (
            <StudentAccounts onBack={() => go('/messages')} />
          ) : thread ? (
            <ThreadView
              key={thread}
              id={thread}
              today={today}
              onBack={() => go('/messages')}
              starredChange={starred}
              onChanged={(t) => setThreads((list) => (list ? list.map((x) => (x.id === t.id ? { ...x, ...t } : x)) : list))}
              onArchived={() => {
                setThreads((list) => (list ? list.filter((x) => x.id !== thread) : list));
                go('/messages');
              }}
            />
          ) : (
            <div className="empty msg-none">
              <Icon name="mail" size={40} color="#9e9e9e" />
              <p>Pick a conversation, or start a new one.</p>
            </div>
          )}
        </div>
      </div>
    </Page>
  );
}

function ThreadView({
  id,
  today,
  onBack,
  onChanged,
  onArchived,
  starredChange,
}: {
  id: number;
  today: string;
  /** Star toggled in the list. */
  starredChange: { id: number; starred: boolean } | null;
  onBack: () => void;
  onChanged: (t: Partial<MsgThreadSummary> & { id: number }) => void;
  onArchived: () => void;
}) {
  const [thread, setThread] = useState<MsgThread | null>(null);
  const [error, setError] = useState('');
  const [reply, setReply] = useState('');
  const [busy, setBusy] = useState(false);
  const [sendError, setSendError] = useState('');
  const end = useRef<HTMLDivElement>(null);
  const firstNew = useRef<HTMLDivElement>(null);
  const session = useSession();
  // Numbers in the messages that are students the user may open: ID -> name.
  const [students, setStudents] = useState<Map<number, string>>(new Map());
  const checked = useRef<Set<number>>(new Set());
  const [card, setCard] = useState<number | null>(null);

  useEffect(() => {
    api
      .messageThread(id)
      .then((t) => {
        setThread(t);
        setUnread(t.unread);
        onChanged({ id: t.id, unread: 0 });
      })
      .catch((e) => setError(e instanceof ApiError && e.status === 404 ? 'This conversation does not exist, or you are not in it.' : 'Could not load the conversation.'));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  // Open at the first unread message, else at the end.
  useEffect(() => {
    if (!thread) return;
    (firstNew.current ?? end.current)?.scrollIntoView({ block: firstNew.current ? 'start' : 'end' });
  }, [thread?.id, thread?.messages.length]);

  useEffect(() => {
    setUnsaved(reply.trim() !== '');
    return () => setUnsaved(false);
  }, [reply]);

  // Look up the numbers not checked yet (new messages included).
  useEffect(() => {
    if (!thread) return;
    const ids = [...new Set(thread.messages.flatMap((m) => bodyParts(m.body).flatMap((p) => (typeof p === 'number' ? [p] : []))))].filter(
      (n) => !checked.current.has(n),
    );
    if (!ids.length) return;
    ids.forEach((n) => checked.current.add(n));
    api
      .messageStudents(ids.slice(0, 200))
      .then((r) => {
        if (r.students.length) setStudents((m) => new Map([...m, ...r.students.map((s) => [s.studentId, s.name] as [number, string])]));
      })
      .catch(() => ids.forEach((n) => checked.current.delete(n)));
  }, [thread]);

  // A star toggled in the list.
  useEffect(() => {
    if (starredChange && starredChange.id === id) setThread((t) => (t ? { ...t, starred: starredChange.starred } : t));
  }, [starredChange, id]);

  if (error) return <div className="empty">{error}</div>;
  if (!thread) return <div className="empty">Loading…</div>;

  async function send(e?: React.FormEvent) {
    e?.preventDefault();
    if (!reply.trim() || busy || !thread) return;
    setBusy(true);
    setSendError('');
    try {
      const t = await api.messageSend({ threadId: thread.id, body: reply });
      setThread({ ...t, firstUnreadId: null });
      setReply('');
      setUnsaved(false);
      const last = t.messages[t.messages.length - 1];
      onChanged({ id: t.id, archived: false, lastMessageAt: last.createdAt, last: { staffId: last.staffId, name: last.name, mine: true, body: last.body.replace(/\s+/g, ' ').slice(0, 160) } });
    } catch {
      setSendError('Could not send. Try again.');
    }
    setBusy(false);
  }

  async function archive() {
    if (!thread) return;
    const r = await api.messageArchive(thread.id, !thread.archived);
    setUnread(r.unread);
    if (r.archived) onArchived();
    else setThread({ ...thread, archived: false });
  }

  return (
    <div className="msg-thread">
      <div className="msg-head">
        <button type="button" className="linkish msg-back" onClick={onBack}>
          <Icon name="chevL" size={18} /> Messages
        </button>
        <div className="msg-head-main">
          <h2>{thread.subject}</h2>
          <div className="muted">
            {thread.participants.length + 1} people: you, {names(thread.participants)}
          </div>
        </div>
        <StarButton
          className="msg-head-star"
          threadId={thread.id}
          starred={thread.starred}
          onChange={(starred) => {
            setThread({ ...thread, starred });
            onChanged({ id: thread.id, starred });
          }}
        />
        <button type="button" className="btn" onClick={archive}>
          {thread.archived ? 'Move to inbox' : 'Archive'}
        </button>
      </div>
      <div className="msg-messages">
        {thread.messages.map((m) => (
          <div key={m.id} ref={m.id === thread.firstUnreadId ? firstNew : undefined}>
            {m.id === thread.firstUnreadId && <div className="msg-new">New</div>}
            <article className={`msg${m.mine ? ' mine' : ''}`}>
              <Avatar name={m.mine ? `${session.user.firstName} ${session.user.lastName}` : m.name} photo={m.mine ? session.user.photo : null} size={32} />
              <div className="msg-body">
                <div className="msg-meta">
                  <b>{m.mine ? 'You' : m.name}</b>
                  {!m.mine && m.staffId < 0 && <span className="tag">Student</span>}
                  <span className="muted" title={whenLong(m.createdAt)}>
                    {when(m.createdAt, today)}
                  </span>
                </div>
                <div className="msg-text">
                  {bodyParts(m.body).map((p, i) =>
                    typeof p === 'number' && students.has(p) ? (
                      <button key={i} type="button" className="msg-student" title={`${students.get(p)} (student ${p})`} onClick={() => setCard(p)}>
                        {p}
                      </button>
                    ) : (
                      <Fragment key={i}>{p}</Fragment>
                    ),
                  )}
                </div>
              </div>
            </article>
          </div>
        ))}
        <div ref={end} />
      </div>
      <form className="msg-reply" onSubmit={send}>
        <textarea
          className="input"
          rows={3}
          maxLength={10000}
          placeholder="Write a reply… (Ctrl+Enter sends)"
          aria-label="Reply"
          value={reply}
          onChange={(e) => setReply(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) send();
          }}
        />
        <div className="msg-reply-bar">
          <span className="grow ferr">{sendError}</span>
          <button type="submit" className="btn primary" disabled={busy || !reply.trim()}>
            <Icon name="send" size={16} /> {busy ? 'Sending…' : 'Send'}
          </button>
        </div>
      </form>
      {card !== null && (
        <StudentCard
          studentId={card}
          profileHref={session.user.profile === 'admin' ? href(`/students/${card}`) : undefined}
          onClose={() => setCard(null)}
        />
      )}
    </div>
  );
}

type Pick =
  | { kind: 'staff'; id: number; label: string }
  | { kind: 'dept'; id: number; label: string; members: number }
  | { kind: 'student'; id: number; label: string; members: number }
  | { kind: 'account'; id: number; label: string };

function Compose({ onSent, onCancel }: { onSent: (t: MsgThread) => void; onCancel: () => void }) {
  const [options, setOptions] = useState<MsgRecipients | null>(null);
  const [to, setTo] = useState<Pick[]>([]);
  const [find, setFind] = useState('');
  const [active, setActive] = useState(0);
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  // A student ID typed in To: their teachers, offered as one recipient.
  const [student, setStudent] = useState<{ id: number; name: string; teachers: { staffId: number; name: string }[] } | null>(null);
  const studentId = /^#?\d{1,9}$/.test(find.trim()) ? Number(find.trim().replace('#', '')) : 0;

  useEffect(() => {
    setStudent(null);
    if (!studentId) return;
    let live = true;
    const t = window.setTimeout(() => {
      api
        .messageStudentTeachers(studentId)
        .then((r) => live && setStudent({ id: r.studentId, name: r.name, teachers: r.teachers }))
        .catch(() => undefined);
    }, 200);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [studentId]);

  useEffect(() => {
    api
      .messageRecipients()
      .then(setOptions)
      .catch(() => setError('Could not load the staff list.'));
  }, []);

  useEffect(() => {
    setUnsaved(body.trim() !== '' || subject.trim() !== '');
    return () => setUnsaved(false);
  }, [body, subject]);

  const matches = useMemo(() => {
    if (!options) return [];
    const words = find.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const picked = new Set(to.map((p) => `${p.kind}${p.id}`));
    const all: (Pick & { sub: string })[] = [
      ...options.departments.map((d) => ({
        kind: 'dept' as const,
        id: d.id,
        label: d.parentTitle ? `${d.parentTitle} › ${d.title}` : d.title,
        members: d.members,
        sub: `Department · ${d.members} ${d.members === 1 ? 'person' : 'people'}`,
      })),
      ...options.staff.map((s) => ({
        kind: 'staff' as const,
        id: s.staffId,
        label: s.name,
        sub: [s.profile === 'admin' ? 'Administrator' : 'Teacher', ...s.departments].join(' · '),
      })),
      ...(options.students ?? []).map((s) => ({
        kind: 'account' as const,
        id: s.studentId,
        label: s.name,
        sub: ['Student', s.grade && `Grade ${s.grade}`, `${s.studentId}`].filter(Boolean).join(' · '),
      })),
    ];
    const byStudent: (Pick & { sub: string })[] =
      student && student.id === studentId && !picked.has(`student${student.id}`)
        ? [
            {
              kind: 'student' as const,
              id: student.id,
              label: `Teachers of ${student.name}`,
              members: student.teachers.length,
              sub: student.teachers.length
                ? `Student ${student.id} · ${student.teachers.map((t) => t.name).join(', ')}`
                : `Student ${student.id} · no teachers this year`,
            },
          ]
        : [];
    return [
      ...byStudent.filter((o) => o.kind === 'student' && o.members > 0),
      ...all.filter((o) => !picked.has(`${o.kind}${o.id}`)).filter((o) => words.every((w) => `${o.label} ${o.sub}`.toLowerCase().includes(w))),
    ].slice(0, words.length ? 12 : 0);
  }, [options, find, to, student, studentId]);

  const add = (p: Pick) => {
    setTo((list) => [...list, p]);
    setFind('');
    setActive(0);
  };

  async function send(e: React.FormEvent) {
    e.preventDefault();
    if (!to.length) return setError('Add at least one person or department.');
    if (!subject.trim()) return setError('Give it a subject.');
    if (!body.trim()) return setError('Write a message.');
    setBusy(true);
    setError('');
    try {
      const t = await api.messageSend({
        subject: subject.trim(),
        staffIds: to.filter((p) => p.kind === 'staff').map((p) => p.id),
        departmentIds: to.filter((p) => p.kind === 'dept').map((p) => p.id),
        studentIds: to.filter((p) => p.kind === 'student').map((p) => p.id),
        accountIds: to.filter((p) => p.kind === 'account').map((p) => p.id),
        body,
      });
      setUnsaved(false);
      refreshUnread();
      onSent(t);
    } catch (err) {
      const code = err instanceof ApiError ? err.code : '';
      setError(
        code === 'no_recipients'
          ? 'No one to send to: those departments or students have no one but you.'
          : code === 'bad_student'
            ? 'One of those students can no longer be found.'
            : 'Could not send. Try again.',
      );
      setBusy(false);
    }
  }

  return (
    <form className="msg-compose" onSubmit={send}>
      <div className="msg-head">
        <button type="button" className="linkish msg-back" onClick={onCancel}>
          <Icon name="chevL" size={18} /> Messages
        </button>
        <div className="msg-head-main">
          <h2>New message</h2>
        </div>
      </div>
      <div className="msg-compose-body">
        <div className="field">
          <label htmlFor="msg-to">To</label>
          <div className="msg-to">
            {to.map((p) => (
              <span key={`${p.kind}${p.id}`} className={`msg-chip${p.kind === 'dept' || p.kind === 'student' ? ' dept' : ''}`}>
                {(p.kind === 'dept' || p.kind === 'student') && <Icon name="roster" size={14} />}
                {p.label}
                {p.kind === 'account' && <span className="muted"> (student)</span>}
                {(p.kind === 'dept' || p.kind === 'student') && <span className="muted"> ({p.members})</span>}
                <button type="button" aria-label={`Remove ${p.label}`} onClick={() => setTo((list) => list.filter((x) => x !== p))}>
                  <Icon name="close" size={14} />
                </button>
              </span>
            ))}
            <input
              id="msg-to"
              className="msg-to-input"
              autoComplete="off"
              placeholder={to.length ? '' : 'Type a name, a department or a student ID'}
              value={find}
              disabled={!options}
              onChange={(e) => {
                setFind(e.target.value);
                setActive(0);
              }}
              onKeyDown={(e) => {
                if (e.key === 'ArrowDown') {
                  e.preventDefault();
                  setActive((a) => Math.min(a + 1, matches.length - 1));
                } else if (e.key === 'ArrowUp') {
                  e.preventDefault();
                  setActive((a) => Math.max(a - 1, 0));
                } else if (e.key === 'Enter' && matches[active]) {
                  e.preventDefault();
                  add(matches[active]);
                } else if (e.key === 'Backspace' && !find && to.length) setTo((list) => list.slice(0, -1));
              }}
            />
          </div>
          {matches.length > 0 && (
            <ul className="msg-suggest" role="listbox">
              {matches.map((m, i) => (
                <li key={`${m.kind}${m.id}`} role="option" aria-selected={i === active}>
                  <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => add(m)} className={i === active ? 'active' : undefined}>
                    {(m.kind === 'dept' || m.kind === 'student') && <Icon name="roster" size={16} color="#616161" />}
                    <b>{m.label}</b>
                    <span className="muted">{m.sub}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
          {options && find.trim() && !matches.length && (
            <span className="hint">
              {student && student.id === studentId && !student.teachers.length
                ? `${student.name} has no teachers this year.`
                : studentId
                  ? 'No one matches, and no student you can see has this ID.'
                  : 'No one matches.'}
            </span>
          )}
        </div>
        <div className="field">
          <label htmlFor="msg-subject">Subject</label>
          <input id="msg-subject" className="input" maxLength={200} value={subject} onChange={(e) => setSubject(e.target.value)} />
        </div>
        <div className="field msg-compose-text">
          <label htmlFor="msg-body">Message</label>
          <textarea id="msg-body" className="input" rows={10} maxLength={10000} value={body} onChange={(e) => setBody(e.target.value)} />
        </div>
      </div>
      <div className="msg-reply-bar">
        <span className="grow ferr">{error}</span>
        <button type="button" className="btn" onClick={onCancel}>
          Cancel
        </button>
        <button type="submit" className="btn primary" disabled={busy}>
          <Icon name="send" size={16} /> {busy ? 'Sending…' : 'Send'}
        </button>
      </div>
    </form>
  );
}

/** Star or unstar a conversation, for the user only. */
function StarButton({ threadId, starred, onChange, className }: { threadId: number; starred: boolean; onChange: (starred: boolean) => void; className?: string }) {
  const [busy, setBusy] = useState(false);
  return (
    <button
      type="button"
      className={`msg-star${starred ? ' on' : ''}${className ? ` ${className}` : ''}`}
      aria-pressed={starred}
      aria-label={starred ? 'Starred' : 'Star'}
      title={starred ? 'Unstar' : 'Star'}
      disabled={busy}
      onClick={async () => {
        setBusy(true);
        onChange(!starred);
        try {
          await api.messageStar(threadId, !starred);
        } catch {
          onChange(starred);
        }
        setBusy(false);
      }}
    >
      <Icon name={starred ? 'star' : 'starLine'} size={20} />
    </button>
  );
}


/**
 * Administrators: the students who have messages. They use them through Claude
 * only (any administrator's Claude connector can read and send as them); staff
 * write to them from New message.
 */
function StudentAccounts({ onBack }: { onBack: () => void }) {
  const [accounts, setAccounts] = useState<MsgStudentAccount[] | null>(null);
  const [error, setError] = useState('');
  const [find, setFind] = useState('');
  const [results, setResults] = useState<StudentListItem[] | null>(null);
  const [busy, setBusy] = useState(0);

  useEffect(() => {
    api
      .messageAccounts()
      .then((r) => setAccounts(r.accounts))
      .catch((e) => setError(e instanceof ApiError && e.code === 'not_allowed' ? 'You cannot manage student accounts (Students > Student Info).' : 'Could not load the accounts.'));
  }, []);

  useEffect(() => {
    const q = find.trim();
    if (!q) return setResults(null);
    let live = true;
    const t = window.setTimeout(() => {
      api
        .students(q)
        .then((r) => live && setResults(r.students.slice(0, 8)))
        .catch(() => live && setResults([]));
    }, 250);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [find]);

  async function save(studentId: number, remove = false) {
    if (remove && !window.confirm('Remove this student\'s messages account? Their conversations stay, and come back if you add them again.')) return;
    setBusy(studentId);
    setError('');
    try {
      setAccounts((await api.messageAccount({ studentId, remove })).accounts);
      setFind('');
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'student_not_found' ? 'That student is not enrolled this year.' : 'Could not save. Try again.');
    } finally {
      setBusy(0);
    }
  }

  const has = new Set(accounts?.map((a) => a.studentId));

  return (
    <div className="msg-accounts">
      <div className="msg-head">
        <button type="button" className="linkish msg-back" onClick={onBack}>
          <Icon name="chevL" size={18} /> Messages
        </button>
        <div className="msg-head-main">
          <h2>Student accounts</h2>
          <div className="muted">Used through Claude: any administrator's connector can read and send as these students.</div>
        </div>
      </div>
      <div className="msg-compose-body">
        {error && <div className="notice err">{error}</div>}
        <div className="field">
          <label htmlFor="msg-acc-find">Add a student</label>
          <input id="msg-acc-find" className="input" type="search" autoComplete="off" placeholder="Name or student ID" value={find} onChange={(e) => setFind(e.target.value)} />
        </div>
        {results && (
          <ul className="msg-acc-results">
            {results.map((s) => (
              <li key={s.studentId}>
                <Avatar name={`${s.firstName} ${s.lastName}`} photo={s.photo} size={28} />
                <span className="grow">
                  {s.lastName}, {s.firstName} <span className="muted">{s.studentId}{s.grade && ` · Gr ${s.grade}`}</span>
                </span>
                {has.has(s.studentId) ? (
                  <span className="muted">Has an account</span>
                ) : (
                  <button type="button" className="btn" disabled={busy === s.studentId} onClick={() => save(s.studentId)}>
                    <Icon name="add" size={16} /> Add
                  </button>
                )}
              </li>
            ))}
            {results.length === 0 && <li className="muted">No students match.</li>}
          </ul>
        )}
        {!accounts && !error && <div className="empty">Loading…</div>}
        {accounts && (
          <table className="list msg-acc-table">
            <thead>
              <tr>
                <th>Student</th>
                <th>ID</th>
                <th>Grade</th>
                <th>Unread</th>
                <th aria-label="Remove" />
              </tr>
            </thead>
            <tbody>
              {accounts.map((a) => (
                <tr key={a.studentId}>
                  <td>
                    <b>
                      {a.lastName}, {a.firstName}
                    </b>
                    {!a.active && <span className="tag">Not enrolled today</span>}
                  </td>
                  <td>{a.studentId}</td>
                  <td>{a.grade ?? '—'}</td>
                  <td>{a.unread || '—'}</td>
                  <td>
                    <button type="button" className="btn" disabled={busy === a.studentId} onClick={() => save(a.studentId, true)}>
                      Remove
                    </button>
                  </td>
                </tr>
              ))}
              {accounts.length === 0 && (
                <tr>
                  <td colSpan={5} className="muted">
                    No student has an account yet.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        )}
      </div>
    </div>
  );
}
