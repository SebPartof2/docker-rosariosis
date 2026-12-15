// Unread internal messages (header, menu, Messages page) and unread intervention
// log notes (menu): one poll for both.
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

let ivUnread = 0;
const ivListeners = new Set<() => void>();

export function setIvUnread(n: number) {
  if (n === ivUnread) return;
  ivUnread = n;
  ivListeners.forEach((l) => l());
}

/** Unread log notes in the user's interventions. */
export function useIvUnread(): number {
  return useSyncExternalStore(
    (l) => {
      ivListeners.add(l);
      return () => ivListeners.delete(l);
    },
    () => ivUnread,
  );
}

/** Ask the server now. */
export function refreshUnread() {
  api
    .messageUnread()
    .then((r) => {
      setUnread(r.unread);
      setIvUnread(r.interventions ?? 0);
    })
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
