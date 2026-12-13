import { useEffect, useRef, type ReactNode } from 'react';
import { Icon } from '../icons';

/**
 * Modal dialog (center) or side panel (drawer). Escape and the backdrop close it;
 * focus moves into it on open and back to where it was on close.
 */
export function Dialog({
  title,
  onClose,
  children,
  footer,
  side = false,
  width,
}: {
  title: ReactNode;
  onClose: () => void;
  children: ReactNode;
  footer?: ReactNode;
  side?: boolean;
  width?: number;
}) {
  const box = useRef<HTMLDivElement>(null);
  const close = useRef(onClose);
  close.current = onClose;

  useEffect(() => {
    const before = document.activeElement as HTMLElement | null;
    const first = box.current?.querySelector<HTMLElement>('input, select, textarea, [data-autofocus]');
    (first ?? box.current)?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') close.current();
    };
    document.addEventListener('keydown', onKey);
    document.body.classList.add('noscroll');
    return () => {
      document.removeEventListener('keydown', onKey);
      document.body.classList.remove('noscroll');
      before?.focus?.();
    };
  }, []);

  return (
    <div className={`dlg-scrim${side ? ' side' : ''}`} onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div ref={box} className={`dlg${side ? ' side' : ''}`} role="dialog" aria-modal="true" aria-label={typeof title === 'string' ? title : undefined} tabIndex={-1} style={width ? { width } : undefined}>
        <div className="dlg-hdr">
          <h2>{title}</h2>
          <button type="button" className="dlg-x" aria-label="Close" onClick={onClose}>
            <Icon name="close" size={22} />
          </button>
        </div>
        <div className="dlg-body">{children}</div>
        {footer && <div className="dlg-ftr">{footer}</div>}
      </div>
    </div>
  );
}
