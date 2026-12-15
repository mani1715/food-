import { useCallback, useEffect, useRef, useState } from 'react';
import { hostingerStoreEnabled } from '../../lib/hostinger/store';
import { fetchAllOrders } from '../../lib/supabase/orders';
import type { Order } from '../../types';

export type OrderRows = { orders: Order[] };

// Customer history belongs to a separate session. Never use it as a staff fallback.
export function useStaffOrders(staffId: string | undefined, legacyOrders: Order[]) {
  const [snapshot, setSnapshot] = useState<{ owner: string; rows: Order[]; error?: string }>();
  const generation = useRef(0);
  const pending = useRef(false);
  const refresh = useCallback(async () => {
    if (!staffId || !hostingerStoreEnabled) return;
    const request = ++generation.current;
    pending.current = true;
    try {
      const rows = await fetchAllOrders(true);
      if (request === generation.current) setSnapshot({ owner: staffId, rows });
    } catch (e) {
      if (request === generation.current) {
        setSnapshot({ owner: staffId, rows: [], error: e instanceof Error ? e.message : 'Please try again.' });
      }
    } finally {
      if (request === generation.current) pending.current = false;
    }
  }, [staffId]);

  useEffect(() => {
    setSnapshot(undefined);
    if (!hostingerStoreEnabled || !staffId) return;
    void refresh();
    const check = () => {
      if (!document.hidden && !pending.current) void refresh();
    };
    const timer = window.setInterval(check, 30000);
    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', check);
    return () => {
      ++generation.current;
      pending.current = false;
      window.clearInterval(timer);
      window.removeEventListener('focus', check);
      document.removeEventListener('visibilitychange', check);
    };
  }, [refresh, staffId]);

  const current = snapshot?.owner === staffId ? snapshot : undefined;
  return {
    orders: hostingerStoreEnabled ? current?.rows ?? [] : legacyOrders,
    loading: hostingerStoreEnabled && !!staffId && !current,
    error: hostingerStoreEnabled && (!staffId ? 'Order access required.' : current?.error),
    refresh,
  };
}
