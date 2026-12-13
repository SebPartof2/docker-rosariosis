import { useEffect, useState } from 'react';
import { api, type TcSection, type TeachingCenter } from '../api';
import { Page, useSession } from '../App';
import { dayMdy, meetingDays } from '../format';
import { AttendanceTakenIcon, Icon } from '../icons';
import { href, navigate } from '../router';
import { SubjectIcon } from '../components/SubjectIcon';

const ART_COLORS = ['#3F7CC4', '#2E9C8F', '#C0582E', '#7E57C2', '#5B8C2A', '#B8860B', '#AD3B6B', '#3A6E8F'];

/** Course tile picture: the subject's icon on a color picked from the course title. */
function TileArt({ title, subject }: { title: string; subject: string }) {
  let h = 0;
  for (const c of title) h = (h * 31 + c.charCodeAt(0)) >>> 0;
  return (
    <div className="tile-art" aria-hidden="true" style={{ background: ART_COLORS[h % ART_COLORS.length] }}>
      <SubjectIcon courseTitle={title} subject={subject} size={30} />
    </div>
  );
}

function Tile({ s, date }: { s: TcSection; date: string }) {
  const taken = s.attendance?.taken;
  const toScore = s.gradebook?.toScore ?? 0;
  return (
    <div className="tile">
      <div className="tile-body">
        <TileArt title={s.courseTitle} subject={s.subject} />
        <div style={{ minWidth: 0 }}>
          <div className="tile-per">{s.period}</div>
          <div className="tile-name" title={s.courseTitle}>
            {s.courseTitle}
          </div>
          <div className="tile-meta">
            {s.sectionCode}
            {s.room ? ` · Rm ${s.room}` : ''}
          </div>
          <div className="tile-meta">{s.students} students</div>
        </div>
      </div>
      <div className="tile-btns">
        {s.attendance ? (
          <a
            className="tb"
            href={href(`/attendance/${s.coursePeriodId}`, { date, period: s.periodId })}
            title={taken ? 'Attendance (taken)' : 'Attendance (not taken)'}
            aria-label={`Attendance, ${s.courseTitle} period ${s.period}, ${taken ? 'taken' : 'not taken'}`}
          >
            {taken ? <AttendanceTakenIcon /> : <Icon name="person" size={22} color="#555555" />}
            {!taken && <span className="pip" />}
          </a>
        ) : (
          <span className="tb off" title="No attendance for this section">
            <Icon name="person" size={22} color="#C8C8C8" />
          </span>
        )}
        {s.gradebook ? (
          <a
            className="tb"
            href={href(`/gradebook/${s.coursePeriodId}`)}
            title={toScore ? `Grade Book (${toScore} to score)` : 'Grade Book'}
            aria-label={`Grade Book, ${s.courseTitle}${toScore ? `, ${toScore} to score` : ''}`}
          >
            <Icon name="doc" size={22} color="#555555" />
            {toScore > 0 && <span className="badge">{toScore}</span>}
          </a>
        ) : (
          <span className="tb off" title="No grade book for this section">
            <Icon name="doc" size={22} color="#C8C8C8" />
          </span>
        )}
        <a className="tb" href={href(`/roster/${s.coursePeriodId}`)} title="Roster" aria-label={`Roster, ${s.courseTitle}`}>
          <Icon name="roster" size={22} color="#555555" />
        </a>
      </div>
    </div>
  );
}

export function TeachingCenterPage({ date }: { date?: string }) {
  const session = useSession();
  const [data, setData] = useState<TeachingCenter | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    setError('');
    api
      .teachingCenter(date)
      .then((d) => live && setData(d))
      .catch(() => live && setError('Could not load your classes.'));
    return () => {
      live = false;
    };
  }, [date]);

  const shown = data && (!date || data.date === date) ? data : null;
  const day = shown?.date ?? date ?? session.today;
  const dayLabel = shown?.rotationDay ? ` - Day ${shown.rotationDay}` : shown?.block ? ` - Day ${shown.block}` : '';
  const go = (d: string | null) => d && navigate('/', d === session.today ? {} : { date: d });

  return (
    <Page title="Teaching Center">
      {error && <div className="notice err">{error}</div>}
      <section className="day" aria-label={dayMdy(day)}>
        <div className="day-hdr">
          <h2>
            {dayMdy(day)}
            {dayLabel}
          </h2>
          <div className="day-nav">
            <button aria-label="Previous school day" title="Previous school day" disabled={!shown?.prevSchoolDay} onClick={() => go(shown!.prevSchoolDay)}>
              <Icon name="chevL" size={24} />
            </button>
            <button aria-label="Today" title={`Today (${dayMdy(session.today)})`} disabled={day === session.today} onClick={() => go(session.today)}>
              <span className="today-dot" />
            </button>
            <button aria-label="Next school day" title="Next school day" disabled={!shown?.nextSchoolDay} onClick={() => go(shown!.nextSchoolDay)}>
              <Icon name="chevR" size={24} />
            </button>
          </div>
        </div>
        {!shown ? (
          !error && <div className="loading">Loading…</div>
        ) : !shown.schoolDay ? (
          <div className="empty">No school on {dayMdy(shown.date)}.</div>
        ) : shown.sections.length === 0 ? (
          <div className="empty">None of your sections meet on this day.</div>
        ) : (
          <div className="tiles">
            {shown.sections.map((s) => (
              <Tile key={`${s.coursePeriodId}-${s.periodId}`} s={s} date={shown.date} />
            ))}
          </div>
        )}
        {shown && shown.schoolDay && shown.notMeeting.length > 0 && (
          <div className="notmeeting">
            Not meeting {shown.date === session.today ? 'today' : 'this day'}:{' '}
            {shown.notMeeting.map((s, i) => (
              <span key={`${s.coursePeriodId}-${s.periodId}`}>
                {i > 0 && '; '}
                <a href={href(`/roster/${s.coursePeriodId}`)}>
                  {s.period} {s.courseTitle} ({s.sectionCode})
                </a>{' '}
                meets {meetingDays(s.meetsOn ?? '')}
              </span>
            ))}
          </div>
        )}
      </section>
    </Page>
  );
}
