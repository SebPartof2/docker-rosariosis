// Section planning checks: run in the browser on every change.
// Blockers stop the load (the server checks them again); warnings never do.

import type { MsPeriod, MsTerm, PlanCourse, PlanRequestStudent, PlanSection, PlanTeacher, StaffDepartment, TeacherRule, TeacherRules } from './api';

export type IssueKind =
  | 'no-teacher'
  | 'no-period'
  | 'settings'
  | 'double-booked'
  | 'requirement'
  | 'seats'
  | 'no-section'
  | 'request-conflict';

export interface Issue {
  level: 'blocker' | 'warning';
  kind: IssueKind;
  text: string;
  detail?: string;
  sectionIds: number[];
  teacherId?: number;
  courseId?: number;
  students?: { studentId: number; name: string; grade: string }[];
  /** section: about these sections themselves (flagged on their chips); teacher or course: about the whole load or course. */
  scope: 'section' | 'teacher' | 'course';
}

export const KIND_LABEL: Record<IssueKind, string> = {
  'no-teacher': 'No teacher',
  'no-period': 'No period',
  settings: 'Course Express settings',
  'double-booked': 'Teacher double-booked',
  requirement: 'Teacher requirements',
  seats: 'Seats short of requests',
  'no-section': 'Requested, no section',
  'request-conflict': 'Request conflicts',
};

export interface CheckInput {
  sections: PlanSection[];
  courses: Map<number, PlanCourse>;
  terms: Map<number, MsTerm>;
  periods: MsPeriod[];
  teachers: Map<number, PlanTeacher>;
  rules: TeacherRules;
  requests: PlanRequestStudent[];
  subjects: Map<number, string>;
}

/** A teacher's rule: their own values, else the school default (lists of subjects and courses are theirs only). */
export function effectiveRule(rules: TeacherRules, staffId: number): TeacherRule {
  const own = rules.teachers[String(staffId)];
  const d = rules.defaults;
  return {
    minSections: own?.minSections ?? d.minSections,
    maxSections: own?.maxSections ?? d.maxSections,
    minFree: own?.minFree ?? d.minFree,
    maxConsecutive: own?.maxConsecutive ?? d.maxConsecutive,
    unavailablePeriods: own?.unavailablePeriods ?? d.unavailablePeriods ?? [],
    subjects: own?.subjects ?? [],
    exclusiveCourses: own?.exclusiveCourses ?? [],
  };
}

export function teacherLabel(t: PlanTeacher | undefined): string {
  return t ? `${t.lastName}, ${t.firstName}` : 'No teacher';
}

/** One department: "Athletics › Football (Lead)". */
export function departmentName(d: StaffDepartment): string {
  return (d.parentTitle ? `${d.parentTitle} › ` : '') + d.title + (d.lead ? ' (Lead)' : '');
}

/** A department filter choice: a department (with its sub-departments) or a sub-department. */
export interface DeptChoice {
  id: number;
  label: string;
  sub: boolean;
}

/** The departments and sub-departments of these teachers, each department followed by its subs. */
export function departmentChoices(teachers: { departments?: StaffDepartment[] }[]): DeptChoice[] {
  const tops = new Map<number, string>();
  const subs = new Map<number, { title: string; parentId: number }>();
  for (const t of teachers)
    for (const d of t.departments ?? []) {
      if (d.parentId && d.parentTitle) {
        tops.set(d.parentId, d.parentTitle);
        subs.set(d.id, { title: d.title, parentId: d.parentId });
      } else tops.set(d.id, d.title);
    }
  const byTitle = (a: [number, string], b: [number, string]) => a[1].localeCompare(b[1]);
  const out: DeptChoice[] = [];
  for (const [id, title] of [...tops].sort(byTitle)) {
    out.push({ id, label: title, sub: false });
    const mine = [...subs].filter(([, s]) => s.parentId === id).map(([sid, s]) => [sid, s.title] as [number, string]);
    for (const [sid, st] of mine.sort(byTitle)) out.push({ id: sid, label: st, sub: true });
  }
  return out;
}

