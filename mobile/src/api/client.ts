import AsyncStorage from '@react-native-async-storage/async-storage';
import Constants from 'expo-constants';
import * as SecureStore from 'expo-secure-store';
import { Platform } from 'react-native';

import { fingerprint } from '../lib/generationOperations';

const GUEST_TOKEN_KEY = 'experience.guest_token';
const AUTH_TOKEN_KEY = 'experience.auth_token';
/** Which account the stored token belongs to: an opaque id, never the token. */
const ACCOUNT_KEY = 'experience.account';

/**
 * Lives in AsyncStorage, which an uninstall wipes. The iOS keychain does not:
 * without this, a reinstall would wake up signed in to the last account while
 * its lock preference, onboarding and guest token are all gone.
 */
const INSTALL_MARKER_KEY = 'experience.install_marker';

/**
 * Set when Sign out could not delete the keychain entry. While it is set a
 * token found in the keychain is the one the traveller signed out of: it is
 * not served, and deleting it is tried again on every read.
 */
const SIGNED_OUT_KEY = 'experience.auth_signed_out';

type PersistedAuthToken = {
  token: string | null;
  /** False when the keychain could not be read — the answer is a guess. */
  ok: boolean;
};

/** Auth tokens belong in the keychain / Keystore on device; AsyncStorage on web. */
async function readPersistedAuthToken(): Promise<PersistedAuthToken> {
  if (Platform.OS === 'web') {
    return { token: await AsyncStorage.getItem(AUTH_TOKEN_KEY), ok: true };
  }

  const [marker, legacy, signedOut] = await Promise.all([
    AsyncStorage.getItem(INSTALL_MARKER_KEY),
    AsyncStorage.getItem(AUTH_TOKEN_KEY),
    AsyncStorage.getItem(SIGNED_OUT_KEY),
  ]);

  if (marker === null) {
    /* First launch of this install (or the first keychain build). Anything
       already in the keychain was left by a previous install — forget it.
       An upgrade's token is still in AsyncStorage and is lifted below. */
    try {
      await SecureStore.deleteItemAsync(AUTH_TOKEN_KEY);
    } catch {
      /* absent key, or keychain unavailable — the read below decides */
    }
    try {
      await AsyncStorage.setItem(INSTALL_MARKER_KEY, '1');
    } catch {
      /* try again next launch */
    }
  }

  let secure: string | null;
  try {
    secure = await readSecureToken();
  } catch {
    if (Platform.OS === 'android') {
      /* Android has no "before first unlock" state for this, and the read
         was already retried once: an entry that still throws is one the
         Keystore can no longer decrypt (restored backup, reset key). It
         never recovers — drop it and carry on as signed out rather than
         failing every request. */
      try {
        await SecureStore.deleteItemAsync(AUTH_TOKEN_KEY);
      } catch {
        /* nothing more to do */
      }
      return { token: legacy, ok: true };
    }
    /* iOS keychain locked (background launch before first unlock). Serve
       whatever AsyncStorage has and let the next request ask again. */
    return { token: legacy, ok: false };
  }
  if (signedOut) {
    /* A sign-out whose keychain delete failed: never serve that token. Any
       AsyncStorage token is a later sign-in that could not reach the
       keychain either — that one is current. */
    const cleared = !secure || (await deleteSecureToken());
    if (cleared) await AsyncStorage.removeItem(SIGNED_OUT_KEY).catch(() => undefined);
    return { token: legacy, ok: true };
  }
  if (secure) return { token: secure, ok: true };

  /* Older builds kept the Sanctum token in AsyncStorage — lift it once. */
  if (!legacy) return { token: null, ok: true };

  try {
    await SecureStore.setItemAsync(AUTH_TOKEN_KEY, legacy);
  } catch {
    /* Keep serving the legacy value if the keychain write fails. */
    return { token: legacy, ok: true };
  }
  await AsyncStorage.removeItem(AUTH_TOKEN_KEY);
  return { token: legacy, ok: true };
}

