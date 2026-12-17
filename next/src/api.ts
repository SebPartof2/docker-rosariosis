// Client for the Next plugin API (plugins/Next/api.php).
// Same origin as RosarioSIS: the RosarioSIS session cookie authenticates every call.

const API = '/plugins/Next/api.php';

export interface Session {
  user: {
    staffId: number;
    name: string;
    profile: string;
    title: string | null;
    firstName: string;
    lastName: string;
    username: string;
    email: string | null;
    profileTitle: string | null;
    photo: string | null;
    lastLogin: string | null;
    sections: number;
  };
  school: { id: number; title: string; shortName: string | null } | null;
  syear: number;
  /** School years the user can switch to, latest first. */
  years: number[];
  /** The school's default year (School > Configuration): others are past or future years. */
  currentSyear: number;
  markingPeriod: { id: number; title: string; shortName: string; startDate: string; endDate: string } | null;
  today: string;
  csrfToken: string;
  /** Password step RosarioSIS asks for after sign-in; null when done. */
  firstLogin: FirstLoginStep | null;
  /** The Teacher_MCP plugin is on: Claude connectors page. */
  mcp: boolean;
  /** NEXT_MODE of the deployment: sports shows staff job titles in scheduling. */
  mode?: 'school' | 'sports';
}

export interface FirstLoginStep {
  /** after_install: admin confirming a new installation; password: forced change on first sign-in. */
  mode: 'password' | 'after_install';
  /** zxcvbn score (0-4) the new password needs. */
  minStrength: number;
  /** Words the password must not be built on. */
  userInputs: string[];
}

export interface MarkingPeriod {
  id: number;
  title: string;
  shortName: string;
  startDate: string;
  endDate: string;
}

export interface TcSection {
  coursePeriodId: number;
  periodId: number;
  period: string;
  periodTitle: string;
  courseTitle: string;
  sectionCode: string;
  subject: string;
  room: string | null;
  students?: number;
  attendance?: { taken: boolean } | null;
  gradebook?: { toScore: number } | null;
  meetsOn?: string;
}

export interface TeachingCenter {
  date: string;
  today: string;
  schoolDay: boolean;
  block: string | null;
  rotationDay: number | null;
  markingPeriodId: number | null;
  prevSchoolDay: string | null;
  nextSchoolDay: string | null;
  sections: TcSection[];
  notMeeting: TcSection[];
}

export interface SectionSummary {
  coursePeriodId: number;
  period: string;
  courseTitle: string;
  sectionCode: string;
  room: string | null;
  hasAttendance: boolean;
  hasGradebook: boolean;
}

export interface SectionInfo {
  coursePeriodId: number;
  title: string;
  courseTitle: string;
  sectionCode: string;
  room: string | null;
  hasAttendance: boolean;
  hasGradebook: boolean;
}

export interface AttendanceCode {
  id: number;
  title: string;
  shortName: string;
  stateCode: string;
  default: boolean;
}

export interface AttendanceStudent {
  studentId: number;
  name: string;
  lastName: string;
  firstName: string;
  middleName: string;
  nameSuffix: string;
  grade: string | null;
  codeId: number | null;
  preselectedCodeId: number | null;
  preselectedFrom: 'office' | 'default' | null;
  comment: string;
  office: { codeId: number; shortName: string | null; title: string | null; stateCode: string | null; comment: string | null } | null;
  dailyComment: string | null;
}

export interface Attendance {
  section: SectionInfo;
  date: string;
  today: string;
  periodId: number;
  periods: { id: number; title: string; shortName: string }[];
  categoryId: number;
  categories: { id: number; title: string }[];
  canTake: boolean;
  warnings: string[];
  editable: boolean;
  taken: boolean;
  codes: AttendanceCode[];
  students: AttendanceStudent[];
}

export interface GbGrade {
  points: number | null;
  comment: string;
  submitted?: boolean;
}

export interface GbStudent {
  studentId: number;
  name: string;
  lastName: string;
  firstName: string;
  middleName: string;
  nameSuffix: string;
  grade: string | null;
  activeStart: string | null;
  activeEnd: string | null;
  total: { points: number | null; possible: number | null; percent: number | null; letter: string | null };
  byType: Record<string, number | null>;
  grades: Record<string, GbGrade>;
}

export interface GbAssignment {
  id: number;
  typeId: number;
  title: string;
  points: number;
  assignedDate: string | null;
  dueDate: string | null;
  due: boolean;
  submission: boolean;
  allSections: boolean;
  defaultPoints: string | null;
}

export interface Gradebook {
  section: SectionInfo;
  markingPeriod: MarkingPeriod | null;
  currentMarkingPeriodId: number;
  markingPeriods: MarkingPeriod[];
  today: string;
  editable: boolean;
  canManageAssignments: boolean;
  canFinalGrades: boolean;
  /** Add, edit and delete categories (Grades > Assignments). */
  canManageTypes: boolean;
  /** Turn "Weight grades" on or off (Grades > Configuration, not overridden by administrators). */
  canConfigure: boolean;
  weighted: boolean;
  weightAssignments: boolean;
  showPercent: boolean;
  showLetter: boolean;
  types: GbType[];
  assignments: GbAssignment[];
  students: GbStudent[];
}

export interface GbType {
  id: number;
  title: string;
  color: string | null;
  /** Fraction of the final grade (0.2 = 20%), when set. */
  percent: number | null;
  sortOrder: number | null;
  /** The teacher's own category (others: a co-teacher's, read-only). */
  own: boolean;
  /** Assignments in it, every quarter and section: only an empty category can be deleted. */
  assignments: number;
}

export interface AssignmentTypeInput {
  coursePeriodId: number;
  markingPeriodId: number;
  id: number;
  title: string;
  sortOrder: string;
  color: string;
  percent: string;
}

export interface AssignmentDetail {
  id: number;
  typeId: number;
  title: string;
  points: number;
  defaultPoints: string;
  weight: number | null;
  description: string;
  assignedDate: string | null;
  dueDate: string | null;
  allSections: boolean;
  submission: boolean;
  hasFile: boolean;
  grades: number;
}

export interface AssignmentInput {
  coursePeriodId: number;
  markingPeriodId: number;
  id: number;
  typeId?: number;
  newType?: { title: string; percent: string };
  title: string;
  points: string;
  defaultPoints: string;
  weight?: string;
  description?: string;
  assignedDate: string;
  dueDate: string;
  allSections?: boolean;
  submission: boolean;
}