/** In the department filter? A department includes its sub-departments; -1 is "No department". */
export function inDepartment(t: { departments?: StaffDepartment[] } | null | undefined, dept: number): boolean {
  if (!dept) return true;
  const list = t?.departments ?? [];
  if (dept === -1) return list.length === 0;
  return list.some((d) => d.id === dept || d.parentId === dept);
}

/** A teacher's departments, shortest form: sub-department titles only. */
export function departmentsLabel(t: { departments?: StaffDepartment[] } | null | undefined, full = false): string {
  return (t?.departments ?? []).map((d) => (full ? departmentName(d) : d.title + (d.lead ? ' (Lead)' : ''))).join(', ');
}

/** Name and departments: for teacher pickers. */
export function teacherOption(t: PlanTeacher): string {
  const depts = departmentsLabel(t);
  return depts ? `${teacherLabel(t)} — ${depts}` : teacherLabel(t);
}

/** Days shared? Empty days means every day. */
export function daysOverlap(a: string, b: string): boolean {
  if (!a || !b) return true;
  return [...a].some((d) => b.includes(d));
}

export interface Meeting {
  termStart: string;
  termEnd: string;
  periodId: number | null;
  days: string;
}

export function meetingsClash(a: Meeting, b: Meeting): boolean {
  if (!a.periodId || a.periodId !== b.periodId) return false;
  if (a.termStart > b.termEnd || b.termStart > a.termEnd) return false;
  return daysOverlap(a.days, b.days);
}

export function sectionMeeting(s: PlanSection, input: Pick<CheckInput, 'courses' | 'terms'>): Meeting {
  const term = input.terms.get(s.termId);
  return {
    termStart: term?.startDate ?? '',
    termEnd: term?.endDate ?? '',
    periodId: s.periodId,
    days: input.courses.get(s.courseId)?.settings.days ?? '',
  };
}

/**
 * Periods a teacher's free periods and runs are counted over, in bell order:
 * every period of the school, so a period nobody teaches yet counts as free.
 */
export function teachingPeriods(_sections: PlanSection[], periods: MsPeriod[]): MsPeriod[] {
  return periods;
}

/** Do two terms' dates overlap? An unknown term overlaps everything. */
export function termOverlaps(a: MsTerm | undefined, b: MsTerm | undefined): boolean {
  if (!a || !b) return true;
  return a.startDate <= b.endDate && b.startDate <= a.endDate;
}

/**
 * The year's smallest terms, in date order: the quarters, else the semesters,
 * else the full year. A teacher's load is counted within each of them, so a
 * semester or quarter class only takes its period while it runs.
 */
export function termSlices(terms: Map<number, MsTerm>): MsTerm[] {
  const all = [...terms.values()];
  const leaves = all.filter(
    (t) => !all.some((o) => o.id !== t.id && o.startDate >= t.startDate && o.endDate <= t.endDate && (o.startDate > t.startDate || o.endDate < t.endDate)),
  );
  // Two terms with the same dates (a one-semester year): keep one.
  const seen = new Set<string>();
  return leaves
    .sort((a, b) => a.startDate.localeCompare(b.startDate) || a.id - b.id)
    .filter((t) => {
      const key = `${t.startDate}:${t.endDate}`;
      if (seen.has(key)) return false;
      seen.add(key);
      return true;
    });
}

/** A teacher's load within one term slice. */
export interface SliceLoad {
  /** null: the school has no terms. */
  term: MsTerm | null;
  sections: number;
  busy: Set<number>;
  free: number;
  longestRun: number;
}

export interface TeacherLoad {
  /** Sections in all (or the chosen) terms. */
  sections: number;
  /** Fewest and most free periods over the term slices. */
  free: number;
  freeMax: number;
  /** Most sections at once (in one slice). */
  sectionsMax: number;
  longestRun: number;
  slices: SliceLoad[];
}

