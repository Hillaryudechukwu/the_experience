import AsyncStorage from '@react-native-async-storage/async-storage';

import { createLock, GenerationOperationStore } from '../lib/generationOperations';
import { newIdempotencyKey } from '../lib/idempotency';

/* Web Locks make "read, then write" one step across browser tabs. Without
   them (and on a phone, where there is only one runtime) the in-process lock
   applies, and the server still refuses to publish over a newer plan. */
const webLocks = typeof navigator !== 'undefined' && 'locks' in navigator ? navigator.locks : undefined;

/** The builds this device is waiting on, on the same storage as the session. */
export const pendingGenerations = new GenerationOperationStore(
  AsyncStorage,
  createLock(
    webLocks && {
      request: <T>(name: string, task: () => Promise<T>) => webLocks.request(name, task) as Promise<T>,
    },
  ),
  newIdempotencyKey,
);