export interface FinalGradesStudent {
  studentId: number;
  name: string;
  lastName: string;
  firstName: string;
  middleName: string;
  nameSuffix: string;
  grade: string | null;
  gradeId: number | null;
  percent: number | null;
  comment: string;
  calculated: { gradeId: number; percent: number | null } | null;
}

export interface FinalGradesPeriod extends MarkingPeriod {
  type: 'QTR' | 'SEM' | 'FY' | 'PRO';
  postStart: string | null;
  postEnd: string | null;
}

export interface FinalGrades {
  section: SectionInfo;
  markingPeriod: FinalGradesPeriod;
  markingPeriods: FinalGradesPeriod[];
  editable: boolean;
  completed: boolean;
  showPercent: boolean;
  showLetter: boolean;
  grades: { id: number; title: string; gpa: number | null; comment: string | null }[];
  students: FinalGradesStudent[];
}

export interface StudentCard {
  studentId: number;
  name: string;
  firstName: string;
  middleName: string;
  nameSuffix: string;
  lastName: string;
  gradeLevel: string | null;
  grade: string | null;
  photo: string | null;
  enrolled: { start: string | null; end: string | null } | null;
  schedule: { coursePeriodId: number; period: string | null; courseTitle: string; subject: string; sectionCode: string; room: string | null; teacher: string }[];
  contacts:
    | {
        name: string;
        relation: string | null;
        custody: boolean;
        emergency: boolean;
        homePhone: string | null;
        details: { title: string; value: string }[];
      }[]
    | null;
  /** Every graded course of the quarter, any teacher; null without Grades > Student Grades. */
  grades: {
    markingPeriod: { id: number; title: string; shortName: string };
    courses: {
      coursePeriodId: number;
      period: string | null;
      courseTitle: string;
      subject: string;
      sectionCode: string;
      teacher: string;
      mine: boolean;
      percent: number | null;
      letter: string | null;
      posted: { letter: string | null; percent: number | null } | null;
    }[];
  } | null;
  section: {
    coursePeriodId: number;
    courseTitle: string;
    sectionCode: string;
    attendance: { shortName: string; title: string; stateCode: string; count: number }[];
    gradebook: { percent: number | null; letter: string | null } | null;
    missing: number;
  } | null;
  classicUrl: string;
}

export interface Roster {
  section: SectionInfo;
  date: string;
  students: { studentId: number; name: string; grade: string | null }[];
}

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    public body: Record<string, unknown> = {},
  ) {
    super(code);
  }
}

let csrfToken = '';

export function setCsrfToken(token: string) {
  csrfToken = token;
}

let appMode: 'school' | 'sports' = 'school';

/** Remember the deployment's mode (Session.mode). */
export function setAppMode(mode: Session['mode']) {
  appMode = mode === 'sports' ? 'sports' : 'school';
}

/** Sports mode (NEXT_MODE=sports): staff job titles in scheduling. */
export function sportsMode(): boolean {
  return appMode === 'sports';
}

