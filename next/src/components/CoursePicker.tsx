import { Fragment, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { Icon } from '../icons';
import { SubjectIcon, subjectColor } from './SubjectIcon';

export interface PickerCourse {
  courseId: number;
  title: string;
  shortName?: string;
  subjectId: number;
  requests?: number;
}

const MAX_RESULTS = 60;

/** Words of a search, lower case. */
const words = (q: string) => q.toLowerCase().split(/\s+/).filter(Boolean);

/** The text with each searched word marked. */
function Marked({ text, q }: { text: string; q: string[] }) {
  if (!q.length) return <>{text}</>;
  const re = new RegExp(`(${q.map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})`, 'ig');
  return (
    <>
      {text.split(re).map((part, i) => (i % 2 ? <mark key={i}>{part}</mark> : <Fragment key={i}>{part}</Fragment>))}
    </>
  );
}

/**
 * Choose a course: a tile for each subject to browse its courses, and a search
 * across every subject. Replaces a long select of all the school's courses.
 */
export function CoursePicker<C extends PickerCourse>({
  courses,
  subjects,
  value,
  onChange,
  id,
  meta,
  spotlight,
  disabled,
}: {
  courses: C[];
  subjects: { subjectId: number; title: string }[];
  value: number;
  onChange: (courseId: number) => void;
  /** id of the search field, for the label. */
  id?: string;
  /** Detail shown on a course's row (requests, sections). */
  meta?: (c: C) => ReactNode;
  /** Courses to put forward above the subjects, such as those still needing sections. */
  spotlight?: { title: string; hint?: string; courseIds: number[] };
  disabled?: boolean;
}) {
  const selected = courses.find((c) => c.courseId === value);
  const [open, setOpen] = useState(!selected);
  const [subjectId, setSubjectId] = useState<number | null>(null);
  const [q, setQ] = useState('');
  const search = useRef<HTMLInputElement>(null);
  const subjectTitle = useMemo(() => new Map(subjects.map((s) => [s.subjectId, s.title])), [subjects]);

  const tiles = useMemo(
    () =>
      subjects
        .map((s) => {
          const list = courses.filter((c) => c.subjectId === s.subjectId);
          return { ...s, count: list.length, requests: list.reduce((n, c) => n + (c.requests ?? 0), 0) };
        })
        .filter((s) => s.count > 0),
    [courses, subjects],
  );

  const terms = words(q);
  const results = useMemo(() => {
    if (!terms.length) return [];
    return courses
      .filter((c) => {
        const text = `${c.title} ${c.shortName ?? ''} ${subjectTitle.get(c.subjectId) ?? ''}`.toLowerCase();
        return terms.every((w) => text.includes(w));
      })
      .sort((a, b) => {
        // Titles starting with the search first.
        const sa = a.title.toLowerCase().startsWith(terms[0]) ? 0 : 1;
        const sb = b.title.toLowerCase().startsWith(terms[0]) ? 0 : 1;
        return sa - sb || a.title.localeCompare(b.title);
      });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [courses, q, subjectTitle]);

  const spot = useMemo(
    () => (spotlight ? spotlight.courseIds.map((cid) => courses.find((c) => c.courseId === cid)).filter((c): c is C => !!c) : []),
    [spotlight, courses],
  );

  useEffect(() => {
    if (open && selected) search.current?.focus();
    // Only when opened by "Change": a dialog that opens on the picker keeps its own focus.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  function pick(c: C) {
    onChange(c.courseId);
    setOpen(false);
    setQ('');
    setSubjectId(null);
  }

  function keyDown(e: React.KeyboardEvent<HTMLInputElement>) {
    if (e.key === 'Enter') {
      e.preventDefault();
      const list = terms.length ? results : subjectId !== null ? courses.filter((c) => c.subjectId === subjectId) : [];
      if (list.length === 1 || (terms.length && list.length)) pick(list[0]);
    } else if (e.key === 'Escape') {
      if (q) setQ('');
      else if (subjectId !== null) setSubjectId(null);
      else if (selected) setOpen(false);
      else return;
      e.preventDefault();
      e.stopPropagation();
    } else if (e.key === 'ArrowDown') {
      e.preventDefault();
      (e.currentTarget.closest('.cp')?.querySelector('.cp-view button') as HTMLButtonElement | null)?.focus();
    }
  }

  const row = (c: C, showSubject: boolean) => (
    <button
      key={c.courseId}
      type="button"
      className={`cp-row${c.courseId === value ? ' on' : ''}`}
      style={{ ['--c' as string]: subjectColor(c.subjectId) }}
      onClick={() => pick(c)}
    >
      <span className="cp-dot">
        <SubjectIcon courseTitle={c.title} subject={subjectTitle.get(c.subjectId)} size={18} />
      </span>
      <span className="cp-row-text">
        <b>
          <Marked text={c.title} q={terms} />
        </b>
        <span className="muted">
          {c.shortName && <Marked text={c.shortName} q={terms} />}
          {showSubject && (
            <>
              {c.shortName ? ' · ' : ''}
              {subjectTitle.get(c.subjectId)}
            </>
          )}
        </span>
      </span>
      {meta && <span className="cp-meta">{meta(c)}</span>}
      {c.courseId === value && <Icon name="check" size={18} color="var(--link)" />}
    </button>
  );

  if (!open && selected)
    return (
      <div className="cp">
        <div className="cp-chosen" style={{ ['--c' as string]: subjectColor(selected.subjectId) }}>
          <span className="cp-dot big">
            <SubjectIcon courseTitle={selected.title} subject={subjectTitle.get(selected.subjectId)} size={22} />
          </span>
          <span className="cp-row-text">
            <b>{selected.title}</b>
            <span className="muted">
              {selected.shortName ? `${selected.shortName} · ` : ''}
              {subjectTitle.get(selected.subjectId)}
            </span>
          </span>
          {!disabled && (
            <button
              type="button"
              className="btn"
              onClick={() => {
                setSubjectId(selected.subjectId);
                setOpen(true);
              }}
            >
              Change
            </button>
          )}
        </div>
      </div>
    );

  const inSubject = subjectId !== null ? tiles.find((t) => t.subjectId === subjectId) : undefined;
  const view = terms.length ? 'search' : inSubject ? `s${inSubject.subjectId}` : 'home';

  return (
    <div className="cp">
      <div className="cp-search">
        <Icon name="search" size={20} color="#757575" />
        <input
          ref={search}
          id={id}
          type="search"
          placeholder={inSubject ? `Search ${inSubject.title} or every course` : 'Search every course by name or code'}
          value={q}
          onChange={(e) => setQ(e.target.value)}
          onKeyDown={keyDown}
          autoComplete="off"
          disabled={disabled}
        />
        {selected && (
          <button type="button" className="linkish" onClick={() => setOpen(false)}>
            Keep {selected.title}
          </button>
        )}
      </div>

      <div className="cp-view" key={view}>
        {view === 'search' ? (
          results.length ? (
            <>
              <div className="cp-count muted">
                {results.length} course{results.length === 1 ? '' : 's'}
                {results.length > MAX_RESULTS && `, first ${MAX_RESULTS} shown`}
              </div>
              <div className="cp-list">{results.slice(0, MAX_RESULTS).map((c) => row(c, true))}</div>
            </>
          ) : (
            <div className="cp-empty">
              <span className="cp-empty-art">
                <Icon name="search" size={28} color="#9e9e9e" />
              </span>
              No course matches “{q.trim()}”.
              <button type="button" className="linkish" onClick={() => setQ('')}>
                Browse by subject
              </button>
            </div>
          )
        ) : inSubject ? (
          <>
            <div className="cp-banner" style={{ ['--c' as string]: subjectColor(inSubject.subjectId) }}>
              <button type="button" className="cp-back" onClick={() => setSubjectId(null)} aria-label="All subjects">
                <Icon name="chevL" size={22} color="#fff" />
              </button>
              <span className="cp-banner-art">
                <SubjectIcon courseTitle="" subject={inSubject.title} size={26} />
              </span>
              <span>
                <b>{inSubject.title}</b>
                <span>
                  {inSubject.count} course{inSubject.count === 1 ? '' : 's'}
                  {inSubject.requests > 0 && ` · ${inSubject.requests} requests`}
                </span>
              </span>
            </div>
            <div className="cp-list">{courses.filter((c) => c.subjectId === inSubject.subjectId).map((c) => row(c, false))}</div>
          </>
        ) : (
          <>
            {spot.length > 0 && spotlight && (
              <div className="cp-spot">
                <div className="cp-spot-hdr">
                  <b>{spotlight.title}</b>
                  {spotlight.hint && <span className="muted"> · {spotlight.hint}</span>}
                </div>
                <div className="cp-spot-row">
                  {spot.map((c) => (
                    <button key={c.courseId} type="button" className="cp-pill" style={{ ['--c' as string]: subjectColor(c.subjectId) }} onClick={() => pick(c)}>
                      <SubjectIcon courseTitle={c.title} subject={subjectTitle.get(c.subjectId)} size={16} />
                      <span>{c.title}</span>
                      {meta && <span className="cp-pill-meta">{meta(c)}</span>}
                    </button>
                  ))}
                </div>
              </div>
            )}
            <div className="cp-tiles">
              {tiles.map((t) => (
                <button key={t.subjectId} type="button" className="cp-tile" style={{ ['--c' as string]: subjectColor(t.subjectId) }} onClick={() => setSubjectId(t.subjectId)}>
                  <span className="cp-tile-art">
                    <SubjectIcon courseTitle="" subject={t.title} size={26} />
                  </span>
                  <b>{t.title}</b>
                  <span className="cp-tile-sub">
                    {t.count} course{t.count === 1 ? '' : 's'}
                    {t.requests > 0 && ` · ${t.requests} req.`}
                  </span>
                </button>
              ))}
            </div>
            {!tiles.length && <div className="cp-empty">No courses this school year.</div>}
          </>
        )}
      </div>
    </div>
  );
}
