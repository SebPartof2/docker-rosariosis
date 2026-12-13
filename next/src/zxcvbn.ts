// Password strength, scored like RosarioSIS's PasswordInput(): its own copy of
// zxcvbn (assets/js/zxcvbn, ~800 KB), loaded only when a password is set.

type Zxcvbn = (password: string, userInputs?: string[]) => { score: number; feedback: { warning: string; suggestions: string[] } };

declare global {
  interface Window {
    zxcvbn?: Zxcvbn;
  }
}

let loading: Promise<Zxcvbn | null> | null = null;

/** zxcvbn, or null when RosarioSIS's copy can't be loaded. */
export function loadZxcvbn(): Promise<Zxcvbn | null> {
  if (window.zxcvbn) return Promise.resolve(window.zxcvbn);
  if (!loading) {
    loading = new Promise((resolve) => {
      const script = document.createElement('script');
      script.src = '/assets/js/zxcvbn/zxcvbn.js';
      script.async = true;
      script.onload = () => resolve(window.zxcvbn ?? null);
      script.onerror = () => {
        loading = null;
        resolve(null);
      };
      document.head.appendChild(script);
    });
  }
  return loading;
}