async function request<T>(
  method: 'GET' | 'POST',
  action: string,
  params: Record<string, string | number | undefined> = {},
  body?: unknown,
  endpoint: string = API,
): Promise<T> {
  const qs = new URLSearchParams({ action });
  for (const [k, v] of Object.entries(params)) {
    if (v !== undefined && v !== '') qs.set(k, String(v));
  }
  const res = await fetch(`${endpoint}?${qs}`, {
    method,
    credentials: 'same-origin',
    headers: method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken } : {},
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  let data: Record<string, unknown> = {};
  try {
    data = await res.json();
  } catch {
    throw new ApiError(res.status, 'bad_response');
  }
  if (!res.ok) {
    throw new ApiError(res.status, String(data.error ?? 'error'), data);
  }
  return data as T;
}

// Admin: master schedule ------------------------------------------------------

export interface MsTerm {
  id: number;
  type: 'FY' | 'SEM' | 'QTR' | string;
  title: string;
  shortName: string;
  parentId?: number | null;
  startDate: string;
  endDate: string;
  current?: boolean;
}

export interface MsPeriod {
  periodId: number;
  title: string;
  shortName: string;
  startTime: string | null;
  endTime: string | null;
}

export interface MsTeacher {
  staffId: number;
  title: string | null;
  firstName: string;
  lastName: string;
  email: string | null;
  /** Departments this school year, leads and sub-departments first. */
  departments?: StaffDepartment[];
}

/** A staff member's department or sub-department. */
export interface StaffDepartment {
  id: number;
  title: string;
  /** Set for a sub-department. */
  parentId?: number | null;
  parentTitle: string | null;
  lead: boolean;
}

export interface Department {
  id: number;
  /** Set for a sub-department. */
  parentId: number | null;
  title: string;
  members: { staffId: number; lead: boolean }[];
}

/** A conversation in the inbox. */
export interface MsgThreadSummary {
  id: number;
  subject: string;
  lastMessageAt: string;
  archived: boolean;
  starred: boolean;
  unread: number;
  /** Everyone but the user. */
  participants: MsgPerson[];
  last: { staffId: number; name: string; mine: boolean; body: string } | null;
}

export interface MsgPerson {
  staffId: number;
  name: string;
  profile: string | null;
}

export interface MsgThread {
  id: number;
  subject: string;
  archived: boolean;
  starred: boolean;
  participants: MsgPerson[];
  /** First message the user had not read, before opening it. */
  firstUnreadId: number | null;
  messages: { id: number; staffId: number; name: string; mine: boolean; body: string; createdAt: string }[];
  unread: number;
}

export interface MsgRecipients {
  staff: { staffId: number; name: string; profile: string; departments: string[] }[];
  departments: { id: number; title: string; parentTitle: string | null; members: number }[];
  /** Student message accounts (used through Claude). */
  students: { studentId: number; name: string; grade: string | null }[];
}

/** A student with a messages account; in conversations they are staffId -studentId. */
export interface MsgStudentAccount {
  studentId: number;
  name: string;
  firstName: string;
  lastName: string;
  grade: string | null;
  active: boolean;
  createdAt: string;
  unread: number;
}

export interface DepartmentsPage {
  /** Departments by title, each followed by its sub-departments. */
  departments: Department[];
  staff: { staffId: number; firstName: string; lastName: string; profile: string }[];
  canEdit: boolean;
}

/** Departments > Copy from last year: what it would do. */
export interface DeptCopy {
  from: number;
  to: number;
  canEdit: boolean;
  /** Last year's members missing this year, mapped to this year's account. */
  add: { departmentId: number; department: string; staffId: number; name: string; lead: boolean }[];
  /** Last year's members with no account this year (not rolled). */
  noAccount: { name: string; username: string; department: string }[];
  /** Already in their department this year. */
  already: number;
  /** Members this year whose account is gone (accounts remade by Rollover); cleared. */
  orphaned: number;
}

export interface MsSection {
  coursePeriodId: number;
  courseId: number;
  courseTitle: string;
  courseShortName: string;
  subjectId: number;
  subject: string;
  sectionCode: string;
  title: string;
  room: string | null;
  teacherId: number;
  secondaryTeacherId: number | null;
  totalSeats: number | null;
  filledSeats: number;
  seatsDate: string;
  credits: number | null;
  takesAttendance: boolean;
  hasGrades: boolean;
  genderRestriction: string | null;
  term: MsTerm;
  meetings: { periodId: number; days: string }[];
}

export interface MasterSchedule {
  term: MsTerm;
  terms: MsTerm[];
  periods: MsPeriod[];
  subjects: { subjectId: number; title: string }[];
  teachers: MsTeacher[];
  sections: MsSection[];
  today: string;
}

export interface MasterSection {
  section: MsSection;
  teachers: MsTeacher[];
  periods: MsPeriod[];
  students: { studentId: number; firstName: string; middleName: string; lastName: string; nameSuffix: string; grade: string; startDate: string }[];
  canSeeStudents: boolean;
  classicUrl: string;
}

// Admin: section planning -------------------------------------------------------

export interface PlanLock {
  staffId: number;
  name: string;
  at: string;
  /** This editor (lock token) holds it. */
  mine: boolean;
}

export interface PlanSummary {
  id: number;
  title: string;
  notes: string;
  status: 'draft' | 'loaded';
  sections: number;
  createdBy: string | null;
  createdAt: string;
  updatedAt: string;
  loadedBy: string | null;
  loadedAt: string | null;
  loadSummary: { create: number; update: number; delete: number; kept: number; renamed: number } | null;
  lock: PlanLock | null;
}

export interface CourseExpressStatus {
  active: boolean;
  defaultsSet: boolean;
  problems: string[];
}

export interface PlanCourseSettings {
  seats: number | null;
  days: string;
  attendance: boolean;
  gradeScale: string | null;
  calendar: string | null;
  classRank: boolean;
  honorRoll: boolean;
  /** Course Express override sets applied. */
  sets: string[];
  problems: string[];
}

export interface PlanCourse {
  courseId: number;
  title: string;
  shortName: string;
  subjectId: number;
  credits: number | null;
  requests: number;
  liveSections: number;
  settings: PlanCourseSettings;
}

export interface PlanTeacher {
  staffId: number;
  title: string | null;
  firstName: string;
  lastName: string;
  /** Departments this school year, leads and sub-departments first. */
  departments?: StaffDepartment[];
}

export interface PlanSection {
  id: number;
  courseId: number;
  termId: number;
  periodId: number | null;
  teacherId: number | null;
  deleted?: boolean;
}

export interface PlanRequestStudent {
  studentId: number;
  name: string;
  grade: string;
  courses: number[];
}

export interface TeacherRule {
  minSections: number | null;
  maxSections: number | null;
  minFree: number | null;
  maxConsecutive: number | null;
  unavailablePeriods: number[] | null;
  subjects: number[] | null;
  exclusiveCourses: number[] | null;
}

export interface TeacherRules {
  defaults: TeacherRule;
  teachers: Record<string, TeacherRule>;
}

export interface PlanData {
  plan: PlanSummary;
  canEdit: boolean;
  courseExpress: CourseExpressStatus;
  terms: MsTerm[];
  periods: MsPeriod[];
  subjects: { subjectId: number; title: string }[];
  teachers: PlanTeacher[];
  courses: PlanCourse[];
  sections: PlanSection[];
  requests: PlanRequestStudent[];
  rules: TeacherRules;
}

export type PlanOp =
  | { op: 'create'; key: string; courseId: number; termId: number; periodId: number | null; teacherId: number | null }
  | { op: 'update'; sectionId: number; courseId?: number; termId?: number; periodId?: number | null; teacherId?: number | null }
  | { op: 'delete' | 'restore'; sectionId: number };

export interface PlanPreviewSection {
  coursePeriodId?: number;
  planSectionId?: number;
  courseTitle: string;
  term: string;
  title?: string;
  teacher: string;
  period?: string;
  students?: number;
  changes?: string[];
  protected?: string[];
}

export interface PlanPreview {
  plan: PlanSummary;
  canEdit: boolean;
  liveSections: number;
  blockers: { text: string; sectionIds: number[] }[];
  counts: { create: number; update: number; delete: number; kept: number };
  create: PlanPreviewSection[];
  update: PlanPreviewSection[];
  delete: PlanPreviewSection[];
  kept: PlanPreviewSection[];
  losing: { studentId: number; name: string; grade: string; courses: string[] }[];
  clashes: { studentId: number; name: string; grade: string; a: string; b: string; period: string }[];
  settings: (PlanCourseSettings & { courseId: number; courseTitle: string })[];
}

export interface TeacherRulesPage {
  rules: TeacherRules;
  teachers: PlanTeacher[];
  periods: MsPeriod[];
  subjects: { subjectId: number; title: string }[];
  courses: { courseId: number; title: string; subjectId: number }[];
  canEdit: boolean;
}

export interface SectionOptions {
  canEdit: boolean;
  courseExpress: CourseExpressStatus;
  courses: PlanCourse[];
  teachers: PlanTeacher[];
  rules: TeacherRules;
}

// Admin: Quick Swap ---------------------------------------------------------------

export interface SwapSection {
  coursePeriodId: number;
  courseId: number;
  courseTitle: string;
  subject: string;
  sectionCode: string;
  room: string | null;
  teacher: string;
  meetings: { periodId: number; period: string; days: string }[];
  term: { id: number; title: string; shortName: string; startDate: string; endDate: string };
}

export interface SwapStudent {
  student: { studentId: number; name: string; lastFirst: string; grade: string | null; active: boolean; photo: string | null };
  today: string;
  canEdit: boolean;
  periods: { periodId: number; title: string; shortName: string }[];
  /** Classes running today or later; start/end are the student's dates in them. */
  classes: (SwapSection & { start: string; end: string | null })[];
}

export interface SwapOption extends SwapSection {
  seats: { filled: number; total: number } | null;
  full: boolean;
  sameCourse: boolean;
  /** Same subject as the class being swapped (another course). */
  sameSubject: boolean;
  /** The student's other classes that meet at the same time. */
  conflicts: string[];
  /** Already in this section. */
  scheduled: boolean;
  /** Already taking this course in another section. */
  inCourse: boolean;
}

export interface SwapOptions {
  from: SwapSection;
  date: string;
  /** Last day in the old section. */
  dropDate: string;
  /** The old class starts on or after the switch date: removed instead of dropped. */
  removesOld: boolean;
  /** Enrolled in the school on the switch date. */
  enrolled: boolean;
  options: SwapOption[];
}

// Admin: students ---------------------------------------------------------------

export interface StudentListItem {
  studentId: number;
  firstName: string;
  middleName: string;
  lastName: string;
  nameSuffix: string;
  grade: string | null;
  /** Enrolled on the (sim) date. */
  active: boolean;
  start: string | null;
  end: string | null;
  photo: string | null;
}

export interface StudentSearch {
  /** Matches in all; students holds at most limit of them. */
  total: number;
  limit: number;
  gradeLevels: { id: number; title: string; shortName: string }[];
  students: StudentListItem[];
}

export interface StudentContact {
  name: string;
  relation: string | null;
  custody: boolean;
  emergency: boolean;
  homePhone: string | null;
  details: { title: string; value: string }[];
}

export interface StudentClass {
  coursePeriodId: number;
  courseTitle: string;
  subject: string;
  sectionCode: string;
  room: string | null;
  teacher: string;
  teacherShort: string;
  graded: boolean;
  meetings: { period: string; periodTitle: string; days: string }[];
  term: { id: number; title: string; shortName: string; type: string; startDate: string; endDate: string } | null;
  /** Dates the student is in the class. */
  start: string | null;
  end: string | null;
}

export interface StudentProfile {
  studentId: number;
  firstName: string;
  middleName: string;
  lastName: string;
  nameSuffix: string;
  gradeLevel: string | null;
  grade: string | null;
  active: boolean;
  photo: string | null;
  username: string | null;
  lastLogin: string | null;
  /** Null without the General Info tab. */
  enrollment: { start: string | null; end: string | null; enrollmentCode: string | null; dropCode: string | null; calendar: string | null } | null;
  /** Student field categories (General Info, Medical, ...); values are text, dates ISO, null when empty. */
  categories: { id: number; title: string; fields: { id: number; title: string; type: string; value: string | null }[] }[];
  addresses:
    | {
        address: string | null;
        city: string | null;
        state: string | null;
        zip: string | null;
        phone: string | null;
        mailing: { address: string | null; city: string | null; state: string | null; zip: string | null } | null;
        residence: boolean;
        mailingAddress: boolean;
        busPickup: boolean;
        busDropoff: boolean;
      }[]
    | null;
  contacts: StudentContact[] | null;
  /** Every class of the year, dropped ones included; null without Scheduling > Schedule. */
  schedule: StudentClass[] | null;
  canGrades: boolean;
  today: string;
  classicUrl: string;
}

export interface PostedGrade {
  letter: string | null;
  percent: number | null;
}

export interface StudentGrades {
  markingPeriod: { id: number; title: string; shortName: string };
  markingPeriods: MarkingPeriod[];
  currentMarkingPeriodId: number;
  showPercent: boolean;
  showLetter: boolean;
  courses: {
    coursePeriodId: number;
    period: string;
    courseTitle: string;
    subject: string;
    sectionCode: string;
    teacher: string;
    /** Grade book total now. */
    percent: number | null;
    letter: string | null;
    /** Quarter grade on the report card. */
    posted: PostedGrade | null;
  }[];
  reportCard: {
    markingPeriods: { id: number; title: string; shortName: string; type: string }[];
    courses: { coursePeriodId: number | null; courseTitle: string; teacher: string; grades: Record<string, PostedGrade & { comment: string }> }[];
  };
}

export interface StudentCourseBreakdown {
  coursePeriodId: number;
  courseTitle: string;
  sectionCode: string;
  teacher: string;
  markingPeriodId: number;
  /** Categories weighted (the teacher's Grades > Configuration). */
  weighted: boolean;
  weightAssignments: boolean;
  showPercent: boolean;
  showLetter: boolean;
  total: { percent: number | null; letter: string | null; points: { earned: number; possible: number } | null };
  types: {
    id: number;
    title: string;
    color: string | null;
    /** Share of the grade, 0-1. */
    weight: number | null;
    percent: number | null;
    points: { earned: number; possible: number } | null;
  }[];
  assignments: {
    id: number;
    typeId: number;
    title: string;
    possible: number;
    weight: number | null;
    assignedDate: string | null;
    dueDate: string | null;
    /** -1: excused. */
    points: number | null;
    letter: string | null;
    comment: string;
    /** missing: due with no grade, counts as 0. */
    status: 'graded' | 'excused' | 'missing' | 'upcoming';
  }[];
}

// Admin: on track ---------------------------------------------------------------

export interface OnTrackClass {
  coursePeriodId: number;
  period: string | null;
  courseTitle: string;
  subject: string;
  sectionCode: string;
  teacher: string;
  teacherShort: string;
  /** posted: report card grade; gradebook: the teacher's grade book now; null: no grade yet. */
  source: 'posted' | 'gradebook' | null;
  letter: string | null;
  percent: number | null;
  gpa: number | null;
  /** The grade earns no credit (GPA value 0 or below the scale's minimum passing grade). */
  failing: boolean;
  /** Due assignments with no grade (counted as 0). */
  missing: number;
}

export interface OnTrackStudent {
  studentId: number;
  firstName: string;
  middleName: string;
  lastName: string;
  nameSuffix: string;
  /** Mean of the classes' percents. */
  average: number | null;
  gpa: number | null;
  graded: number;
  failing: number;
  missing: number;
  classes: OnTrackClass[];
}

export interface OnTrackGradeLevel {
  id: number;
  title: string;
  shortName: string;
  students: number;
  /** 8th or 12th. */
  key: boolean;
  number: number | null;
}

export interface OnTrack {
  gradeLevels: OnTrackGradeLevel[];
  gradeLevel: OnTrackGradeLevel | null;
  markingPeriod: MarkingPeriod;
  markingPeriods: MarkingPeriod[];
  currentMarkingPeriodId: number;
  showPercent: boolean;
  showLetter: boolean;
  students: OnTrackStudent[];
}

export const api = {
  session: () => request<Session>('GET', 'session'),
  /** Switch school year: RosarioSIS shares the session, so it switches too. */
  switchYear: (syear: number) => request<Session>('POST', 'context', {}, { syear }),
  teachingCenter: (date?: string) => request<TeachingCenter>('GET', 'teaching-center', { date }),
  sections: () => request<{ sections: SectionSummary[] }>('GET', 'sections'),
  attendance: (cp: number, date?: string, period?: number, category?: number) =>
    request<Attendance>('GET', 'attendance', { cp, date, period, category }),
  saveAttendance: (body: {
    coursePeriodId: number;
    date: string;
    periodId: number;
    categoryId: number;
    entries: { studentId: number; codeId: number; comment: string }[];
  }) => request<Attendance>('POST', 'attendance', {}, body),
  gradebook: (cp: number, mp?: number) => request<Gradebook>('GET', 'gradebook', { cp, mp }),
  saveGrades: (body: {
    coursePeriodId: number;
    markingPeriodId: number;
    grades: { studentId: number; assignmentId: number; points?: string; comment?: string }[];
  }) => request<Gradebook>('POST', 'gradebook', {}, body),
  assignment: (cp: number, mp: number, id: number) => request<{ assignment: AssignmentDetail }>('GET', 'assignment', { cp, mp, id }),
  saveAssignmentType: (body: AssignmentTypeInput) => request<{ typeId: number; gradebook: Gradebook }>('POST', 'assignment-type', {}, body),
  deleteAssignmentType: (coursePeriodId: number, markingPeriodId: number, id: number) =>
    request<Gradebook>('POST', 'assignment-type-delete', {}, { coursePeriodId, markingPeriodId, id }),
  saveGradebookWeight: (coursePeriodId: number, markingPeriodId: number, weighted: boolean) =>
    request<Gradebook>('POST', 'gradebook-weight', {}, { coursePeriodId, markingPeriodId, weighted }),
  saveAssignment: (body: AssignmentInput) => request<{ assignmentId: number; gradebook: Gradebook }>('POST', 'assignment', {}, body),
  deleteAssignment: (body: { coursePeriodId: number; markingPeriodId: number; id: number }) =>
    request<Gradebook>('POST', 'assignment-delete', {}, body),
  finalGrades: (cp: number, mp?: number) => request<FinalGrades>('GET', 'final-grades', { cp, mp }),
  saveFinalGrades: (body: {
    coursePeriodId: number;
    markingPeriodId: number;
    grades: { studentId: number; gradeId?: number | null; percent?: string; comment?: string }[];
  }) => request<FinalGrades>('POST', 'final-grades', {}, body),
  student: (id: number, cp?: number) => request<StudentCard>('GET', 'student', { id, cp }),
  roster: (cp: number) => request<Roster>('GET', 'roster', { cp }),
  firstLogin: (password: string) => request<Session>('POST', 'first-login', {}, { password }),
  masterSchedule: (mp?: number) => request<MasterSchedule>('GET', 'master-schedule', { mp }),
  masterSection: (cp: number, mp?: number) => request<MasterSection>('GET', 'master-section', { cp, mp }),
  students: (q: string, grade?: number, inactive?: boolean) =>
    request<StudentSearch>('GET', 'students', { q, grade, inactive: inactive ? 1 : undefined }),
  quickSwapStudent: (id: number) => request<SwapStudent>('GET', 'quick-swap-student', { id }),
  quickSwapOptions: (student: number, cp: number, period: number, date: string) =>
    request<SwapOptions>('GET', 'quick-swap-options', { student, cp, period, date }),
  quickSwap: (body: { studentId: number; fromCoursePeriodId: number; toCoursePeriodId: number; periodId: number; date: string }) =>
    request<{ ok: true; dropDate: string; removedOld: boolean; requestRemoved: boolean; requestAdded: boolean }>('POST', 'quick-swap', {}, body),
  rollUsers: () => request<RollUsers>('GET', 'roll-users'),
  rollUsersApply: (body: { staffIds: number[]; updateIds: number[]; departments: boolean }) =>
    request<RollUsers & { rolled: number; updated: number }>('POST', 'roll-users-apply', {}, body),
  board: (period?: number, date?: string) => request<Board>('GET', 'board', { period, date }),
  boardMove: (body: { periodId: number; date: string; moves: BoardMove[] }) =>
    request<{ ok: true; moved: number }>('POST', 'board-move', {}, body),
  studentProfile: (id: number) => request<StudentProfile>('GET', 'student-profile', { id }),
  studentGrades: (id: number, mp?: number) => request<StudentGrades>('GET', 'student-grades', { id, mp }),
  studentCourse: (id: number, cp: number, mp: number) => request<StudentCourseBreakdown>('GET', 'student-course', { id, cp, mp }),
  onTrack: (grade?: number, mp?: number) => request<OnTrack>('GET', 'on-track', { grade, mp }),
  plans: () => request<{ plans: PlanSummary[]; syear: number; canEdit: boolean; courseExpress: CourseExpressStatus; liveSections: number }>('GET', 'plans'),
  planCreate: (title: string, notes: string) => request<{ id: number }>('POST', 'plan-create', {}, { title, notes }),
  planRename: (id: number, title: string, notes: string) => request<{ plan: PlanSummary }>('POST', 'plan-rename', {}, { id, title, notes }),
  planDelete: (id: number, token?: string) => request<{ deleted: boolean }>('POST', 'plan-delete', {}, { id, token }),
  plan: (id: number, token?: string) => request<PlanData>('GET', 'plan', { id, token }),
  /** previous: this tab's token before a reload, so the old page's lock passes to the new one. */
  planLock: (id: number, token: string, takeover = false, previous?: string) =>
    request<{ plan: PlanSummary }>('POST', 'plan-lock', {}, { id, token, takeover, previous }),
  planHeartbeat: (id: number, token: string) => request<{ plan: PlanSummary }>('POST', 'plan-heartbeat', {}, { id, token }),
  planSections: (id: number, token: string, ops: PlanOp[]) =>
    request<{ created: Record<string, number>; sections: PlanSection[]; plan: PlanSummary }>('POST', 'plan-sections', {}, { id, token, ops }),
  planPreview: (id: number, token?: string) => request<PlanPreview>('GET', 'plan-preview', { id, token }),
  planLoad: (id: number, token: string) =>
    request<{ loaded: boolean; summary: { create: number; update: number; delete: number; kept: number; renamed: number } }>('POST', 'plan-load', {}, { id, token }),
  teacherRules: () => request<TeacherRulesPage>('GET', 'teacher-rules'),
  saveTeacherRule: (staffId: number, rule: Partial<TeacherRule> & { remove?: boolean }) =>
    request<{ rules: TeacherRules }>('POST', 'teacher-rules', {}, { staffId, ...rule }),
  messages: (box: 'inbox' | 'starred' | 'sent' | 'archived' | 'all', q: string) =>
    request<{ threads: MsgThreadSummary[]; unread: number }>('GET', 'messages', { box, ...(q ? { q } : {}) }),
  messageThread: (id: number) => request<MsgThread>('GET', 'message-thread', { id }),
  messageSend: (body: { threadId: number; body: string } | { subject: string; staffIds: number[]; departmentIds: number[]; studentIds?: number[]; accountIds?: number[]; body: string }) =>
    request<MsgThread>('POST', 'message-send', {}, body),
  /** A student's teachers (this year), to write to them all. */
  messageStudentTeachers: (id: number) =>
    request<{ studentId: number; name: string; teachers: { staffId: number; name: string }[] }>('GET', 'message-student-teachers', { id }),
  /** Which of these numbers are students the user may open. */
  messageStudents: (ids: number[]) => request<{ students: { studentId: number; name: string }[] }>('GET', 'message-students', { ids: ids.join(',') }),
  messageStar: (threadId: number, starred: boolean) =>
    request<{ threadId: number; starred: boolean }>('POST', 'message-star', {}, { threadId, starred }),
  messageArchive: (threadId: number, archived: boolean) =>
    request<{ threadId: number; archived: boolean; unread: number }>('POST', 'message-archive', {}, { threadId, archived }),
  messageRecipients: () => request<MsgRecipients>('GET', 'message-recipients'),
  messageAccounts: () => request<{ accounts: MsgStudentAccount[] }>('GET', 'message-accounts'),
  messageAccount: (body: { studentId: number; remove?: boolean }) => request<{ accounts: MsgStudentAccount[] }>('POST', 'message-account', {}, body),
  messageUnread: () => request<{ unread: number; interventions: number }>('GET', 'message-unread'),
  departments: () => request<DepartmentsPage>('GET', 'departments'),
  departmentSave: (body: { id?: number; parentId?: number | null; title: string }) => request<DepartmentsPage>('POST', 'department-save', {}, body),
  departmentDelete: (id: number) => request<DepartmentsPage>('POST', 'department-delete', {}, { id }),
  departmentMember: (body: { departmentId: number; staffId: number; member: boolean; lead: boolean }) =>
    request<DepartmentsPage>('POST', 'department-member', {}, body),
  departmentCopy: () => request<DeptCopy>('GET', 'department-copy'),
  departmentCopyApply: () => request<{ added: number; removed: number; page: DepartmentsPage }>('POST', 'department-copy-apply', {}, {}),
  sectionOptions: () => request<SectionOptions>('GET', 'section-options'),
  sectionCreate: (body: { courseId: number; termId: number; periodId: number; teacherId: number }) =>
    request<{ coursePeriodId: number; title: string }>('POST', 'section-create', {}, body),
};

let unlocking: Promise<unknown> = Promise.resolve();

/** Resolves once the last lock release sent on leaving an editor is done (the plans list waits for it). */
export function planUnlocked(): Promise<unknown> {
  return unlocking;
}

/** Release a plan's editing lock while the page goes away (survives unload). */
export function planUnlockOnExit(id: number, token: string) {
  try {
    unlocking = fetch(`${API}?action=plan-unlock`, {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ id, token }),
    }).catch(() => undefined);
  } catch {
    // The lock expires on its own.
  }
}

