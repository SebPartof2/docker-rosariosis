import { startUnreadPolling, useIvUnread, useUnread } from './unread';
import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react';
import { api, ApiError, classicUrl, setAppMode, setCsrfToken, signIn, signOut, type FirstLoginStep, type Session } from './api';
import { honorific, mdy, schoolYear } from './format';
import { Icon } from './icons';
import { confirmLeave, href, setUnsaved, useRoute } from './router';
import { TeachingCenterPage } from './pages/TeachingCenter';
import { AttendancePage } from './pages/Attendance';
import { GradeBookPage } from './pages/GradeBook';
import { RosterPage } from './pages/Roster';
import { FinalGradesPage } from './pages/FinalGrades';
import { MasterSchedulePage } from './pages/MasterSchedule';
import { ConnectorsPage } from './pages/Connectors';
import { StudentProfilePage, StudentSearchPage } from './pages/Students';
import { OnTrackPage } from './pages/OnTrack';
import { PlanEditorPage, PlanLoadPage, PlansPage } from './pages/Planning';
import { DepartmentsPage } from './pages/Departments';
import { MessagesPage } from './pages/Messages';
import { QuickSwapPage } from './pages/QuickSwap';
import { BoardPage } from './pages/Board';
import { InterventionPage, InterventionsPage } from './pages/Interventions';
import { TeacherRulesPage } from './pages/TeacherRules';
import { GradPlanEditorPage, GraduationPage } from './pages/Graduation';
import { Avatar } from './components/StudentCard';
import { loadZxcvbn } from './zxcvbn';

const SessionContext = createContext<Session | null>(null);

export function useSession(): Session {
  const s = useContext(SessionContext);
  if (!s) throw new Error('No session');
  return s;
}

type State =
  | { kind: 'loading' }
  | { kind: 'signedOut' }
  | { kind: 'notTeacher' }
  | { kind: 'error'; message: string }
  | { kind: 'ready'; session: Session };

export function App() {
  const [state, setState] = useState<State>({ kind: 'loading' });

  const load = useCallback(async () => {
    try {
      const session = await api.session();
      setCsrfToken(session.csrfToken);
      setAppMode(session.mode);
      setState({ kind: 'ready', session });
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) setState({ kind: 'signedOut' });
      else if (e instanceof ApiError && e.code === 'profile_not_supported') setState({ kind: 'notTeacher' });
      else if (e instanceof ApiError && e.code === 'plugin_inactive')
        setState({ kind: 'error', message: 'Next is not turned on. An administrator can activate the "Next" plugin in School > Configuration > Plugins.' });
      else setState({ kind: 'error', message: 'Next could not reach RosarioSIS. Try again in a moment.' });
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    document.title = state.kind === 'ready' && state.session.school ? `Next · ${state.session.school.title}` : 'Next';
  }, [state]);

  // Signed in on the way to a RosarioSIS page that sent here (Claude's connect page): go back to it.
  const back = returnTo();
  const leaving = state.kind === 'ready' && !state.session.firstLogin && back !== null;
  useEffect(() => {
    if (leaving && back) window.location.replace(back);
  }, [leaving, back]);

  if (state.kind === 'loading' || leaving) return <div className="loading">Loading…</div>;
  if (state.kind === 'signedOut') return <SignIn onSignedIn={load} />;
  if (state.kind === 'notTeacher')
    return (
      <Message title="Next is for teachers and administrators for now">
        Student and parent accounts use RosarioSIS. <a href="/Modules.php?modname=misc/Portal.php">Go to RosarioSIS</a>
      </Message>
    );
  if (state.kind === 'error')
    return (
      <Message title="Something went wrong">
        {state.message} <button className="btn" onClick={load}>Try again</button>
      </Message>
    );

  if (state.session.firstLogin)
    return (
      <FirstLogin
        session={state.session}
        step={state.session.firstLogin}
        onDone={(session) => setState({ kind: 'ready', session })}
        onSignedOut={() => setState({ kind: 'signedOut' })}
      />
    );

  return (
    <SessionContext.Provider value={state.session}>
      <Shell onSignedOut={() => setState({ kind: 'signedOut' })} />
    </SessionContext.Provider>
  );
}