/**
 * On Android one retry absorbs a transient Keystore hiccup before a failure
 * is judged permanent. iOS failures here are a locked keychain, which an
 * immediate retry cannot change — the next request asks again anyway.
 */
async function readSecureToken(): Promise<string | null> {
  if (Platform.OS !== 'android') return SecureStore.getItemAsync(AUTH_TOKEN_KEY);
  try {
    return await SecureStore.getItemAsync(AUTH_TOKEN_KEY);
  } catch {
    return SecureStore.getItemAsync(AUTH_TOKEN_KEY);
  }
}

/** True once the entry is gone; retried once. */
async function deleteSecureToken(): Promise<boolean> {
  for (let attempt = 0; attempt < 2; attempt++) {
    try {
      await SecureStore.deleteItemAsync(AUTH_TOKEN_KEY);
      return true;
    } catch {
      /* try again, then report */
    }
  }
  return false;
}

async function writePersistedAuthToken(token: string | null): Promise<void> {
  if (Platform.OS === 'web') {
    if (token) await AsyncStorage.setItem(AUTH_TOKEN_KEY, token);
    else await AsyncStorage.removeItem(AUTH_TOKEN_KEY);
    return;
  }

  if (token) {
    /* This install owns the keychain entry from here on. */
    await AsyncStorage.setItem(INSTALL_MARKER_KEY, '1');
    try {
      await SecureStore.setItemAsync(AUTH_TOKEN_KEY, token);
    } catch {
      /* A sign-in the server accepted must not fail on the keychain. Park it
         in AsyncStorage; the next launch lifts it into the keychain. An
         older token may still be in the keychain (an earlier session never
         signed out of) and the read prefers the keychain — remove it, or if
         that fails too, set the signed-out flag so this token wins. Any flag
         already set stays for the same reason. */
      await AsyncStorage.setItem(AUTH_TOKEN_KEY, token);
      if (!(await deleteSecureToken())) await AsyncStorage.setItem(SIGNED_OUT_KEY, '1');
      return;
    }
    /* The keychain now holds this sign-in, so a pending sign-out is moot. */
    await AsyncStorage.removeItem(SIGNED_OUT_KEY);
  } else if (!(await deleteSecureToken())) {
    /* The token would come back on the next launch. Remember the sign-out
       so the read refuses it and keeps trying to delete it. */
    await AsyncStorage.setItem(SIGNED_OUT_KEY, '1');
  }
  await AsyncStorage.removeItem(AUTH_TOKEN_KEY);
}

const FALLBACK_API_URL = 'http://127.0.0.1:8099/api';

function isLoopback(url: string): boolean {
  return /^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(:|\/|$)/i.test(url);
}

/**
 * Works out where the API actually is.
 *
 * The trap this avoids: on a physical phone, `127.0.0.1` is the phone, not the
 * machine running the API, so a loopback URL can never reach it however
 * correctly the backend is running. The symptom is an unreachable API and no
 * clue why.
 *
 * Expo already solved the addressing problem — the device downloaded this
 * bundle from the dev server over the LAN — so when the configured URL is
 * loopback and we are not on web, we borrow that host and keep the API port.
 * An explicit non-loopback URL always wins, so staging and production are
 * untouched.
 */
function resolveApiUrl(): string {
  const configured = process.env.EXPO_PUBLIC_API_URL?.replace(/\/$/, '');

  if (configured && !isLoopback(configured)) return configured;

  // On web the browser is on the same machine, so loopback is correct.
  if (Platform.OS === 'web') return configured ?? FALLBACK_API_URL;

  const devHost = Constants.expoConfig?.hostUri?.split(':')[0];

  if (devHost && devHost !== 'localhost' && devHost !== '127.0.0.1') {
    const base = configured ?? FALLBACK_API_URL;
    const port = base.match(/:(\d+)/)?.[1] ?? '8099';
    const path = base.replace(/^https?:\/\/[^/]+/, '') || '/api';

    return `http://${devHost}:${port}${path}`;
  }

  return configured ?? FALLBACK_API_URL;
}

