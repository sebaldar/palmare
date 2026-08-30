// Chiamate all'API di autenticazione (sessione cookie-based, stessa origin
// del backend: nessun bisogno di CORS, "same-origin" è comunque esplicito
// per chiarezza).

const BASE = '/api/auth';

/**
 * @returns {Promise<{ok: boolean, status: number, data: any}>}
 */
async function call(path, method) {
  const response = await fetch(`${BASE}${path}`, {
    method,
    credentials: 'same-origin',
    headers: method === 'POST' ? { 'Content-Type': 'application/json' } : undefined,
    body: undefined,
  });
  const data = await response.json();
  return { ok: response.ok, status: response.status, data };
}

export async function login(email, password) {
  const response = await fetch(`${BASE}/login`, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password }),
  });
  const data = await response.json();
  return { ok: response.ok, status: response.status, data };
}

export async function logout() {
  return call('/logout', 'POST');
}

export async function me() {
  return call('/me', 'GET');
}