/**
 * Sign in through RosarioSIS's own login form (index.php), so Next and the
 * classic screens share one session. RosarioSIS answers a good login with a
 * redirect and a bad one with its login page (200).
 */
export async function signIn(username: string, password: string): Promise<boolean> {
  // Opens the RosarioSIS session (cookie) the login form needs.
  await fetch('/index.php', { credentials: 'same-origin' });
  const form = new URLSearchParams({ USERNAME: username, PASSWORD: password });
  const res = await fetch('/index.php', {
    method: 'POST',
    credentials: 'same-origin',
    body: form,
    redirect: 'manual',
  });
  return res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400);
}

export async function signOut(): Promise<void> {
  await fetch(`/index.php?modfunc=logout&token=${encodeURIComponent(csrfToken)}`, {
    credentials: 'same-origin',
    redirect: 'manual',
  });
}

/** Link to a classic RosarioSIS program. */
export function classicUrl(program: string, params: Record<string, string | number> = {}): string {
  const qs = new URLSearchParams({ modname: program });
  for (const [k, v] of Object.entries(params)) qs.set(k, String(v));
  return `/Modules.php?${qs}`;
}

// Claude connectors (plugins/Teacher_MCP/api.php) ----------------------------

const MCP_API = '/plugins/Teacher_MCP/api.php';

