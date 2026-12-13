import { supabase } from '../supabase/client';

export const hostingerStoreEnabled = import.meta.env.VITE_HOSTINGER_STORE === 'true';

export class StoreRequestError extends Error {
  constructor(public readonly status: number, message: string) { super(message); }
}

export async function storeRequest<T>(action: string, body?: unknown, privateRequest = true): Promise<T> {
  const headers: Record<string, string> = {};
  const staffAction = ['category-create','category-edit','category-delete','adjust-stock','stock-history','staff-orders', 'staff-cancel-order', 'staff-edit-order', 'photo', 'product-create', 'product-edit', 'product-archive', 'store-settings', 'home-sections', 'remove-home-section', 'reorder-home-sections', 'hero-banners'].includes(action);
  if (privateRequest && staffAction) {
    const { data, error } = await supabase.auth.getSession();
    if (error) throw error;
    if (data.session) headers.Authorization = 'Bearer ' + data.session.access_token;
  }
  const multipart = body instanceof FormData;
  if (body !== undefined && !multipart) headers['Content-Type'] = 'application/json';
  const response = await fetch('/api/store.php?action=' + encodeURIComponent(action), {
    method: body === undefined ? 'GET' : 'POST', headers,
    body: multipart ? body : body === undefined ? undefined : JSON.stringify(body), cache: 'no-store',
  });
  const result = await response.json();
  if (!response.ok) throw new StoreRequestError(response.status, result.error || 'The store request failed.');
  return result as T;
}
