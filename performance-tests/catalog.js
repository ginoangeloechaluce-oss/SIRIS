import http from 'k6/http';
import { check, sleep } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://localhost:8080';
const EMAIL = __ENV.SIRIS_EMAIL;
const PASSWORD = __ENV.SIRIS_PASSWORD;

export const options = {
  scenarios: {
    catalog_load: {
      executor: 'constant-vus',
      vus: Number(__ENV.VUS || 1),
      duration: __ENV.DURATION || '30s',
    },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
  },
};

export function setup() {
  if (!EMAIL || !PASSWORD) {
    throw new Error('Set SIRIS_EMAIL and SIRIS_PASSWORD before running this test.');
  }

  const jar = http.cookieJar();

  const csrfResponse = http.get(`${BASE_URL}/sanctum/csrf-cookie`);

  check(csrfResponse, {
    'CSRF endpoint responds successfully': (r) =>
      r.status >= 200 && r.status < 300,
  });

  const xsrfCookie = jar.cookiesForURL(BASE_URL)['XSRF-TOKEN']?.[0];

  if (!xsrfCookie) {
    throw new Error('CSRF cookie was not received; stopping before login.');
  }

  const loginResponse = http.post(
    `${BASE_URL}/login`,
    JSON.stringify({
      email: EMAIL,
      password: PASSWORD,
    }),
    {
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie),
      },
      redirects: 0,
    }
  );

  const loginOK = check(loginResponse, {
    'login succeeds': (r) => r.status === 200,
  });

  if (!loginOK) {
    throw new Error(`Login failed with HTTP ${loginResponse.status}.`);
  }

  const cookiesAfterLogin = jar.cookiesForURL(BASE_URL);
  console.log(`Cookie names after login: ${Object.keys(cookiesAfterLogin).join(', ') || '(none)'}`);

  const sessionCookieName = 'siris-session';
  const sessionCookie = cookiesAfterLogin[sessionCookieName]?.[0];

  if (!sessionCookie) {
    throw new Error(`Session cookie '${sessionCookieName}' was not received after login.`);
  }

  return {
    sessionCookie,
    xsrfCookie,
  };
}

export default function (data) {
  const jar = http.cookieJar();

  jar.set(BASE_URL, 'siris-session', data.sessionCookie);
  jar.set(BASE_URL, 'XSRF-TOKEN', data.xsrfCookie);

  const response = http.get(`${BASE_URL}/api/catalog`, {
    headers: {
      Accept: 'application/json',
      Origin: BASE_URL,
      Referer: `${BASE_URL}/`,
    },
    tags: {
      transaction: 'catalog_read',
    },
  });

  if (response.status !== 200) {
    console.error(
      `Catalog request failed: HTTP ${response.status}; ` +
      `body=${String(response.body || '').slice(0, 300)}`
    );
  }

  check(response, {
    'catalog returns HTTP 200': (r) => r.status === 200,
    'catalog returns JSON': (r) =>
      (r.headers['Content-Type'] || '').includes('application/json'),
  });

  sleep(1);
}
