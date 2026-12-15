// Unread internal messages: one count for the header, the menu and the Messages page.
import { useSyncExternalStore } from 'react';
import { api } from './api';

let unread = 0;
const listeners = new Set<() => void>();

export function setUnread(n: number) {
  if (n === unread) return;
  unread = n;
  listeners.forEach((l) => l());
}

export function useUnread(): number {
  return useSyncExternalStore(
    (l) => {
      listeners.add(l);
      return () => listeners.delete(l);
    },
    () => unread,
  );
}

/** Ask the server now. */
export function refreshUnread() {
  api
    .messageUnread()
    .then((r) => setUnread(r.unread))
    .catch(() => undefined);
}

/** Poll every minute while the tab is visible, and when it comes back. Returns the stop function. */
export function startUnreadPolling(): () => void {
  refreshUnread();
  const timer = window.setInterval(() => {
    if (document.visibilityState === 'visible') refreshUnread();
  }, 60000);
  const onVisible = () => document.visibilityState === 'visible' && refreshUnread();
  document.addEventListener('visibilitychange', onVisible);
  return () => {
    window.clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
  };
}