function sliceLoad(term: MsTerm | null, mine: PlanSection[], teaching: MsPeriod[]): SliceLoad {
  const busy = new Set(mine.map((s) => s.periodId).filter((p): p is number => !!p));
  let run = 0;
  let longest = 0;
  for (const p of teaching) {
    run = busy.has(p.periodId) ? run + 1 : 0;
    longest = Math.max(longest, run);
  }
  return { term, sections: mine.length, busy, free: teaching.filter((p) => !busy.has(p.periodId)).length, longestRun: longest };
}

/**
 * A teacher's load, term slice by term slice (termSlices): a section counts in
 * each slice its term overlaps. within: only the slices of that term (grid filter).
 */
export function teacherLoad(
  staffId: number,
  sections: PlanSection[],
  teaching: MsPeriod[],
  terms: Map<number, MsTerm>,
  within?: MsTerm,
): TeacherLoad {
  const mine = sections.filter((s) => s.teacherId === staffId && (!within || termOverlaps(terms.get(s.termId), within)));
  const slices = termSlices(terms).filter((t) => !within || termOverlaps(t, within));
  const loads = slices.length
    ? slices.map((t) => sliceLoad(t, mine.filter((s) => termOverlaps(terms.get(s.termId), t)), teaching))
    : [sliceLoad(null, mine, teaching)];
  return {
    sections: mine.length,
    free: Math.min(...loads.map((l) => l.free)),
    freeMax: Math.max(...loads.map((l) => l.free)),
    sectionsMax: Math.max(...loads.map((l) => l.sections)),
    longestRun: Math.max(...loads.map((l) => l.longestRun)),
    slices: loads,
  };
}

/** Requirement problems of one teacher, as short texts. Load rules are checked in each term slice. */
export function requirementProblems(
  staffId: number,
  input: CheckInput,
  teaching: MsPeriod[],
): { text: string; sectionIds: number[]; scope: 'section' | 'teacher' }[] {
  const rule = effectiveRule(input.rules, staffId);
  const mine = input.sections.filter((s) => s.teacherId === staffId);
  const load = teacherLoad(staffId, input.sections, teaching, input.terms);
  const out: { text: string; sectionIds: number[]; scope: 'section' | 'teacher' }[] = [];
  const s = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;

  // Same problem in several slices: one entry, "Q1, Q2: …"; no prefix when it is every slice.
  const grouped = new Map<string, SliceLoad[]>();
  if (mine.length > 0) {
    for (const l of load.slices) {
      const texts: string[] = [];
      if (rule.maxSections !== null && l.sections > rule.maxSections) texts.push(`${s(l.sections, 'section')}, more than the maximum of ${rule.maxSections}`);
      if (rule.minSections !== null && l.sections < rule.minSections) texts.push(`${s(l.sections, 'section')}, fewer than the minimum of ${rule.minSections}`);
      if (rule.minFree !== null && l.free < rule.minFree) texts.push(`${s(l.free, 'free period')}, needs at least ${rule.minFree}`);
      if (rule.maxConsecutive !== null && l.longestRun > rule.maxConsecutive) texts.push(`${l.longestRun} periods in a row, more than ${rule.maxConsecutive}`);
      for (const t of texts) grouped.set(t, [...(grouped.get(t) ?? []), l]);
    }
  }
  for (const [text, slices] of grouped) {
    const every = slices.length === load.slices.length;
    const names = slices.map((l) => l.term?.shortName || l.term?.title || '').join(', ');
    const ids = mine.filter((x) => slices.some((l) => !l.term || termOverlaps(input.terms.get(x.termId), l.term))).map((x) => x.id);
    out.push({ text: every || !names ? text : `${names}: ${text}`, sectionIds: ids, scope: 'teacher' });
  }

  const unavailable = new Set(rule.unavailablePeriods ?? []);
  const blocked = mine.filter((s) => s.periodId && unavailable.has(s.periodId));
  if (blocked.length) {
    const names = [...new Set(blocked.map((s) => input.periods.find((p) => p.periodId === s.periodId)?.title ?? ''))].join(', ');
    out.push({ text: `teaches in an unavailable period (${names})`, sectionIds: blocked.map((s) => s.id), scope: 'section' });
  }
  if (rule.subjects && rule.subjects.length) {
    const allowed = new Set(rule.subjects);
    const off = mine.filter((s) => !allowed.has(input.courses.get(s.courseId)?.subjectId ?? 0));
    if (off.length) {
      const names = [...new Set(off.map((s) => input.courses.get(s.courseId)?.title ?? ''))].join(', ');
      out.push({ text: `teaches outside their subjects (${names})`, sectionIds: off.map((s) => s.id), scope: 'section' });
    }
  }
  return out;
}