function Message({ title, children }: { title: string; children: ReactNode }) {
  return (
    <div className="signin">
      <Header />
      <div className="signin-box">
        <h1>{title}</h1>
        <p style={{ marginTop: 12 }}>{children}</p>
      </div>
    </div>
  );
}

/**
 * ?return= address: only RosarioSIS pages that send people here to sign in
 * (Claude's connect page), never another site.
 */
function returnTo(): string | null {
  const value = new URLSearchParams(window.location.search).get('return');
  return value && /^\/plugins\/Teacher_MCP\/authorize\.php\?[^\\]*$/.test(value) ? value : null;
}

function SignIn({ onSignedIn }: { onSignedIn: () => void }) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      const ok = await signIn(username, password);
      if (!ok) {
        setError('Incorrect username or password.');
        return;
      }
      onSignedIn();
    } catch {
      setError('Could not reach RosarioSIS. Try again in a moment.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="signin">
      <Header />
      <form className="signin-box" onSubmit={submit}>
        <h1>Sign in</h1>
        <p>Use your RosarioSIS username and password.</p>
        {error && (
          <div className="notice err" role="alert">
            {error}
          </div>
        )}
        <div className="field">
          <label htmlFor="u">Username</label>
          <input id="u" className="input" autoComplete="username" value={username} onChange={(e) => setUsername(e.target.value)} required autoFocus />
        </div>
        <div className="field">
          <label htmlFor="p">Password</label>
          <input id="p" className="input" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />
        </div>
        <button className="btn primary big" style={{ width: '100%' }} disabled={busy}>
          {busy ? 'Signing in…' : 'Sign in'}
        </button>
        <div className="alt">
          Forgot your password or use another sign-in option? <a href="/index.php">Sign in on RosarioSIS</a>, then come back to /next/.
        </div>
      </form>
    </div>
  );
}

const STRENGTH = ['Very weak', 'Weak', 'Fair', 'Strong', 'Very strong'];

/**
 * The password step RosarioSIS asks for after sign-in (first login, or the
 * admin confirming a new installation), so it no longer needs the classic screen.
 */
