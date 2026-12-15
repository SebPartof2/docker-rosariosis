// Dates come from the API as ISO (YYYY-MM-DD); shown US style like RosarioSIS en_US.

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

function parts(iso: string) {
  const [y, m, d] = iso.split('-').map(Number);
  return { y, m, d, dow: new Date(Date.UTC(y, m - 1, d)).getUTCDay() };
}

export function mdy(iso: string | null | undefined): string {
  if (!iso) return '';
  const { y, m, d } = parts(iso);
  return `${String(m).padStart(2, '0')}/${String(d).padStart(2, '0')}/${y}`;
}

export function md(iso: string | null | undefined): string {
  if (!iso) return '';
  const { m, d } = parts(iso);
  return `${String(m).padStart(2, '0')}/${String(d).padStart(2, '0')}`;
}

export function dayMdy(iso: string): string {
  return `${DAYS[parts(iso).dow]} ${mdy(iso)}`;
}

export function schoolYear(syear: number): string {
  return `${String(syear).slice(-2)}-${String(syear + 1).slice(-2)}`;
}

/** "MWF" -> "Mon, Wed, Fri" (RosarioSIS day letters; H = Thursday, U = Sunday). */
export function meetingDays(days: string): string {
  if (!days) return 'no meeting days set';
  if (days.startsWith('Day ')) return days;
  const names: Record<string, string> = { M: 'Mon', T: 'Tue', W: 'Wed', H: 'Thu', F: 'Fri', S: 'Sat', U: 'Sun' };
  const out = days.split('').map((c) => names[c]).filter(Boolean);
  return out.length ? out.join(', ') : days;
}

export function pct(n: number | null | undefined): string {
  return n === null || n === undefined ? '' : `${n.toFixed(1)}%`;
}

/** Grade points as RosarioSIS shows them: -1 is excused (*). */
export function points(p: number | null | undefined): string {
  if (p === null || p === undefined) return '';
  if (p < 0) return '*';
  return String(Number(p.toFixed(2)));
}

export function byLastName<T extends { lastName: string; firstName: string }>(a: T, b: T): number {
  return a.lastName.localeCompare(b.lastName) || a.firstName.localeCompare(b.firstName);
}

/** "Adams Jr., Leo James": last name (and suffix), first name, full middle name. */
export function lastFirst(s: { lastName: string; firstName: string; middleName?: string; nameSuffix?: string }): string {
  const last = [s.lastName, s.nameSuffix].filter(Boolean).join(' ');
  return `${last}, ${[s.firstName, s.middleName].filter(Boolean).join(' ')}`;
}

/** Title as written in US English: RosarioSIS stores "Mr", "Mrs", "Ms", "Dr" without a period. */
export function honorific(title: string | null | undefined): string {
  const t = (title ?? '').trim();
  return /^(mr|mrs|ms|mx|dr|prof)$/i.test(t) ? `${t}.` : t;
}

/**
 * A message body cut into text and numbers that could be student IDs: a number
 * on its own (or after "#"), not part of a time (3:30), a date (12/14), a
 * decimal (1.5), an amount ($20, 50%) or a word (Q3, 2nd).
 */
export function bodyParts(body: string): (string | number)[] {
  const parts: (string | number)[] = [];
  const re = /\d+/g;
  let at = 0;
  let m: RegExpExecArray | null;
  while ((m = re.exec(body))) {
    const before = body[m.index - 1] ?? '';
    const after = body[m.index + m[0].length] ?? '';
    const after2 = body[m.index + m[0].length + 1] ?? '';
    const ok =
      m[0].length <= 9 &&
      !/[\w.:/$\-+]/.test(before) &&
      !/[\w%]/.test(after) &&
      !(/[.:/,\-]/.test(after) && /\d/.test(after2));
    if (!ok) continue;
    if (m.index > at) parts.push(body.slice(at, m.index));
    parts.push(Number(m[0]));
    at = m.index + m[0].length;
  }
  if (at < body.length) parts.push(body.slice(at));
  return parts;
}
