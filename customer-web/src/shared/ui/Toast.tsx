import { createContext, useCallback, useContext, useMemo, useRef, useState, type ReactNode } from 'react';
import { Icon } from './Icon';

type Tone = 'success' | 'error' | 'info';
interface ToastItem {
  id: number;
  message: string;
  tone: Tone;
  action?: { label: string; onClick: () => void } | undefined;
}

interface ToastApi {
  show: (message: string, tone?: Tone, action?: ToastItem['action']) => void;
}

const ToastContext = createContext<ToastApi | null>(null);

/** Polite live-region toasts (errors are assertive). Auto-dismiss after 5 s. */
export function ToastProvider({ children }: { children: ReactNode }) {
  const [items, setItems] = useState<ToastItem[]>([]);
  const nextId = useRef(1);
  const dismiss = useCallback((id: number) => setItems((list) => list.filter((i) => i.id !== id)), []);
  const show = useCallback<ToastApi['show']>(
    (message, tone = 'success', action) => {
      const id = nextId.current++;
      setItems((list) => [...list.slice(-2), { id, message, tone, action }]);
      setTimeout(() => dismiss(id), 5000);
    },
    [dismiss],
  );
  const api = useMemo(() => ({ show }), [show]);
  return (
    <ToastContext.Provider value={api}>
      {children}
      <div className="pointer-events-none fixed inset-x-0 bottom-20 z-[60] flex flex-col items-center gap-2 px-4 lg:bottom-6">
        <div role="status" aria-live="polite" className="contents">
          {items
            .filter((i) => i.tone !== 'error')
            .map((item) => (
              <ToastView key={item.id} item={item} onClose={() => dismiss(item.id)} />
            ))}
        </div>
        <div role="alert" aria-live="assertive" className="contents">
          {items
            .filter((i) => i.tone === 'error')
            .map((item) => (
              <ToastView key={item.id} item={item} onClose={() => dismiss(item.id)} />
            ))}
        </div>
      </div>
    </ToastContext.Provider>
  );
}

function ToastView({ item, onClose }: { item: ToastItem; onClose: () => void }) {
  const tone =
    item.tone === 'error'
      ? 'bg-danger text-white dark:text-black'
      : item.tone === 'info'
        ? 'bg-ink text-bg'
        : 'bg-hero text-on-hero';
  return (
    <div
      className={`pointer-events-auto flex w-full max-w-md items-center gap-3 rounded-button px-4 py-3 shadow-lg ${tone}`}
    >
      <span className="flex-1 text-sm font-semibold">{item.message}</span>
      {item.action ? (
        <button
          type="button"
          className="text-sm font-bold underline underline-offset-4"
          onClick={() => {
            item.action?.onClick();
            onClose();
          }}
        >
          {item.action.label}
        </button>
      ) : null}
      <button type="button" onClick={onClose} className="-m-1 rounded-chip p-1" aria-label="×">
        <Icon name="close" className="size-4" />
      </button>
    </div>
  );
}

// eslint-disable-next-line react-refresh/only-export-components
export function useToast(): ToastApi {
  const ctx = useContext(ToastContext);
  if (!ctx) throw new Error('useToast must be used inside ToastProvider');
  return ctx;
}
