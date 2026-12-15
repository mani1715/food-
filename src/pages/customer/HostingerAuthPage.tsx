import { useRef, useState } from 'react';
import { Navigate, Link, useSearchParams } from 'react-router-dom';
import { useApp } from '../../context/AppContext';
import { storeRequest } from '../../lib/hostinger/store';

const titles = { register: 'Create your account', login: 'Sign in', recover: 'Recover your account',
  'change-password': 'Change password', 'recovery-code': 'Create recovery code' };
type Mode = keyof typeof titles;

export default function HostingerAuthPage({ mode }: { mode: Mode }) {
  return <AccountForm key={mode} mode={mode} />;
}

function AccountForm({ mode }: { mode: Mode }) {
  const [params] = useSearchParams();
  const { supabaseUser, authLoading } = useApp();
  const requested = params.get('next') || '/profile';
  const next = /^\/(account(?:\/change-password|\/recovery-code)?|profile|orders|track-order|wishlist|checkout|order-success\/[a-zA-Z0-9_-]+)(\?|$)/.test(requested) ? requested : '/profile';
  const nextQuery = 'next=' + encodeURIComponent(next);
  const [recoveryCode, setRecoveryCode] = useState('');
  const lock = useRef(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [visible, setVisible] = useState(false);
  const choosing = ['register', 'recover', 'change-password'].includes(mode);
  const settings = mode === 'change-password' || mode === 'recovery-code';
  const input = 'block w-full border rounded-xl p-3 mt-1';
  async function submit(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    if (lock.current) return;
    const form = new FormData(e.currentTarget);
    const body = Object.fromEntries(form);
    if (choosing && (body.password !== body.confirm || new TextEncoder().encode(String(body.password)).length > 72)) {
      setError('Passwords must match and fit within 72 bytes.'); return;
    }
    lock.current = true; setBusy(true); setError('');
    try {
      const result = await storeRequest<{ success?: boolean; recoveryCode?: string }>('auth-' + mode, { ...body, remember: form.has('remember') }, false);
      if (mode === 'recovery-code' && result.recoveryCode) {
        setRecoveryCode(result.recoveryCode);
        return;
      }
      if (!result.success) throw new Error('The request could not be confirmed.');
      if (mode === 'login') {
        window.location.replace(next);
      } else {
        window.location.replace('/login?' + (mode === 'register' ? 'registered=1' : 'changed=1') + '&' + nextQuery);
      }
    } catch (err) { setError(err instanceof Error ? err.message : 'Please try again.'); }
    finally { lock.current = false; setBusy(false); }
  }
  if (supabaseUser && !authLoading && (mode === 'login' || mode === 'register')) {
    return <Navigate to={next} replace />;
  }
  return <section className="max-w-md mx-auto my-12 p-6 border rounded-3xl space-y-6">
    <h1 className="text-2xl font-bold">{titles[mode]}</h1>
    {next === '/checkout' && mode === 'login' && <p>Sign in or create an account to place your order. Your cart is saved.</p>}
    {error && <p role="alert" className="text-red-700">{error}</p>}
    {mode === 'login' && params.has('registered') && <p role="status">Sign in with your account password. If you already had an account, use its existing password.</p>}
    {mode === 'login' && params.has('changed') && <p role="status">Password updated. Sign in again and save a fresh recovery code in your profile.</p>}
    {mode === 'recover' && <p>Enter the recovery code you previously saved from your profile.</p>}
    {mode === 'change-password' && <p>Changing your password signs you out on every device and expires your saved recovery code.</p>}
    {mode === 'recovery-code' && <p>Save your single-use recovery code in a password manager. Creating a code replaces your previous one.</p>}
    {recoveryCode ? <p role="status">Your code is shown only once. <code className="select-all break-all">{recoveryCode}</code></p> :
      <form onSubmit={submit} className="space-y-4">
        {mode === 'register' && <label className="block">Full name<input name="name" className={input} required maxLength={160} autoComplete="name" /></label>}
        {!settings && <label className="block">Email address<input name="email" type="email" className={input} required maxLength={254} autoComplete="username" /></label>}
        {settings && <label className="block">Current password<input name="currentPassword" type={visible ? 'text' : 'password'} required autoComplete="current-password" className={input} /></label>}
        {mode === 'recover' && <label className="block">Saved recovery code<input name="recoveryCode" className={input} autoComplete="off" autoCapitalize="none" spellCheck={false} required /></label>}
        {mode !== 'recovery-code' && <>
          <label className="block">{choosing ? 'New password' : 'Password'}<input name="password" type={visible ? 'text' : 'password'} required minLength={choosing ? 12 : 1}
            autoComplete={choosing ? 'new-password' : 'current-password'} className={input} /></label>
          {choosing && <><p className="text-sm">Use a passphrase of at least 12 characters and at most 72 bytes.</p>
            <label className="block">Confirm password<input name="confirm" type={visible ? 'text' : 'password'} required autoComplete="new-password" className={input} /></label></>}
        </>}
        <button type="button" aria-pressed={visible} onClick={() => setVisible(!visible)} className="underline">{visible ? 'Hide password' : 'Show password'}</button>
        {mode === 'login' && <label className="block"><input type="checkbox" name="remember" /> Remember me for 30 days</label>}
        <button className="w-full bg-black text-white rounded-xl p-3 disabled:opacity-50" disabled={busy}>{busy ? 'Please wait…' : titles[mode]}</button>
      </form>}
    <nav className="flex gap-4 flex-wrap text-sm underline" aria-label="Account options">
      {settings ? <Link to="/profile">Back to profile</Link> : mode !== 'login' && <Link to={'/login?' + nextQuery}>Sign in</Link>}
      {mode === 'login' && <><Link to={'/register?' + nextQuery}>Create account</Link><Link to={'/forgot-password?' + nextQuery}>Use a saved recovery code</Link></>}
    </nav>
  </section>;
}