export interface Connector {
  id: number;
  title: string;
  clientId: string;
  teachers: { id: number; name: string }[];
  canGrades: boolean;
  canAttendance: boolean;
  canMessages: boolean;
  /** Course request tools (administrators' connectors), run as the owner. */
  canRequests: boolean;
  /** Student profile and grade tools (administrators' connectors), run as the owner. */
  canStudents: boolean;
  /** Office absence tools (administrators' connectors), run as the owner. */
  canOfficeAttendance: boolean;
  createdAt: string;
  lastUsedAt: string | null;
  /** Claude holds a valid token. */
  connected: boolean;
  /** False after rollover or when the owner's profile changed. */
  usable: boolean;
}

export interface Connectors {
  serverUrl: string;
  callbackUrl: string;
  /** Administrators pick the teachers; a teacher's connector is for themselves. */
  chooseTeachers: boolean;
  teachers: { id: number; name: string }[];
  connectors: Connector[];
}

export interface ConnectorInput {
  id?: number;
  title: string;
  teacherIds: number[];
  canGrades: boolean;
  canAttendance: boolean;
  canMessages: boolean;
  canRequests: boolean;
  canStudents: boolean;
  canOfficeAttendance: boolean;
}

/** Answer of a change that makes a client secret (shown once). */
export type ConnectorsWithSecret = Connectors & { id: number; clientSecret: string | null };

