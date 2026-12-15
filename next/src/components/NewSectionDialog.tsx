import { useEffect, useMemo, useState } from 'react';
import { api, ApiError, type MasterSchedule, type MsSection, type SectionOptions } from '../api';
import { meetingDays } from '../format';
import { Icon } from '../icons';
import { daysOverlap, effectiveRule, teacherLabel, teacherOption, termOverlaps, termSlices } from '../planChecks';
import { CoursePicker } from './CoursePicker';
import { Dialog } from './Dialog';

const EVERY_DAY = 'MTWHF';

/**
 * One-off section in the live schedule: course and term chosen here, settings
 * and days from Course Express, named the next "Section N". Same warnings as
 * the planner: double booking and teacher requirements.
 */
export function NewSectionDialog({
  schedule,
  teacherId: teacherStart,
  periodId: periodStart,
  onClose,
  onCreated,
}: {
  schedule: MasterSchedule;
  teacherId?: number;
  periodId?: number;
  onClose: () => void;
  onCreated: (coursePeriodId: number) => void;
}) {
  const [opts, setOpts] = useState<SectionOptions | null>(null);
  const [year, setYear] = useState<MsSection[] | null>(null);
  const [error, setError] = useState('');
  const fy = schedule.terms.find((t) => t.type === 'FY') ?? schedule.terms[0];
  const [courseId, setCourseId] = useState(0);
  const [termId, setTermId] = useState(fy?.id ?? 0);
  const [teacherId, setTeacherId] = useState(teacherStart ?? 0);
  const [periodId, setPeriodId] = useState(periodStart ?? 0);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let live = true;
    api
      .sectionOptions()
      .then((o) => live && setOpts(o))
      .catch(() => live && setError('Could not load the courses.'));
    // Every section of the year (they all overlap the full year), for the checks.
    if (fy)
      api
        .masterSchedule(fy.id)
        .then((m) => live && setYear(m.sections))
        .catch(() => live && setYear([]));
    return () => {
      live = false;
    };
  }, [fy]);

  const course = opts?.courses.find((c) => c.courseId === courseId);
  const term = schedule.terms.find((t) => t.id === termId);
  const subjects = schedule.subjects;

  const warnings = useMemo(() => {
    if (!opts || !year || !course || !term || !teacherId) return [];
    const out: string[] = [];
    const days = course.settings.days;
    const mine = year.filter((s) => s.teacherId === teacherId || s.secondaryTeacherId === teacherId);
    if (periodId) {
      const clash = mine.filter(
        (s) =>
          s.term.startDate <= term.endDate &&
          term.startDate <= s.term.endDate &&
          s.meetings.some((m) => m.periodId === periodId && daysOverlap(m.days, days)),
      );
      if (clash.length) out.push(`Double-booked: already teaches ${clash.map((s) => `${s.courseTitle} ${s.sectionCode}`).join(', ')} then.`);
    }
    const rule = effectiveRule(opts.rules, teacherId);
    if (periodId && (rule.unavailablePeriods ?? []).includes(periodId)) out.push('This period is unavailable for this teacher.');
    if (rule.maxSections !== null) {
      // Counted in each term slice the new section runs in: semester and quarter classes only count while they run.
      const slices = termSlices(new Map(schedule.terms.map((t) => [t.id, t]))).filter((t) => termOverlaps(t, term));
      let most = 0;
      let busiest = term;
      for (const sl of slices.length ? slices : [term]) {
        const n = mine.filter((s) => termOverlaps(s.term, sl)).length;
        if (n > most) [most, busiest] = [n, sl];
      }
      if (most + 1 > rule.maxSections)
        out.push(
          `${most + 1} sections with this one${slices.length > 1 ? ` in ${busiest.shortName || busiest.title}` : ''}, more than the maximum of ${rule.maxSections}.`,
        );
    }
    if (rule.subjects && rule.subjects.length && !rule.subjects.includes(course.subjectId)) out.push("Outside this teacher's subjects.");
    for (const [owner, r] of Object.entries(opts.rules.teachers))
      if (Number(owner) !== teacherId && (r.exclusiveCourses ?? []).includes(course.courseId)) {
        const t = opts.teachers.find((x) => x.staffId === Number(owner));
        out.push(`${course.title} is ${teacherLabel(t)}'s only.`);
      }
    return out;
  }, [opts, year, course, term, teacherId, periodId, schedule.terms]);

  const problems = [...(opts?.courseExpress.problems ?? []), ...(course?.settings.problems ?? [])];
  const ready = !!opts?.canEdit && !!course && !!termId && !!teacherId && !!periodId && problems.length === 0 && !busy;

  async function create(e: React.FormEvent) {
    e.preventDefault();
    if (!ready) return;
    setBusy(true);
    setError('');
    try {
      const r = await api.sectionCreate({ courseId, termId, periodId, teacherId });
      onCreated(r.coursePeriodId);
    } catch (err) {
      setError(
        err instanceof ApiError && err.code === 'course_express'
          ? `Course Express: ${((err.body.problems as string[]) ?? []).join(' ')}`
          : 'Could not create the section.',
      );
      setBusy(false);
    }
  }

  const sectionsOfCourse = year?.filter((s) => s.courseId === courseId).length ?? 0;
  const sectionsNow = useMemo(() => {
    const n = new Map<number, number>();
    (year ?? []).forEach((s) => n.set(s.courseId, (n.get(s.courseId) ?? 0) + 1));
    return n;
  }, [year]);
  const unserved = useMemo(
    () =>
      year
        ? (opts?.courses ?? [])
            .filter((c) => c.requests > 0 && !sectionsNow.has(c.courseId))
            .sort((a, b) => b.requests - a.requests)
            .slice(0, 8)
            .map((c) => c.courseId)
        : [],
    [opts, year, sectionsNow],
  );

  return (
    <Dialog
      title="New section"
      onClose={onClose}
      width={640}
      footer={
        <>
          <span className="grow ferr">{error}</span>
          <button type="button" className="btn" onClick={onClose}>
            Cancel
          </button>
          <button type="submit" form="newsec" className="btn primary" disabled={!ready}>
            {busy ? 'Creating…' : 'Create section'}
          </button>
        </>
      }
    >
      {!opts && !error && <p className="muted">Loading…</p>}
      {opts && !opts.canEdit && <div className="notice info">Creating sections needs edit rights to Scheduling &gt; Courses.</div>}
      {opts && (
        <form id="newsec" className="form" onSubmit={create}>
          <div className="field full">
            <label htmlFor="nsc">Course</label>
            <CoursePicker
              id="nsc"
              courses={opts.courses}
              subjects={subjects}
              value={courseId}
              onChange={setCourseId}
              meta={(c) => {
                const n = sectionsNow.get(c.courseId) ?? 0;
                return c.requests || n ? `${c.requests} req. · ${n} section${n === 1 ? '' : 's'}` : null;
              }}
              spotlight={{ title: 'Requested, no section yet', courseIds: unserved }}
            />
            {course && (
              <span className="hint">
                {sectionsOfCourse} section{sectionsOfCourse === 1 ? '' : 's'} now · {course.requests} request{course.requests === 1 ? '' : 's'}
              </span>
            )}
          </div>
          <div className="field">
            <label htmlFor="nst">Term</label>
            <div className="select">
              <select id="nst" value={termId} onChange={(e) => setTermId(Number(e.target.value))}>
                {schedule.terms.map((t) => (
                  <option key={t.id} value={t.id}>
                    {t.title}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field">
            <label htmlFor="nsp">Period</label>
            <div className="select">
              <select id="nsp" value={periodId} onChange={(e) => setPeriodId(Number(e.target.value))}>
                <option value={0}>Choose a period</option>
                {schedule.periods.map((p) => (
                  <option key={p.periodId} value={p.periodId}>
                    {p.title}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          <div className="field full">
            <label htmlFor="nsteach">Teacher</label>
            <div className="select">
              <select id="nsteach" value={teacherId} onChange={(e) => setTeacherId(Number(e.target.value))}>
                <option value={0}>Choose a teacher</option>
                {opts.teachers.map((t) => (
                  <option key={t.staffId} value={t.staffId}>
                    {teacherOption(t)}
                  </option>
                ))}
              </select>
              <Icon name="dropdown" size={24} color="#424242" />
            </div>
          </div>
          {problems.length > 0 && <div className="notice err">{problems.join(' ')}</div>}
          {course && problems.length === 0 && (
            <p className="hint full">
              Course Express: {course.settings.seats === null ? 'no seat limit' : `${course.settings.seats} seats`},{' '}
              {course.settings.days === EVERY_DAY ? 'every day' : meetingDays(course.settings.days)}, {course.settings.attendance ? 'takes attendance' : 'no attendance'},{' '}
              {course.settings.gradeScale ?? 'not graded'}
              {course.settings.sets.length > 0 && ` (${course.settings.sets.join(', ')})`}. Named the next "Section N".
            </p>
          )}
          {warnings.map((w) => (
            <div key={w} className="notice warn">
              <span className="dot" /> {w}
            </div>
          ))}
        </form>
      )}
    </Dialog>
  );
}
