import { useEffect, useState } from 'react';

/** True once `active` has stayed true for `afterMs`; resets when it ends. */
export function useSlowFlag(active: boolean, afterMs: number): boolean {
  const [slow, setSlow] = useState(false);

  useEffect(() => {
    if (!active) {
      setSlow(false);
      return;
    }

    const timer = setTimeout(() => setSlow(true), afterMs);
    return () => clearTimeout(timer);
  }, [active, afterMs]);

  return slow;
}
