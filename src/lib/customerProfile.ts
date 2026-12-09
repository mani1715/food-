import type { UserProfile } from '../types';
import type { DbProfile } from './supabase/types';

export const emptyCustomerProfile: UserProfile = {
  name: '', email: '', phone: '', avatar: '', joinedDate: '',
};

export function authenticatedProfile(
  user: { id: string; email?: string | null; created_at?: string; user_metadata?: { full_name?: string } },
  profile: DbProfile | null,
): UserProfile {
  if (profile && profile.id !== user.id) throw new Error('Customer session changed');
  const timestamp = user.created_at || profile?.created_at;
  const joined = timestamp ? new Date(timestamp.replace(' ', 'T')) : null;
  return {
    id: user.id, name: profile?.full_name || user.user_metadata?.full_name || 'Customer',
    email: user.email || '', phone: profile?.phone_number || '', avatar: profile?.avatar_url || '',
    joinedDate: joined && Number.isFinite(joined.getTime())
      ? joined.toLocaleDateString('en-IN', { month: 'long', year: 'numeric', timeZone: 'UTC' }) : '',
    role: profile?.role || 'customer',
  };
}