export const mcpApi = {
  list: () => request<Connectors>('GET', 'connectors', {}, undefined, MCP_API),
  save: (body: ConnectorInput) => request<ConnectorsWithSecret>('POST', 'connector', {}, body, MCP_API),
  newSecret: (id: number) => request<ConnectorsWithSecret>('POST', 'connector-secret', {}, { id }, MCP_API),
  disconnect: (id: number) => request<Connectors>('POST', 'connector-disconnect', {}, { id }, MCP_API),
  remove: (id: number) => request<Connectors>('POST', 'connector-delete', {}, { id }, MCP_API),
};

// ---------------------------------------------------------------------------
// Graduation requirements (admins, per school)
// ---------------------------------------------------------------------------

export interface GradGroup {
  id: number;
  title: string;
  /** Matches the Credit Category of grades typed in Edit Report Card Grades (10 characters). */
  code: string;
}

export interface GradTag {
  id: number;
  title: string;
}

export interface GradSub {
  id?: string;
  title: string;
  credits: number;
  tagIds: number[];
}

export type GradRequirementKind = 'groups' | 'tags' | 'electives';

export interface GradRequirement {
  id?: string;
  title: string;
  /** groups: courses of its credit groups; tags: courses with one of its tags; electives: what is left. */
  kind: GradRequirementKind;
  credits: number;
  groupIds: number[];
  tagIds: number[];
  subs: GradSub[];
}

