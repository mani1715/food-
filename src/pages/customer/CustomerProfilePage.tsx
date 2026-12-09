import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';

type Customer = { id: string; email?: string; full_name?: string; phone?: string };
type Account = { state: 'checking' | 'unavailable' | 'guest' } | { state: 'member'; customer: Customer };

async function accountRequest(action: string, body?: object) {
  const response = await fetch('/api/store.php?action=' + action, {
    method: body ? 'POST' : 'GET',
    credentials: 'same-origin',
    cache: 'no-store',
    headers: body ? { 'Content-Type': 'application/json', Accept: 'application/json' } : { Accept: 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
  });
  if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('Account service unavailable');
  if (!response.ok) throw new Error(response.status === 401 ? 'Check your email and password.' : 'Please try again in a moment.');
  return response.json();
}

export function CustomerProfilePage() {
  const [account, setAccount] = useState<Account>({ state: 'checking' });
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const revision = useRef(0);
  const checkSession = useCallback(async () => {
    const version = ++revision.current;
    setAccount({ state: 'checking' });
    try {
      const session = await accountRequest('auth-session');
      if (version !== revision.current) return;
      if (session?.user === null) setAccount({ state: 'guest' });
      else if (typeof session?.user?.id === 'string' && session.user.id) {
        setAccount({ state: 'member', customer: session.user });
      } else setAccount({ state: 'unavailable' });
    } catch {
      if (version === revision.current) setAccount({ state: 'unavailable' });
    }
  }, []);
  useEffect(() => {
    void checkSession();
    window.addEventListener('pageshow', checkSession);
    const visibility = () => {
      if (document.hidden) { revision.current++; setAccount({ state: 'checking' }); }
      else void checkSession();
    };
    document.addEventListener('visibilitychange', visibility);
    return () => {
      revision.current++;
      window.removeEventListener('pageshow', checkSession);
      document.removeEventListener('visibilitychange', visibility);
    };
  }, [checkSession]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    setMessage('');
    setBusy(true);
    try {
      const result = account.state === 'member'
        ? await accountRequest('auth-logout', {})
        : await accountRequest('auth-login', { email: fields.get('email'), password: fields.get('password') });
      if (result?.success !== true) throw new Error('Please try again in a moment.');
      await checkSession();
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'Please try again in a moment.');
    } finally { setBusy(false); }
  }

  return (
    <main className="mx-auto max-w-md px-6 py-12 space-y-5">
      <h1 className="text-2xl font-bold">{account.state === 'guest' ? 'Sign in to your account' : 'Your account'}</h1>
      {account.state === 'checking' && <p role="status">Checking your session…</p>}
      {account.state === 'unavailable' && <>
        <p>Customer sign-in is temporarily unavailable.</p>
        <button className="underline" onClick={checkSession}>Try again</button>
      </>}
      {account.state === 'member' && <div className="space-y-1">
        <p className="font-semibold">{account.customer.full_name || 'Customer'}</p>
        {account.customer.email && <p>{account.customer.email}</p>}
        {account.customer.phone && <p>{account.customer.phone}</p>}
      </div>}
      {(account.state === 'guest' || account.state === 'member') && (
        <form onSubmit={submit} className="space-y-4">
          {account.state === 'guest' && <>
            <label className="block">Email<input type="email" name="email" autoComplete="username" required className="mt-1 w-full rounded-xl border p-3" /></label>
            <label className="block">Password<input type="password" name="password" autoComplete="current-password" required className="mt-1 w-full rounded-xl border p-3" /></label>
          </>}
          <button disabled={busy} className="rounded-xl bg-black px-5 py-3 text-white">{account.state === 'member' ? 'Sign out' : 'Sign in'}</button>
        </form>
      )}
      {message && <p role="alert">{message}</p>}
      <Link to="/products" className="inline-block underline">Continue shopping</Link>
    </main>
  );
}
