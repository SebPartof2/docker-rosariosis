import { useEffect, useState } from 'react';
import { api, ApiError, type StudentCard as Card, type StudentContact } from '../api';
import { mdy, pct } from '../format';
import { Dialog } from './Dialog';
import { SubjectIcon } from './SubjectIcon';

/** Initials on a colored circle, when there is no photo. */
export function Avatar({ name, photo, size = 64 }: { name: string; photo?: string | null; size?: number }) {
  if (photo) return <img className="avatar" src={photo} alt="" width={size} height={size} style={{ width: size, height: size }} />;
  const parts = name.trim().split(/\s+/);
  const initials = ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
  return (
    <span className="avatar initials" aria-hidden="true" style={{ width: size, height: size, fontSize: size * 0.38 }}>
      {initials}
    </span>
  );
}

/**
 * Student card side panel: photo, this class (grade, missing work, attendance),
 * grades in all of the student's courses, today's schedule and contacts. Opened from Roster, Attendance and Grade Book.
 */
export function StudentCard({
  studentId,
  coursePeriodId,
  profileHref,
  onClose,
}: {
  studentId: number;
  coursePeriodId?: number;
  /** Administrators: the student's page in Next. */
  profileHref?: string;
  onClose: () => void;
}) {
  const [card, setCard] = useState<Card | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    api
      .student(studentId, coursePeriodId)
      .then((c) => live && setCard(c))
      .catch((e) => live && setError(e instanceof ApiError && e.code === 'student_not_found' ? 'This student is not in your sections, or no longer exists.' : 'Could not load the student.'));
    return () => {
      live = false;
    };
  }, [studentId, coursePeriodId]);

  const sec = card?.section;
  const absences = sec?.attendance.filter((a) => a.stateCode === 'A').reduce((n, a) => n + a.count, 0) ?? 0;

  return (
    <Dialog title="Student" onClose={onClose} side>
      {error && <div className="notice err">{error}</div>}
      {!card && !error && <div className="loading">Loading…</div>}
      {card && (
        <div className="scard">
          <div className="scard-id">
            <Avatar name={`${card.firstName} ${card.lastName}`} photo={card.photo} size={72} />
            <div>
              <div className="scard-name">{card.name}</div>
              <div className="scard-meta">
                {card.gradeLevel && <span>Grade {card.gradeLevel}</span>}
                <span>ID {card.studentId}</span>
                {card.enrolled?.start && <span>Enrolled {mdy(card.enrolled.start)}</span>}
              </div>
            </div>
          </div>

          {sec && (
            <section>
              <h3>
                {sec.sectionCode} {sec.courseTitle}
              </h3>
              <div className="scard-stats">
                {sec.gradebook && (
                  <div className={`stat${sec.gradebook.percent !== null && sec.gradebook.percent < 70 ? ' low' : ''}`}>
                    <b>{sec.gradebook.letter ?? '—'}</b>
                    <span>{sec.gradebook.percent !== null ? pct(sec.gradebook.percent) : 'No grades yet'}</span>
                  </div>
                )}
                {sec.gradebook && (
                  <div className={`stat${sec.missing ? ' warn' : ''}`}>
                    <b>{sec.missing}</b>
                    <span>Missing (due, no grade)</span>
                  </div>
                )}
                <div className={`stat${absences ? ' warn' : ''}`}>
                  <b>{absences}</b>
                  <span>Absences this year</span>
                </div>
              </div>
              {sec.attendance.length > 0 && (
                <div className="scard-codes">
                  {sec.attendance.map((a) => (
                    <span key={a.shortName} title={a.title}>
                      {a.title} <b>{a.count}</b>
                    </span>
                  ))}
                </div>
              )}
            </section>
          )}

          {card.grades && (
            <section>
              <h3>Grades · {card.grades.markingPeriod.title}</h3>
              {card.grades.courses.length === 0 ? (
                <p className="muted">No graded courses this quarter.</p>
              ) : (
                <table className="list compact scard-grades">
                  <thead>
                    <tr>
                      <th colSpan={3}>Course</th>
                      <th className="num">Current</th>
                      <th className="num">Posted</th>
                    </tr>
                  </thead>
                  <tbody>
                    {card.grades.courses.map((c) => (
                      <tr key={c.coursePeriodId} className={c.coursePeriodId === sec?.coursePeriodId ? 'here' : undefined}>
                        <td style={{ width: 40 }}>{c.period}</td>
                        <td style={{ width: 26 }} className="sched-icon">
                          <SubjectIcon courseTitle={c.courseTitle} subject={c.subject} />
                        </td>
                        <td>
                          {c.courseTitle}
                          <div className="muted">{c.mine ? 'You' : c.teacher}</div>
                        </td>
                        <td className={`num${c.percent !== null && c.percent < 70 ? ' low' : ''}`}>
                          {c.letter || c.percent !== null ? (
                            <>
                              <b>{c.letter ?? ''}</b>
                              {c.percent !== null && <div className="muted">{pct(c.percent)}</div>}
                            </>
                          ) : (
                            <span className="muted" title="No grades in this teacher's grade book yet">
                              —
                            </span>
                          )}
                        </td>
                        <td className="num">
                          {c.posted ? (
                            <>
                              <b>{c.posted.letter ?? ''}</b>
                              {c.posted.percent !== null && <div className="muted">{pct(c.posted.percent)}</div>}
                            </>
                          ) : (
                            <span className="muted">—</span>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
              <p className="hint" style={{ marginTop: 6 }}>
                Current: each teacher's grade book total. Posted: the {card.grades.markingPeriod.shortName || 'quarter'} grade on the report card.
              </p>
            </section>
          )}

          <section>
            <h3>Today's schedule</h3>
            {card.schedule.length === 0 ? (
              <p className="muted">No classes today.</p>
            ) : (
              <table className="list compact">
                <tbody>
                  {card.schedule.map((c) => (
                    <tr key={c.coursePeriodId} className={c.coursePeriodId === sec?.coursePeriodId ? 'here' : undefined}>
                      <td style={{ width: 40 }}>{c.period}</td>
                      <td style={{ width: 26 }} className="sched-icon">
                        <SubjectIcon courseTitle={c.courseTitle} subject={c.subject} />
                      </td>
                      <td>
                        {c.courseTitle}
                        <div className="muted">{c.teacher}</div>
                      </td>
                      <td style={{ textAlign: 'right' }}>{c.room}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>

          {card.contacts && (
            <section>
              <h3>Contacts</h3>
              <ContactList contacts={card.contacts} />
            </section>
          )}

          {profileHref && (
            <a className="btn primary" href={profileHref}>
              Open student page
            </a>
          )}
          <a className="btn" href={`/${card.classicUrl}`}>
            Full record in RosarioSIS
          </a>
        </div>
      )}
    </Dialog>
  );
}

/** Contacts: name, relation, custody / emergency, phones and emails as links. */
export function ContactList({ contacts }: { contacts: StudentContact[] }) {
  if (contacts.length === 0) return <p className="muted">No contacts on file.</p>;
  return (
    <>
      {contacts.map((p, i) => (
        <div key={i} className="contact">
          <div>
            <b>{p.name}</b>
            {p.relation && <span className="muted"> · {p.relation}</span>}
            {(p.custody || p.emergency) && (
              <span className="tags">
                {p.custody && <span>Custody</span>}
                {p.emergency && <span>Emergency</span>}
              </span>
            )}
          </div>
          {p.homePhone && (
            <div>
              Home <a href={`tel:${p.homePhone}`}>{p.homePhone}</a>
            </div>
          )}
          {p.details.map((d, j) => (
            <div key={j}>
              {d.title}{' '}
              {/@/.test(d.value) ? <a href={`mailto:${d.value}`}>{d.value}</a> : /^[\d\s()+.-]{7,}$/.test(d.value) ? <a href={`tel:${d.value}`}>{d.value}</a> : d.value}
            </div>
          ))}
        </div>
      ))}
    </>
  );
}