export const API_URL = resolveApiUrl();

let guestToken: string | null = null;
let authToken: string | null = null;
let hydrated = false;

/**
 * One first contact at a time.
 *
 * A guest is created by the request that arrives without a token. Discover
 * fires several of those together on a cold start. Each one is a different
 * guest, and the last response to land replaces the token the others were
 * given. The journey was saved under the first guest; every later read asks
 * as the last one and the API answers 404, because a journey is only returned
 * to the actor that owns it.
 */
let minting: Promise<void> | null = null;

function claimFirstGuest<T>(task: () => Promise<T>): Promise<T> {
  /* Wait for the mint, then go — alongside the other waiters rather than
     behind them. Chaining each request onto the last made the whole cold-start
     burst run end to end in series, which is a slow first paint in exchange
     for a guarantee only the first request needs. */
  if (minting) return minting.then(task, task);

  const run = task();
  const settled = run.then(
    () => undefined,
    () => undefined,
  );

  minting = settled;

  /* Cleared once it settles, so a later burst with still no token mints once
     rather than racing again — a failed first contact leaves us where we
     started. */
  void settled.finally(() => {
    if (minting === settled) minting = null;
  });

  return run;
}

async function hydrate() {
  if (hydrated) return;
  const [g, a] = await Promise.all([
    AsyncStorage.getItem(GUEST_TOKEN_KEY),
    readPersistedAuthToken(),
  ]);
  guestToken = g;
  if (a.ok) {
    authToken = a.token;
    hydrated = true;
  } else {
    /* Keychain unreadable: keep any token already in memory, and leave
       hydrated false so the next request asks the keychain again. */
    authToken = authToken ?? a.token;
  }
}

/** Moves the moment this device starts, or stops, acting as an account. */
let epoch = 0;

export function identityEpoch(): number {
  return epoch;
}

export async function setAuthToken(token: string | null, accountId?: number | string) {
  authToken = token;
  epoch += 1;
  await writePersistedAuthToken(token);
  if (token && accountId !== undefined) {
    await AsyncStorage.setItem(ACCOUNT_KEY, JSON.stringify({ id: String(accountId), token: fingerprint(token) }));
  } else {
    await AsyncStorage.removeItem(ACCOUNT_KEY);
  }
}

/**
 * Who this device is acting as, as an opaque name to file local records under.
 *
 * The account id rather than its token, so signing back in after the session
 * expired finds the same records. The stored id counts only alongside the
 * token it was saved with. A sign-in from before it was saved is filed by a
 * one-way fingerprint of its token instead, which nobody else can share.
 */
export async function actorScope(): Promise<string> {
  await hydrate();
  if (!authToken) return guestToken ? `guest:${fingerprint(guestToken)}` : 'guest:new';

  const mark = fingerprint(authToken);
  try {
    const saved = JSON.parse((await AsyncStorage.getItem(ACCOUNT_KEY)) ?? 'null') as { id?: unknown; token?: unknown } | null;
    if (saved?.token === mark && typeof saved.id === 'string') return `user:${saved.id}`;
  } catch {
    /* unreadable: fall through */
  }

  return `token:${mark}`;
}

export async function getAuthToken() {
  await hydrate();
  return authToken;
}

/**
 * Forgets who this device is.
 *
 * Used after account deletion. The guest token has to go with the auth token:
 * the server has just destroyed that session, so keeping it locally would mean
 * every subsequent request presenting a token for something that no longer
 * exists. Clearing both lets the next call mint a clean session.
 */
export async function clearIdentity() {
  authToken = null;
  guestToken = null;
  epoch += 1;
  await Promise.all([
    writePersistedAuthToken(null),
    AsyncStorage.removeItem(ACCOUNT_KEY),
    AsyncStorage.removeItem(GUEST_TOKEN_KEY),
  ]);
}

export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly body: unknown,
    /**
     * The request carried a sign-in the server no longer accepts. It answers
     * such a request as a new guest, so a 404 then means "not yours any more",
     * not that the thing is gone.
     */
    readonly sessionExpired = false,
  ) {
    super(message);
  }
}

