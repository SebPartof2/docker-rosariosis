import { useEffect, useState } from 'react';
import { api, ApiError, classicUrl, type Roster } from '../api';
import { Page } from '../App';
import { href } from '../router';

export function RosterPage({ coursePeriodId }: { coursePeriodId: number }) {
  const [data, setData] = useState<Roster | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    api
      .roster(coursePeriodId)
      .then((d) => live && setData(d))
      .catch((e) => live && setError(e instanceof ApiError && e.code === 'section_not_found' ? 'This section is not one of yours.' : 'Could not load the roster.'));
    return () => {
      live = false;
    };
  }, [coursePeriodId]);

  if (error)
    return (
      <Page title="Roster">
        <div className="notice err">{error}</div>
      </Page>
    );
  if (!data)
    return (
      <Page title="Roster">
        <div className="loading">Loading…</div>
      </Page>
    );

  const s = data.section;
  return (
    <Page title="Roster">
      <div className="panel">
        <div className="sec-hdr" style={{ borderRadius: '4px 4px 0 0' }}>
          <h2 style={{ fontSize: 22 }}>
            {s.sectionCode} {s.courseTitle}
          </h2>
          <span style={{ display: 'flex', gap: 8 }}>
            {s.hasAttendance && (
              <a className="btn" href={href(`/attendance/${s.coursePeriodId}`)}>
                Attendance
              </a>
            )}
            {s.hasGradebook && (
              <a className="btn" href={href(`/gradebook/${s.coursePeriodId}`)}>
                Grade Book
              </a>
            )}
          </span>
        </div>
        <table className="list">
          <thead>
            <tr>
              <th>Student ({data.students.length})</th>
              <th>Grade</th>
              <th className="hide-sm">Student ID</th>
            </tr>
          </thead>
          <tbody>
            {data.students.map((st) => (
              <tr key={st.studentId}>
                <td>
                  <a href={classicUrl('Students/Student.php', { student_id: st.studentId })}>{st.name}</a>
                </td>
                <td>{st.grade}</td>
                <td className="hide-sm">{st.studentId}</td>
              </tr>
            ))}
          </tbody>
        </table>
        {data.students.length === 0 && <div className="empty">No students are scheduled in this section.</div>}
      </div>
    </Page>
  );
}
