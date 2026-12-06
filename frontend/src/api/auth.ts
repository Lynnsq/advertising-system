import { requestGet, requestPatch, requestPost } from './http';
import type {
  AuthSessionPayload,
  LoginPayload,
  LoginResponsePayload,
  UpdatePreferencesPayload,
  UserProfile,
} from '@/types/phase1';

export async function login(payload: LoginPayload): Promise<LoginResponsePayload> {
  return requestPost<LoginResponsePayload>('/auth/login', payload);
}

export async function logout(): Promise<void> {
  await requestPost<unknown>('/auth/logout');
}

export async function fetchMe(): Promise<AuthSessionPayload> {
  return requestGet<AuthSessionPayload>('/auth/me');
}

export async function updatePreferences(payload: UpdatePreferencesPayload): Promise<UserProfile> {
  const data = await requestPatch<UserProfile | { user: UserProfile }>('/auth/preferences', payload);
  if (typeof data === 'object' && data !== null && 'user' in data) {
    return data.user;
  }
  return data;
}
