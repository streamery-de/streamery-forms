import { useCallback, useEffect, useRef, useState } from 'react';
import { apiGet, apiPost, ApiResponse } from '@/lib/api';

export type DeliveryStatus = 'pending' | 'running' | 'success' | 'failed' | 'skipped' | 'cancelled';

export interface DeliveryAttempt {
  id: number;
  attempt: number;
  dispatch: string | null;
  started_at: string | null;
  duration_ms: number;
  success: boolean;
  retryable: boolean;
  code: string | null;
  error: string | null;
  /** Only returned to users who may manage the plugin settings. */
  request?: unknown;
  response?: unknown;
}

export interface Delivery {
  id: number;
  entry_id: number;
  feed_id: number;
  feed_name: string | null;
  provider_type: string;
  action_type: string | null;
  status: DeliveryStatus;
  skip_reason: string | null;
  dispatch: string | null;
  attempts: number;
  max_attempts: number;
  next_attempt_at: string | null;
  last_code: string | null;
  last_error: string | null;
  date_created: string | null;
  date_completed: string | null;
  can_retry: boolean;
  attempts_log: DeliveryAttempt[];
  /** The recipient token of the page was not valid; the feed address was used. */
  recipient_rejected?: boolean;
}

/**
 * Deliveries of one entry.
 *
 * @param entryId      Entry ID.
 * @param refreshToken Reloads whenever this value changes (e.g. the entry
 *                     object after the inbox was refreshed).
 */
export function useDeliveries(entryId: number, refreshToken: unknown) {
  const [deliveries, setDeliveries] = useState<Delivery[]>([]);
  const [loadFailed, setLoadFailed] = useState(false);
  // ID of the delivery being sent again, "all", or null.
  const [retrying, setRetrying] = useState<number | 'all' | null>(null);
  // Only the newest request may write: a slow reload must not overwrite the
  // result of a retry that finished in the meantime.
  const latest = useRef(0);

  const load = useCallback(async () => {
    const request = ++latest.current;
    try {
      const response = await apiGet<ApiResponse<Delivery[]>>(`entries/${entryId}/deliveries`);
      if (request !== latest.current) return;
      setDeliveries(response.data || []);
      setLoadFailed(false);
    } catch (err) {
      if (request !== latest.current) return;
      setLoadFailed(true);
    }
  }, [entryId]);

  useEffect(() => {
    load();
  }, [load, refreshToken]);

  const send = async (target: number | 'all') => {
    setRetrying(target);
    try {
      const response = await apiPost<ApiResponse<Delivery[]>>(
        target === 'all' ? `entries/${entryId}/deliveries/retry-failed` : `deliveries/${target}/retry`,
        {}
      );
      ++latest.current;
      setDeliveries(response.data || []);
    } finally {
      setRetrying(null);
    }
  };

  return {
    deliveries,
    loadFailed,
    retrying,
    retry: (id: number) => send(id),
    retryAllFailed: () => send('all'),
  };
}
