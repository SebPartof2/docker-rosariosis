import { useSyncExternalStore } from 'react';

// Hash routes (#/attendance/3?date=...): Apache serves /next/index.html as is,
// no rewrite rules needed.
export interface Route {
  path: string[];
  query: URLSearchParams;
}

function parse(): Route {
  const hash = window.location.hash.replace(/^#/, '') || '/';
  const [p, q = ''] = hash.split('?');
  return { path: p.split('/').filter(Boolean), query: new URLSearchParams(q) };
}

// Unsaved changes: pages report them; leaving asks first.
let unsaved = false;
let currentHash = window.location.hash;

export function setUnsaved(value: boolean) {
  unsaved = value;
}

export function confirmLeave(): boolean {
  return !unsaved || window.confirm('You have unsaved changes. Leave without saving?');
}

window.addEventListener('beforeunload', (e) => {
  if (unsaved) {
    e.preventDefault();
  }
});

// One listener for the whole app: every useRoute() reads the same route.
let route: Route = parse();
const listeners = new Set<() => void>();

window.addEventListener('hashchange', () => {
  if (window.location.hash === currentHash) return;
  if (!confirmLeave()) {
    // Stay: put the previous address back without a new history entry.
    history.replaceState(null, '', currentHash || '#/');
    return;
  }
  unsaved = false;
  currentHash = window.location.hash;
  route = parse();
  listeners.forEach((l) => l());
});

function subscribe(l: () => void) {
  listeners.add(l);
  return () => {
    listeners.delete(l);
  };
}

export function useRoute(): Route {
  return useSyncExternalStore(subscribe, () => route);
}

export function href(path: string, query: Record<string, string | number | undefined> = {}): string {
  const qs = new URLSearchParams();
  for (const [k, v] of Object.entries(query)) {
    if (v !== undefined && v !== '') qs.set(k, String(v));
  }
  const s = qs.toString();
  return `#${path}${s ? `?${s}` : ''}`;
}

export function navigate(path: string, query: Record<string, string | number | undefined> = {}) {
  window.location.hash = href(path, query);
}

/** Change the address without a new history entry (search filters as they change). */
export function replaceRoute(path: string, query: Record<string, string | number | undefined> = {}) {
  window.location.replace(href(path, query));
}