function FirstLogin({ session, step, onDone, onSignedOut }: { session: Session; step: FirstLoginStep; onDone: (s: Session) => void; onSignedOut: () => void }) {
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [show, setShow] = useState(false);
  const [score, setScore] = useState<number | null>(null);
  const [hint, setHint] = useState('');
  // undefined: loading; null: RosarioSIS's zxcvbn unavailable.
  const [scorer, setScorer] = useState<Awaited<ReturnType<typeof loadZxcvbn>> | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    loadZxcvbn().then((z) => setScorer(() => z));
  }, []);

  useEffect(() => {
    if (!password || !scorer) {
      setScore(null);
      setHint('');
      return;
    }
    const r = scorer(password.slice(0, 100), step.userInputs);
    setScore(r.score);
    setHint(r.feedback.warning || r.feedback.suggestions[0] || '');
  }, [password, scorer, step.userInputs]);

  // Without zxcvbn, fall back to a length rule.
  const strongEnough = !step.minStrength || (scorer ? (score ?? -1) >= step.minStrength : password.length >= 8);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setError('');
    if (!strongEnough) {
      setError('Your password must be stronger.');
      return;
    }
    if (password !== confirm) {
      setError('The two passwords do not match.');
      return;
    }
    setBusy(true);
    try {
      const next = await api.firstLogin(password);
      setCsrfToken(next.csrfToken);
      setAppMode(next.mode);
      onDone(next);
    } catch (err) {
      const code = err instanceof ApiError ? err.code : '';
      if (code === 'password_is_username') setError('Your password cannot be your username.');
      else if (code === 'not_first_login') {
        const s = await api.session().catch(() => null);
        if (s) onDone(s);
      } else if (err instanceof ApiError && err.status === 401) onSignedOut();
      else setError('Your password could not be saved. Try again in a moment.');
    } finally {
      setBusy(false);
    }
  }

  async function cancel() {
    await signOut();
    onSignedOut();
  }

  return (
    <div className="signin">
      <Header />
      <form className="signin-box" onSubmit={submit}>
        <h1>{step.mode === 'after_install' ? 'Welcome to RosarioSIS' : 'Set your password'}</h1>
        <p>
          {step.mode === 'after_install'
            ? 'This is the first sign-in on this installation. Choose a new password for the administrator account to finish setting it up.'
            : `Welcome, ${session.user.firstName}. This is your first sign-in: choose a new password to replace the one you were given.`}
        </p>
        {error && (
          <div className="notice err" role="alert">
            {error}
          </div>
        )}
        <div className="field">
          <label htmlFor="np">New password</label>
          <div className="pw-wrap">
            <input
              id="np"
              className="input"
              type={show ? 'text' : 'password'}
              autoComplete="new-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              maxLength={128}
              required
              autoFocus
            />
            <button type="button" className="pw-toggle" onClick={() => setShow((v) => !v)} aria-pressed={show}>
              {show ? 'Hide' : 'Show'}
            </button>
          </div>
          {step.minStrength > 0 && scorer !== null && (
            <div className="pw-meter" aria-live="polite">
              <div className={`pw-bars s${score ?? -1}`}>
                {[0, 1, 2, 3, 4].map((i) => (
                  <span key={i} className={score !== null && i <= score ? 'on' : ''} />
                ))}
              </div>
              <span className="pw-label">
                {scorer === undefined ? 'Loading strength check…' : score === null ? `Needs at least "${STRENGTH[step.minStrength]}"` : STRENGTH[score]}
              </span>
            </div>
          )}
          {scorer === null && step.minStrength > 0 && <div className="pw-hint">Use at least 8 characters.</div>}
          {hint && password && !strongEnough && <div className="pw-hint">{hint}</div>}
        </div>
        <div className="field">
          <label htmlFor="cp">Confirm new password</label>
          <input id="cp" className="input" type={show ? 'text' : 'password'} autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} maxLength={128} required />
        </div>
        <button className="btn primary big" style={{ width: '100%' }} disabled={busy || scorer === undefined}>
          {busy ? 'Saving…' : 'Save password and continue'}
        </button>
        <div className="alt">
          Signed in as <b>{session.user.username}</b>. Not you?{' '}
          <button type="button" className="linkish" onClick={cancel}>
            Sign out
          </button>
        </div>
      </form>
    </div>
  );
}

/** Header envelope: unread messages. */
function MailButton() {
  const unread = useUnread();
  return (
    <a className="hdr-btn r hdr-mail" href={href('/messages')} aria-label={unread ? `Messages: ${unread} unread` : 'Messages'} title="Messages">
      <Icon name="mail" size={24} />
      {unread > 0 && <span className="hdr-badge">{unread > 99 ? '99+' : unread}</span>}
    </a>
  );
}