export interface GradGradeLevel {
  id: number;
  title: string;
  shortName: string;
}

/** Status by grade level: on track before the final year means credits on pace. */
export interface GradPaceSettings {
  /** null: the school's last grade level. */
  finalGradeId: number | null;
  years: number;
  /** Credits expected by the end of a grade (grade level ID); missing: an even share per year. */
  checkpoints: Record<string, number>;
}

/** Where a student is in a plan. */
export interface GradPace {
  year: number;
  years: number;
  final: boolean;
  gradeId: number | null;
  grade: string | null;
  finalGrade: string | null;
  /** Credits expected by the end of this year (null in the final year). */
  expected: number | null;
}

export interface GradPlan {
  id: number;
  title: string;
  description: string;
  totalCredits: number;
  requirements: GradRequirement[];
  pace: GradPaceSettings;
  students: number;
  updatedAt: string | null;
}

export interface GradPlanSummary {
  id: number;
  title: string;
  description: string;
  totalCredits: number;
  requirements: number;
  students: number;
}

export interface GradCourse {
  courseId: number;
  title: string;
  shortName: string;
  subjectId: number;
  credits: number | null;
  sections: number;
  groupId: number | null;
  tagIds: number[];
  repeatable: boolean;
  /** Has settings, its own or another year's. */
  mapped: boolean;
  /** Settings taken from the same course in another year. */
  inherited: boolean;
}

export interface GradSetup {
  groups: GradGroup[];
  tags: GradTag[];
  plans: GradPlanSummary[];
  subjects: { id: number; title: string }[];
  gradeLevels: GradGradeLevel[];
  courses: GradCourse[];
  canSetup: boolean;
  canAssign: boolean;
}

export interface GradCourseInput {
  courseId: number;
  groupId: number | null;
  tagIds: number[];
  repeatable: boolean;
  inherit?: boolean;
}

export type GradStatus = 'complete' | 'on_track' | 'behind' | 'no_plan';

export interface GradStudentRow {
  studentId: number;
  firstName: string;
  middleName: string;
  lastName: string;
  nameSuffix: string;
  grade: string | null;
  planId: number | null;
  earned: number;
  inProgress: number;
  required: number | null;
  status: GradStatus;
  short: string[];
  pace: GradPace | null;
}

export interface GradStudents {
  gradeLevels: { id: number; title: string; shortName: string }[];
  plans: { id: number; title: string; totalCredits: number }[];
  students: GradStudentRow[];
  canAssign: boolean;
}

/** One course (a section, or an older course) of the student, its credits counted once. */
export interface GradAuditCourse {
  key: string;
  courseTitle: string;
  syear: number;
  otherSchool: boolean;
  term: string;
  letter: string | null;
  earned: number;
  attempted: number;
  inProgress: number;
  current: boolean;
  /** Requested in Scheduling > Requests, not scheduled yet: its credits are in progress. */
  requested?: boolean;
  groupId: number | null;
  tagIds: number[];
  repeatable: boolean;
  /** course: the course's settings; title: a course of the same title; category: Credit Category; none: no group. */
  source: 'course' | 'title' | 'category' | 'none';
  state: 'earned' | 'in_progress' | 'failed' | 'repeat';
  countedEarned: number;
  countedInProgress: number;
}

export interface GradItem {
  key: string;
  earned: number;
  inProgress: number;
}

/** not_yet: short, before the plan's final year. */
export type GradPartStatus = 'met' | 'in_progress' | 'short' | 'not_yet';

export interface GradAuditSub {
  id: string;
  title: string;
  credits: number;
  tagIds: number[];
  earned: number;
  inProgress: number;
  needed: number;
  status: GradPartStatus;
  items: GradItem[];
}

export interface GradAuditRequirement extends Omit<GradAuditSub, 'tagIds'> {
  kind: GradRequirementKind;
  groupIds: number[];
  tagIds: number[];
  subs: GradAuditSub[];
}

export interface GradAudit {
  studentId: number;
  assignedPlanId: number | null;
  plan: { id: number; title: string; description: string; totalCredits: number } | null;
  /** Checked against a plan other than the student's own. */
  whatIf: boolean;
  plans: { id: number; title: string; totalCredits: number }[];
  groups: GradGroup[];
  tags: GradTag[];
  courses: GradAuditCourse[];
  audit: {
    required: number;
    earned: number;
    inProgress: number;
    needed: number;
    status: Exclude<GradStatus, 'no_plan'>;
    /** Not covered even if every current class is passed. */
    short: string[];
    pace: GradPace;
    requirements: GradAuditRequirement[];
    /** Credits beyond every requirement: they count toward the total only. */
    extra: GradItem[];
  } | null;
  today: string;
  canAssign: boolean;
  canSetup: boolean;
}

/** Rolling / Retention Options of the student's enrollment. */
export type GradOutcome = 'next_grade' | 'retain' | 'do_not_enroll' | 'other_school' | 'not_set';

export interface GradReportStudent {
  studentId: number;
  firstName: string;
  middleName: string;
  lastName: string;
  nameSuffix: string;
  outcome: GradOutcome;
  /** Title of the school, for other_school. */
  nextSchool: string | null;
  /** 8th grade: next grade (here or another school); 12th grade: do not enroll. */
  graduating: boolean;
  /** Cumulative GPA, weighted by credits, on the school's reporting scale. */
  gpa: number | null;
  unweightedGpa: number | null;
  /** Weighted GPA of the class rank courses. */
  rankGpa: number | null;
  rank: number | null;
  earned: number;
  inProgress: number;
  required: number | null;
  status: GradStatus;
  planId: number | null;
}