type RequestOptions = { method?: string; body?: unknown; headers?: Record<string, string> };

/**
 * The single HTTP entry point.
 *
 * Guest-first: the API mints a guest token on first contact and returns it in a
 * header. We persist it and send it back, so browsing, saving and planning all
 * work before there is an account.
 */
export async function api<T>(path: string, options: RequestOptions = {}): Promise<T> {
  await hydrate();

  /* Already somebody. Parallel calls share that token; only the mint is queued. */
  if (authToken || guestToken) return perform<T>(path, options);

  return claimFirstGuest(() => perform<T>(path, options));
}

async function perform<T>(path: string, options: RequestOptions): Promise<T> {
  const sentGuest = guestToken;
  const sentAuth = authToken;

  const headers: Record<string, string> = {
    Accept: 'application/json',
    'X-Client-Platform': 'mobile',
    ...options.headers,
  };

  if (options.body !== undefined) headers['Content-Type'] = 'application/json';
  if (guestToken) headers['X-Guest-Token'] = guestToken;
  if (sentAuth) headers.Authorization = `Bearer ${sentAuth}`;

  let response: Response;
  try {
    response = await fetch(`${API_URL}${path}`, {
      method: options.method ?? 'GET',
      headers,
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
    });
  } catch (cause) {
    throw new ApiError(
      /* The address helps a developer and nobody else. */
      __DEV__ ? `Could not reach the API at ${API_URL}. Is the backend running?` : 'We could not connect. Check your connection and try again.',
      0,
      cause,
    );
  }

  const returned = response.headers.get('x-guest-token');
  if (returned && returned !== guestToken) {
    /*
     * Accept a token from the request that went out as this guest, or from
     * the request that minted the first one. A late response from an earlier
     * token-less call must not overwrite a guest we have already started
     * using — that is how a journey ends up owned by a session the app no
     * longer sends.
     */
    const firstMint = sentGuest === null && guestToken === null;
    const sameGuest = sentGuest !== null && guestToken === sentGuest;

    if (firstMint || sameGuest) {
      guestToken = returned;
      AsyncStorage.setItem(GUEST_TOKEN_KEY, returned).catch(() => {});
    }
  }

  const text = await response.text();
  const { payload, readable } = text ? safeParse(text) : { payload: null, readable: false };

  if (!response.ok) {
    /* Only a guest is given a guest token, so one here means the sign-in was not recognised. */
    throw new ApiError(
      errorMessage(payload, response.status),
      response.status,
      /* A page from a proxy or sign-in portal is not the API's answer; the null says so. */
      readable ? payload : null,
      sentAuth !== null && returned !== null,
    );
  }

  return payload as T;
}

function safeParse(text: string): { payload: unknown; readable: boolean } {
  try {
    return { payload: JSON.parse(text), readable: true };
  } catch {
    return { payload: { message: text.slice(0, 200) }, readable: false };
  }
}

/** Prefer the first Laravel field error over a generic 422 envelope. */
function errorMessage(payload: unknown, status: number): string {
  const body = payload as {
    message?: string;
    errors?: Record<string, string[] | string>;
  } | null;

  const fields = body?.errors;
  if (fields && typeof fields === 'object') {
    for (const value of Object.values(fields)) {
      const first = Array.isArray(value) ? value[0] : value;
      if (typeof first === 'string' && first.trim()) return first;
    }
  }

  if (typeof body?.message === 'string' && body.message.trim()) {
    return body.message;
  }

  return `Request failed (${status})`;
}

export const http = {
  get: <T>(path: string) => api<T>(path),
  post: <T>(path: string, body?: unknown, headers?: Record<string, string>) =>
    api<T>(path, { method: 'POST', body: body ?? {}, headers }),
  patch: <T>(path: string, body: unknown) => api<T>(path, { method: 'PATCH', body }),
  delete: <T>(path: string, body?: unknown) => api<T>(path, { method: 'DELETE', body }),
};