function Header({ session, onMenu, onSignedOut }: { session?: Session; onMenu?: () => void; onSignedOut?: () => void }) {
  const [acctOpen, setAcctOpen] = useState(false);
  const route = useRoute();

  // A new page closes the account menu.
  useEffect(() => setAcctOpen(false), [route]);

  useEffect(() => {
    if (!acctOpen) return;
    const close = (e: MouseEvent) => {
      if (!(e.target as Element).closest('.acct')) setAcctOpen(false);
    };
    document.addEventListener('click', close);
    return () => document.removeEventListener('click', close);
  }, [acctOpen]);

  async function logout() {
    if (!confirmLeave()) return;
    await signOut();
    onSignedOut?.();
  }

  const short = session?.school?.shortName || session?.school?.title.split(' ')[0];

  return (
    <header className="hdr">
      {onMenu && (
        <button className="hdr-btn l" aria-label="Main menu" onClick={onMenu}>
          <Icon name="menu" size={26} />
        </button>
      )}
      <a className="brand" href={href('/')}>
        <b>next</b>
        {short && <span className="hide-sm">for {short}</span>}
      </a>
      {session && (
        <div className="hdr-right">
          <div className="ctx" title="School, school year and marking period">
            <span className="hide-sm">{session.school?.title} &nbsp;·&nbsp;</span>
            <YearPicker session={session} />
            {session.markingPeriod && <>&nbsp;·&nbsp;{session.markingPeriod.shortName || session.markingPeriod.title}</>}
          </div>
          <MailButton />
          <div className="acct">
            <button className="hdr-btn r acct-btn" aria-label={`Account: ${session.user.name}`} aria-expanded={acctOpen} onClick={() => setAcctOpen((o) => !o)}>
              <Avatar name={`${session.user.firstName} ${session.user.lastName}`} photo={session.user.photo} size={34} />
              <span className="acct-name hide-sm">
                <b>{[honorific(session.user.title), session.user.lastName].filter(Boolean).join(' ')}</b>
                <span>{session.user.profileTitle ?? (session.user.profile === 'admin' ? 'Administrator' : 'Teacher')}</span>
              </span>
            </button>
            {acctOpen && (
              <div className="acct-menu" role="menu">
                <div className="profile">
                  <Avatar name={`${session.user.firstName} ${session.user.lastName}`} photo={session.user.photo} size={56} />
                  <div>
                    <b>
                      {session.user.title ? `${honorific(session.user.title)} ` : ''}
                      {session.user.name}
                    </b>
                    <span>{session.user.profileTitle ?? (session.user.profile === 'admin' ? 'Administrator' : 'Teacher')}</span>
                    {session.school && <span>{session.school.title}</span>}
                  </div>
                </div>
                <dl className="profile-facts">
                  <dt>Username</dt>
                  <dd>{session.user.username}</dd>
                  {session.user.email && (
                    <>
                      <dt>Email</dt>
                      <dd>{session.user.email}</dd>
                    </>
                  )}
                  {session.user.profile === 'teacher' && (
                    <>
                      <dt>Sections</dt>
                      <dd>
                        {session.user.sections} in {schoolYear(session.syear)}
                      </dd>
                    </>
                  )}
                  {session.user.lastLogin && (
                    <>
                      <dt>Last login</dt>
                      <dd>{lastLogin(session.user.lastLogin)}</dd>
                    </>
                  )}
                </dl>
                <a role="menuitem" href={classicUrl('Users/User.php', { staff_id: session.user.staffId })}>
                  <Icon name="user" size={18} color="#616161" /> My Info
                </a>
                <a role="menuitem" href={classicUrl('misc/Portal.php')}>
                  <Icon name="open" size={18} color="#616161" /> Open RosarioSIS
                </a>
                <a role="menuitem" href={classicUrl('Users/Preferences.php')}>
                  <Icon name="user" size={18} color="#616161" /> My Preferences
                </a>
                <button role="menuitem" onClick={logout}>
                  <Icon name="close" size={18} color="#616161" /> Log Out
                </button>
              </div>
            )}
          </div>
        </div>
      )}
    </header>
  );
}

/** Reload Next in another school year: sections, plans and IDs are per year, so start over at home. */
async function switchYear(syear: number) {
  if (!confirmLeave()) return false;
  try {
    await api.switchYear(syear);
  } catch {
    window.alert('Could not switch the school year. Try again.');
    return false;
  }
  setUnsaved(false);
  window.location.hash = href('/');
  window.location.reload();
  return true;
}

/** School year of the context bar: a menu when the user has more than one. */
function YearPicker({ session }: { session: Session }) {
  const [busy, setBusy] = useState(false);
  if (session.years.length < 2) return <>{schoolYear(session.syear)}</>;
  return (
    <select
      className={`ctx-year${session.syear !== session.currentSyear ? ' other' : ''}`}
      aria-label="School year"
      value={session.syear}
      disabled={busy}
      onChange={async (e) => {
        setBusy(true);
        if (!(await switchYear(Number(e.target.value)))) setBusy(false);
      }}
    >
      {session.years.map((y) => (
        <option key={y} value={y}>
          {schoolYear(y)}
          {y === session.currentSyear ? ' (current)' : ''}
        </option>
      ))}
    </select>
  );
}