/** Every check, in order: blockers first. */
export function runChecks(input: CheckInput): Issue[] {
  const issues: Issue[] = [];
  const { sections, courses, teachers, periods } = input;
  const title = (courseId: number) => courses.get(courseId)?.title ?? `Course ${courseId}`;
  const periodTitle = (id: number | null) => periods.find((p) => p.periodId === id)?.title ?? 'No period';

  // Blockers.
  const noTeacher = sections.filter((s) => !s.teacherId);
  if (noTeacher.length)
    issues.push({ level: 'blocker', kind: 'no-teacher', text: `${noTeacher.length} section${noTeacher.length === 1 ? ' has' : 's have'} no teacher`, sectionIds: noTeacher.map((s) => s.id), scope: 'course' });
  const noPeriod = sections.filter((s) => !s.periodId);
  if (noPeriod.length)
    issues.push({ level: 'blocker', kind: 'no-period', text: `${noPeriod.length} section${noPeriod.length === 1 ? ' has' : 's have'} no period`, sectionIds: noPeriod.map((s) => s.id), scope: 'course' });
  const used = [...new Set(sections.map((s) => s.courseId))];
  for (const courseId of used) {
    const c = courses.get(courseId);
    if (c && c.settings.problems.length)
      issues.push({
        level: 'blocker',
        kind: 'settings',
        text: `${c.title}: ${c.settings.problems.join(' ')}`,
        sectionIds: sections.filter((s) => s.courseId === courseId).map((s) => s.id),
        courseId,
        scope: 'section',
      });
  }

  // Teacher double-booked.
  const byTeacher = new Map<number, PlanSection[]>();
  for (const s of sections) if (s.teacherId && s.periodId) byTeacher.set(s.teacherId, [...(byTeacher.get(s.teacherId) ?? []), s]);
  for (const [staffId, list] of byTeacher) {
    for (const periodId of new Set(list.map((s) => s.periodId))) {
      const here = list.filter((s) => s.periodId === periodId);
      const clashing = here.filter((a) => here.some((b) => b !== a && meetingsClash(sectionMeeting(a, input), sectionMeeting(b, input))));
      if (!clashing.length) continue;
      issues.push({
        level: 'warning',
        kind: 'double-booked',
        text: `${teacherLabel(teachers.get(staffId))}: ${periodTitle(periodId)}`,
        detail: clashing.map((x) => `${title(x.courseId)} (${input.terms.get(x.termId)?.shortName ?? ''})`).join(', '),
        sectionIds: clashing.map((x) => x.id),
        teacherId: staffId,
        scope: 'section',
      });
    }
  }

  // Teacher requirements.
  const teaching = teachingPeriods(sections, periods);
  const rulesSet = hasAnyRule(input.rules);
  if (rulesSet) {
    for (const t of teachers.values()) {
      for (const p of requirementProblems(t.staffId, input, teaching))
        issues.push({ level: 'warning', kind: 'requirement', text: `${teacherLabel(t)}: ${p.text}`, sectionIds: p.sectionIds, teacherId: t.staffId, scope: p.scope });
    }
    // Exclusive courses: only that teacher teaches them.
    for (const [key, rule] of Object.entries(input.rules.teachers)) {
      const owner = Number(key);
      for (const courseId of rule.exclusiveCourses ?? []) {
        const others = sections.filter((s) => s.courseId === courseId && s.teacherId && s.teacherId !== owner);
        if (others.length)
          issues.push({
            level: 'warning',
            kind: 'requirement',
            text: `${title(courseId)} is ${teacherLabel(teachers.get(owner))}'s only, but ${others.length} section${others.length === 1 ? ' has' : 's have'} another teacher`,
            sectionIds: others.map((s) => s.id),
            courseId,
            teacherId: owner,
            scope: 'section',
          });
      }
    }
  }

  // Seats against requests, and requested courses without a section.
  for (const c of courses.values()) {
    if (!c.requests) continue;
    const list = sections.filter((s) => s.courseId === c.courseId);
    if (!list.length) {
      issues.push({ level: 'warning', kind: 'no-section', text: `${c.title}: ${c.requests} request${c.requests === 1 ? '' : 's'}, no section`, sectionIds: [], courseId: c.courseId, scope: 'course' });
      continue;
    }
    if (c.settings.seats === null) continue;
    const seats = c.settings.seats * list.length;
    if (seats < c.requests)
      issues.push({
        level: 'warning',
        kind: 'seats',
        text: `${c.title}: ${c.requests} requests, ${seats} seats`,
        detail: `${c.requests - seats} short: ${Math.ceil((c.requests - seats) / Math.max(1, c.settings.seats))} more section(s) of ${c.settings.seats} would cover it`,
        sectionIds: list.map((s) => s.id),
        courseId: c.courseId,
        scope: 'course',
      });
  }

  // Request conflicts: two requested courses whose placed sections all clash.
  const placed = new Map<number, Meeting[]>();
  const placedIds = new Map<number, number[]>();
  for (const s of sections) {
    if (!s.periodId) continue;
    placed.set(s.courseId, [...(placed.get(s.courseId) ?? []), sectionMeeting(s, input)]);
    placedIds.set(s.courseId, [...(placedIds.get(s.courseId) ?? []), s.id]);
  }
  const pairCache = new Map<string, boolean>();
  const allClash = (a: number, b: number) => {
    const key = a < b ? `${a}:${b}` : `${b}:${a}`;
    let v = pairCache.get(key);
    if (v === undefined) {
      const ma = placed.get(a)!;
      const mb = placed.get(b)!;
      v = ma.every((x) => mb.every((y) => meetingsClash(x, y)));
      pairCache.set(key, v);
    }
    return v;
  };
  const conflicts = new Map<string, { a: number; b: number; students: PlanRequestStudent[] }>();
  for (const st of input.requests) {
    const cs = st.courses.filter((c) => placed.has(c));
    for (let i = 0; i < cs.length; i++)
      for (let j = i + 1; j < cs.length; j++) {
        if (!allClash(cs[i], cs[j])) continue;
        const [a, b] = cs[i] < cs[j] ? [cs[i], cs[j]] : [cs[j], cs[i]];
        const key = `${a}:${b}`;
        if (!conflicts.has(key)) conflicts.set(key, { a, b, students: [] });
        conflicts.get(key)!.students.push(st);
      }
  }
  for (const c of [...conflicts.values()].sort((x, y) => y.students.length - x.students.length)) {
    const per = [...new Set((placed.get(c.a) ?? []).map((m) => periodTitle(m.periodId)))].join(', ');
    issues.push({
      level: 'warning',
      kind: 'request-conflict',
      text: `${title(c.a)} + ${title(c.b)}: ${c.students.length} student${c.students.length === 1 ? '' : 's'} can't take both`,
      detail: `Every section of both meets at the same time (${per})`,
      sectionIds: [...(placedIds.get(c.a) ?? []), ...(placedIds.get(c.b) ?? [])],
      students: c.students.map(({ studentId, name, grade }) => ({ studentId, name, grade })),
      scope: 'course',
    });
  }

  return issues;
}

export function hasAnyRule(rules: TeacherRules): boolean {
  const set = (r: TeacherRule) =>
    r.minSections !== null ||
    r.maxSections !== null ||
    r.minFree !== null ||
    r.maxConsecutive !== null ||
    !!r.unavailablePeriods?.length ||
    !!r.subjects?.length ||
    !!r.exclusiveCourses?.length;
  return set(rules.defaults) || Object.values(rules.teachers).some(set);
}