/** Graduation report of the 8th or 12th grade class. */
export interface GradReport {
  title: string;
  syear: number;
  yearTitle: string;
  gradeLevels: { id: number; title: string; kind: 'promotion' | 'graduation' }[];
  grade: { id: number; title: string; kind: 'promotion' | 'graduation' } | null;
  asOf?: string;
  gpaScale?: number;
  /** Students with a class rank. */
  classSize?: number;
  plans?: { id: number; title: string }[];
  students: GradReportStudent[];
}

export const gradApi = {
  report: (grade?: number) => request<GradReport>('GET', 'grad-report', { grade }),
  setup: () => request<GradSetup>('GET', 'grad-setup'),
  saveLists: (body: { groups?: Omit<GradGroup, 'id'>[] | GradGroup[]; tags?: Omit<GradTag, 'id'>[] | GradTag[] }) =>
    request<GradSetup>('POST', 'grad-lists', {}, body),
  saveCourses: (courses: GradCourseInput[]) => request<GradSetup>('POST', 'grad-courses', {}, { courses }),
  plan: (id: number) => request<{ plan: GradPlan; groups: GradGroup[]; tags: GradTag[]; gradeLevels: GradGradeLevel[]; canSetup: boolean }>('GET', 'grad-plan', { id }),
  savePlan: (body: { id?: number; title: string; description: string; totalCredits: number; requirements: GradRequirement[]; pace: GradPaceSettings }) =>
    request<{ plan: GradPlan }>('POST', 'grad-plan', {}, body),
  deletePlan: (id: number) => request<{ deleted: boolean; students: number }>('POST', 'grad-plan-delete', {}, { id }),
  students: (grade?: number, plan?: number, q?: string) => request<GradStudents>('GET', 'grad-students', { grade, plan, q }),
  assign: (studentIds: number[], planId: number | null) =>
    request<{ assigned: number; planId: number | null }>('POST', 'grad-assign', {}, { studentIds, planId }),
  audit: (id: number, plan?: number) => request<GradAudit>('GET', 'grad-audit', { id, plan }),
};

// ---------------------------------------------------------------------------
// Interventions
// ---------------------------------------------------------------------------

export type IvStaff = { staffId: number; firstName: string; lastName: string; profile: string };

export interface IvListItem {
  id: number;
  studentId: number;
  name: string;
  grade: string;
  startDate: string;
  status: 'open' | 'closed';
  closedAt: string | null;
  caseManager: string | null;
  intervenists: number;
  notes: number;
  lastNoteAt: string | null;
  lastNoteBy: string | null;
  unread: number;
}

export interface IvList {
  canManage: boolean;
  staff: IvStaff[];
  today: string;
  interventions: IvListItem[];
}

export interface IvMember {
  staffId: number;
  name: string;
  lastName: string;
  role: string;
  caseManager: boolean;
  intervenist: boolean;
  addedAt: string | null;
  addedBy: string | null;
  classes: { period: string; courseTitle: string }[];
}

export interface Intervention {
  id: number;
  status: 'open' | 'closed';
  startDate: string;
  createdAt: string;
  closedAt: string | null;
  closedBy: string | null;
  student: { studentId: number; name: string; firstName: string; lastName: string; grade: string; photo: string | null; program: string | null; position: string | null };
  caseManager: { staffId: number; name: string };
  dorm: string | null;
  da: string | null;
  ohana: string | null;
  team: IvMember[];
  accommodations: { id: number; body: string; by: string; createdAt: string }[];
  notes: { id: number; body: string; staffId: number; by: string; role: string; createdAt: string }[];
  can: { note: boolean; accommodations: boolean; manage: boolean };
  staff: IvStaff[];
}

export type IvGrades = StudentGrades & { average: { percent: number | null; courses: number } };

export const ivApi = {
  list: (status: 'open' | 'closed' | 'all', q: string) => request<IvList>('GET', 'interventions', { status, q: q || undefined }),
  create: (body: { studentId: number; startDate: string; caseManagerId: number }) => request<{ id: number }>('POST', 'intervention-create', {}, body),
  get: (id: number) => request<Intervention>('GET', 'intervention', { id }),
  grades: (id: number, mp?: number) => request<IvGrades>('GET', 'intervention-grades', { id, mp }),
  course: (id: number, cp: number, mp: number) => request<StudentCourseBreakdown>('GET', 'intervention-course', { id, cp, mp }),
  note: (id: number, body: string) => request<Intervention>('POST', 'intervention-note', {}, { id, body }),
  addAccommodation: (id: number, body: string) => request<Intervention>('POST', 'intervention-accommodation', {}, { id, body }),
  removeAccommodation: (id: number, accommodationId: number) =>
    request<Intervention>('POST', 'intervention-accommodation', {}, { id, accommodationId, remove: true }),
  update: (body: { id: number; addStaffId?: number; removeStaffId?: number; caseManagerId?: number; startDate?: string; status?: 'open' | 'closed' }) =>
    request<Intervention>('POST', 'intervention-update', {}, body),
};

/** Section Board: the sections of one period (Ohana by default) by course, with their students on a date. */
export interface BoardStudent {
  studentId: number;
  firstName: string;
  lastName: string;
  grade: string | null;
}
export interface BoardSection {
  coursePeriodId: number;
  sectionCode: string;
  teacher: string;
  room: string | null;
  term: string;
  days: string;
  seats: number | null;
  students: BoardStudent[];
}
export interface BoardCourse {
  courseId: number;
  title: string;
  subject: string;
  sections: BoardSection[];
}
export interface Board {
  today: string;
  date: string;
  canEdit: boolean;
  periods: { periodId: number; title: string; shortName: string }[];
  periodId: number;
  courses: BoardCourse[];
}
export interface BoardMove {
  studentId: number;
  fromCoursePeriodId: number;
  toCoursePeriodId: number;
}

/** Users added after Rollover (no account next year), and users changed since. */
export interface RollUsers {
  from: number | null;
  to: number | null;
  canEdit: boolean;
  missing: { staffId: number; name: string; username: string; profile: string; departments: string }[];
  changed: { staffId: number; name: string; changes: string[] }[];
}