/** Warning while working in a past or future school year. */
function YearBanner({ session }: { session: Session }) {
  const [busy, setBusy] = useState(false);
  if (session.syear === session.currentSyear) return null;
  const past = session.syear < session.currentSyear;
  return (
    <div className={`year-banner ${past ? 'past' : 'future'}`} role="status">
      <Icon name="warn" size={20} />
      <span>
        <b>
          You are in {past ? 'a past' : 'a future'} school year: {schoolYear(session.syear)}.
        </b>{' '}
        {past
          ? 'Everything you see and change is in that year, not the current one.'
          : 'This year is still being set up; changes do not affect the current year.'}
      </span>
      {session.years.includes(session.currentSyear) && (
        <button
          type="button"
          className="btn"
          disabled={busy}
          onClick={async () => {
            setBusy(true);
            if (!(await switchYear(session.currentSyear))) setBusy(false);
          }}
        >
          Back to {schoolYear(session.currentSyear)}
        </button>
      )}
    </div>
  );
}

/** "2026-12-12 11:59:23.79" -> "12/12/2026 11:59 AM". */
function lastLogin(ts: string): string {
  const [d, t = ''] = ts.split(' ');
  const [h, m] = t.split(':').map(Number);
  if (Number.isNaN(h)) return mdy(d);
  return `${mdy(d)} ${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
}

const ADMIN_NAV = [
  { page: '', title: 'Master Schedule' },
  { page: 'students', title: 'Students' },
  { page: 'quick-swap', title: 'Quick Swap' },
  { page: 'board', title: 'Section Board' },
  { page: 'interventions', title: 'Interventions' },
  { page: 'on-track', title: 'On Track' },
  { page: 'planning', title: 'Section Planning' },
  { page: 'departments', title: 'Departments' },
  { page: 'graduation', title: 'Graduation' },
] as const;

const CONNECTORS_NAV = { page: 'connectors', title: 'Claude Connectors' } as const;

const MESSAGES_NAV = { page: 'messages', title: 'Messages' } as const;

const NAV = [
  { page: '', title: 'Teaching Center' },
  { page: 'attendance', title: 'Attendance' },
  { page: 'gradebook', title: 'Grade Book' },
  { page: 'final-grades', title: 'Final Grades' },
  { page: 'roster', title: 'Roster' },
  { page: 'interventions', title: 'Interventions' },
] as const;

type SectionPage = 'attendance' | 'gradebook' | 'final-grades' | 'roster';

function SideMenu({ open, onClose }: { open: boolean; onClose: () => void }) {
  const route = useRoute();
  const page = route.path[0] ?? '';
  const session = useSession();
  const unread = useUnread();
  const ivUnread = useIvUnread();
  const items = [...(session.user.profile === 'admin' ? ADMIN_NAV : NAV), MESSAGES_NAV, ...(session.mcp ? [CONNECTORS_NAV] : [])];

  return (
    <>
      <div className={`nav-scrim${open ? ' open' : ''}`} onClick={onClose} />
      <nav className={`nav ${open ? 'open' : 'closed'}`} aria-label="Main menu">
        <div className="nav-title">Main Menu</div>
        {items.map((n) => (
          <a
            key={n.page}
            className={`item${page === n.page ? ' current' : ''}`}
            href={href(n.page ? `/${n.page}` : '/')}
          >
            {n.title}
            {n.page === 'messages' && unread > 0 && (
              <span className="nav-badge" aria-label={`${unread} unread`}>
                {unread > 99 ? '99+' : unread}
              </span>
            )}
            {n.page === 'interventions' && ivUnread > 0 && (
              <span className="nav-badge" aria-label={`${ivUnread} unread`}>
                {ivUnread > 99 ? '99+' : ivUnread}
              </span>
            )}
          </a>
        ))}
      </nav>
    </>
  );
}

/** The section last opened in Next, so menu links return to it. */
let lastSection: number | null = null;

/** Menu link without a section: open the last section used, else a sensible first one. */
function OpenSection({ page }: { page: SectionPage }) {
  const [message, setMessage] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    const go = (cp: number) => live && window.location.replace(href(`/${page}/${cp}`));
    (async () => {
      if (page === 'attendance') {
        // Today's sections that take attendance: the first not taken yet, else the first.
        const tc = await api.teachingCenter();
        const take = tc.sections.filter((s) => s.attendance);
        const pick =
          take.find((s) => s.coursePeriodId === lastSection) ?? take.find((s) => !s.attendance?.taken) ?? take[0];
        if (pick) return go(pick.coursePeriodId);
        if (live) setMessage('None of your sections take attendance today.');
        return;
      }
      const { sections } = await api.sections();
      const usable = page === 'gradebook' || page === 'final-grades' ? sections.filter((s) => s.hasGradebook) : sections;
      const pick = usable.find((s) => s.coursePeriodId === lastSection) ?? usable[0];
      if (pick) return go(pick.coursePeriodId);
      if (live) setMessage(page === 'gradebook' || page === 'final-grades' ? 'None of your sections have a grade book.' : 'You have no sections.');
    })().catch(() => live && setMessage('Could not load your sections.'));
    return () => {
      live = false;
    };
  }, [page]);

  const title = NAV.find((n) => n.page === page)!.title;
  return (
    <Page title={title}>
      <div className="panel empty">
        {message ?? 'Loading…'} {message && <a href={href('/')}>Go to Teaching Center</a>}
      </div>
    </Page>
  );
}

function Shell({ onSignedOut }: { onSignedOut: () => void }) {
  const session = useSession();
  const route = useRoute();
  const wide = () => window.matchMedia('(min-width: 901px)').matches;
  const [menuOpen, setMenuOpen] = useState(wide);

  // Unread messages for the header and the menu.
  useEffect(() => startUnreadPolling(), []);

  useEffect(() => {
    // New page: start at the top. On phones and tablets the menu is an overlay: close it.
    window.scrollTo(0, 0);
    if (!wide()) setMenuOpen(false);
  }, [route]);

  const [page, id] = route.path;
  const cp = Number(id);
  if (cp && page !== 'students' && page !== 'planning' && page !== 'graduation' && page !== 'messages' && page !== 'interventions') lastSection = cp;

  let content: ReactNode;
  if (page === 'connectors' && session.mcp) content = <ConnectorsPage />;
  else if (page === 'interventions')
    content = cp ? (
      <InterventionPage key={cp} id={cp} mp={Number(route.query.get('mp')) || undefined} cp={Number(route.query.get('cp')) || undefined} />
    ) : (
      <InterventionsPage status={(['closed', 'all'] as const).find((s) => s === route.query.get('status')) ?? 'open'} q={route.query.get('q') ?? ''} />
    );
  else if (page === 'messages')
    content = (
      <MessagesPage
        thread={id === 'new' ? 'new' : id === 'accounts' && session.user.profile === 'admin' ? 'accounts' : cp || undefined}
        box={(['starred', 'sent', 'archived'] as const).find((b) => b === route.query.get('box')) ?? 'inbox'}
        q={route.query.get('q') ?? ''}
      />
    );
  else if (session.user.profile === 'admin' && page === 'students')
    content = cp ? (
      <StudentProfilePage
        key={cp}
        studentId={cp}
        tab={route.path[2] ?? 'summary'}
        mp={Number(route.query.get('mp')) || undefined}
        cp={Number(route.query.get('cp')) || undefined}
        all={route.query.get('all') === '1'}
        plan={Number(route.query.get('plan')) || undefined}
      />
    ) : (
      <StudentSearchPage
        q={route.query.get('q') ?? ''}
        grade={Number(route.query.get('grade')) || 0}
        inactive={route.query.get('inactive') === '1'}
      />
    );
  else if (session.user.profile === 'admin' && page === 'quick-swap')
    content = <QuickSwapPage key={route.query.get('student') ?? ''} studentId={Number(route.query.get('student')) || undefined} />;
  else if (session.user.profile === 'admin' && page === 'board') content = <BoardPage />;
  else if (session.user.profile === 'admin' && page === 'departments') content = <DepartmentsPage />;
  else if (session.user.profile === 'admin' && page === 'planning')
    content =
      id === 'requirements' ? (
        <TeacherRulesPage />
      ) : cp && route.path[2] === 'load' ? (
        <PlanLoadPage key={cp} planId={cp} />
      ) : cp && !route.path[2] ? (
        <PlanEditorPage key={cp} planId={cp} view={route.query.get('view') ?? undefined} term={Number(route.query.get('term')) || undefined} dept={Number(route.query.get('dept')) || undefined} />
      ) : !id ? (
        <PlansPage />
      ) : (
        <Page title="Not found" area="Scheduling">
          <div className="panel empty">
            This page does not exist. <a href={href('/planning')}>Go to Section Planning</a>
          </div>
        </Page>
      );
  else if (session.user.profile === 'admin' && page === 'graduation')
    content =
      id === 'plans' && route.path[2] ? (
        <GradPlanEditorPage key={route.path[2]} planId={route.path[2] === 'new' ? 0 : Number(route.path[2]) || -1} />
      ) : (
        <GraduationPage
          tab={id ?? 'plans'}
          grade={Number(route.query.get('grade')) || undefined}
          plan={Number(route.query.get('plan')) || undefined}
          q={route.query.get('q') ?? ''}
          sort={route.query.get('sort') ?? undefined}
          show={route.query.get('show') ?? undefined}
        />
      );
  else if (session.user.profile === 'admin' && page === 'on-track')
    content = (
      <OnTrackPage
        grade={Number(route.query.get('grade')) || undefined}
        mp={Number(route.query.get('mp')) || undefined}
        show={route.query.get('show') ?? 'all'}
        course={Number(route.query.get('course')) || undefined}
        sort={route.query.get('sort') ?? 'name'}
      />
    );
  else if (session.user.profile === 'admin')
    content = !page ? (
      <MasterSchedulePage
        key={route.query.get('mp') ?? ''}
        mp={Number(route.query.get('mp')) || undefined}
        rows={route.query.get('rows') ?? undefined}
        subject={Number(route.query.get('subject')) || undefined}
      />
    ) : (
      <Page title="Not found" area="Scheduling">
        <div className="panel empty">
          This page does not exist. <a href={href('/')}>Go to Master Schedule</a>
        </div>
      </Page>
    );
  else if (!page) content = <TeachingCenterPage date={route.query.get('date') ?? undefined} />;
  else if (page === 'attendance' && cp)
    content = (
      <AttendancePage
        key={`${cp}-${route.query.get('date')}-${route.query.get('period')}-${route.query.get('category')}`}
        coursePeriodId={cp}
        date={route.query.get('date') ?? session.today}
        periodId={Number(route.query.get('period')) || undefined}
        categoryId={Number(route.query.get('category')) || undefined}
      />
    );
  else if (page === 'gradebook' && cp) {
    const mp = Number(route.query.get('mp')) || undefined;
    content = <GradeBookPage key={`${cp}-${mp}`} coursePeriodId={cp} mp={mp} />;
  } else if (page === 'final-grades' && cp) {
    const mp = Number(route.query.get('mp')) || undefined;
    content = <FinalGradesPage key={`${cp}-${mp}`} coursePeriodId={cp} mp={mp} />;
  }
  else if (page === 'roster' && cp) content = <RosterPage key={cp} coursePeriodId={cp} />;
  else if ((page === 'attendance' || page === 'gradebook' || page === 'final-grades' || page === 'roster') && !id)
    content = <OpenSection key={page} page={page} />;
  else
    content = (
      <Page title="Not found">
        <div className="panel empty">
          This page does not exist. <a href={href('/')}>Go to Teaching Center</a>
        </div>
      </Page>
    );

  return (
    <>
      <Header session={session} onMenu={() => setMenuOpen((o) => !o)} onSignedOut={onSignedOut} />
      <YearBanner session={session} />
      <div className="frame">
        <SideMenu open={menuOpen} onClose={() => setMenuOpen(false)} />
        <div className="main">{content}</div>
      </div>
    </>
  );
}

/** Page frame: title bar with breadcrumb, then content. */
export function Page({ title, children, crumb = true, area = 'Instruction' }: { title: string; children: ReactNode; crumb?: boolean; area?: string }) {
  return (
    <>
      <div className="pagehdr">
        <h1>{title}</h1>
        {crumb && (
          <div className="crumbs hide-sm">
            <a href={href('/')}>{area}</a>
            <span className="sep">›</span>
            {title}
          </div>
        )}
      </div>
      <div className="content">{children}</div>
    </>
  );
}
